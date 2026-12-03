<?php

declare(strict_types=1);

namespace App\UI\Tui\Render;

use App\Shared\Infrastructure\Process\MinimalProcessEnv;

/**
 * Immutable snapshot of modern terminal capabilities detected from the
 * environment (Kitty, Ghostty, CMUX, WezTerm, iTerm2, Alacritty, etc.).
 *
 * Every capability can be explicitly toggled via `GICKERS_TUI_*` environment
 * variables (`1`/`true`/`on` or `0`/`false`/`off`) for testing or user override.
 */
final readonly class TerminalCapabilities
{
    public function __construct(
        public bool $kittyGraphics = false,
        public bool $synchronizedOutput = false,
        public bool $osc52Clipboard = false,
        public bool $styledUnderlines = false,
        public bool $kittyTextSizing = false,
        public string $terminalName = 'unknown',
    ) {
    }

    public static function detect(): self
    {
        $protocol = MinimalProcessEnv::applyTerminalImageProtocolHint();
        $base = \Termstrap\Terminal\Capabilities::detect($protocol);

        return new self(
            kittyGraphics: self::override('GICKERS_TUI_KITTY_GRAPHICS') ?? $base->kittyGraphics,
            synchronizedOutput: self::override('GICKERS_TUI_SYNC_OUTPUT') ?? $base->synchronizedOutput,
            osc52Clipboard: self::override('GICKERS_TUI_OSC52') ?? $base->osc52Clipboard,
            styledUnderlines: self::override('GICKERS_TUI_STYLED_UNDERLINES') ?? $base->styledUnderlines,
            kittyTextSizing: self::override('GICKERS_TUI_TEXT_SIZING') ?? $base->kittyTextSizing,
            terminalName: $base->terminalName,
        );
    }

    private static function env(string $name): string
    {
        $val = getenv($name);
        if (\is_string($val) && '' !== trim($val)) {
            return trim($val);
        }
        if (isset($_ENV[$name]) && \is_string($_ENV[$name]) && '' !== trim($_ENV[$name])) {
            return trim($_ENV[$name]);
        }
        if (isset($_SERVER[$name]) && \is_string($_SERVER[$name]) && '' !== trim($_SERVER[$name])) {
            return trim($_SERVER[$name]);
        }

        return '';
    }

    private static function override(string $name): ?bool
    {
        $raw = strtolower(self::env($name));
        if ('' === $raw) {
            return null;
        }
        if (\in_array($raw, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (\in_array($raw, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return null;
    }
}
