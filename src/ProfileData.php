<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\DevTool;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\Storage\DocumentCodec;

/** Closed, lossless profile shape shared by import, SQL persistence and export. */
final class ProfileData
{
    public static function Validate(array $Data): void
    {
        self::Keys($Data, ['profiles']);
        self::List($Data['profiles']);
        $Tokens = [];
        foreach ($Data['profiles'] as $Profile) {
            if (!is_array($Profile)) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('A profile must be an array.'),
                    'ender.devtool.profile_structure_invalid',
                );
            }
            $Fields = ['token', 'created_at', 'method', 'path', 'request', 'route', 'exceptions', 'spans', 'status', 'duration_ms', 'memory_bytes', 'response_bytes', 'php'];
            if (array_key_exists('versions', $Profile)) {
                $Fields[] = 'versions';
                self::Keys($Profile['versions'], ['ender', 'odyssey']);
                foreach ($Profile['versions'] as $Version) { if ($Version !== null) { self::Text($Version); } }
            }
            self::Keys($Profile, $Fields);
            foreach (['token', 'method', 'path', 'php'] as $Field) { self::Text($Profile[$Field]); }
            if (preg_match('/\A[a-f0-9]{32}\z/D', $Profile['token']) !== 1 || isset($Tokens[$Profile['token']])) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Invalid or duplicate profile token.'),
                    'ender.devtool.profile_identifier_invalid',
                );
            }
            $Tokens[$Profile['token']] = true;
            foreach (['created_at', 'status', 'memory_bytes', 'response_bytes'] as $Field) { self::Integer($Profile[$Field]); }
            self::Duration($Profile['duration_ms']);
            self::Keys($Profile['request'], ['content_type', 'body_bytes', 'query_keys']);
            self::Text($Profile['request']['content_type']); self::Integer($Profile['request']['body_bytes']);
            self::Strings($Profile['request']['query_keys']);
            if ($Profile['route'] !== null) {
                self::Keys($Profile['route'], ['name', 'pattern', 'parameter_names']);
                foreach (['name', 'pattern'] as $Field) { if ($Profile['route'][$Field] !== null) { self::Text($Profile['route'][$Field]); } }
                self::Strings($Profile['route']['parameter_names']);
            }
            self::List($Profile['exceptions']);
            foreach ($Profile['exceptions'] as $Error) {
                self::Keys($Error, ['class', 'file', 'line', 'trace']);
                self::Text($Error['class']); self::Text($Error['file']); self::Integer($Error['line']); self::List($Error['trace']);
                foreach ($Error['trace'] as $Frame) {
                    self::Keys($Frame, ['file', 'line', 'call']); self::Text($Frame['file']); self::Integer($Frame['line']); self::Text($Frame['call']);
                }
            }
            self::List($Profile['spans']);
            foreach ($Profile['spans'] as $Span) {
                $Keys = ['category', 'label', 'duration_ms', 'success'];
                if (is_array($Span) && array_key_exists('start_ms', $Span)) { $Keys[] = 'start_ms'; self::Duration($Span['start_ms']); }
                if (is_array($Span) && array_key_exists('source', $Span) && in_array('start_ms', $Keys, true)) { $Keys[] = 'source'; self::Text($Span['source']); }
                self::Keys($Span, $Keys);
                self::Text($Span['category']); self::Text($Span['label']); self::Duration($Span['duration_ms']);
                if (!is_bool($Span['success'])) {
                    throw ExceptionMessages::Attach(
                        new \InvalidArgumentException('Span success must be boolean.'),
                        'ender.devtool.span_status_invalid',
                    );
                }
            }
        }
        DocumentCodec::Encode($Data); // Keep the existing size/depth limits; never stored as an SQL payload.
    }

    public static function Equivalent(mixed $Left, mixed $Right): bool
    {
        if (!is_array($Left) || !is_array($Right)) { return $Left === $Right; }
        if (array_is_list($Left) !== array_is_list($Right) || count($Left) !== count($Right)) { return false; }
        foreach ($Left as $Key => $Value) { if (!array_key_exists($Key, $Right) || !self::Equivalent($Value, $Right[$Key])) { return false; } }
        return true;
    }
    private static function Keys(mixed $Value, array $Keys): void
    {
        if (!is_array($Value) || count($Value) !== count($Keys) || array_diff($Keys, array_keys($Value)) !== []) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Unknown or incomplete profile fields; explicit conversion required.'),
                'ender.devtool.profile_schema_invalid',
            );
        }
    }
    private static function List(mixed $Value): void { if (!is_array($Value) || !array_is_list($Value)) {
        throw ExceptionMessages::Attach(
            new \InvalidArgumentException('Ordered profile fields must be lists.'),
            'ender.devtool.profile_list_invalid',
        );
    } }
    private static function Text(mixed $Value): void { if (!is_string($Value)) {
        throw ExceptionMessages::Attach(
            new \InvalidArgumentException('Profile text must be a string.'),
            'ender.devtool.profile_text_invalid',
        );
    } }
    private static function Integer(mixed $Value): void { if (!is_int($Value) || $Value < 0) {
        throw ExceptionMessages::Attach(
            new \InvalidArgumentException('Profile counts and timestamps must be nonnegative integers.'),
            'ender.devtool.profile_numbers_invalid',
        );
    } }
    private static function Duration(mixed $Value): void
    {
        if (!is_float($Value) || !is_finite($Value) || $Value < 0) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Profile durations must preserve their finite float representation.'),
                'ender.devtool.profile_duration_invalid',
            );
        }
    }
    private static function Strings(mixed $Value): void { self::List($Value); foreach ($Value as $Text) { self::Text($Text); } }
}
