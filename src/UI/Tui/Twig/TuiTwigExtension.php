<?php

declare(strict_types=1);

namespace App\UI\Tui\Twig;

use App\UI\Tui\Format\Ansi;
use App\UI\Tui\Format\Chrome;
use App\UI\Tui\Render\TerminalCapabilities;
use App\UI\Tui\Render\Theme;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Twig helpers for terminal rendering (ANSI formatting, responsive padding, theme tokens).
 */
final class TuiTwigExtension extends AbstractExtension
{
    /** @var array<string, string> */
    private const COLOR_TOKENS = [
        'highlight' => Theme::HIGHLIGHT,
        'highlight_dim' => Theme::HIGHLIGHT_DIM,
        'selector' => Theme::SELECTOR,
        'hash' => Theme::HASH,
        'orange' => Theme::ORANGE,
        'blue' => Theme::BLUE,
        'cyan' => Theme::CYAN,
        'green' => Theme::GREEN,
        'teal' => Theme::TEAL,
        'property' => Theme::PROPERTY,
        'fg' => Theme::FG,
        'fg_dim' => Theme::FG_DIM,
        'muted' => Theme::MUTED,
        'muted2' => Theme::MUTED2,
        'gutter_fg' => Theme::GUTTER_FG,
        'bg' => Theme::BG,
        'surface' => Theme::SURFACE,
        'gutter' => Theme::GUTTER,
        'border' => Theme::BORDER,
        'border2' => Theme::BORDER2,
        'server_bg' => Theme::SERVER_BG,
    ];

    public function getFunctions(): array
    {
        return [
            new TwigFunction('tui_style', [$this, 'style']),
            new TwigFunction('tui_pad_between', [$this, 'padBetween']),
            new TwigFunction('tui_pad_left', [$this, 'padLeft']),
            new TwigFunction('tui_fit', [$this, 'fit']),
            new TwigFunction('tui_wrap', [$this, 'wrap']),
            new TwigFunction('tui_wrap_block', [$this, 'wrapBlock']),
            new TwigFunction('tui_bar', [$this, 'bar']),
            new TwigFunction('tui_rule', [$this, 'rule']),
            new TwigFunction('tui_badge', [$this, 'badge']),
            new TwigFunction('tui_status_badge', [$this, 'statusBadge']),
            new TwigFunction('tui_tab_label', [$this, 'tabLabel']),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('tui_style', [$this, 'style']),
            new TwigFilter('tui_pad_left', [$this, 'padLeft']),
            new TwigFilter('tui_fit', [$this, 'fit']),
            new TwigFilter('tui_wrap', [$this, 'wrap']),
        ];
    }

    public function style(
        string $text,
        ?string $fg = null,
        ?string $bg = null,
        bool $bold = false,
        bool $italic = false,
        bool $underline = false,
        bool $faint = false,
    ): string {
        return Theme::style(
            $text,
            $this->resolveColor($fg),
            $this->resolveColor($bg),
            bold: $bold,
            italic: $italic,
            underline: $underline,
            faint: $faint,
        );
    }

    /**
     * Places $left and $right on a line of $width with space padding in between,
     * or wraps to 2 lines if they exceed available width.
     */
    public function padBetween(
        string $left,
        string $right,
        int $width,
        string $linePrefix = '',
        string $wrapIndent = '',
    ): string {
        $prefixW = '' !== $linePrefix ? Ansi::width($linePrefix) : 0;
        $inner = max(1, $width - $prefixW);
        $wLeft = Ansi::width($left);
        $wRight = Ansi::width($right);

        if ($wLeft + 1 + $wRight <= $inner) {
            $pad = max(1, $inner - $wLeft - $wRight);

            return Ansi::fit($linePrefix . $left . str_repeat(' ', $pad) . $right, $width);
        }

        return Ansi::fit($linePrefix . $left, $width)
            . "\n"
            . Ansi::fit($linePrefix . $wrapIndent . $right, $width);
    }

    public function bar(bool $selected): string
    {
        return ($selected ? Theme::style('┃', Theme::HIGHLIGHT) : ' ') . ' ';
    }

    public function rule(int $width, string $color = 'border'): string
    {
        if ($width <= 0) {
            return '';
        }

        return Theme::style(str_repeat('─', $width), $this->resolveColor($color) ?? Theme::BORDER);
    }

    public function badge(string $text, ?string $fg = 'fg', ?string $bg = 'server_bg', bool $bold = true): string
    {
        return Theme::style(
            ' ' . $text . ' ',
            $this->resolveColor($fg),
            $this->resolveColor($bg),
            bold: $bold,
        );
    }

    public function statusBadge(string $status): string
    {
        $color = match ($status) {
            'running', 'succeeded', 'active' => Theme::GREEN,
            'failed', 'error' => Theme::SELECTOR,
            'building', 'queued', 'pending' => Theme::HASH,
            default => Theme::MUTED,
        };

        return Theme::style('[' . $status . ']', $color, bold: true);
    }

    public function tabLabel(string $label, bool $active): string
    {
        if (!$active) {
            return Theme::style($label, Theme::FG);
        }

        if (TerminalCapabilities::detect()->styledUnderlines) {
            return "\e[1;4:1;58:2::125:207:255;38;2;125;207;255m" . $label . "\e[0m";
        }

        return Theme::style($label, Theme::CYAN, underline: true);
    }

    /**
     * Wraps $text inside ($width - prefix width), styles each line, and joins with newlines.
     */
    public function wrapBlock(
        string $text,
        int $width,
        ?string $fg = null,
        string $linePrefix = '',
        string $indent = '',
        bool $bold = false,
        bool $italic = false,
    ): string {
        $prefixW = '' !== $linePrefix ? Ansi::width($linePrefix) : 0;
        $inner = max(10, $width - $prefixW);
        $resolvedFg = $this->resolveColor($fg);
        $out = [];

        foreach (Ansi::wrap($text, $inner, $indent) as $line) {
            $styled = Theme::style($line, $resolvedFg, bold: $bold, italic: $italic);
            $out[] = Ansi::fit($linePrefix . $styled, $width);
        }

        return implode("\n", $out);
    }

    private function resolveColor(?string $color): ?string
    {
        if (null === $color || '' === $color) {
            return null;
        }

        return self::COLOR_TOKENS[$color] ?? $color;
    }

    public function padLeft(string $text, int $width): string
    {
        $w = Ansi::width($text);
        if ($w < $width) {
            return str_repeat(' ', $width - $w) . $text;
        }

        return $text;
    }

    public function fit(string $text, int $width): string
    {
        return Ansi::fit($text, $width);
    }

    /**
     * @return list<string>
     */
    public function wrap(string $text, int $width, string $indent = ''): array
    {
        return Ansi::wrap($text, $width, $indent);
    }
}
