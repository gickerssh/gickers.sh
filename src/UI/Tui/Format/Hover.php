<?php

declare(strict_types=1);

namespace App\UI\Tui\Format;

use Symfony\Component\Tui\Ansi\AnsiUtils;

/**
 * Hover highlight helper: overlays a background (and underline) on a visible
 * column range of an ANSI line without disturbing the surrounding styles.
 */
final class Hover
{
    /** TokyoNight selection background (#3b4261) + underline. */
    public const STYLE = "\e[48;2;59;66;97m\e[4m";

    /** Subtle full-row highlight (#292e42), no underline. */
    public const ROW_STYLE = "\e[48;2;41;46;66m";

    public static function range(string $line, int $startCol, int $endCol, string $style = self::STYLE): string
    {
        $total = AnsiUtils::visibleWidth($line);
        $endCol = min($endCol, $total);
        if ($startCol < 0 || $endCol <= $startCol) {
            return $line;
        }

        $before = 0 === $startCol ? '' : AnsiUtils::sliceByColumn($line, 0, $startCol);
        $mid = AnsiUtils::sliceByColumn($line, $startCol, $endCol - $startCol);
        $after = $endCol >= $total ? '' : AnsiUtils::sliceByColumn($line, $endCol, $total - $endCol);

        // Keep the replayed leading SGR state first, then force the hover style,
        // and re-apply it after any reset inside the span.
        $leading = '';
        if (1 === preg_match('/^((?:\e\[[0-9;:]*m)*)(.*)$/s', $mid, $m)) {
            $leading = $m[1];
            $mid = $m[2];
        }
        $mid = preg_replace('/\e\[0?m/', "\e[m" . $style, $mid) ?? $mid;

        return $before . $leading . $style . $mid . "\e[24m\e[49m" . $after;
    }
}
