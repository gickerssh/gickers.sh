<?php

declare(strict_types=1);

namespace App\UI\Tui\Format;

use App\UI\Tui\Render\TerminalEnhancer;
use Symfony\Component\Tui\Ansi\AnsiUtils;

/**
 * Detects hovered code blocks and bordered Feature cards in rendered
 * {@see ScrollWidget} lines and renders an animated perimeter border using
 * their accent color.
 *
 * All transformations happen at paint time on the visible slice, leaving the
 * underlying document lines untouched so copy-paste and link extraction stay
 * 100% clean.
 */
final class HoverBlock
{
    public const TYPE_CODE = 'code';
    public const TYPE_CARD = 'card';

    public const KITTY_ID_TOP_CORNER = 9001;
    public const KITTY_ID_TOP_BAR = 9002;
    public const KITTY_ID_BOT_CORNER = 9003;
    public const KITTY_ID_BOT_BAR = 9004;
    public const KITTY_ID_RIGHT_BAR = 9005;
    public const KITTY_ID_RIGHT_TOP_CORNER = 9006;
    public const KITTY_ID_RIGHT_BOT_CORNER = 9007;

    public const KITTY_ID_RIGHT_BAR_BASE = 9100;
    public const KITTY_ID_RIGHT_BAR_MAX = 9199;

    /** @var array<string, string> cache key => base64 PNG */
    private static array $cornerPngCache = [];

    /** @var array<string, array{0: array{0: int, 1: int, 2: int}, 1: array{0: int, 1: int, 2: int}}|null> */
    private static array $decodedBorderPngCache = [];

    public static function kittyClearSequence(): string
    {
        return \sprintf("\x1b_Ga=d,d=r,x=%d,y=%d,q=2\x1b\\", self::KITTY_ID_TOP_CORNER, self::KITTY_ID_RIGHT_BAR_MAX);
    }

    /**
     * Extract and strip zero-width hover-border color markers from rendered lines
     * so no terminal ever renders a replacement glyph for U+200B / Variation Selectors.
     *
     * @param list<string> $lines
     *
     * @return array{0: list<string>, 1: array<int, list<array{col: int, color: array{0: int, 1: int, 2: int}}>>}
     */
    public static function extractAndStripMarkers(array $lines): array
    {
        $clean = [];
        $markers = [];

        foreach ($lines as $i => $line) {
            if (!str_contains($line, "\u{200B}")) {
                $clean[] = $line;
                continue;
            }

            if (preg_match_all('/\x{200B}([\x{FE00}-\x{FE0F}]{6})/u', $line, $matches, \PREG_OFFSET_CAPTURE)) {
                foreach ($matches[1] as $m) {
                    $chars = preg_split('//u', $m[0], -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    if (6 === \count($chars)) {
                        $nibbles = array_map(static fn (string $c): int => (int) mb_ord($c, 'UTF-8') - 0xFE00, $chars);
                        $prefix = substr($line, 0, $m[1]);
                        $col = AnsiUtils::visibleWidth($prefix);
                        $markers[$i][] = [
                            'col' => $col,
                            'color' => [
                                ($nibbles[0] << 4) | $nibbles[1],
                                ($nibbles[2] << 4) | $nibbles[3],
                                ($nibbles[4] << 4) | $nibbles[5],
                            ],
                        ];
                    }
                }
            }

            $clean[] = self::stripZeroWidthMarkers($line);
        }

        return [$clean, $markers];
    }

    /**
     * Detect a code block or bordered card covering ($lineIndex, $col).
     *
     * @param list<string> $lines
     * @param array<int, list<array{col: int, color: array{0: int, 1: int, 2: int}}>> $markerColors
     * @param array<int, string> $borderPngsById
     *
     * @return array{
     *     type: string,
     *     startLine: int,
     *     endLine: int,
     *     leftCol: int,
     *     rightCol: int,
     *     color: array{0: int, 1: int, 2: int},
     *     bgColor: array{0: int, 1: int, 2: int},
     *     hasTopCap: bool,
     *     hasBottomCap: bool,
     * }|null
     */
    public static function detectAt(
        array $lines,
        int $lineIndex,
        int $col,
        array $markerColors = [],
        bool $requireMarker = false,
        array $borderPngsById = [],
    ): ?array {
        if (!isset($lines[$lineIndex])) {
            return null;
        }

        $code = self::detectCodeBlock($lines, $lineIndex, $col, $markerColors, $requireMarker, $borderPngsById);
        if (null !== $code) {
            return $code;
        }

        return self::detectCard($lines, $lineIndex, $col, $markerColors, $requireMarker);
    }

    /**
     * Pre-index all code blocks and hoverable cards across $lines for O(1) hover lookups.
     *
     * @param list<string> $lines
     * @param array<int, list<array{col: int, color: array{0: int, 1: int, 2: int}}>> $markerColors
     * @param array<int, string> $borderPngsById
     *
     * @return array<int, list<array{
     *     type: string,
     *     startLine: int,
     *     endLine: int,
     *     leftCol: int,
     *     rightCol: int,
     *     color: array{0: int, 1: int, 2: int},
     *     bgColor: array{0: int, 1: int, 2: int},
     *     hasTopCap: bool,
     *     hasBottomCap: bool,
     *     vChar?: string,
     * }>>
     */
    public static function buildIndex(
        array $lines,
        array $markerColors = [],
        bool $requireMarker = false,
        array $borderPngsById = [],
    ): array {
        $buckets = [];
        $count = \count($lines);

        for ($i = 0; $i < $count; ++$i) {
            $line = $lines[$i];
            $isCodeBody = TerminalEnhancer::isCodeBlockLine($line);
            $isCodeTopCap = !$isCodeBody
                && self::isTopCapLine($line)
                && isset($lines[$i + 1])
                && TerminalEnhancer::isCodeBlockLine($lines[$i + 1]);

            if ($isCodeBody || $isCodeTopCap) {
                $bodyLine = $isCodeTopCap ? $lines[$i + 1] : $line;
                $probeCol = strspn($bodyLine, ' ');
                $block = self::detectCodeBlock($lines, $i, $probeCol, $markerColors, $requireMarker, $borderPngsById);
                if (null !== $block) {
                    for ($r = $block['startLine']; $r <= $block['endLine']; ++$r) {
                        $buckets[$r][] = $block;
                    }
                    $i = max($i, $block['endLine']);
                    continue;
                }
            }

            if (1 === preg_match('/[╭┌╔┏]/u', $line)) {
                $plain = self::stripZeroWidthMarkers(AnsiUtils::stripAnsiCodes($line));
                foreach (self::findBoxTopSpans($plain) as [$l, $_rr, $_style]) {
                    $card = self::detectCard($lines, $i, $l, $markerColors, $requireMarker);
                    if (null === $card) {
                        continue;
                    }
                    for ($r = $card['startLine']; $r <= $card['endLine']; ++$r) {
                        $buckets[$r][] = $card;
                    }
                }
            }
        }

        return $buckets;
    }

    /**
     * Look up a pre-indexed block covering ($lineIndex, $col) in O(1).
     *
     * @param array<int, list<array{
     *     type: string,
     *     startLine: int,
     *     endLine: int,
     *     leftCol: int,
     *     rightCol: int,
     *     color: array{0: int, 1: int, 2: int},
     *     bgColor: array{0: int, 1: int, 2: int},
     *     hasTopCap: bool,
     *     hasBottomCap: bool,
     *     vChar?: string,
     * }>> $index
     *
     * @return array{
     *     type: string,
     *     startLine: int,
     *     endLine: int,
     *     leftCol: int,
     *     rightCol: int,
     *     color: array{0: int, 1: int, 2: int},
     *     bgColor: array{0: int, 1: int, 2: int},
     *     hasTopCap: bool,
     *     hasBottomCap: bool,
     *     vChar?: string,
     * }|null
     */
    public static function lookupIndex(array $index, int $lineIndex, int $col): ?array
    {
        if (!isset($index[$lineIndex])) {
            return null;
        }

        $fallbackCard = null;
        foreach ($index[$lineIndex] as $block) {
            if ($col < $block['leftCol'] || $col > $block['rightCol']) {
                continue;
            }
            if (self::TYPE_CODE === $block['type']) {
                return $block;
            }
            $fallbackCard ??= $block;
        }

        return $fallbackCard;
    }

    /**
     * Build `a=t` Kitty transmit sequences for the 7 code-border hover sprites (9001..9007)
     * so animation frames can emit lightweight `a=p` placements instead of re-uploading PNGs.
     *
     * @param array{
     *     color: array{0: int, 1: int, 2: int},
     *     bgColor: array{0: int, 1: int, 2: int},
     * } $block
     */
    public static function buildKittyTransmits(array $block): string
    {
        [$r, $g, $b] = $block['color'];
        [$bgR, $bgG, $bgB] = $block['bgColor'];

        $sprites = [
            self::KITTY_ID_TOP_CORNER => self::buildCornerPngBase64($r, $g, $b, $bgR, $bgG, $bgB, true),
            self::KITTY_ID_TOP_BAR => self::buildHorizontalBarPngBase64($r, $g, $b, $bgR, $bgG, $bgB, true),
            self::KITTY_ID_BOT_CORNER => self::buildCornerPngBase64($r, $g, $b, $bgR, $bgG, $bgB, false),
            self::KITTY_ID_BOT_BAR => self::buildHorizontalBarPngBase64($r, $g, $b, $bgR, $bgG, $bgB, false),
            self::KITTY_ID_RIGHT_BAR_BASE => self::buildRightBarPngBase64($r, $g, $b, $bgR, $bgG, $bgB),
            self::KITTY_ID_RIGHT_TOP_CORNER => self::buildRightCornerPngBase64($r, $g, $b, $bgR, $bgG, $bgB, true),
            self::KITTY_ID_RIGHT_BOT_CORNER => self::buildRightCornerPngBase64($r, $g, $b, $bgR, $bgG, $bgB, false),
        ];

        $out = '';
        foreach ($sprites as $id => $b64) {
            if (null === $b64) {
                continue;
            }
            $out .= \sprintf("\x1b_Ga=t,f=100,q=2,i=%d,s=12,v=24;%s\x1b\\", $id, $b64);
        }

        return $out;
    }

    /**
     * Paint the animated hover border onto a single rendered line.
     *
     * @param array{
     *     type: string,
     *     startLine: int,
     *     endLine: int,
     *     leftCol: int,
     *     rightCol: int,
     *     color: array{0: int, 1: int, 2: int},
     *     bgColor: array{0: int, 1: int, 2: int},
     *     hasTopCap: bool,
     *     hasBottomCap: bool,
     *     vChar?: string,
     * } $block
     */
    public static function applyToLine(
        string $line,
        int $lineIndex,
        array $block,
        float $progress,
        bool $usePlacementsOnly = false,
    ): string {
        if ($lineIndex < $block['startLine'] || $lineIndex > $block['endLine']) {
            return $line;
        }

        $progress = max(0.0, min(1.0, $progress));
        if ($progress <= 0.0) {
            return $line;
        }

        if (self::TYPE_CODE === $block['type']) {
            return self::applyToCodeLine($line, $lineIndex, $block, $progress, $usePlacementsOnly);
        }

        return self::applyToCardLine($line, $lineIndex, $block, $progress);
    }

    /**
     * @param list<string> $lines
     * @param array<int, list<array{col: int, color: array{0: int, 1: int, 2: int}}>> $markerColors
     * @param array<int, string> $borderPngsById
     *
     * @return array{
     *     type: string,
     *     startLine: int,
     *     endLine: int,
     *     leftCol: int,
     *     rightCol: int,
     *     color: array{0: int, 1: int, 2: int},
     *     bgColor: array{0: int, 1: int, 2: int},
     *     hasTopCap: bool,
     *     hasBottomCap: bool,
     * }|null
     */
    private static function detectCodeBlock(
        array $lines,
        int $lineIndex,
        int $col,
        array $markerColors = [],
        bool $requireMarker = false,
        array $borderPngsById = [],
    ): ?array {
        $isBody = TerminalEnhancer::isCodeBlockLine($lines[$lineIndex]);
        $isTopCap = !$isBody && self::isTopCapLine($lines[$lineIndex]) && isset($lines[$lineIndex + 1]) && TerminalEnhancer::isCodeBlockLine($lines[$lineIndex + 1]);
        $isBottomCap = !$isBody && self::isBottomCapLine($lines[$lineIndex]) && $lineIndex > 0 && TerminalEnhancer::isCodeBlockLine($lines[$lineIndex - 1]);

        if (!$isBody && !$isTopCap && !$isBottomCap) {
            return null;
        }

        $bodyStart = $isTopCap ? $lineIndex + 1 : $lineIndex;
        while ($bodyStart > 0 && TerminalEnhancer::isCodeBlockLine($lines[$bodyStart - 1])) {
            --$bodyStart;
        }

        $bodyEnd = $isBottomCap ? $lineIndex - 1 : $lineIndex;
        $max = \count($lines) - 1;
        while ($bodyEnd < $max && TerminalEnhancer::isCodeBlockLine($lines[$bodyEnd + 1])) {
            ++$bodyEnd;
        }

        $hasTopCap = $bodyStart > 0 && self::isTopCapLine($lines[$bodyStart - 1]);
        $hasBottomCap = $bodyEnd < $max && self::isBottomCapLine($lines[$bodyEnd + 1]);
        $startLine = $hasTopCap ? $bodyStart - 1 : $bodyStart;
        $endLine = $hasBottomCap ? $bodyEnd + 1 : $bodyEnd;

        $leftCol = 1 === preg_match('/^( *)/', $lines[$bodyStart], $lm) ? \strlen($lm[1]) : 0;
        // Body rows are often padded to the viewport width by Termstrap, while
        // the half-block cap contains the real code-block width. Using the body
        // row here makes the animated top edge overshoot the cap (and leaves a
        // detached right corner). Prefer a cap whenever one is present.
        $edgeLine = $hasTopCap ? $startLine : ($hasBottomCap ? $endLine : $bodyStart);
        $rightCol = AnsiUtils::visibleWidth(rtrim($lines[$edgeLine], ' ')) - 1;
        if ($col < $leftCol || $col > $rightCol) {
            return null;
        }

        $color = [122, 162, 247]; // TokyoNight blue fallback
        $bgColor = [26, 27, 38];  // #1a1b26 fallback

        // Extract border color & background (check Kitty PNG first because its fallback cell carries bgColor)
        $extracted = null;
        if (1 === preg_match('/\x1b_Ga=[Tt],[^;]*;([A-Za-z0-9+\/=]+)\x1b\\\\/', $lines[$bodyStart], $m)) {
            $extracted = self::colorsFromKittyBorderPng($m[1]);
        } elseif (1 === preg_match('/\x1b_Ga=p,i=(500\d{3})\b/', $lines[$bodyStart], $m) && isset($borderPngsById[(int) $m[1]])) {
            $extracted = self::colorsFromKittyBorderPng($borderPngsById[(int) $m[1]]);
        }
        if (null !== $extracted) {
            [$color, $bgColor] = $extracted;
        } elseif (1 === preg_match('/\x1b\[48;2;(\d+);(\d+);(\d+)m \x1b\[m\x1b\[48;2;(\d+);(\d+);(\d+)m/', $lines[$bodyStart], $m)) {
            $color = [(int) $m[1], (int) $m[2], (int) $m[3]];
            $bgColor = [(int) $m[4], (int) $m[5], (int) $m[6]];
        } elseif ($hasTopCap && 1 === preg_match('/\x1b\[38;2;(\d+);(\d+);(\d+)m▄\x1b\[m\x1b\[38;2;(\d+);(\d+);(\d+)m▄/', $lines[$startLine], $m)) {
            $color = [(int) $m[1], (int) $m[2], (int) $m[3]];
            $bgColor = [(int) $m[4], (int) $m[5], (int) $m[6]];
        } elseif (1 === preg_match('/\x1b\[48;2;(26;27;38|31;35;53)m/', $lines[$bodyStart], $m)) {
            $parts = explode(';', $m[1]);
            $bgColor = [(int) $parts[0], (int) $parts[1], (int) $parts[2]];
        }

        $markerColor = self::findMarkerColor($markerColors, $bodyStart, $bodyEnd, $leftCol, $rightCol)
            ?? self::extractHoverMarkerColor($lines, $bodyStart, $bodyEnd, $leftCol, $rightCol);
        if (null !== $markerColor) {
            $color = $markerColor;
        } elseif ($requireMarker && [122, 162, 247] === $color) {
            return null;
        }

        return [
            'type' => self::TYPE_CODE,
            'startLine' => $startLine,
            'endLine' => $endLine,
            'leftCol' => $leftCol,
            'rightCol' => $rightCol,
            'color' => $color,
            'bgColor' => $bgColor,
            'hasTopCap' => $hasTopCap,
            'hasBottomCap' => $hasBottomCap,
        ];
    }

    private const BOX_STYLES = [
        '╭' => ['topRight' => '╮', 'botLeft' => '╰', 'botRight' => '╯', 'vertical' => '│'],
        '┌' => ['topRight' => '┐', 'botLeft' => '└', 'botRight' => '┘', 'vertical' => '│'],
        '╔' => ['topRight' => '╗', 'botLeft' => '╚', 'botRight' => '╝', 'vertical' => '║'],
        '┏' => ['topRight' => '┓', 'botLeft' => '┗', 'botRight' => '┛', 'vertical' => '┃'],
    ];

    /**
     * @param list<string>                                                      $lines
     * @param array<int, list<array{col: int, color: array{0: int, 1: int, 2: int}}>> $markerColors
     *
     * @return array{
     *     type: string,
     *     startLine: int,
     *     endLine: int,
     *     leftCol: int,
     *     rightCol: int,
     *     color: array{0: int, 1: int, 2: int},
     *     bgColor: array{0: int, 1: int, 2: int},
     *     hasTopCap: bool,
     *     hasBottomCap: bool,
     *     vChar: string,
     * }|null
     */
    private static function detectCard(array $lines, int $lineIndex, int $col, array $markerColors = [], bool $requireMarker = false): ?array
    {
        $max = \count($lines) - 1;

        // Scan upward (up to 16 rows) for any box-drawing top border spanning $col
        $topLine = null;
        $leftCol = 0;
        $rightCol = 0;
        $boxStyle = null;

        for ($r = $lineIndex; $r >= max(0, $lineIndex - 16); --$r) {
            $plain = self::stripZeroWidthMarkers(AnsiUtils::stripAnsiCodes($lines[$r]));
            $boxes = self::findBoxTopSpans($plain);
            foreach ($boxes as [$l, $rr, $style]) {
                if ($col >= $l && $col <= $rr) {
                    $topLine = $r;
                    $leftCol = $l;
                    $rightCol = $rr;
                    $boxStyle = $style;
                    break 2;
                }
            }
        }

        if (null === $topLine || null === $boxStyle) {
            return null;
        }

        // Scan downward from $topLine + 1 to find the matching bottom corners at [$leftCol, $rightCol]
        $bottomLine = null;
        for ($r = $topLine + 1; $r <= min($max, $topLine + 20); ++$r) {
            $plain = self::stripZeroWidthMarkers(AnsiUtils::stripAnsiCodes($lines[$r]));
            $leftChar = self::charAtCol($plain, $leftCol);
            $rightChar = self::charAtCol($plain, $rightCol);
            if ($boxStyle['botLeft'] === $leftChar && $boxStyle['botRight'] === $rightChar) {
                $bottomLine = $r;
                break;
            }
            if ($boxStyle['vertical'] !== $leftChar || ($boxStyle['vertical'] !== $rightChar && '' !== $rightChar && ' ' !== $rightChar)) {
                return null;
            }
        }

        if (null === $bottomLine || $lineIndex > $bottomLine) {
            return null;
        }

        // Prefer explicit `hover-border-*` / `data-hover-border` marker color,
        // otherwise pick accent color from the first colored badge/heading inside the card.
        $markerColor = self::findMarkerColor($markerColors, $topLine + 1, $bottomLine - 1, $leftCol + 1, $rightCol - 1)
            ?? self::extractHoverMarkerColor($lines, $topLine + 1, $bottomLine - 1, $leftCol + 1, $rightCol - 1);
        if ($requireMarker && null === $markerColor) {
            return null;
        }

        $color = $markerColor
            ?? self::extractCardAccentColor($lines, $topLine, $bottomLine, $leftCol, $rightCol);

        return [
            'type' => self::TYPE_CARD,
            'startLine' => $topLine,
            'endLine' => $bottomLine,
            'leftCol' => $leftCol,
            'rightCol' => $rightCol,
            'color' => $color,
            'bgColor' => [36, 40, 59],
            'hasTopCap' => false,
            'hasBottomCap' => false,
            'vChar' => $boxStyle['vertical'],
        ];
    }

    /**
     * @param array{
     *     type: string,
     *     startLine: int,
     *     endLine: int,
     *     leftCol: int,
     *     rightCol: int,
     *     color: array{0: int, 1: int, 2: int},
     *     bgColor: array{0: int, 1: int, 2: int},
     *     hasTopCap: bool,
     *     hasBottomCap: bool,
     * } $block
     */
    private static function applyToCodeLine(
        string $line,
        int $lineIndex,
        array $block,
        float $progress,
        bool $usePlacementsOnly = false,
    ): string {
        [$r, $g, $b] = $block['color'];
        [$bgR, $bgG, $bgB] = $block['bgColor'];
        $leftCol = $block['leftCol'];
        $rightCol = $block['rightCol'];
        $innerWidth = max(1, $rightCol - $leftCol);

        $total = AnsiUtils::visibleWidth($line);
        $trailingCount = max(0, $total - ($rightCol + 1));
        $trailing = $trailingCount > 0 ? str_repeat(' ', $trailingCount) : '';
        $hasKitty = str_contains($line, "\x1b_G");

        $eased = self::easeInOut($progress);

        if ($block['hasTopCap'] && $lineIndex === $block['startLine']) {
            return self::renderCodeCapEdge($line, $block, $eased, true, $innerWidth, $trailing, $hasKitty, $usePlacementsOnly);
        }

        if ($block['hasBottomCap'] && $lineIndex === $block['endLine']) {
            return self::renderCodeCapEdge($line, $block, $eased, false, $innerWidth, $trailing, $hasKitty, $usePlacementsOnly);
        }

        // Code body lines -> animate 3px right border top-to-bottom once horizontal sweep reaches >35%
        if ($eased < 0.35) {
            return $line;
        }
        $bodyStart = $block['hasTopCap'] ? $block['startLine'] + 1 : $block['startLine'];
        $bodyEnd = $block['hasBottomCap'] ? $block['endLine'] - 1 : $block['endLine'];
        $bodyRows = max(1, $bodyEnd - $bodyStart + 1);
        $vProgress = min(1.0, ($eased - 0.35) / 0.65);
        $litRows = (int) ceil($vProgress * $bodyRows);
        if (($lineIndex - $bodyStart + 1) > $litRows) {
            return $line;
        }

        if ($total <= $leftCol + 1) {
            return $line;
        }
        $beforeRight = AnsiUtils::sliceByColumn($line, 0, $rightCol);
        if ($hasKitty) {
            if ($usePlacementsOnly) {
                $placementId = 1 + ($lineIndex - $bodyStart);
                $rightEdge = \sprintf(
                    "\x1b_Ga=p,i=%d,p=%d,z=10,c=1,r=1,C=1,q=2\x1b\\\x1b[48;2;%d;%d;%dm \x1b[m",
                    self::KITTY_ID_RIGHT_BAR_BASE,
                    $placementId,
                    $bgR,
                    $bgG,
                    $bgB,
                );

                return $beforeRight . $rightEdge . $trailing;
            }
            $rbB64 = self::buildRightBarPngBase64($r, $g, $b, $bgR, $bgG, $bgB);
            if (null !== $rbB64) {
                $rowId = min(self::KITTY_ID_RIGHT_BAR_MAX, self::KITTY_ID_RIGHT_BAR_BASE + ($lineIndex - $bodyStart));
                $rightEdge = \sprintf("\x1b_Ga=T,f=100,q=2,i=%d,z=10,s=12,v=24,c=1,r=1,C=1;%s\x1b\\\x1b[48;2;%d;%d;%dm \x1b[m", $rowId, $rbB64, $bgR, $bgG, $bgB);

                return $beforeRight . $rightEdge . $trailing;
            }
        }
        $rightEdge = \sprintf("\x1b[38;2;%d;%d;%dm\x1b[48;2;%d;%d;%dm┃\x1b[m", $r, $g, $b, $bgR, $bgG, $bgB);

        return $beforeRight . $rightEdge . $trailing;
    }

    /**
     * @param array{
     *     leftCol: int,
     *     color: array{0: int, 1: int, 2: int},
     *     bgColor: array{0: int, 1: int, 2: int},
     * } $block
     */
    private static function renderCodeCapEdge(
        string $line,
        array $block,
        float $eased,
        bool $isTop,
        int $innerWidth,
        string $trailing,
        bool $hasKitty,
        bool $usePlacementsOnly,
    ): string {
        $litCols = (int) round(min(1.0, $eased * 1.2) * $innerWidth);
        if ($litCols <= 0) {
            return $line;
        }

        [$r, $g, $b] = $block['color'];
        [$bgR, $bgG, $bgB] = $block['bgColor'];
        $leftCol = $block['leftCol'];
        $indent = str_repeat(' ', $leftCol);
        $capGlyph = $isTop ? '▄' : '▀';

        if ($hasKitty) {
            $leftId = $isTop ? self::KITTY_ID_TOP_CORNER : self::KITTY_ID_BOT_CORNER;
            $barId = $isTop ? self::KITTY_ID_TOP_BAR : self::KITTY_ID_BOT_BAR;
            $rightId = $isTop ? self::KITTY_ID_RIGHT_TOP_CORNER : self::KITTY_ID_RIGHT_BOT_CORNER;

            $hasCorner = $litCols >= $innerWidth;
            $barCols = $hasCorner ? max(0, $innerWidth - 1) : $litCols;

            if ($usePlacementsOnly) {
                $leftCell = \sprintf("\x1b_Ga=p,i=%d,p=1,z=10,c=1,r=1,C=1,q=2\x1b\\ ", $leftId);
                $lit = $barCols > 0
                    ? \sprintf("\x1b_Ga=p,i=%d,p=1,z=10,c=%d,r=1,C=1,q=2\x1b\\", $barId, $barCols) . str_repeat(' ', $barCols)
                    : '';
                if ($hasCorner) {
                    $lit .= \sprintf("\x1b_Ga=p,i=%d,p=1,z=10,c=1,r=1,C=1,q=2\x1b\\ ", $rightId);
                }
            } else {
                $cornerB64 = self::buildCornerPngBase64($r, $g, $b, $bgR, $bgG, $bgB, $isTop);
                $leftCell = null !== $cornerB64
                    ? \sprintf("\x1b_Ga=T,f=100,q=2,i=%d,z=10,s=12,v=24,c=1,r=1,C=1;%s\x1b\\ ", $leftId, $cornerB64)
                    : AnsiUtils::sliceByColumn($line, 0, $leftCol + 1);
                $barB64 = $barCols > 0 ? self::buildHorizontalBarPngBase64($r, $g, $b, $bgR, $bgG, $bgB, $isTop) : null;
                $lit = null !== $barB64
                    ? \sprintf("\x1b_Ga=T,f=100,q=2,i=%d,z=10,s=12,v=24,c=%d,r=1,C=1;%s\x1b\\", $barId, $barCols, $barB64) . str_repeat(' ', $barCols)
                    : \sprintf("\x1b[38;2;%d;%d;%dm%s\x1b[m", $r, $g, $b, str_repeat('━', $barCols));
                if ($hasCorner) {
                    $rcB64 = self::buildRightCornerPngBase64($r, $g, $b, $bgR, $bgG, $bgB, $isTop);
                    $lit .= null !== $rcB64
                        ? \sprintf("\x1b_Ga=T,f=100,q=2,i=%d,z=10,s=12,v=24,c=1,r=1,C=1;%s\x1b\\ ", $rightId, $rcB64)
                        : \sprintf("\x1b[38;2;%d;%d;%dm%s\x1b[m", $r, $g, $b, $isTop ? '┓' : '┛');
                }
            }

            $restCount = max(0, $innerWidth - $litCols);
            $rest = $restCount > 0 ? \sprintf("\x1b[38;2;%d;%d;%dm%s\x1b[m", $bgR, $bgG, $bgB, str_repeat($capGlyph, $restCount)) : '';

            return $indent . $leftCell . $lit . $rest . $trailing;
        }

        $leftGlyph = $isTop ? '┏' : '┗';
        $rightGlyph = $isTop ? '┓' : '┛';
        $prefix = $indent . \sprintf("\x1b[38;2;%d;%d;%dm%s\x1b[m", $r, $g, $b, $leftGlyph);
        $hasCorner = $litCols >= $innerWidth;
        $barCount = $hasCorner ? max(0, $innerWidth - 1) : $litCols;
        $litText = str_repeat('━', $barCount) . ($hasCorner ? $rightGlyph : '');
        $lit = \sprintf("\x1b[38;2;%d;%d;%dm%s\x1b[m", $r, $g, $b, $litText);
        $restCount = max(0, $innerWidth - $litCols);
        $rest = $restCount > 0 ? \sprintf("\x1b[38;2;%d;%d;%dm%s\x1b[m", $bgR, $bgG, $bgB, str_repeat($capGlyph, $restCount)) : '';

        return $prefix . $lit . $rest . $trailing;
    }

    /**
     * @param array{
     *     type: string,
     *     startLine: int,
     *     endLine: int,
     *     leftCol: int,
     *     rightCol: int,
     *     color: array{0: int, 1: int, 2: int},
     *     bgColor: array{0: int, 1: int, 2: int},
     *     hasTopCap: bool,
     *     hasBottomCap: bool,
     *     vChar?: string,
     * } $block
     */
    private static function applyToCardLine(string $line, int $lineIndex, array $block, float $progress): string
    {
        [$r, $g, $b] = $block['color'];
        $fg = \sprintf("\x1b[38;2;%d;%d;%dm", $r, $g, $b);
        $leftCol = $block['leftCol'];
        $rightCol = $block['rightCol'];
        $boxWidth = $rightCol - $leftCol + 1;
        $total = AnsiUtils::visibleWidth($line);
        $eased = self::easeInOut($progress);

        // Top border (`╭───...───╮`): sweeps left -> right
        if ($lineIndex === $block['startLine']) {
            $litWidth = (int) round(min(1.0, $eased * 1.35) * $boxWidth);
            if ($litWidth <= 0) {
                return $line;
            }
            $litEnd = min($rightCol + 1, $leftCol + $litWidth);
            $before = 0 === $leftCol ? '' : AnsiUtils::sliceByColumn($line, 0, $leftCol);
            $litPlain = AnsiUtils::stripAnsiCodes(AnsiUtils::sliceByColumn($line, $leftCol, $litEnd - $leftCol));
            $afterLit = $litEnd >= $total ? '' : AnsiUtils::sliceByColumn($line, $litEnd, $total - $litEnd);

            return $before . $fg . $litPlain . "\x1b[39m" . $afterLit;
        }

        // Bottom border (`╰───...───╯`): sweeps left -> right slightly delayed
        if ($lineIndex === $block['endLine']) {
            $bProgress = max(0.0, ($eased - 0.2) / 0.8);
            $litWidth = (int) round($bProgress * $boxWidth);
            if ($litWidth <= 0) {
                return $line;
            }
            $litEnd = min($rightCol + 1, $leftCol + $litWidth);
            $before = 0 === $leftCol ? '' : AnsiUtils::sliceByColumn($line, 0, $leftCol);
            $litPlain = AnsiUtils::stripAnsiCodes(AnsiUtils::sliceByColumn($line, $leftCol, $litEnd - $leftCol));
            $afterLit = $litEnd >= $total ? '' : AnsiUtils::sliceByColumn($line, $litEnd, $total - $litEnd);

            return $before . $fg . $litPlain . "\x1b[39m" . $afterLit;
        }

        // Middle rows (`│ ... │`): left edge lights up early, right edge sweeps down later
        $midRows = max(1, $block['endLine'] - $block['startLine'] - 1);
        $rowPos = $lineIndex - $block['startLine'];
        $lightLeft = $rowPos <= (int) ceil(min(1.0, $eased / 0.6) * $midRows);
        $lightRight = $eased >= 0.4 && $rowPos <= (int) ceil((($eased - 0.4) / 0.6) * $midRows);

        if (!$lightLeft && !$lightRight) {
            return $line;
        }

        $vChar = $block['vChar'] ?? '│';
        $before = 0 === $leftCol ? '' : AnsiUtils::sliceByColumn($line, 0, $leftCol);
        $leftEdge = $lightLeft ? ($fg . $vChar . "\x1b[39m") : AnsiUtils::sliceByColumn($line, $leftCol, 1);
        $innerWidth = max(0, $rightCol - $leftCol - 1);
        $inner = $innerWidth > 0
            ? AnsiUtils::sliceByColumn($line, $leftCol + 1, $innerWidth)
            : '';
        $actualInnerWidth = AnsiUtils::visibleWidth($inner);
        if ($actualInnerWidth < $innerWidth) {
            $inner .= str_repeat(' ', $innerWidth - $actualInnerWidth);
        }
        $rightEdge = $lightRight ? ($fg . $vChar . "\x1b[39m") : AnsiUtils::sliceByColumn($line, $rightCol, 1);
        $after = ($rightCol + 1) < $total ? AnsiUtils::sliceByColumn($line, $rightCol + 1, $total - ($rightCol + 1)) : '';

        return $before . $leftEdge . $inner . $rightEdge . $after;
    }

    private static function easeInOut(float $t): float
    {
        return $t < 0.5
            ? 2.0 * $t * $t
            : 1.0 - (((-2.0 * $t + 2.0) ** 2) / 2.0);
    }

    private static function isTopCapLine(string $line): bool
    {
        return str_contains($line, '▄▄▄');
    }

    private static function isBottomCapLine(string $line): bool
    {
        return str_contains($line, '▀▀▀');
    }

    /**
     * @return array{0: array{0: int, 1: int, 2: int}, 1: array{0: int, 1: int, 2: int}}|null
     */
    private static function colorsFromKittyBorderPng(string $b64): ?array
    {
        $hash = md5($b64);
        if (\array_key_exists($hash, self::$decodedBorderPngCache)) {
            return self::$decodedBorderPngCache[$hash];
        }
        if (!\function_exists('imagecreatefromstring')) {
            return self::$decodedBorderPngCache[$hash] = null;
        }
        $raw = base64_decode($b64, true);
        if (false === $raw) {
            return self::$decodedBorderPngCache[$hash] = null;
        }
        $img = @imagecreatefromstring($raw);
        if (false === $img) {
            return self::$decodedBorderPngCache[$hash] = null;
        }

        $b = imagecolorat($img, 0, 18);
        $bg = imagecolorat($img, 6, 18);
        if (false === $b || false === $bg) {
            return self::$decodedBorderPngCache[$hash] = null;
        }

        return self::$decodedBorderPngCache[$hash] = [
            [($b >> 16) & 0xFF, ($b >> 8) & 0xFF, $b & 0xFF],
            [($bg >> 16) & 0xFF, ($bg >> 8) & 0xFF, $bg & 0xFF],
        ];
    }

    /**
     * Build an opaque 12x24 Kitty PNG corner connecting the 3px left border (`x=0..2`)
     * seamlessly into the 3px horizontal arm (`y=12..14` top / `y=9..11` bottom),
     * using the terminal canvas outside the cap and the code-block background
     * inside it. Keeping these cells opaque is important: a transparent corner
     * would reveal the old static border underneath while the hover perimeter
     * is being animated, producing a split colour.
     */
    private static function buildCornerPngBase64(int $r, int $g, int $b, int $bgR, int $bgG, int $bgB, bool $isTop): ?string
    {
        $key = \sprintf('%d,%d,%d|%d,%d,%d|%d', $r, $g, $b, $bgR, $bgG, $bgB, $isTop ? 1 : 0);
        if (isset(self::$cornerPngCache[$key])) {
            return self::$cornerPngCache[$key];
        }

        if (!\function_exists('imagecreatetruecolor') || !\function_exists('imagepng')) {
            return null;
        }

        $img = @imagecreatetruecolor(12, 24);
        if (false === $img) {
            return null;
        }

        $cr = max(0, min(255, $r));
        $cg = max(0, min(255, $g));
        $cb = max(0, min(255, $b));
        $border = imagecolorallocate($img, $cr, $cg, $cb);
        $bg = imagecolorallocate($img, max(0, min(255, $bgR)), max(0, min(255, $bgG)), max(0, min(255, $bgB)));
        $canvas = imagecolorallocate($img, 36, 40, 59); // #24283b
        if (false === $border || false === $bg || false === $canvas) {
            return null;
        }

        // Keep the outside half on the terminal canvas while filling only the
        // inside half with the code background. This prevents the cap's
        // background from protruding above/below the perimeter.
        imagefilledrectangle($img, 0, 0, 11, 23, $canvas);

        if ($isTop) {
            imagefilledrectangle($img, 3, 15, 11, 23, $bg);
            imagefilledrectangle($img, 0, 12, 2, 23, $border);
            imagefilledrectangle($img, 0, 12, 11, 14, $border);
        } else {
            imagefilledrectangle($img, 3, 0, 11, 8, $bg);
            imagefilledrectangle($img, 0, 0, 2, 11, $border);
            imagefilledrectangle($img, 0, 9, 11, 11, $border);
        }

        ob_start();
        $ok = @imagepng($img, null, 9);
        $png = ob_get_clean();

        if (!$ok || !\is_string($png) || '' === $png) {
            return null;
        }

        return self::$cornerPngCache[$key] = base64_encode($png);
    }

    private static function buildHorizontalBarPngBase64(int $r, int $g, int $b, int $bgR, int $bgG, int $bgB, bool $isTop): ?string
    {
        $key = \sprintf('hbar12|%d,%d,%d|%d,%d,%d|%d', $r, $g, $b, $bgR, $bgG, $bgB, $isTop ? 1 : 0);
        if (isset(self::$cornerPngCache[$key])) {
            return self::$cornerPngCache[$key];
        }
        if (!\function_exists('imagecreatetruecolor') || !\function_exists('imagepng')) {
            return null;
        }

        $img = @imagecreatetruecolor(12, 24);
        if (false === $img) {
            return null;
        }

        $cr = max(0, min(255, $r));
        $cg = max(0, min(255, $g));
        $cb = max(0, min(255, $b));
        $border = imagecolorallocate($img, $cr, $cg, $cb);
        $bg = imagecolorallocate($img, max(0, min(255, $bgR)), max(0, min(255, $bgG)), max(0, min(255, $bgB)));
        $canvas = imagecolorallocate($img, 36, 40, 59);
        if (false === $border || false === $bg || false === $canvas) {
            return null;
        }

        imagefilledrectangle($img, 0, 0, 11, 23, $canvas);
        if ($isTop) {
            imagefilledrectangle($img, 0, 15, 11, 23, $bg);
            imagefilledrectangle($img, 0, 12, 11, 14, $border);
        } else {
            imagefilledrectangle($img, 0, 0, 11, 8, $bg);
            imagefilledrectangle($img, 0, 9, 11, 11, $border);
        }

        ob_start();
        $ok = @imagepng($img, null, 9);
        $png = ob_get_clean();

        if (!$ok || !\is_string($png) || '' === $png) {
            return null;
        }

        return self::$cornerPngCache[$key] = base64_encode($png);
    }

    private static function buildRightCornerPngBase64(int $r, int $g, int $b, int $bgR, int $bgG, int $bgB, bool $isTop): ?string
    {
        $key = \sprintf('rcorner|%d,%d,%d|%d,%d,%d|%d', $r, $g, $b, $bgR, $bgG, $bgB, $isTop ? 1 : 0);
        if (isset(self::$cornerPngCache[$key])) {
            return self::$cornerPngCache[$key];
        }
        if (!\function_exists('imagecreatetruecolor') || !\function_exists('imagepng')) {
            return null;
        }

        $img = @imagecreatetruecolor(12, 24);
        if (false === $img) {
            return null;
        }

        $cr = max(0, min(255, $r));
        $cg = max(0, min(255, $g));
        $cb = max(0, min(255, $b));
        $border = imagecolorallocate($img, $cr, $cg, $cb);
        $bg = imagecolorallocate($img, max(0, min(255, $bgR)), max(0, min(255, $bgG)), max(0, min(255, $bgB)));
        $canvas = imagecolorallocate($img, 36, 40, 59);
        if (false === $border || false === $bg || false === $canvas) {
            return null;
        }

        imagefilledrectangle($img, 0, 0, 11, 23, $canvas);
        if ($isTop) {
            imagefilledrectangle($img, 0, 15, 8, 23, $bg);
            imagefilledrectangle($img, 9, 12, 11, 23, $border);
            imagefilledrectangle($img, 0, 12, 11, 14, $border);
        } else {
            imagefilledrectangle($img, 0, 0, 8, 8, $bg);
            imagefilledrectangle($img, 9, 0, 11, 11, $border);
            imagefilledrectangle($img, 0, 9, 11, 11, $border);
        }

        ob_start();
        $ok = @imagepng($img, null, 9);
        $png = ob_get_clean();

        if (!$ok || !\is_string($png) || '' === $png) {
            return null;
        }

        return self::$cornerPngCache[$key] = base64_encode($png);
    }

    private static function buildRightBarPngBase64(int $r, int $g, int $b, int $bgR, int $bgG, int $bgB): ?string
    {
        $key = \sprintf('rbar|%d,%d,%d|%d,%d,%d', $r, $g, $b, $bgR, $bgG, $bgB);
        if (isset(self::$cornerPngCache[$key])) {
            return self::$cornerPngCache[$key];
        }
        if (!\function_exists('imagecreatetruecolor') || !\function_exists('imagepng')) {
            return null;
        }

        $img = @imagecreatetruecolor(12, 24);
        if (false === $img) {
            return null;
        }

        $border = imagecolorallocate($img, max(0, min(255, $r)), max(0, min(255, $g)), max(0, min(255, $b)));
        $bg = imagecolorallocate($img, max(0, min(255, $bgR)), max(0, min(255, $bgG)), max(0, min(255, $bgB)));
        if (false === $border || false === $bg) {
            return null;
        }

        imagefilledrectangle($img, 0, 0, 8, 23, $bg);
        imagefilledrectangle($img, 9, 0, 11, 23, $border);

        ob_start();
        $ok = @imagepng($img, null, 9);
        $png = ob_get_clean();

        if (!$ok || !\is_string($png) || '' === $png) {
            return null;
        }

        return self::$cornerPngCache[$key] = base64_encode($png);
    }

    /**
     * Find all `[leftCol, rightCol, style]` spans of box top borders on a plain line.
     *
     * @return list<array{0: int, 1: int, 2: array{topRight: string, botLeft: string, botRight: string, vertical: string}}>
     */
    private static function findBoxTopSpans(string $plain): array
    {
        if (1 !== preg_match('/[╭┌╔┏]/u', $plain)) {
            return [];
        }

        $spans = [];
        $chars = preg_split('//u', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $col = 0;
        $openCol = null;
        $openStyle = null;

        foreach ($chars as $ch) {
            if ("\u{200B}" === $ch) {
                continue;
            }
            if (isset(self::BOX_STYLES[$ch])) {
                $openCol = $col;
                $openStyle = self::BOX_STYLES[$ch];
            } elseif (null !== $openStyle && $openStyle['topRight'] === $ch && null !== $openCol) {
                $spans[] = [$openCol, $col, $openStyle];
                $openCol = null;
                $openStyle = null;
            }
            $col += max(0, mb_strwidth($ch, 'UTF-8'));
        }

        return $spans;
    }

    /**
     * @param array<int, list<array{col: int, color: array{0: int, 1: int, 2: int}}>> $markerColors
     *
     * @return array{0: int, 1: int, 2: int}|null
     */
    private static function findMarkerColor(array $markerColors, int $startLine, int $endLine, int $leftCol, int $rightCol): ?array
    {
        for ($r = $startLine; $r <= $endLine; ++$r) {
            if (!isset($markerColors[$r])) {
                continue;
            }
            foreach ($markerColors[$r] as $entry) {
                if ($entry['col'] >= $leftCol && $entry['col'] <= $rightCol) {
                    return $entry['color'];
                }
            }
        }

        return null;
    }

    /**
     * Extract explicit hover border color from zero-width marker `\u{200B}[\u{FE00}-\u{FE0F}]{6}`.
     *
     * @param list<string> $lines
     *
     * @return array{0: int, 1: int, 2: int}|null
     */
    private static function extractHoverMarkerColor(array $lines, int $startLine, int $endLine, int $leftCol, int $rightCol): ?array
    {
        $width = max(1, $rightCol - $leftCol + 1);
        for ($r = $startLine; $r <= $endLine; ++$r) {
            if (!isset($lines[$r]) || !str_contains($lines[$r], "\u{200B}")) {
                continue;
            }
            $slice = AnsiUtils::sliceByColumn($lines[$r], $leftCol, $width);
            if (1 === preg_match('/\x{200B}([\x{FE00}-\x{FE0F}]{6})/u', $slice, $m)) {
                $chars = preg_split('//u', $m[1], -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if (6 === \count($chars)) {
                    $nibbles = array_map(static fn (string $c): int => (int) mb_ord($c, 'UTF-8') - 0xFE00, $chars);

                    return [
                        ($nibbles[0] << 4) | $nibbles[1],
                        ($nibbles[2] << 4) | $nibbles[3],
                        ($nibbles[4] << 4) | $nibbles[5],
                    ];
                }
            }
        }

        return null;
    }

    private static function stripZeroWidthMarkers(string $plain): string
    {
        if (!str_contains($plain, "\u{200B}")) {
            return $plain;
        }

        return preg_replace('/[\x{200B}\x{FE00}-\x{FE0F}]/u', '', $plain) ?? $plain;
    }

    private static function charAtCol(string $plain, int $targetCol): string
    {
        $chars = preg_split('//u', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $col = 0;
        foreach ($chars as $ch) {
            if ("\u{200B}" === $ch) {
                continue;
            }
            if ($col === $targetCol) {
                return $ch;
            }
            $col += max(0, mb_strwidth($ch, 'UTF-8'));
            if ($col > $targetCol) {
                break;
            }
        }

        return '';
    }

    /**
     * @param list<string> $lines
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private static function extractCardAccentColor(array $lines, int $topLine, int $bottomLine, int $leftCol, int $rightCol): array
    {
        $backgroundAccent = null;

        for ($r = $topLine + 1; $r < $bottomLine; ++$r) {
            $slice = AnsiUtils::sliceByColumn($lines[$r], $leftCol + 1, max(1, $rightCol - $leftCol - 1));
            if (preg_match_all('/\x1b\[(?:1;)?(38|48);2;(\d+);(\d+);(\d+)m/', $slice, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $rgb = [(int) $m[2], (int) $m[3], (int) $m[4]];
                    // Skip dark background / neutral text / muted border grays
                    $isNeutral = abs($rgb[0] - $rgb[1]) < 15 && abs($rgb[1] - $rgb[2]) < 15;
                    $isDarkBg = $rgb[0] < 50 && $rgb[1] < 55 && $rgb[2] < 70;
                    if ($isNeutral || $isDarkBg) {
                        continue;
                    }

                    // The title is rendered as foreground text. Prefer it over
                    // the badge background so the animated border matches the
                    // title exactly, including one-channel RGB differences.
                    if ('38' === $m[1]) {
                        return $rgb;
                    }

                    $backgroundAccent ??= $rgb;
                }
            }
        }

        if (null !== $backgroundAccent) {
            return $backgroundAccent;
        }

        return [122, 162, 247]; // TokyoNight blue fallback
    }
}
