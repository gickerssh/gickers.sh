<?php

declare(strict_types=1);

namespace App\UI\Tui\Render;

/**
 * Atomic disk cache for rendered Termstrap document lines keyed by
 * filename, content hash, target width, terminal capabilities, and cached
 * remote-image override state.
 */
final class DocumentCache
{
    private const CACHE_VERSION = 'v2';

    private readonly string $dir;

    public function __construct(?string $cacheDir = null)
    {
        $preferred = $cacheDir ?? (\dirname(__DIR__, 4) . '/var/cache/tui_docs');
        $this->dir = self::ensureWritableDir($preferred) ?? (sys_get_temp_dir() . '/gickers_tui_docs');
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0o775, true);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    public function buildKey(string $filename, string $content, int $width, array $options = []): string
    {
        $caps = TerminalCapabilities::detect();
        $capsSig = \sprintf(
            '%s:%d%d%d%d',
            MinimalProcessEnvKey::imageProtocolHint(),
            (int) $caps->kittyGraphics,
            (int) $caps->styledUnderlines,
            (int) $caps->kittyTextSizing,
            (int) $caps->synchronizedOutput,
        );

        $overrides = $options['image_path_overrides'] ?? [];
        $overrideSig = \is_array($overrides) && [] !== $overrides ? md5(serialize($overrides)) : '';
        $textSizing = \is_string($options['text_sizing'] ?? null) ? $options['text_sizing'] : 'none';
        $remoteMode = \is_string($options['remote_images'] ?? null) ? $options['remote_images'] : 'auto';

        return md5(implode('|', [
            self::CACHE_VERSION,
            $filename,
            md5($content),
            (string) $width,
            $capsSig,
            $textSizing,
            $remoteMode,
            $overrideSig,
        ]));
    }

    /**
     * @return list<string>|null
     */
    public function get(string $key): ?array
    {
        $path = $this->pathFor($key);
        if (!is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if (false === $raw || '' === $raw) {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);
        if (!\is_array($decoded)) {
            return null;
        }

        /** @var list<string> $lines */
        $lines = array_values(array_filter($decoded, static fn (mixed $line): bool => \is_string($line)));

        return $lines;
    }

    /**
     * @param list<string> $lines
     */
    public function put(string $key, array $lines): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0o775, true)) {
            return;
        }

        $target = $this->pathFor($key);
        $tmp = $target . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.tmp';
        try {
            $encoded = json_encode($lines, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Throwable) {
            return;
        }

        if (false !== @file_put_contents($tmp, $encoded)) {
            if (!@rename($tmp, $target)) {
                @unlink($tmp);
            }
        }
    }

    private function pathFor(string $key): string
    {
        return $this->dir . '/' . $key . '.json';
    }

    private static function ensureWritableDir(string $dir): ?string
    {
        if (is_dir($dir) && is_writable($dir)) {
            return $dir;
        }
        if (!is_dir($dir) && @mkdir($dir, 0o775, true) && is_writable($dir)) {
            return $dir;
        }

        return null;
    }
}

/**
 * @internal lightweight helper without touching $_ENV/$_SERVER directly in cache keys.
 */
final class MinimalProcessEnvKey
{
    public static function imageProtocolHint(): string
    {
        $caps = TerminalCapabilities::detect();

        return $caps->kittyGraphics ? 'kitty' : 'blocks';
    }
}
