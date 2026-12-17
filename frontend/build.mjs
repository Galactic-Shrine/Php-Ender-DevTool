import { build } from 'esbuild';
import { readFile, writeFile } from 'node:fs/promises';

const Legal = [];
for (const Name of ['echarts', 'zrender', 'tslib']) {
    for (const File of ['LICENSE', 'NOTICE', 'CopyrightNotice.txt']) {
        try {
            const Text = await readFile(new URL('../node_modules/' + Name + '/' + File, import.meta.url), 'utf8');
            Legal.push(Name + ' / ' + File + '\n' + Text.trim());
        } catch (Error) {
            if (Error.code !== 'ENOENT') throw Error;
        }
    }
}
await build({
    entryPoints: ['frontend/timeline.js'], bundle: true, minify: true,
    format: 'iife', target: 'es2022', outfile: 'assets/devtool-timeline.min.js',
    legalComments: 'eof',
});
await writeFile('assets/devtool-timeline-LICENSE.txt', Legal.join('\n\n') + '\n');
