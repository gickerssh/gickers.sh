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

        $term = strtolower(self::env('TERM'));
        $termProgram = strtolower(self::env('TERM_PROGRAM'));
        $lcTerminal = strtolower(self::env('LC_TERMINAL'));
        $kittyWindowId = self::env('KITTY_WINDOW_ID');
        $colorTerm = strtolower(self::env('COLORTERM'));

        $isKitty = '' !== $kittyWindowId || str_contains($term, 'kitty') || 'kitty' === $termProgram;
        $isGhostty = str_contains($term, 'ghostty') || str_contains($termProgram, 'ghostty');
        $isCmux = str_contains($termProgram, 'cmux');
        $isWezTerm = 'wezterm' === $termProgram || str_contains($term, 'wezterm');
        $isITerm = 'iterm.app' === $termProgram || 'iterm2' === $lcTerminal;
        $isAlacritty = 'alacritty' === $termProgram || str_contains($term, 'alacritty');
        $isFoot = str_contains($term, 'foot');
        $isRio = 'rio' === $termProgram || str_contains($term, 'rio');
        $isVte = '' !== self::env('VTE_VERSION');
        $isTmux = '' !== self::env('TMUX') || str_starts_with($term, 'tmux') || str_starts_with($term, 'screen');
        $isModern = $isKitty || $isGhostty || $isCmux || $isWezTerm || $isITerm || $isAlacritty || $isFoot || $isRio;
        $isTruecolor = 'truecolor' === $colorTerm || '24bit' === $colorTerm;

        $terminalName = match (true) {
            $isCmux => 'cmux',
            $isKitty => 'kitty',
            $isGhostty => 'ghostty',
            $isWezTerm => 'wezterm',
            $isITerm => 'iterm2',
            $isAlacritty => 'alacritty',
            $isFoot => 'foot',
            $isRio => 'rio',
            '' !== $termProgram => $termProgram,
            '' !== $term => $term,
            default => 'unknown',
        };

        // 1. Kitty Graphics Protocol (Kitty, Ghostty, CMUX, WezTerm)
        $kittyGraphics = self::override('GICKERS_TUI_KITTY_GRAPHICS')
            ?? ('kitty' === $protocol || $isKitty || $isGhostty || $isCmux || $isWezTerm);

        // 2. DEC Mode 2026 Synchronized Output (prevents flicker/tearing)
        $synchronizedOutput = self::override('GICKERS_TUI_SYNC_OUTPUT')
            ?? ($isModern || $isVte || $isTruecolor || str_contains($term, '256color'));

        // 3. OSC 52 Clipboard Copy over SSH
        $osc52Clipboard = self::override('GICKERS_TUI_OSC52')
            ?? ($isModern || $isVte || $isTmux || $isTruecolor || str_contains($term, 'xterm'));

        // 4. Styled / Colored Underlines (SGR 4:x + 58:2::R:G:B)
        $styledUnderlines = self::override('GICKERS_TUI_STYLED_UNDERLINES')
            ?? ($isModern || $isVte || ($isTruecolor && !$isTmux));

        // 5. Kitty Text Sizing Protocol (OSC 66) — only Kitty natively renders it
        // reliably today; terminals without support silently swallow OSC 66 text,
        // so Ghostty/CMUX/iTerm2 stay off unless explicitly opted in.
        $kittyTextSizing = self::override('GICKERS_TUI_TEXT_SIZING')
            ?? $isKitty;

        return new self(
            kittyGraphics: $kittyGraphics,
            synchronizedOutput: $synchronizedOutput,
            osc52Clipboard: $osc52Clipboard,
            styledUnderlines: $styledUnderlines,
            kittyTextSizing: $kittyTextSizing,
            terminalName: $terminalName,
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
