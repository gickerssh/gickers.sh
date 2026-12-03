<?php

declare(strict_types=1);

namespace App\UI\Tui\Render;

use Termstrap\Image\ImageOverlay;
use Termstrap\Image\ImageOverlayCompositor as BaseImageOverlayCompositor;

/**
 * @see BaseImageOverlayCompositor
 */
final class ImageOverlayCompositor
{
    /**
     * @param list<ImageOverlay> $overlays
     */
    public static function composite(string $rendered, array $overlays, int $width, bool $centerFallback = false): string
    {
        return BaseImageOverlayCompositor::composite($rendered, $overlays, $width, $centerFallback);
    }

    /**
     * @param list<string> $lines
     *
     * @return list<array{id: int, startRow: int, rows: int, cols: int, pxW: int, pxH: int, padCol: int, escape: string}>
     */
    public static function extractKittyImagePlacements(array $lines): array
    {
        return BaseImageOverlayCompositor::extractKittyImagePlacements($lines);
    }

    /**
     * @param list<string> $visibleLines
     * @param list<array{id: int, startRow: int, rows: int, cols: int, pxW: int, pxH: int, padCol: int, escape: string}> $placements
     * @param array<int, string> $transmittedIds
     *
     * @return array{lines: list<string>, placements: string, activeIds: array<int, bool>}
     */
    public static function applyKittyViewportPlacements(
        array $visibleLines,
        array $placements,
        int $scroll,
        int $viewHeight,
        int $topOffset,
        int $leftOffset,
        array &$transmittedIds,
    ): array {
        return BaseImageOverlayCompositor::applyKittyViewportPlacements(
            $visibleLines,
            $placements,
            $scroll,
            $viewHeight,
            $topOffset,
            $leftOffset,
            $transmittedIds,
        );
    }

    public static function buildKittyDeleteEscape(int $id): string
    {
        return BaseImageOverlayCompositor::buildKittyDeleteEscape($id);
    }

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
        return BaseImageOverlayCompositor::buildKittyPutEscape(
            $imageId,
            $pxW,
            $pxH,
            $totalCols,
            $totalRows,
            $topClipRows,
            $visRows,
            $visCols,
        );
    }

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
        return BaseImageOverlayCompositor::cropKittyEscape(
            $escape,
            $pxW,
            $pxH,
            $totalCols,
            $totalRows,
            $topClipRows,
            $visRows,
            $visCols,
        );
    }
}
