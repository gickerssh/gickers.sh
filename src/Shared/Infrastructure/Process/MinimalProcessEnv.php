<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Process;

/**
 * Builds a Symfony Process environment map that explicitly clears inherited parent
 * variables (by setting them to `false`) except an explicit allowlist.
 */
final class MinimalProcessEnv
{
    /** @var list<string> */
    public const DEFAULT_PASSTHROUGH = [
        'PATH',
        'HOME',
        'TMPDIR',
        'TZ',
        'LANG',
        'LC_ALL',
    ];

    /**
     * @param array<string, string> $overrides
     * @param list<string>          $passthroughKeys
     *
     * @return array<string, string|false>
     */
    public static function build(
        array $overrides = [],
        array $passthroughKeys = self::DEFAULT_PASSTHROUGH,
    ): array {
        $env = [];

        foreach (array_keys(getenv()) as $key) {
            $env[$key] = false;
        }
        foreach (array_keys($_ENV) as $key) {
            if (\is_string($key)) {
                $env[$key] = false;
            }
        }
        foreach ($_SERVER as $key => $value) {
            if (\is_string($key) && (\is_string($value) || \is_int($value) || \is_float($value))) {
                $env[$key] = false;
            }
        }

        foreach ($passthroughKeys as $key) {
            $val = getenv($key);
            if (false === $val && isset($_ENV[$key]) && \is_string($_ENV[$key])) {
                $val = $_ENV[$key];
            }
            if (false === $val && isset($_SERVER[$key]) && \is_string($_SERVER[$key])) {
                $val = $_SERVER[$key];
            }
            if (\is_string($val)) {
                $env[$key] = $val;
            }
        }

        foreach ($overrides as $key => $value) {
            $env[$key] = $value;
        }

        return $env;
    }

    /**
     * Detects terminals compatible with the Kitty Graphics Protocol that Termstrap's
     * built-in detector does not yet recognize (e.g. CMUX, Ghostty) and sets
     * `TERMSTRAP_IMAGE_PROTOCOL=kitty` when no explicit override is present.
     */
    public static function applyTerminalImageProtocolHint(): string
    {
        $override = self::readVar('TERMSTRAP_IMAGE_PROTOCOL');
        if ('' !== $override) {
            return strtolower($override);
        }

        $term = strtolower(self::readVar('TERM'));
        $termProgram = strtolower(self::readVar('TERM_PROGRAM'));
        $lcTerminal = strtolower(self::readVar('LC_TERMINAL'));

        if (
            str_contains($term, 'kitty')
            || str_contains($term, 'ghostty')
            || str_contains($termProgram, 'cmux')
            || str_contains($termProgram, 'ghostty')
            || 'kitty' === $termProgram
            || 'wezterm' === $termProgram
        ) {
            putenv('TERMSTRAP_IMAGE_PROTOCOL=kitty');

            return 'kitty';
        }

        if ('iterm.app' === $termProgram || 'iterm2' === $lcTerminal) {
            return 'iterm2';
        }

        return 'auto';
    }

    private static function readVar(string $key): string
    {
        $val = getenv($key);
        if (\is_string($val) && '' !== trim($val)) {
            return trim($val);
        }
        if (isset($_ENV[$key]) && \is_string($_ENV[$key]) && '' !== trim($_ENV[$key])) {
            return trim($_ENV[$key]);
        }
        if (isset($_SERVER[$key]) && \is_string($_SERVER[$key]) && '' !== trim($_SERVER[$key])) {
            return trim($_SERVER[$key]);
        }

        return '';
    }
}
