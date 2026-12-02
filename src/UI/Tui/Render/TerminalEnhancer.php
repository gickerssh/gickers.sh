<?php

declare(strict_types=1);

namespace App\UI\Tui\Render;

/**
 * Progressive-enhancement ANSI post-processor for modern terminals:
 *
 * 1. DEC Mode 2026 Synchronized Output (flicker-free frame/document writes)
 * 2. OSC 52 Clipboard Copy (copy commands/code blocks cleanly over SSH)
 * 3. Styled & Colored Underlines (SGR 4:x + 58:2::R:G:B on headings & links)
 * 4. Kitty Text Sizing Protocol (OSC 66 2x headings on Kitty v0.40+)
 * 5. Kitty Graphics 3px Thin Left Borders for code blocks (copy-paste safe, scroll-safe)
 */
final class TerminalEnhancer
{
    public const SYNC_BEGIN = "\x1b[?2026h";
    public const SYNC_END = "\x1b[?2026l";
    public const KITTY_CLEAR = "\x1b_Ga=d,q=2\x1b\\";
    /** IDs reserved for the per-cell code-block border images. */
    public const KITTY_BORDER_CLEAR = "\x1b_Ga=d,d=r,x=500000,y=500999,q=2\x1b\\";

    /** @var array<string, string> cache key "r,g,b|bgR,bgG,bgB" => base64 PNG */
    private static array $borderPngCache = [];

    /**
     * Apply all enabled visual enhancements to rendered Termstrap ANSI output.
     */
    public static function enhance(string $ansi, ?TerminalCapabilities $caps = null, bool $allowTextSizing = true): string
    {
        $caps ??= TerminalCapabilities::detect();

        if ($caps->styledUnderlines) {
            $ansi = self::applyStyledUnderlines($ansi);
        }

        if ($allowTextSizing && $caps->kittyTextSizing) {
            $ansi = self::applyKittyTextSizing($ansi);
        }
        if (str_contains($ansi, "\x1b]66;")) {
            $ansi = self::clampOsc66LinePadding($ansi);
        }

        if ($caps->kittyGraphics) {
            $ansi = self::applyKittyCodeBorders($ansi);
        }

        return $ansi;
    }

    /**
     * Wrap output in DEC Mode 2026 synchronized output delimiters when supported.
     */
    public static function wrapSyncOutput(string $output, ?TerminalCapabilities $caps = null): string
    {
        $caps ??= TerminalCapabilities::detect();
        if (!$caps->synchronizedOutput || '' === $output) {
            return $output;
        }

        return self::SYNC_BEGIN . $output . self::SYNC_END;
    }

    /**
     * Build an OSC 52 clipboard write sequence (works transparently over SSH).
     */
    public static function osc52Copy(string $text): string
    {
        return "\x1b]52;c;" . base64_encode($text) . "\x1b\\";
    }

    /**
     * Upgrade H1/H2 headings and OSC 8 hyperlinks with SGR 4:x + 58:2::R:G:B
     * colored underlines (Tokyo Night palette).
     */
    public static function applyStyledUnderlines(string $ansi): string
    {
        // H1 headings (# Title): straight blue underline (#7aa2f7)
        $ansi = (string) preg_replace(
            '/(\x1b\[1;38;2;122;162;247m\x1b\[38;2;65;72;104m#\x1b\[m )(\x1b\[1;38;2;122;162;247m)([^\x1b\r\n]+)(\x1b\[m)/',
            "$1\x1b[1;4:1;58:2::122:162:247;38;2;122;162;247m$3\x1b[59;24m$4",
            $ansi
        );

        // H2 headings (## Section): subtle dotted slate-blue underline (#414868)
        $ansi = (string) preg_replace(
            '/(\x1b\[1;38;2;192;202;245m\x1b\[38;2;65;72;104m##\x1b\[m )(\x1b\[1;38;2;192;202;245m)([^\x1b\r\n]+)(\x1b\[m)/',
            "$1\x1b[1;4:4;58:2::122:162:247;38;2;192;202;245m$3\x1b[59;24m$4",
            $ansi
        );

        // OSC 8 hyperlinks: upgrade plain underline to dotted cyan (#7dcfff) underline
        $ansi = (string) preg_replace(
            '/(\x1b\]8;[^;\x1b]*;[^\x1b\x07]+(?:\x1b\\\\|\x07))\x1b\[4m/',
            "$1\x1b[4:4;58:2::125:207:255m",
            $ansi
        );

        return $ansi;
    }

    /**
     * Render H1/H2/H3 headings with scaled text using Kitty's OSC 66 Text Sizing Protocol:
     * - H1 (`#`):   s=2 (2.0x, reserves 1 blank line below)
     * - H2 (`##`):  s=2:n=3:d=4:v=1 (1.5x, bottom-aligned, reserves 1 blank line below)
     * - H3 (`###`): s=2:n=5:d=8:v=1 (1.25x, bottom-aligned, reserves 1 blank line below)
     */
    public static function applyKittyTextSizing(string $ansi): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $ansi);
        if (false === $lines) {
            return $ansi;
        }

        $scales = [
            1 => 's=2',
            2 => 's=2:n=3:d=4:v=1',
            3 => 's=2:n=5:d=8:v=1',
        ];

        $out = [];
        foreach ($lines as $line) {
            if (1 === preg_match('/^(\s*)\x1b\[[^\x1b]*m\x1b\[38;2;65;72;104m(#{1,3})\x1b\[m (\x1b\[[^\x1b]*m)([^\x1b\r\n]+?)\x1b\[/', $line, $m)) {
                $indent = $m[1];
                $level = \strlen($m[2]);
                $style = $m[3];
                $title = trim($m[4]);
                if ('' !== $title && isset($scales[$level])) {
                    $out[] = $indent . $style . "\x1b]66;" . $scales[$level] . ';' . $title . "\x1b\\\x1b[m";
                    $out[] = '';
                    continue;
                }
            }
            $out[] = $line;
        }

        return implode("\n", $out);
    }

    /**
     * Trim excess trailing spaces appended by Termstrap when padding lines that
     * contain Kitty OSC 66 sequences (whose cell advance equals `s * len(text)`
     * rather than 0), preventing line-wrap and vertical scroll drift in Kitty.
     */
    private static function clampOsc66LinePadding(string $ansi): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $ansi);
        if (false === $lines) {
            return $ansi;
        }

        $count = \count($lines);
        for ($i = 0; $i < $count; ++$i) {
            $line = $lines[$i];
            if (!str_contains($line, "\x1b]66;")) {
                continue;
            }
            $maxScale = 1;
            if (preg_match_all('/\x1b\]66;([^;\x07\x1b]*);([^\x07\x1b]*)(?:\x07|\x1b\\\\)/', $line, $matches, \PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    if (1 === preg_match('/(?:^|:)s=(\d+)/', $m[1], $sm)) {
                        $maxScale = max($maxScale, (int) $sm[1]);
                    }
                }
            }
            // Strip trailing padding spaces after OSC 66 so the line never exceeds terminal width
            if (1 === preg_match('/^(.*?)( +)((?:\x1b\[[0-9;:]*m)*)$/', $line, $pm)) {
                $line = $pm[1] . $pm[3];
            }
            $lines[$i] = $line;

            // Keep reserved companion rows below multi-row OSC 66 (s=2, s=3) completely empty:
            // writing spaces over row 2 of an s=2 multicell glyph erases the glyph in Kitty!
            for ($r = 1; $r < $maxScale && ($i + $r) < $count; ++$r) {
                if ('' === trim(preg_replace('/\x1b\[[0-9;:]*m/', '', $lines[$i + $r]) ?? '')) {
                    $lines[$i + $r] = '';
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Replace Termstrap's 1-cell `border-style: background` code-block left border
     * with a crisp 3px Kitty Graphics PNG overlay on top of a plain space cell.
     *
     * Because each line gets its own 1x1 cell (`c=1,r=1,C=1`) inline graphic over
     * a space character:
     * - Copy-paste produces zero border characters (just a normal space).
     * - Vertical scrolling clips cleanly line-by-line with no overflow.
     */
    public static function applyKittyCodeBorders(string $ansi): string
    {
        if (!\function_exists('imagecreatetruecolor') || !\function_exists('imagepng')) {
            return $ansi;
        }

        // Keep image IDs in a dedicated range. Kitty graphics are independent
        // from the text screen, so erasing a row while scrolling does not erase
        // an inline image that used to occupy that row. The TUI clears this
        // range before a viewport scroll, without touching document images or
        // animated hover images.
        $nextImageId = 500000;

        // Full-height code-block left border cells
        $ansi = (string) preg_replace_callback(
            '/\x1b\[48;2;(\d+);(\d+);(\d+)m \x1b\[m(?=\x1b\[48;2;(\d+);(\d+);(\d+)m)/',
            static function (array $m) use (&$nextImageId): string {
                $r = (int) $m[1];
                $g = (int) $m[2];
                $b = (int) $m[3];
                $bgR = (int) $m[4];
                $bgG = (int) $m[5];
                $bgB = (int) $m[6];

                // Only enhance borders adjacent to a code-block surface. The
                // elevated TUI surface (#24283b) is deliberately excluded: it
                // is used by section panels and would create fake vertical
                // code borders across the whole document.
                if ($bgR > 60 || $bgG > 65 || $bgB > 85) {
                    return $m[0];
                }

                $b64 = self::buildBorderPngBase64($r, $g, $b, $bgR, $bgG, $bgB, 'full');
                if (null === $b64) {
                    return $m[0];
                }

                return \sprintf(
                    "\x1b_Ga=T,f=100,q=2,s=12,v=24,c=1,r=1,C=1,i=%d;%s\x1b\\\x1b[48;2;%d;%d;%dm \x1b[m",
                    $nextImageId++,
                    $b64,
                    $bgR,
                    $bgG,
                    $bgB,
                );
            },
            $ansi
        );

        // Half-line vertical padding cap borders (`▄` top cap / `▀` bottom cap)
        return (string) preg_replace_callback(
            '/\x1b\[38;2;(\d+);(\d+);(\d+)m([▄▀])\x1b\[m(?=\x1b\[38;2;(\d+);(\d+);(\d+)m\4)/u',
            static function (array $m) use (&$nextImageId): string {
                $r = (int) $m[1];
                $g = (int) $m[2];
                $b = (int) $m[3];
                $glyph = $m[4];
                $bgR = (int) $m[5];
                $bgG = (int) $m[6];
                $bgB = (int) $m[7];

                if ($bgR > 60 || $bgG > 65 || $bgB > 85) {
                    return $m[0];
                }

                $half = '▄' === $glyph ? 'bottom' : 'top';
                $b64 = self::buildBorderPngBase64($r, $g, $b, $bgR, $bgG, $bgB, $half);
                if (null === $b64) {
                    return $m[0];
                }

                return \sprintf(
                    "\x1b_Ga=T,f=100,q=2,s=12,v=24,c=1,r=1,C=1,i=%d;%s\x1b\\ ",
                    $nextImageId++,
                    $b64,
                );
            },
            $ansi
        );
    }

    /**
     * Extract copyable command/code text from a rendered ScrollWidget line array
     * at the given line index.
     *
     * When $singleCommand is true (e.g. clicking a line), returns that specific
     * command line if it is a non-empty, non-comment line; otherwise returns all
     * non-empty command lines of the surrounding code block.
     *
     * @param list<string> $lines
     */
    public static function extractCodeBlockAt(array $lines, int $lineIndex, bool $singleCommand = true): ?string
    {
        if (!isset($lines[$lineIndex]) || !self::isCodeBlockLine($lines[$lineIndex])) {
            return null;
        }

        if ($singleCommand) {
            $clicked = self::cleanCodeLine($lines[$lineIndex]);
            if ('' !== $clicked && !str_starts_with($clicked, '#')) {
                return $clicked;
            }
        }

        $start = $lineIndex;
        while ($start > 0 && self::isCodeBlockLine($lines[$start - 1])) {
            --$start;
        }
        $end = $lineIndex;
        $max = \count($lines) - 1;
        while ($end < $max && self::isCodeBlockLine($lines[$end + 1])) {
            ++$end;
        }

        $commands = [];
        for ($i = $start; $i <= $end; ++$i) {
            $clean = self::cleanCodeLine($lines[$i]);
            if ('' !== $clean && !str_starts_with($clean, '#')) {
                $commands[] = $clean;
            }
        }

        if ([] === $commands) {
            return null;
        }

        return implode("\n", $commands);
    }

    /**
     * Find the first code block anywhere in the visible viewport (or document)
     * for keyboard yank (`y`).
     *
     * @param list<string> $lines
     */
    public static function extractFirstCodeBlock(array $lines, int $fromLine = 0): ?string
    {
        $total = \count($lines);
        for ($i = max(0, $fromLine); $i < $total; ++$i) {
            if (self::isCodeBlockLine($lines[$i])) {
                $extracted = self::extractCodeBlockAt($lines, $i, false);
                if (null !== $extracted) {
                    return $extracted;
                }
            }
        }

        return null;
    }

    public static function isCodeBlockLine(string $line): bool
    {
        // Matches code-block backgrounds only. #24283b is the shared elevated
        // surface for panels/sections, not a code block.
        return str_contains($line, "\x1b[48;2;26;27;38m")
            || str_contains($line, "\x1b[48;2;31;35;53m");
    }

    private static function cleanCodeLine(string $line): string
    {
        // Strip Kitty APC graphics, OSC, DCS, and CSI SGR sequences
        $stripped = preg_replace('/\x1b_[^\x1b]*\x1b\\\\|\x1b\][^\x07\x1b]*(?:\x07|\x1b\\\\)|\x1bP[^\x1b]*\x1b\\\\|\x1b\[[0-9;:?]*[A-Za-z]/', '', $line) ?? $line;

        return trim($stripped);
    }

    /**
     * Generate a tiny 12x24 PNG with a 3px colored left border and 9px code background.
     *
     * @param 'full'|'bottom'|'top' $verticalHalf
     */
    private static function buildBorderPngBase64(int $r, int $g, int $b, int $bgR, int $bgG, int $bgB, string $verticalHalf = 'full'): ?string
    {
        $key = \sprintf('%d,%d,%d|%d,%d,%d|%s', $r, $g, $b, $bgR, $bgG, $bgB, $verticalHalf);
        if (isset(self::$borderPngCache[$key])) {
            return self::$borderPngCache[$key];
        }

        $img = @imagecreatetruecolor(12, 24);
        if (false === $img) {
            return null;
        }

        $startY = 0;
        $endY = 23;
        if ('full' !== $verticalHalf) {
            imagealphablending($img, false);
            imagesavealpha($img, true);
            $cr = max(0, min(255, $r));
            $cg = max(0, min(255, $g));
            $cb = max(0, min(255, $b));
            $transparent = imagecolorallocatealpha($img, $cr, $cg, $cb, 127);
            if (false !== $transparent) {
                imagefilledrectangle($img, 0, 0, 11, 23, $transparent);
            }
            if ('bottom' === $verticalHalf) {
                $startY = 12;
            } else {
                $endY = 11;
            }
        }

        $borderColor = imagecolorallocate($img, max(0, min(255, $r)), max(0, min(255, $g)), max(0, min(255, $b)));
        $bgColor = imagecolorallocate($img, max(0, min(255, $bgR)), max(0, min(255, $bgG)), max(0, min(255, $bgB)));
        if (false === $borderColor || false === $bgColor) {
            return null;
        }

        imagefilledrectangle($img, 0, $startY, 11, $endY, $bgColor);
        imagefilledrectangle($img, 0, $startY, 2, $endY, $borderColor);

        ob_start();
        $ok = @imagepng($img, null, 9);
        $png = ob_get_clean();

        if (!$ok || !\is_string($png) || '' === $png) {
            return null;
        }

        return self::$borderPngCache[$key] = base64_encode($png);
    }
}
