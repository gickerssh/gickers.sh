<?php

declare(strict_types=1);

namespace App\UI\Tui\Widget;

use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\AbstractWidget;

/**
 * Fixed-height, width-aware lines: the painter receives the available columns
 * and returns the rows to show (headers with right-aligned segments, status
 * bars, blank spacer rows). Lines wider than the space are truncated.
 */
final class LinesWidget extends AbstractWidget
{
    /** @var \Closure(int): list<string> */
    private \Closure $painter;

    private int $lastPaintedCols = 0;

    /** @var list<string>|null */
    private ?array $lastPaintedLines = null;

    /** @var list<string>|null */
    private ?array $precomputedLines = null;

    private int $precomputedCols = 0;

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
