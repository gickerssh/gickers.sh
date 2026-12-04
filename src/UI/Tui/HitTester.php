<?php

declare(strict_types=1);

namespace App\UI\Tui;

use App\UI\Tui\Debug\TuiDebugTracer;
use App\UI\Tui\Format\HoverBlock;
use App\UI\Tui\Render\TerminalCapabilities;
use App\UI\Tui\Widget\Clickable;
use App\UI\Tui\Widget\Hoverable;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ParentInterface;
use Symfony\Component\Tui\Widget\WidgetContainerInterface;

/**
 * Maps a terminal cell to the deepest {@see Clickable} widget of the top view,
 * using the rects the {@see Renderer} tracked during the last render.
 *
 * The Renderer is framework-internal; this class is the only one relying on it.
 */
final class HitTester
{
    private ?AbstractWidget $hovered = null;
    private ?AbstractWidget $animatingWidget = null;
    private ?string $hoverIntervalId = null;
    private bool $pointer = false;
    private ?int $lastRow = null;
    private ?int $lastCol = null;

    public function __construct(
        private readonly Renderer $renderer,
        private readonly Navigator $navigator,
        private readonly Tui $tui,
        private readonly ?AsyncLoader $async = null,
    ) {
    }

    /**
     * Pointer moved to ($x, $y) (1-based): update hover state of the widget under
     * it (clearing the previous one) and switch the mouse cursor shape (OSC 22)
     * when entering/leaving an interactive target. Renders only on change.
     */
    public function hover(int $x, int $y): void
    {
        $row = $y - 1;
        $col = $x - 1;
        if ($row === $this->lastRow && $col === $this->lastCol) {
            return;
        }
        $this->lastRow = $row;
        $this->lastCol = $col;

        $best = null;
        $bestDepth = -1;
        $bestRect = null;
        $this->walk($this->navigator->top(), 0, function (AbstractWidget $w, int $depth) use ($row, $col, &$best, &$bestDepth, &$bestRect): void {
            if (!$w instanceof Hoverable || $depth <= $bestDepth) {
                return;
            }
            $rect = $this->renderer->getWidgetRect($w);
            if (null !== $rect && $rect->contains($row, $col)) {
                $best = $w;
                $bestDepth = $depth;
                $bestRect = $rect;
            }
        });

        $needsRender = false;
        if ($this->hovered !== $best) {
            $this->stopHoverAnimation();
            if ($this->hovered instanceof Hoverable) {
                $prevRev = $this->hovered->getRenderRevision();
                $this->hovered->hoverLeave();
                $clearPrev = method_exists($this->hovered, 'consumeKittyHoverClear') && $this->hovered->consumeKittyHoverClear();
                if ($clearPrev && TerminalCapabilities::detect()->kittyGraphics) {
                    $this->tui->getTerminal()->write(HoverBlock::kittyClearSequence());
                }
                if ($clearPrev || $this->hovered->getRenderRevision() !== $prevRev) {
                    $needsRender = true;
                }
            }
        }
        $this->hovered = $best;

        $pointer = false;
        if ($best instanceof Hoverable && null !== $bestRect) {
            $rel = $bestRect->toRelative($row, $col);
            if (TuiDebugTracer::isEnabled()) {
                TuiDebugTracer::log('mouse.move', [
                    'x' => $x,
                    'y' => $y,
                    'widget' => $best::class,
                    'relRow' => $rel['row'],
                    'relCol' => $rel['col'],
                ]);
            }
            $revBefore = $best->getRenderRevision();
            $pointer = $best->hover($rel['row'], $rel['col']);
            $clearBest = method_exists($best, 'consumeKittyHoverClear') && $best->consumeKittyHoverClear();
            if ($clearBest && TerminalCapabilities::detect()->kittyGraphics) {
                $this->tui->getTerminal()->write(HoverBlock::kittyClearSequence());
            }
            if ($clearBest || $best->getRenderRevision() !== $revBefore) {
                $needsRender = true;
            }

            if (
                $this->animatingWidget !== $best
                && method_exists($best, 'stepHoverAnimation')
                && method_exists($best, 'isHoverAnimating')
                && $best->isHoverAnimating()
            ) {
                $this->startHoverAnimation($best);
            }
        }

        if ($needsRender) {
            $this->tui->requestRender();
        }

        if ($pointer !== $this->pointer) {
            $this->pointer = $pointer;
            $this->tui->getTerminal()->write($pointer ? "\e]22;pointer\e\\" : "\e]22;default\e\\");
        }
    }

    public function clearHover(): void
    {
        $this->lastRow = null;
        $this->lastCol = null;
        $this->stopHoverAnimation();
        if ($this->hovered instanceof Hoverable) {
            $prevRev = $this->hovered->getRenderRevision();
            $this->hovered->hoverLeave();
            $clearPrev = method_exists($this->hovered, 'consumeKittyHoverClear') && $this->hovered->consumeKittyHoverClear();
            if ($clearPrev && TerminalCapabilities::detect()->kittyGraphics) {
                $this->tui->getTerminal()->write(HoverBlock::kittyClearSequence());
            }
            if ($clearPrev || $this->hovered->getRenderRevision() !== $prevRev) {
                $this->tui->requestRender();
            }
        }
        $this->hovered = null;
        if ($this->pointer) {
            $this->pointer = false;
            $this->tui->getTerminal()->write("\e]22;default\e\\");
        }
    }

    /**
     * @param int $x 1-based terminal column (SGR)
     * @param int $y 1-based terminal row (SGR)
     */
    public function click(int $x, int $y, bool $nav): bool
    {
        $row = $y - 1;
        $col = $x - 1;
        $best = null;
        $bestDepth = -1;
        $bestRect = null;
        $this->walk($this->navigator->top(), 0, function (AbstractWidget $w, int $depth) use ($row, $col, &$best, &$bestDepth, &$bestRect): void {
            if (!$w instanceof Clickable || $depth <= $bestDepth) {
                return;
            }
            $rect = $this->renderer->getWidgetRect($w);
            if (null !== $rect && $rect->contains($row, $col)) {
                $best = $w;
                $bestDepth = $depth;
                $bestRect = $rect;
            }
        });
        if (!$best instanceof Clickable || null === $bestRect) {
            return false;
        }
        $rel = $bestRect->toRelative($row, $col);
        $handled = $best->click($rel['row'], $rel['col'], $nav);
        $this->tui->requestRender();

        return $handled;
    }

    /**
     * Resolves the deepest widget at given terminal coordinates (1-based),
     * returning [widget => AbstractWidget, rect => WidgetRect] or null.
     *
     * @param int $x 1-based column
     * @param int $y 1-based row
     * @return array{widget: AbstractWidget, rect: \Symfony\Component\Tui\Render\WidgetRect}|null
     */
    public function findAt(int $x, int $y): ?array
    {
        $row = $y - 1;
        $col = $x - 1;
        $best = null;
        $bestDepth = -1;
        $bestRect = null;
        $this->walk($this->navigator->top(), 0, function (AbstractWidget $w, int $depth) use ($row, $col, &$best, &$bestDepth, &$bestRect): void {
            if ($depth <= $bestDepth) {
                return;
            }
            $rect = $this->renderer->getWidgetRect($w);
            if (null !== $rect && $rect->contains($row, $col)) {
                $best = $w;
                $bestDepth = $depth;
                $bestRect = $rect;
            }
        });

        if (null === $best || null === $bestRect) {
            return null;
        }

        return ['widget' => $best, 'rect' => $bestRect];
    }

    /**
     * @param \Closure(AbstractWidget, int): void $visit
     */
    private function walk(AbstractWidget $widget, int $depth, \Closure $visit): void
    {
        if (true === $this->renderer->resolveStyle($widget)->getHidden()) {
            return;
        }
        $visit($widget, $depth);
        if ($widget instanceof WidgetContainerInterface || $widget instanceof ParentInterface) {
            foreach ($widget->all() as $child) {
                $this->walk($child, $depth + 1, $visit);
            }
        }
    }

    private function startHoverAnimation(AbstractWidget $widget): void
    {
        $this->stopHoverAnimation();
        $this->animatingWidget = $widget;
        $this->hoverIntervalId = $this->tui->scheduleInterval(function () use ($widget): void {
            if ($this->hovered !== $widget || !method_exists($widget, 'stepHoverAnimation')) {
                $this->stopHoverAnimation();

                return;
            }

            $stepped = (bool) $widget->stepHoverAnimation();
            if ($stepped) {
                $this->tui->requestRender();
            }

            if (!$stepped || (method_exists($widget, 'isHoverAnimating') && !$widget->isHoverAnimating())) {
                $this->stopHoverAnimation();
            }
        }, 0.025);
    }

    private function stopHoverAnimation(): void
    {
        $this->animatingWidget = null;
        if (null !== $this->hoverIntervalId) {
            $id = $this->hoverIntervalId;
            $this->hoverIntervalId = null;
            $this->tui->cancelInterval($id);
        }
        $this->async?->removeTicker($this);
    }
}
