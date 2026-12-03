<?php

declare(strict_types=1);

namespace App\UI\Tui\Widget;

use App\UI\Tui\Debug\TuiDebugTracer;
use App\UI\Tui\Format\Ansi;
use App\UI\Tui\Format\Hover;
use App\UI\Tui\Format\HoverBlock;
use App\UI\Tui\Render\ImageOverlayCompositor;
use App\UI\Tui\Render\TerminalEnhancer;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\FocusableInterface;
use Symfony\Component\Tui\Widget\FocusableTrait;
use Symfony\Component\Tui\Widget\KeybindingsTrait;
use Symfony\Component\Tui\Widget\VerticallyExpandableInterface;

/**
 * A scrollable viewport over pre-formatted ANSI lines (documents, diffs, code).
 *
 * Keys (less-style): ↑/k ↓/j, Ctrl+D/d Ctrl+U/u (half page), PgDn/Ctrl+F/f/Space
 * and PgUp/Ctrl+B/b (page), Home/g, End/G.
 */
final class ScrollWidget extends AbstractWidget implements FocusableInterface, VerticallyExpandableInterface, Clickable, Hoverable
{
    use FocusableTrait;
    use KeybindingsTrait;

    private const HOVER_ANIM_STEPS = 14;

    /** @var list<string> */
    private array $lines = [];
    /** @var list<array{id: int, startRow: int, rows: int, cols: int, pxW: int, pxH: int, padCol: int, escape: string}> */
    private array $kittyImages = [];
    /** @var array<int, array{key: string, line: string}> */
    private array $transmittedImages = [];
    /** @var array<int, array{hash: string, b64: string, seq: string, firstRow: ?int}> */
    private array $borderSprites = [];
    /** @var array<int, list<int>> absLine => list<canonicalSpriteId> */
    private array $lineBorderSpriteIds = [];
    /** @var array<int, string> canonicalSpriteId => md5(b64) */
    private array $transmittedBorderSprites = [];
    private ?string $transmittedHoverColorKey = null;
    private int $scroll = 0;
    private ?int $lastRenderedScroll = null;
    private bool $hasCodeBorderImages = false;
    private int $rows = 20;
    private bool $expanded = true;
    /** @var \Closure(int, int, bool): bool|null */
    private ?\Closure $onClickLine = null;
    /** @var \Closure(int, int): ?array{0: int, 1: int}|null */
    private ?\Closure $hoverSpan = null;
    /** @var array{line: int, start: int, end: int}|null */
    private ?array $hover = null;
    private bool $hoverBlocksEnabled = false;
    /** @var array{type: string, startLine: int, endLine: int, leftCol: int, rightCol: int, color: array{0: int, 1: int, 2: int}, bgColor: array{0: int, 1: int, 2: int}, hasTopCap: bool, hasBottomCap: bool}|null */
    private ?array $hoverBlock = null;
    /** @var array<int, list<array{col: int, color: array{0: int, 1: int, 2: int}}>> */
    private array $hoverMarkerColors = [];
    /** @var array<int, list<array{type: string, startLine: int, endLine: int, leftCol: int, rightCol: int, color: array{0: int, 1: int, 2: int}, bgColor: array{0: int, 1: int, 2: int}, hasTopCap: bool, hasBottomCap: bool}>>|null */
    private ?array $hoverBlockIndex = null;
    /** @var array<int, string> absLine => truncated ANSI line for $truncatedCacheCols */
    private array $truncatedLineCache = [];
    private int $truncatedCacheCols = 0;
    private int $hoverBlockStep = 0;
    private bool $needsKittyHoverClear = false;

    public function enableHoverBlocks(bool $enable = true): static
    {
        $this->hoverBlocksEnabled = $enable;

        return $this;
    }

    /**
     * Provide the hoverable span of a line: `fn(int $lineIndex, int $col): ?array{start, end}`
     * (visible columns, end exclusive), or null when the cell is not interactive.
     *
     * @param \Closure(int $lineIndex, int $col): ?array{0: int, 1: int} $fn
     */
    public function onHoverSpan(\Closure $fn): static
    {
        $this->hoverSpan = $fn;

        return $this;
    }

    public function hover(int $row, int $col): bool
    {
        $span = null;
        $block = null;
        $line = $this->scroll + $row;
        if ($line < \count($this->lines)) {
            if (null !== $this->hoverSpan) {
                $span = ($this->hoverSpan)($line, $col);
            }
            if ($this->hoverBlocksEnabled) {
                $this->ensureHoverBlockIndex();
                $block = null !== $this->hoverBlockIndex
                    ? HoverBlock::lookupIndex($this->hoverBlockIndex, $line, $col)
                    : null;
                if (TuiDebugTracer::isEnabled()) {
                    TuiDebugTracer::log('hover.detect', [
                        'line' => $line,
                        'col' => $col,
                        'scroll' => $this->scroll,
                        'block' => $block,
                    ]);
                }
            }
        }

        $changed = false;
        $next = null === $span ? null : ['line' => $line, 'start' => $span[0], 'end' => $span[1]];
        if ($next !== $this->hover) {
            $this->hover = $next;
            $changed = true;
        }

        if (!self::sameBlock($this->hoverBlock, $block)) {
            if (null !== $this->hoverBlock && HoverBlock::TYPE_CODE === $this->hoverBlock['type']) {
                $this->needsKittyHoverClear = true;
            }
            $this->hoverBlock = $block;
            $this->hoverBlockStep = null === $block ? 0 : 1;
            $changed = true;
        }

        if ($changed) {
            $this->invalidate();
        }

        return null !== $next || (null !== $block && HoverBlock::TYPE_CODE === $block['type'] && null !== $this->onClickLine);
    }

    public function hoverLeave(): void
    {
        if (null !== $this->hover || null !== $this->hoverBlock) {
            if (null !== $this->hoverBlock && HoverBlock::TYPE_CODE === $this->hoverBlock['type']) {
                $this->needsKittyHoverClear = true;
            }
            $this->hover = null;
            $this->hoverBlock = null;
            $this->hoverBlockStep = 0;
            $this->invalidate();
        }
    }

    public function consumeKittyHoverClear(): bool
    {
        if (!$this->needsKittyHoverClear) {
            return false;
        }
        $this->needsKittyHoverClear = false;

        return true;
    }

    public function isHoverAnimating(): bool
    {
        return null !== $this->hoverBlock && $this->hoverBlockStep < self::HOVER_ANIM_STEPS;
    }

    public function stepHoverAnimation(): bool
    {
        if (null === $this->hoverBlock || $this->hoverBlockStep >= self::HOVER_ANIM_STEPS) {
            return false;
        }
        ++$this->hoverBlockStep;
        if (TuiDebugTracer::isEnabled()) {
            TuiDebugTracer::log('hover.anim', [
                'step' => $this->hoverBlockStep,
                'maxSteps' => self::HOVER_ANIM_STEPS,
                'progress' => round($this->hoverBlockStep / self::HOVER_ANIM_STEPS, 3),
                'type' => $this->hoverBlock['type'],
            ]);
        }
        $this->invalidate();

        return true;
    }

    /**
     * @param list<string> $lines
     */
    public function setLines(array $lines): static
    {
        [$lines, $this->hoverMarkerColors] = HoverBlock::extractAndStripMarkers($lines);
        $lines = $this->normalizeCodeBorderSprites($lines);
        $this->lines = $lines;
        $this->kittyImages = ImageOverlayCompositor::extractKittyImagePlacements($lines);
        $this->transmittedImages = [];
        $this->transmittedBorderSprites = [];
        $this->transmittedHoverColorKey = null;
        $this->hoverBlockIndex = null;
        $this->truncatedLineCache = [];
        $this->truncatedCacheCols = 0;
        $this->scroll = max(0, min($this->scroll, $this->maxScroll()));
        $this->lastRenderedScroll = null;
        $this->invalidate();

        return $this;
    }

    /**
     * Clears cached Kitty image transmission state (e.g. after terminal-level `a=d` clear).
     */
    public function resetImageState(): void
    {
        $this->transmittedImages = [];
        $this->transmittedBorderSprites = [];
        $this->transmittedHoverColorKey = null;
    }

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        return $this->lines;
    }

    public function scroll(): int
    {
        return $this->scroll;
    }

    public function setScroll(int $s): static
    {
        $s = max(0, min($s, $this->maxScroll()));
        if ($s !== $this->scroll) {
            $this->scroll = $s;
            $this->invalidate();
        }

        return $this;
    }

    /**
     * Viewport height from the last render.
     */
    public function rows(): int
    {
        return $this->rows;
    }

    /**
     * @param \Closure(int $lineIndex, int $col, bool $nav): bool $fn
     */
    public function onClickLine(\Closure $fn): static
    {
        $this->onClickLine = $fn;

        return $this;
    }

    /**
     * Apply a scroll action (up, down, half_down, half_up, page_down, page_up, top, bottom).
     */
    public function apply(string $action): bool
    {
        $half = max(1, (int) round($this->rows / 2));
        $page = max(1, $this->rows - 2);
        match ($action) {
            'up' => $this->setScroll($this->scroll - 1),
            'down' => $this->setScroll($this->scroll + 1),
            'half_down' => $this->setScroll($this->scroll + $half),
            'half_up' => $this->setScroll($this->scroll - $half),
            'page_down' => $this->setScroll($this->scroll + $page),
            'page_up' => $this->setScroll($this->scroll - $page),
            'top' => $this->setScroll(0),
            'bottom' => $this->setScroll($this->maxScroll()),
            default => null,
        };

        return isset(self::getDefaultKeybindings()[$action]);
    }

    public function handleInput(string $data): void
    {
        if (null !== $this->onInput && ($this->onInput)($data)) {
            return;
        }
        $kb = $this->getKeybindings();
        foreach (array_keys(self::getDefaultKeybindings()) as $action) {
            if ($kb->matches($data, $action)) {
                $this->apply($action);

                return;
            }
        }
    }

    public function click(int $row, int $col, bool $nav): bool
    {
        $line = $this->scroll + $row;
        if (null === $this->onClickLine || $line >= \count($this->lines)) {
            return false;
        }

        return ($this->onClickLine)($line, $col, $nav);
    }

    public function expandVertically(bool $expand): static
    {
        if ($this->expanded !== $expand) {
            $this->expanded = $expand;
            $this->invalidate();
        }

        return $this;
    }

    public function isVerticallyExpanded(): bool
    {
        return $this->expanded;
    }

    public function render(RenderContext $context): array
    {
        $cols = max(1, $context->getColumns());
        $this->rows = max(1, $context->getRows());
        $this->scroll = max(0, min($this->scroll, $this->maxScroll()));
        if ($cols !== $this->truncatedCacheCols) {
            $this->truncatedLineCache = [];
            $this->truncatedCacheCols = $cols;
        }

        $out = [];
        [$croppedByAbsLine, $deletePrefix] = $this->buildCroppedKittyLines($cols);
        if ($this->hasCodeBorderImages && $this->scroll !== $this->lastRenderedScroll) {
            $this->lastRenderedScroll = $this->scroll;
            $deletePrefix = TerminalEnhancer::KITTY_BORDER_CLEAR . $deletePrefix;
        }

        $borderTransmitPrefix = $this->collectBorderSpriteTransmits();
        $hoverTransmitPrefix = '';
        $useHoverPlacementsOnly = false;
        $progress = null !== $this->hoverBlock ? ($this->hoverBlockStep / self::HOVER_ANIM_STEPS) : 0.0;
        if (null !== $this->hoverBlock && HoverBlock::TYPE_CODE === $this->hoverBlock['type'] && $this->blockUsesKitty($this->hoverBlock)) {
            $useHoverPlacementsOnly = true;
            $colorKey = \sprintf(
                '%d,%d,%d|%d,%d,%d',
                $this->hoverBlock['color'][0],
                $this->hoverBlock['color'][1],
                $this->hoverBlock['color'][2],
                $this->hoverBlock['bgColor'][0],
                $this->hoverBlock['bgColor'][1],
                $this->hoverBlock['bgColor'][2],
            );
            if ($colorKey !== $this->transmittedHoverColorKey) {
                $this->transmittedHoverColorKey = $colorKey;
                $hoverTransmitPrefix = HoverBlock::buildKittyTransmits($this->hoverBlock);
            }
        }

        foreach (\array_slice($this->lines, $this->scroll, $this->rows) as $i => $line) {
            $absLine = $this->scroll + $i;
            $isCropped = isset($croppedByAbsLine[$absLine]);
            $isBlockHovered = null !== $this->hoverBlock && $absLine >= $this->hoverBlock['startLine'] && $absLine <= $this->hoverBlock['endLine'];
            $isSpanHovered = null !== $this->hover && $this->hover['line'] === $absLine;

            if (!$isCropped && !$isBlockHovered && !$isSpanHovered && isset($this->truncatedLineCache[$absLine])) {
                $out[] = $this->truncatedLineCache[$absLine];
                continue;
            }

            if ($isCropped) {
                $line = $croppedByAbsLine[$absLine];
            }
            if ($isBlockHovered) {
                $line = HoverBlock::applyToLine($line, $absLine, $this->hoverBlock, $progress, $useHoverPlacementsOnly);
            }
            if ($isSpanHovered && !str_contains($line, "\x1b_G")) {
                $line = Hover::range($line, $this->hover['start'], $this->hover['end']);
            }
            $truncated = str_contains($line, "\x1b]66;")
                ? Ansi::truncate($line, $cols)
                : AnsiUtils::truncateToWidth($line, $cols, '');

            if (!$isCropped && !$isBlockHovered && !$isSpanHovered) {
                $this->truncatedLineCache[$absLine] = $truncated;
            }
            $out[] = $truncated;
        }

        $prefix = $deletePrefix . $borderTransmitPrefix . $hoverTransmitPrefix;
        if ('' !== $prefix && isset($out[0])) {
            $out[0] = $prefix . $out[0];
        }

        return $out;
    }

    /**
     * Deduplicate 500xxx Kitty code-border PNGs into a minimal set of `a=t`
     * sprites and lightweight per-cell `a=p` placements on every row.
     *
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function normalizeCodeBorderSprites(array $lines): array
    {
        $this->borderSprites = [];
        $this->lineBorderSpriteIds = [];
        $this->hasCodeBorderImages = false;

        /** @var array<string, int> $spriteByHash */
        $spriteByHash = [];
        /** @var array<int, int> $idRemap */
        $idRemap = [];
        $nextCanonicalId = 500000;
        $nextPlacementId = 2;

        foreach ($lines as $idx => $line) {
            if (!str_contains($line, ',i=500') || !str_contains($line, "\x1b_G")) {
                continue;
            }

            $this->hasCodeBorderImages = true;
            $lineIds = [];

            $line = (string) preg_replace_callback(
                '/\x1b_Ga=(?:([Tt]),([^\x1b;]*),i=(500\d{3})([^\x1b;]*);([A-Za-z0-9+\/=]+)|p,i=(500\d{3}),([^\x1b;]*))\x1b\\\\/',
                function (array $m) use (&$spriteByHash, &$idRemap, &$nextCanonicalId, &$nextPlacementId, &$lineIds, $idx): string {
                    $isFirstTransmit = false;
                    $sizeParams = 's=12,v=24';
                    $b64 = '';
                    if ('' !== $m[1]) {
                        $oldId = (int) $m[3];
                        $b64 = $m[5];
                        $hash = md5($b64);
                        $meta = $m[2] . ',' . $m[4];
                        if (1 === preg_match('/\bs=(\d+),v=(\d+)/', $meta, $sm)) {
                            $sizeParams = 's=' . $sm[1] . ',v=' . $sm[2];
                        }

                        if (!isset($spriteByHash[$hash])) {
                            $canonicalId = $nextCanonicalId <= 500999 ? $nextCanonicalId++ : 500999;
                            $spriteByHash[$hash] = $canonicalId;
                            $this->borderSprites[$canonicalId] = [
                                'hash' => $hash,
                                'b64' => $b64,
                                'seq' => \sprintf("\x1b_Ga=t,f=100,q=2,%s,i=%d;%s\x1b\\", $sizeParams, $canonicalId, $b64),
                                'firstRow' => $idx,
                            ];
                            $isFirstTransmit = true;
                        }

                        $canonicalId = $spriteByHash[$hash];
                        $idRemap[$oldId] = $canonicalId;
                    } else {
                        $oldId = (int) $m[6];
                        $canonicalId = $idRemap[$oldId] ?? $oldId;
                    }

                    $lineIds[] = $canonicalId;

                    if ($isFirstTransmit) {
                        return \sprintf("\x1b_Ga=T,f=100,q=2,%s,c=1,r=1,C=1,i=%d;%s\x1b\\", $sizeParams, $canonicalId, $b64);
                    }

                    return \sprintf("\x1b_Ga=p,i=%d,p=%d,c=1,r=1,C=1,q=2\x1b\\", $canonicalId, $nextPlacementId++);
                },
                $line,
            );

            $lines[$idx] = $line;
            if ([] !== $lineIds) {
                $this->lineBorderSpriteIds[$idx] = array_values(array_unique($lineIds));
            }
        }

        return $lines;
    }

    private function collectBorderSpriteTransmits(): string
    {
        if ([] === $this->borderSprites) {
            return '';
        }

        $out = '';
        $end = min(\count($this->lines), $this->scroll + $this->rows);
        for ($absLine = $this->scroll; $absLine < $end; ++$absLine) {
            if (!isset($this->lineBorderSpriteIds[$absLine])) {
                continue;
            }
            foreach ($this->lineBorderSpriteIds[$absLine] as $sid) {
                if (!isset($this->borderSprites[$sid])) {
                    continue;
                }
                $sprite = $this->borderSprites[$sid];
                if (($this->transmittedBorderSprites[$sid] ?? null) === $sprite['hash']) {
                    continue;
                }
                $this->transmittedBorderSprites[$sid] = $sprite['hash'];
                if ($sprite['firstRow'] === $absLine) {
                    continue; // first row already transmits `a=T` inline
                }
                $out .= $sprite['seq'];
            }
        }

        return $out;
    }

    private function ensureHoverBlockIndex(): void
    {
        if (null !== $this->hoverBlockIndex) {
            return;
        }

        $borderPngs = [];
        foreach ($this->borderSprites as $id => $sprite) {
            $borderPngs[$id] = $sprite['b64'];
        }
        $this->hoverBlockIndex = HoverBlock::buildIndex($this->lines, $this->hoverMarkerColors, true, $borderPngs);
    }

    /**
     * @param array{startLine: int, endLine: int} $block
     */
    private function blockUsesKitty(array $block): bool
    {
        for ($r = $block['startLine']; $r <= $block['endLine']; ++$r) {
            if (isset($this->lines[$r]) && str_contains($this->lines[$r], "\x1b_G")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Computes Kitty image lines for the current scroll viewport:
     * - First visible render transmits the PNG (`a=T`).
     * - Subsequent scroll/crop changes update placement atomically via `a=p` (~70 bytes)
     *   inside ScreenWriter's synchronized output block, eliminating flicker.
     * - Non-scroll re-renders (e.g. hover ticks) reuse the exact previous line (0 diff).
     * - Images scrolled completely off-screen emit `a=d,d=i,i=<id>` inside the frame.
     *
     * @return array{0: array<int, string>, 1: string}
     */
    private function buildCroppedKittyLines(int $cols): array
    {
        if ([] === $this->kittyImages) {
            return [[], ''];
        }

        $cropped = [];
        $deletePrefix = '';
        $viewportEnd = $this->scroll + $this->rows;

        foreach ($this->kittyImages as $img) {
            $id = $img['id'];
            $imgStart = $img['startRow'];
            $imgEnd = $imgStart + $img['rows'];
            $visStart = max($imgStart, $this->scroll);
            $visEnd = min($imgEnd, $viewportEnd);
            $visRows = $visEnd - $visStart;
            $padCol = $img['padCol'];

            if ($visRows <= 0 || $padCol >= $cols) {
                if (isset($this->transmittedImages[$id])) {
                    $deletePrefix .= ImageOverlayCompositor::buildKittyDeleteEscape($id);
                    unset($this->transmittedImages[$id]);
                }
                continue;
            }

            $topClipRows = $visStart - $imgStart;
            $visCols = min($img['cols'], $cols - $padCol);
            $stateKey = $this->scroll . ':' . $topClipRows . ':' . $visRows . ':' . $visCols;

            if (isset($this->transmittedImages[$id])) {
                if ($this->transmittedImages[$id]['key'] === $stateKey) {
                    $cropped[$visStart] = $this->transmittedImages[$id]['line'];
                    continue;
                }

                $line = str_repeat(' ', $padCol) . ImageOverlayCompositor::buildKittyPutEscape(
                    $id,
                    $img['pxW'],
                    $img['pxH'],
                    $img['cols'],
                    $img['rows'],
                    $topClipRows,
                    $visRows,
                    $visCols,
                );
                $this->transmittedImages[$id] = ['key' => $stateKey, 'line' => $line];
                $cropped[$visStart] = $line;
                continue;
            }

            $escape = (0 === $topClipRows && $visRows === $img['rows'] && $visCols === $img['cols'])
                ? $img['escape']
                : ImageOverlayCompositor::cropKittyEscape(
                    $img['escape'],
                    $img['pxW'],
                    $img['pxH'],
                    $img['cols'],
                    $img['rows'],
                    $topClipRows,
                    $visRows,
                    $visCols,
                );

            $line = str_repeat(' ', $padCol) . $escape;
            $this->transmittedImages[$id] = ['key' => $stateKey, 'line' => $line];
            $cropped[$visStart] = $line;
        }

        return [$cropped, $deletePrefix];
    }

    /**
     * @return array<string, string[]>
     */
    protected static function getDefaultKeybindings(): array
    {
        return [
            'up' => [Key::UP, 'k'],
            'down' => [Key::DOWN, 'j'],
            'half_down' => ['ctrl+d', 'd'],
            'half_up' => ['ctrl+u', 'u'],
            'page_down' => [Key::PAGE_DOWN, 'ctrl+f', 'f', Key::SPACE],
            'page_up' => [Key::PAGE_UP, 'ctrl+b', 'b'],
            'top' => [Key::HOME, 'g'],
            'bottom' => [Key::END, 'shift+g'],
        ];
    }

    private function maxScroll(): int
    {
        return max(0, \count($this->lines) - $this->rows);
    }

    /**
     * @param array{type: string, startLine: int, endLine: int, leftCol: int, rightCol: int}|null $a
     * @param array{type: string, startLine: int, endLine: int, leftCol: int, rightCol: int}|null $b
     */
    private static function sameBlock(?array $a, ?array $b): bool
    {
        if (null === $a || null === $b) {
            return $a === $b;
        }

        return $a['type'] === $b['type']
            && $a['startLine'] === $b['startLine']
            && $a['endLine'] === $b['endLine']
            && $a['leftCol'] === $b['leftCol']
            && $a['rightCol'] === $b['rightCol'];
    }
}
