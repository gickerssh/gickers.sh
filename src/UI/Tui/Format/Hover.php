<?php

declare(strict_types=1);

namespace App\UI\Tui\Format;

use Termstrap\Bridge\Symfony\Hover as BaseHover;

/**
 * @see BaseHover
 */
final class Hover
{
    public const STYLE = BaseHover::STYLE;
    public const ROW_STYLE = BaseHover::ROW_STYLE;

    public static function range(string $line, int $startCol, int $endCol, string $style = self::STYLE): string
    {
        return BaseHover::range($line, $startCol, $endCol, $style);
    }
}
