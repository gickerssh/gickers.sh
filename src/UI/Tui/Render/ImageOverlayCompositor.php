<?php

declare(strict_types=1);

namespace App\UI\Tui\Render;

use Termstrap\Image\ImageOverlay;

/**
 * Composites Termstrap graphic image overlays (Kitty APC / iTerm2 OSC / Sixel)
 * into rendered ANSI lines and crops Kitty placements to a visible scroll viewport.
 */
final class ImageOverlayCompositor
{
    /**
     * Composites Termstrap graphic image overlays inline into the rendered output,
     * reserving enough vertical rows so text below never overlaps the image.
     *
     * @param list<ImageOverlay> $overlays
     */
    public static function composite(string $rendered, array $overlays, int $width, bool $centerFallback = false): string
    {
        if ([] === $overlays) {
            return $rendered;
        }

        $lines = preg_split('/\r\n|\r|\n/', $rendered) ?: [''];
        $rowShift = 0;

        foreach ($overlays as $overlay) {
            $escape = $overlay->escape;
            $cols = min(max(1, $width), max(1, $overlay->width));
            $rows = max(1, $overlay->height);

            // Kitty Graphics Protocol: inject explicit cell grid dimensions (c=cols,r=rows),
            // C=1 (do not move cursor), and deterministic i=<id>,p=1 so ScreenWriter
            // differential rendering stays in sync and scrolling can update placement
            // atomically via a=p without re-transmitting the PNG or flickering.
            if (str_starts_with($escape, "\x1b_G") && 1 === preg_match('/s=(\d+),v=(\d+)/', $escape, $dims)) {
                $pxW = max(1, (int) $dims[1]);
                $pxH = max(1, (int) $dims[2]);
                $rows = max(1, (int) ceil($cols * ($pxH / $pxW) / 2.0));
                $extraParams = '';
                if (!str_contains($escape, ',i=')) {
                    $imageId = (abs(crc32($escape)) % 900000) + 10000;
                    $extraParams .= ',i=' . $imageId . ',p=1';
                }
                if (!str_contains($escape, ',c=')) {
                    $extraParams .= ',c=' . $cols . ',r=' . $rows;
                }
                if (!str_contains($escape, ',C=')) {
                    $extraParams .= ',C=1';
                }
                if ('' !== $extraParams) {
                    $escape = (string) preg_replace(
                        '/(\x1b_G[^\x1b;]*s=\d+,v=\d+)/',
                        '$1' . $extraParams,
                        $escape,
                        1
                    );
                }
            }

            $padCol = $overlay->col > 1
                ? $overlay->col
                : ($centerFallback ? max(0, intdiv($width - $cols, 2)) : 0);

            $targetRow = max(0, $overlay->row + $rowShift);
            while (\count($lines) <= $targetRow) {
                $lines[] = '';
            }

            $lines[$targetRow] = str_repeat(' ', $padCol) . $escape;
            $extraRows = max(0, $rows - max(1, $overlay->height));
            if ($extraRows > 0) {
                array_splice($lines, $targetRow + 1, 0, array_fill(0, $extraRows, ''));
                $rowShift += $extraRows;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Scans rendered lines for multi-row Kitty Graphics Protocol image placements.
     *
     * @param list<string> $lines
     *
     * @return list<array{id: int, startRow: int, rows: int, cols: int, pxW: int, pxH: int, padCol: int, escape: string}>
     */
    public static function extractKittyImagePlacements(array $lines): array
    {
        $placements = [];

        foreach ($lines as $rowIdx => $line) {
            if (!str_contains($line, "\x1b_G")) {
                continue;
            }

            if (1 !== preg_match(
                '/^( *)(\x1b_G[^\x1b;]*,s=(\d+),v=(\d+)[^\x1b;]*,c=(\d+),r=(\d+)[^\x1b]*\x1b\\\\(?:\x1b_G[^\x1b]*\x1b\\\\)*)/',
                $line,
                $m,
            )) {
                continue;
            }

            $rows = (int) $m[6];
            if ($rows <= 1) {
                continue;
            }

            $imageId = 1 === preg_match('/,i=(\d+)/', $m[2], $idMatch)
                ? (int) $idMatch[1]
                : (abs(crc32($m[2])) % 900000) + 10000;

            $placements[] = [
                'id' => $imageId,
                'startRow' => $rowIdx,
                'rows' => $rows,
                'cols' => max(1, (int) $m[5]),
                'pxW' => max(1, (int) $m[3]),
                'pxH' => max(1, (int) $m[4]),
                'padCol' => \strlen($m[1]),
                'escape' => $m[2],
            ];
        }

        return $placements;
    }

    /**
     * Builds a lightweight Kitty placement command (`a=p`) for an already-transmitted
     * image, avoiding re-sending the PNG payload on scroll.
     */
    public static function buildKittyPutEscape(
        int $imageId,
        int $pxW,
        int $pxH,
        int $totalCols,
        int $totalRows,
        int $topClipRows,
        int $visRows,
        int $visCols,
    ): string {
        $srcY = max(0, min($pxH - 1, (int) round($pxH * $topClipRows / $totalRows)));
        $srcEndY = max($srcY + 1, min($pxH, (int) round($pxH * ($topClipRows + $visRows) / $totalRows)));
        $srcH = $srcEndY - $srcY;
        $srcW = $visCols < $totalCols
            ? max(1, min($pxW, (int) round($pxW * $visCols / $totalCols)))
            : $pxW;

        return sprintf(
            "\x1b_Ga=p,i=%d,p=1,q=2,x=0,y=%d,w=%d,h=%d,c=%d,r=%d,C=1\x1b\\",
            $imageId,
            $srcY,
            $srcW,
            $srcH,
            $visCols,
            $visRows,
        );
    }

    /**
     * Builds a Kitty delete command for a single image ID (`d=i,i=<id>`).
     */
    public static function buildKittyDeleteEscape(int $imageId): string
    {
        return sprintf("\x1b_Ga=d,d=i,i=%d,q=2\x1b\\", $imageId);
    }

    /**
     * Rewrites a Kitty Graphics Protocol escape sequence to display only the
     * cropped source rectangle corresponding to [$topClipRows, $topClipRows + $visRows)
     * and [0, $visCols) within the original $totalCols x $totalRows placement.
     */
    public static function cropKittyEscape(
        string $escape,
        int $pxW,
        int $pxH,
        int $totalCols,
        int $totalRows,
        int $topClipRows,
        int $visRows,
        int $visCols,
    ): string {
        if ($topClipRows <= 0 && $visRows >= $totalRows && $visCols >= $totalCols) {
            return $escape;
        }

        $semiPos = strpos($escape, ';');
        if (false === $semiPos) {
            return $escape;
        }

        $header = substr($escape, 0, $semiPos);
        $rest = substr($escape, $semiPos);

        $srcY = max(0, min($pxH - 1, (int) round($pxH * $topClipRows / $totalRows)));
        $srcEndY = max($srcY + 1, min($pxH, (int) round($pxH * ($topClipRows + $visRows) / $totalRows)));
        $srcH = $srcEndY - $srcY;

        $header = (string) preg_replace('/,r=\d+/', ',r=' . $visRows, $header, 1);

        $cropParams = ',y=' . $srcY . ',h=' . $srcH;
        if ($visCols < $totalCols) {
            $srcW = max(1, min($pxW, (int) round($pxW * $visCols / $totalCols)));
            $header = (string) preg_replace('/,c=\d+/', ',c=' . $visCols, $header, 1);
            $cropParams = ',x=0,w=' . $srcW . $cropParams;
        }

        $header = (string) preg_replace('/(s=\d+,v=\d+)/', '$1' . $cropParams, $header, 1);

        return $header . $rest;
    }
}
