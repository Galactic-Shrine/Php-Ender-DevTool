import { init, graphic, use } from 'echarts/core';
import { CustomChart } from 'echarts/charts';
import { GridComponent, DataZoomComponent } from 'echarts/components';
import { CanvasRenderer } from 'echarts/renderers';

use([CustomChart, GridComponent, DataZoomComponent, CanvasRenderer]);

const Colors = { routing: '#80b4ff', controller: '#b5a0ff', odyssey: '#efb770', sql: '#76dfb1', custom: '#9eafff' };
for (const Root of document.querySelectorAll('[data-dt-interactive]')) {
    const Plot = Root.querySelector('[data-dt-plot]');
    const Style = getComputedStyle(Root);
    const Color = (Name, Fallback) => Style.getPropertyValue('--dt-' + Name).trim() || Fallback;
    const Labels = {
        rangeSeparator: 'à', startLabel: 'début', durationLabel: 'durée', errorLabel: 'erreur',
        detailPrompt: 'Sélectionne une barre ou une opération pour afficher son détail.',
        operationsLabel: 'opérations', chooseOperation: 'Choisir une opération',
        emptyFilter: 'Aucune opération pour ce filtre et ce seuil.',
        ...Root.dataset,
    };
    const Filter = Root.querySelector('[data-dt-filter]');
    const Minimum = Root.querySelector('[data-dt-minimum]');
    const Count = Root.querySelector('[data-dt-count]');
    const Detail = Root.querySelector('[data-dt-detail]');
    const RangeLabel = Root.querySelector('[data-dt-window]');
    const Selection = Root.querySelector('[data-dt-selection]');
    const Table = Root.parentElement.querySelector('[data-dt-timeline-rows]');
    const Duration = Number(Root.dataset.duration);
    const Rows = [...Table.querySelectorAll('[data-dt-start]')].map((Row, Index) => ({
        index: Index,
        label: Row.querySelector('[data-dt-type]').textContent.trim(),
        subject: Row.querySelector('[data-dt-subject]')?.textContent.trim() ?? '',
        source: Row.querySelector('[data-dt-source]')?.textContent.trim() ?? '',
        start: Number(Row.dataset.dtStart),
        duration: Number(Row.dataset.dtDuration),
        kind: Object.hasOwn(Colors, Row.dataset.dtKind) ? Row.dataset.dtKind : 'custom',
        success: Row.dataset.dtSuccess === '1',
    })).filter((Row) => Number.isFinite(Row.start) && Row.start >= 0 && Number.isFinite(Row.duration) && Row.duration >= 0);
    if (!Rows.length || !Number.isFinite(Duration) || Duration < 0) continue;

    const Max = Math.max(0.001, Duration);
    const Reset = [0, 100];
    let WindowRange = [...Reset];
    let Chart;
    let Visible = Rows;
    const ShowRange = () => {
        RangeLabel.textContent = WindowRange.map((Limit) => (Max * Limit / 100).toFixed(2)).join(' ' + Labels.rangeSeparator + ' ') + ' ms';
    };
    const Describe = (Row) => {
        Detail.textContent = Row
            ? `${Row.label}${Row.subject ? ' · ' + Row.subject : ''}${Row.source ? ' · ' + Row.source : ''} · ${Labels.startLabel} ${Row.start.toFixed(3)} ms · ${Labels.durationLabel} ${Row.duration.toFixed(3)} ms${Row.success ? '' : ' · ' + Labels.errorLabel}`
            : Labels.detailPrompt;
    };
    const Render = () => {
        const Threshold = Math.max(0, Minimum.valueAsNumber || 0);
        Visible = Rows.filter((Row) => Row.duration >= Threshold && (Filter.value === 'all' || Row.kind === Filter.value));
        Count.textContent = Visible.length + ' / ' + Rows.length + ' ' + Labels.operationsLabel;
        Selection.replaceChildren(new Option(Labels.chooseOperation, ''));
        Visible.forEach((Row, Index) => Selection.add(new Option(Row.label + (Row.subject ? ' · ' + Row.subject : '') + ' · ' + Row.start.toFixed(3) + ' ms', String(Index))));
        Selection.disabled = Visible.length === 0;
        Describe(null);
        if (!Visible.length) Detail.textContent = Labels.emptyFilter;
        ShowRange();
        Plot.style.height = Math.min(540, Math.max(210, Visible.length * 22 + 105)) + 'px';
        Chart.clear();
        Chart.resize();
        Chart.setOption({
            animation: false,
            textStyle: { color: Color('muted', '#b8c7df') },
            grid: { left: 102, right: 22, top: 14, bottom: 69 },
            xAxis: { type: 'value', min: 0, max: Max, axisLabel: { color: Color('muted', '#b8c7df'), formatter: '{value} ms' }, splitLine: { lineStyle: { color: Color('border', '#2c3a52') } } },
            yAxis: { type: 'category', inverse: true, data: Visible.map((Row) => Row.label), axisLabel: { color: Color('ink-strong', '#dce8f8'), width: 90, overflow: 'truncate' } },
            dataZoom: [{ type: 'slider', xAxisIndex: 0, filterMode: 'none', start: WindowRange[0], end: WindowRange[1], bottom: 13, height: 18, showDetail: false },
                { type: 'inside', xAxisIndex: 0, filterMode: 'none', zoomOnMouseWheel: 'ctrl', moveOnMouseMove: true }],
            series: [{ type: 'custom', clip: true, encode: { x: [1, 2], y: 0 },
                data: Visible.map((Row, Index) => [Index, Row.start, Math.min(Max, Row.start + Row.duration)]),
                renderItem: (Params, Api) => {
                    const Row = Visible[Params.dataIndex];
                    const Y = Api.value(0);
                    const Start = Api.coord([Api.value(1), Y]);
                    const End = Api.coord([Api.value(2), Y]);
                    const Height = Math.min(15, Api.size([0, 1])[1] * 0.62);
                    const Shape = graphic.clipRectByRect({ x: Start[0], y: Start[1] - Height / 2, width: Math.max(2, End[0] - Start[0]), height: Height }, Params.coordSys);
                    return Shape ? { type: 'rect', shape: Shape, style: { fill: Row.success ? Colors[Row.kind] : Color('error', '#ffa6af') } } : null;
                },
            }],
        }, { notMerge: true });
    };
    const Zoom = (Start, End) => Chart.dispatchAction({ type: 'dataZoom', start: Start, end: End });
    try {
        Root.hidden = false;
        Chart = init(Plot, null, { renderer: 'canvas' });
        Render();
        Chart.on('datazoom', () => {
            const ZoomState = Chart.getOption().dataZoom[0];
            WindowRange = [ZoomState.start, ZoomState.end];
            ShowRange();
        });
        Chart.on('click', 'series', (Event) => {
            const Row = Visible[Event.dataIndex];
            if (Row) { Selection.value = String(Event.dataIndex); Describe(Row); }
        });
        Filter.addEventListener('change', Render);
        Minimum.addEventListener('input', Render);
        Selection.addEventListener('change', () => Describe(Selection.value === '' ? null : Visible[Number(Selection.value)]));
        Root.querySelector('[data-dt-reset]').addEventListener('click', () => { Filter.value = 'all'; Minimum.value = '0'; WindowRange = [...Reset]; Render(); });
        Root.querySelector('[data-dt-zoom-in]').addEventListener('click', () => {
            const [Start, End] = WindowRange;
            if (End - Start > 2) Zoom(Start + (End - Start) / 4, End - (End - Start) / 4);
        });
        Root.querySelector('[data-dt-zoom-out]').addEventListener('click', () => {
            const [Start, End] = WindowRange;
            Zoom(Math.max(0, Start - (End - Start) / 2), Math.min(100, End + (End - Start) / 2));
        });
        new ResizeObserver(() => Chart.resize()).observe(Plot);
        Root.dataset.dtReady = '1';
    } catch (Error) {
        Chart?.dispose();
        Root.hidden = true;
        console.warn('Ender DevTool: interactive timeline unavailable.');
    }
}
