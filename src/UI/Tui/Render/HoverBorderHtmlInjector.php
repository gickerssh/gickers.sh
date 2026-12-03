<?php

declare(strict_types=1);

namespace App\UI\Tui\Render;

/**
 * Injects a zero-width color marker into HTML elements carrying `hover-border` /
 * `hover-border-*` classes or `data-hover-border` attributes so {@see HoverBlock}
 * can animate any bordered element with its requested hover color without
 * altering its static CSS layout or borders.
 */
final class HoverBorderHtmlInjector
{
    private const COLOR_MAP = [
        'blue' => '#7aa2f7',
        'primary' => '#7aa2f7',
        'cyan' => '#7dcfff',
        'info' => '#7dcfff',
        'green' => '#9ece6a',
        'success' => '#9ece6a',
        'purple' => '#bb9af7',
        'warning' => '#e0af68',
        'yellow' => '#e0af68',
        'red' => '#f7768e',
        'danger' => '#f7768e',
        'orange' => '#ff9e64',
        'teal' => '#73daca',
    ];

    private const BLOCK_TAGS = '(?:div|section|article|aside|header|footer|main|nav|p|h[1-6]|ul|ol|li|blockquote|pre|table|thead|tbody|tr)';

    public static function inject(string $html): string
    {
        if (!str_contains($html, 'hover-border') && !str_contains($html, 'data-hover-border')) {
            return $html;
        }

        // Match opening tags that contain either class="...hover-border..." or data-hover-border
        $pattern = '/<([a-zA-Z][a-zA-Z0-9]*)\b([^>]*(?:\bclass\s*=\s*(["\'])[^"\']*\bhover-border(?:-[a-zA-Z]+)?\b[^"\']*\3|\bdata-hover-border(?:\s*=\s*(["\'])[^"\']*\4)?)[^>]*)>/';

        $offset = 0;
        $result = '';
        $len = \strlen($html);

        while ($offset < $len && 1 === preg_match($pattern, $html, $m, \PREG_OFFSET_CAPTURE, $offset)) {
            $tagFull = $m[0][0];
            $tagStart = $m[0][1];
            $tagEnd = $tagStart + \strlen($tagFull);
            $attrs = $m[2][0];

            // Skip self-closing tags
            if (str_ends_with(rtrim($tagFull), '/>')) {
                $result .= substr($html, $offset, $tagEnd - $offset);
                $offset = $tagEnd;
                continue;
            }

            $hex = self::resolveHexColor($attrs);
            if (null === $hex) {
                $result .= substr($html, $offset, $tagEnd - $offset);
                $offset = $tagEnd;
                continue;
            }

            $marker = self::encodeMarker($hex);

            // Advance past leading nested block opening tags so Termstrap does not
            // synthesize an extra blank anonymous inline line above the first child.
            $insertPos = $tagEnd;
            while (1 === preg_match('/\G\s*<' . self::BLOCK_TAGS . '\b[^>]*>/i', $html, $inner, 0, $insertPos)) {
                $insertPos += \strlen($inner[0]);
            }

            $result .= substr($html, $offset, $insertPos - $offset) . $marker;
            $offset = $insertPos;
        }

        return $result . substr($html, $offset);
    }

    private static function resolveHexColor(string $attrs): ?string
    {
        // Prefer explicit data-hover-border="..."
        if (1 === preg_match('/\bdata-hover-border\s*=\s*(["\'])([^"\']*)\1/i', $attrs, $m)) {
            $val = strtolower(trim($m[2]));
            if (isset(self::COLOR_MAP[$val])) {
                return self::COLOR_MAP[$val];
            }
            if (1 === preg_match('/^#[0-9a-f]{6}$/i', $val)) {
                return $val;
            }

            return self::COLOR_MAP['blue'];
        }

        if (1 === preg_match('/\bdata-hover-border\b/i', $attrs)) {
            return self::COLOR_MAP['blue'];
        }

        // Check class="... hover-border-<color> ..." or "hover-border"
        if (1 === preg_match('/\bclass\s*=\s*(["\'])([^"\']*)\1/i', $attrs, $m)) {
            if (1 === preg_match('/\bhover-border-([a-z]+)\b/i', $m[2], $cm)) {
                $name = strtolower($cm[1]);

                return self::COLOR_MAP[$name] ?? self::COLOR_MAP['blue'];
            }
            if (1 === preg_match('/\bhover-border\b/i', $m[2])) {
                return self::COLOR_MAP['blue'];
            }
        }

        return null;
    }

    /**
     * Encode #RRGGBB as U+200B followed by 6 Unicode Variation Selectors (U+FE00..U+FE0F).
     * All 7 codepoints have 0 terminal display width and survive syntax highlighters.
     */
    private static function encodeMarker(string $hex): string
    {
        $hex = ltrim($hex, '#');
        $out = "\u{200B}";
        for ($i = 0; $i < 6; ++$i) {
            $nibble = (int) hexdec($hex[$i]);
            $out .= mb_chr(0xFE00 + $nibble, 'UTF-8');
        }

        return $out;
    }
}
