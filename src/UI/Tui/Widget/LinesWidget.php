<?php

declare(strict_types=1);

namespace App\UI\Tui\Widget;

use App\UI\Tui\Format\Hover;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\AbstractWidget;

/**
 * Fixed-height, width-aware lines: the painter receives the available columns
 * and returns the rows to show (headers with right-aligned segments, status
 * bars, blank spacer rows). Lines wider than the space are truncated.
 */
final class LinesWidget extends AbstractWidget implements Clickable, Hoverable
{
    /** @var \Closure(int): list<string> */
    private \Closure $painter;

    private int $lastPaintedCols = 0;

    /** @var list<string>|null */
    private ?array $lastPaintedLines = null;

    /** @var list<string>|null */
    private ?array $precomputedLines = null;

    private int $precomputedCols = 0;

    /** @var \Closure(int, int, bool): bool|null */
    private ?\Closure $onClickLine = null;

    /** @var \Closure(int, int): ?array{0: int, 1: int}|null */
    private ?\Closure $hoverSpan = null;

    /** @var array{line: int, start: int, end: int}|null */
    private ?array $hover = null;

    /**
     * @param (\Closure(int $cols): list<string>)|list<string> $painter
     */
    public function __construct(\Closure|array $painter = [])
    {
        $this->setPainter($painter);
    }

    /**
     * @param (\Closure(int $cols): list<string>)|list<string> $painter
     */
    public function setPainter(\Closure|array $painter): static
    {
        $this->painter = $painter instanceof \Closure ? $painter : static fn (int $cols): array => $painter;
        $this->lastPaintedLines = null;
        $this->precomputedLines = null;
        $this->invalidate();

        return $this;
    }

    /**
     * Re-run the painter on the next render (its inputs changed).
     */
    public function refresh(): void
    {
        $this->precomputedLines = null;
        $this->invalidate();
    }

    /**
     * Re-evaluate at the previous render width and invalidate only if output changed.
     */
    public function refreshIfChanged(): void
    {
        if ($this->lastPaintedCols <= 0 || null === $this->lastPaintedLines) {
            return;
        }

        $next = $this->paintLines($this->lastPaintedCols);
        if ($next === $this->lastPaintedLines) {
            return;
        }

        $this->precomputedLines = $next;
        $this->precomputedCols = $this->lastPaintedCols;
        $this->invalidate();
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
     * @param \Closure(int $lineIndex, int $col): ?array{0: int, 1: int} $fn
     */
    public function onHoverSpan(\Closure $fn): static
    {
        $this->hoverSpan = $fn;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        return $this->lastPaintedLines ?? [];
    }

    public function click(int $row, int $col, bool $nav): bool
    {
        $lines = $this->lastPaintedLines ?? [];
        if (null === $this->onClickLine || $row < 0 || $row >= \count($lines)) {
            return false;
        }

        return ($this->onClickLine)($row, $col, $nav);
    }

    public function hover(int $row, int $col): bool
    {
        $span = null;
        $lines = $this->lastPaintedLines ?? [];
        if (null !== $this->hoverSpan && $row >= 0 && $row < \count($lines)) {
            $span = ($this->hoverSpan)($row, $col);
        }

        $next = null === $span ? null : ['line' => $row, 'start' => $span[0], 'end' => $span[1]];
        if ($next !== $this->hover) {
            $this->hover = $next;
            $this->invalidate();
        }

        return null !== $next;
    }

    public function hoverLeave(): void
    {
        if (null !== $this->hover) {
            $this->hover = null;
            $this->invalidate();
        }
    }

    public function render(RenderContext $context): array
    {
        $cols = max(1, $context->getColumns());
        if (null !== $this->precomputedLines && $this->precomputedCols === $cols) {
            $out = $this->precomputedLines;
            $this->precomputedLines = null;
        } else {
            $this->precomputedLines = null;
            $out = $this->paintLines($cols);
        }

        $this->lastPaintedCols = $cols;
        $this->lastPaintedLines = $out;

        if (null !== $this->hover && isset($out[$this->hover['line']]) && !str_contains($out[$this->hover['line']], "\x1b_G")) {
            $hovered = Hover::range($out[$this->hover['line']], $this->hover['start'], $this->hover['end']);
            $out[$this->hover['line']] = AnsiUtils::truncateToWidth($hovered, $cols, '');
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function paintLines(int $cols): array
    {
        $out = [];
        foreach (($this->painter)($cols) as $line) {
            $out[] = AnsiUtils::truncateToWidth($line, $cols, '');
        }

        return $out;
    }
}
