<?php

declare(strict_types=1);

namespace App\UI\Tui\Widget;

interface Selectable
{
    public function beginSelection(int $row, int $col): bool;
    public function updateSelection(int $row, int $col): bool;
    public function endSelection(): void;
    public function selectedText(): ?string;
    public function selectionActive(): bool;
}
