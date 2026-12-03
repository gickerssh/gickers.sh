<?php

declare(strict_types=1);

namespace App\UI\Tui\Render;

use Termstrap\Renderer\TerminalEnhancer as BaseTerminalEnhancer;
use Termstrap\Terminal\Capabilities;

/**
 * Thin adapter delegating to {@see BaseTerminalEnhancer} with {@see TerminalCapabilities}.
 */
final class TerminalEnhancer
{
    public const SYNC_BEGIN = BaseTerminalEnhancer::SYNC_BEGIN;
    public const SYNC_END = BaseTerminalEnhancer::SYNC_END;
    public const KITTY_CLEAR = BaseTerminalEnhancer::KITTY_CLEAR;
    public const KITTY_BORDER_CLEAR = BaseTerminalEnhancer::KITTY_BORDER_CLEAR;

    public static function enhance(string $ansi, ?TerminalCapabilities $caps = null, bool $allowTextSizing = true): string
    {
        return BaseTerminalEnhancer::enhance($ansi, self::toTermstrapCaps($caps), $allowTextSizing);
    }

    public static function wrapSyncOutput(string $output, ?TerminalCapabilities $caps = null): string
    {
        return BaseTerminalEnhancer::wrapSyncOutput($output, self::toTermstrapCaps($caps));
    }

    public static function osc52Copy(string $text): string
    {
        return BaseTerminalEnhancer::osc52Copy($text);
    }

    public static function isCodeBlockLine(string $line): bool
    {
        return BaseTerminalEnhancer::isCodeBlockLine($line);
    }

    /**
     * @param list<string> $lines
     */
    public static function extractCodeBlockAt(array $lines, int $lineIndex, bool $stripPrompts = false): ?string
    {
        return BaseTerminalEnhancer::extractCodeBlockAt($lines, $lineIndex, $stripPrompts);
    }

    /**
     * @param list<string> $lines
     */
    public static function extractFirstCodeBlock(array $lines, int $fromLine = 0): ?string
    {
        return BaseTerminalEnhancer::extractFirstCodeBlock($lines, $fromLine);
    }

    private static function toTermstrapCaps(?TerminalCapabilities $caps): Capabilities
    {
        $caps ??= TerminalCapabilities::detect();

        return new Capabilities(
            kittyGraphics: $caps->kittyGraphics,
            synchronizedOutput: $caps->synchronizedOutput,
            osc52Clipboard: $caps->osc52Clipboard,
            styledUnderlines: $caps->styledUnderlines,
            kittyTextSizing: $caps->kittyTextSizing,
            terminalName: $caps->terminalName,
        );
    }
}
