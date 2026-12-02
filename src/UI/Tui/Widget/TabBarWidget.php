<?php

declare(strict_types=1);

namespace App\UI\Tui\Widget;

use App\UI\Tui\Format\Ansi;
use App\UI\Tui\Format\Chrome;
use App\UI\Tui\Format\Hover;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\AbstractWidget;

/**
 * A one-line tab bar, clickable per label.
 *
 * Styles: {@see self::BAR} (repository tabs: labels joined by " │ ", active
 * cyan underlined, {@see Chrome::tabBar()}) and {@see self::DOTS} (top-level
 * tabs: active prefixed with "• ", three-space gaps, {@see Chrome::tabBarDots()}).
 */
final class TabBarWidget extends AbstractWidget implements Clickable, Hoverable
{
    public const BAR = 'bar';
    public const DOTS = 'dots';

    private ?int $hoverIndex = null;
    private int $active = 0;
    /** @var \Closure(int): void|null */
    private ?\Closure $onSelect = null;
    /** @var array<int, array{0: int, 1: int}> tab index => [startCol, endCol) */
    private array $hitRanges = [];

    /**
     * @param list<string> $labels
     * @param int          $blankAfter blank rows rendered below the bar
     */
    public function __construct(
        private readonly array $labels,
        private readonly string $style = self::BAR,
        private readonly int $blankAfter = 0,
    ) {
    }

    public function setActive(int $i): void
    {
        if ($i !== $this->active) {
            $this->active = $i;
            $this->invalidate();
        }
    }

    public function active(): int
    {
        return $this->active;
    }

    /**
     * @return list<string>
     */
    public function labels(): array
    {
        return $this->labels;
    }

    /**
     * @param \Closure(int $index): void $fn
     */
    public function onSelect(\Closure $fn): static
    {
        $this->onSelect = $fn;

        return $this;
    }

    public function click(int $row, int $col, bool $nav): bool
    {
        if (0 !== $row) {
            return false;
        }
        if ([] !== $this->hitRanges) {
            foreach ($this->hitRanges as $i => [$start, $end]) {
                if ($col >= $start && $col < $end) {
                    if ($i !== $this->active && null !== $this->onSelect) {
                        ($this->onSelect)($i);
                    }

                    return true;
                }
            }

            return false;
        }

        $pos = 0;
        foreach ($this->labels as $i => $label) {
            $len = Ansi::width($label) + (self::DOTS === $this->style && $i === $this->active ? 2 : 0);
            if ($col >= $pos && $col < $pos + $len) {
                if ($i !== $this->active && null !== $this->onSelect) {
                    ($this->onSelect)($i);
                }

                return true;
            }
            $pos += $len + 3;
        }

        return false;
    }

    public function hover(int $row, int $col): bool
    {
        $found = null;
        if (0 === $row) {
            foreach ($this->hitRanges as $i => [$start, $end]) {
                if ($col >= $start && $col < $end) {
                    $found = $i;
                    break;
                }
            }
        }
        if ($found !== $this->hoverIndex) {
            $this->hoverIndex = $found;
            $this->invalidate();
        }

        return null !== $found && $found !== $this->active;
    }

    public function hoverLeave(): void
    {
        if (null !== $this->hoverIndex) {
            $this->hoverIndex = null;
            $this->invalidate();
        }
    }

    public function render(RenderContext $context): array
    {
        $cols = max(1, $context->getColumns());
        $line = self::DOTS === $this->style
            ? Chrome::tabBarDots($this->labels, $this->active, $cols)
            : Chrome::tabBar($this->labels, $this->active, $cols);
        $truncated = AnsiUtils::truncateToWidth($line, $cols, '');
        $this->hitRanges = $this->computeHitRanges($truncated);
        if (null !== $this->hoverIndex && $this->hoverIndex !== $this->active && isset($this->hitRanges[$this->hoverIndex])) {
            [$start, $end] = $this->hitRanges[$this->hoverIndex];
            $truncated = Hover::range($truncated, $start, $end);
        }
        $out = [$truncated];
        for ($i = 0; $i < $this->blankAfter; ++$i) {
            $out[] = '';
        }

        return $out;
    }

    /**
     * Derives exact [startCol, endCol) hit-boxes for each tab label directly
     * from the rendered line so clicks stay accurate regardless of template
     * spacing, whitespace collapsing, or truncation.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private function computeHitRanges(string $renderedLine): array
    {
        $plain = AnsiUtils::stripAnsiCodes($renderedLine);
        $ranges = [];
        $byteOffset = 0;

        foreach ($this->labels as $i => $label) {
            $needle = (self::DOTS === $this->style && $i === $this->active) ? '• ' . $label : $label;
            $pos = strpos($plain, $needle, $byteOffset);
            if (false === $pos && $needle !== $label) {
                $needle = $label;
                $pos = strpos($plain, $needle, $byteOffset);
            }
            if (false === $pos) {
                break;
            }
            $startCol = Ansi::width(substr($plain, 0, $pos));
            $endCol = $startCol + Ansi::width($needle);
            $ranges[$i] = [$startCol, $endCol];
            $byteOffset = $pos + \strlen($needle);
        }

        return $ranges;
    }
}
