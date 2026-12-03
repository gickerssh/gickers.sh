<?php

declare(strict_types=1);

namespace App\UI\Tui\Debug;

/**
 * Lightweight JSONL event tracer for TUI interactions (mouse motion, hover
 * detection, animation steps, key presses).
 *
 * Disabled by default (zero overhead in production). Enable via:
 * - `TUI_DEBUG=1` (writes to `var/log/tui-debug.jsonl` or `TUI_DEBUG_LOG`)
 * - `TuiDebugTracer::enable('/path/to/file.jsonl')` (e.g. `--debug-tui`)
 */
final class TuiDebugTracer
{
    private static ?bool $enabled = null;
    private static ?string $logPath = null;

    public static function isEnabled(): bool
    {
        if (null !== self::$enabled) {
            return self::$enabled;
        }

        $env = $_ENV['TUI_DEBUG'] ?? $_SERVER['TUI_DEBUG'] ?? getenv('TUI_DEBUG');
        $logEnv = $_ENV['TUI_DEBUG_LOG'] ?? $_SERVER['TUI_DEBUG_LOG'] ?? getenv('TUI_DEBUG_LOG');

        self::$enabled = ('1' === (string) $env || 'true' === strtolower((string) $env))
            || (\is_string($logEnv) && '' !== trim($logEnv));

        if (self::$enabled && null === self::$logPath) {
            self::$logPath = (\is_string($logEnv) && '' !== trim($logEnv))
                ? trim($logEnv)
                : \dirname(__DIR__, 4) . '/var/log/tui-debug.jsonl';
        }

        return self::$enabled;
    }

    public static function enable(?string $logPath = null): void
    {
        self::$enabled = true;
        self::$logPath = $logPath ?? (\dirname(__DIR__, 4) . '/var/log/tui-debug.jsonl');
    }

    public static function disable(): void
    {
        self::$enabled = false;
        self::$logPath = null;
    }

    public static function getLogPath(): ?string
    {
        self::isEnabled();

        return self::$logPath;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function log(string $event, array $data = []): void
    {
        if (!self::isEnabled() || null === self::$logPath) {
            return;
        }

        $dir = \dirname(self::$logPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $payload = [
            'ts' => round(microtime(true), 4),
            'event' => $event,
            'data' => $data,
        ];

        $json = json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if (false !== $json) {
            @file_put_contents(self::$logPath, $json . "\n", \FILE_APPEND | \LOCK_EX);
        }
    }
}
