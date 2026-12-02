<?php

declare(strict_types=1);

namespace App\UI\Tui\Widget;

/**
 * A widget reacting to the mouse pointer resting over it (hover highlight).
 * Coordinates are 0-based and relative to the widget's rendered rect, like
 * {@see Clickable}.
 */
interface Hoverable
{
    /**
     * The pointer is over cell ($row, $col). Implementations update their hover
     * state (and invalidate when it changes).
     *
     * @return bool true when the cell is an interactive target (pointer cursor)
     */
    public function hover(int $row, int $col): bool;

    /**
     * The pointer left the widget: clear any hover state.
     */
    public function hoverLeave(): void;
}
