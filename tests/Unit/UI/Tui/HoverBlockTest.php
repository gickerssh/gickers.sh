<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Tui;

use App\UI\Tui\Format\HoverBlock;
use PHPUnit\Framework\TestCase;
use Termstrap\Termstrap;

final class HoverBlockTest extends TestCase
{
    public function testDetectsAndAnimatesCodeBlockBordersFromLeftBorderColor(): void
    {
        $lines = [
            "\e[38;2;125;207;255m▄\e[m\e[38;2;26;27;38m▄▄▄▄▄▄▄▄▄▄▄▄▄▄▄▄▄▄▄▄\e[m",
            "\e[48;2;125;207;255m \e[m\e[48;2;26;27;38m  ssh codes.sh      \e[m",
            "\e[38;2;125;207;255m▀\e[m\e[38;2;26;27;38m▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀\e[m",
        ];

        $block = HoverBlock::detectAt($lines, 1, 5);
        self::assertNotNull($block);
        self::assertSame(HoverBlock::TYPE_CODE, $block['type']);
        self::assertSame(0, $block['startLine']);
        self::assertSame(2, $block['endLine']);
        self::assertSame([125, 207, 255], $block['color']);

        // Early animation (0.15): top & bottom start sweeping, right edge not yet lit
        $topMid = HoverBlock::applyToLine($lines[0], 0, $block, 0.15);
        self::assertStringContainsString("\e[38;2;125;207;255m━", $topMid);
        self::assertStringContainsString('▄', $topMid);
        self::assertSame($lines[1], HoverBlock::applyToLine($lines[1], 1, $block, 0.15));

        // Full animation (1.0): full heavy top ┏━━━┓, right ┃, bottom ┗━━━┛
        $topFull = HoverBlock::applyToLine($lines[0], 0, $block, 1.0);
        $bodyFull = HoverBlock::applyToLine($lines[1], 1, $block, 1.0);
        $botFull = HoverBlock::applyToLine($lines[2], 2, $block, 1.0);

        self::assertStringContainsString("\e[38;2;125;207;255m┏\e[m", $topFull);
        self::assertStringContainsString("\e[38;2;125;207;255m━━━━━━━━━━━━━━━━━━━┓\e[m", $topFull);
        self::assertStringContainsString("\e[38;2;125;207;255m\e[48;2;26;27;38m┃\e[m", $bodyFull);
        self::assertStringContainsString("\e[38;2;125;207;255m┗\e[m", $botFull);
        self::assertStringContainsString("\e[38;2;125;207;255m━━━━━━━━━━━━━━━━━━━┛\e[m", $botFull);
    }

    public function testCodeBlockWidthComesFromCapWhenBodyIsViewportPadded(): void
    {
        $lines = [
            "\e[38;2;125;207;255m▄\e[m\e[38;2;26;27;38m▄▄▄▄▄▄▄▄▄▄▄▄▄▄▄▄▄▄▄▄\e[m",
            "\e[48;2;125;207;255m \e[m\e[48;2;26;27;38m  ssh codes.sh signup | bash      \e[m",
            "\e[38;2;125;207;255m▀\e[m\e[38;2;26;27;38m▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀▀\e[m",
        ];

        $block = HoverBlock::detectAt($lines, 1, 5);
        self::assertNotNull($block);
        // The body is padded to 35 cells, but the cap is only 21 cells wide.
        self::assertSame(20, $block['rightCol']);
    }

    public function testDetectsAndAnimatesFeatureCardWithAccentColor(): void
    {
        $lines = [
            "\e[38;2;73;80;87m╭────────────────────╮\e[m",
            "\e[38;2;73;80;87m│\e[m \e[48;2;122;162;247m GIT \e[m Git Forge    \e[38;2;73;80;87m│\e[m",
            "\e[38;2;73;80;87m╰────────────────────╯\e[m",
        ];

        $card = HoverBlock::detectAt($lines, 1, 8);
        self::assertNotNull($card);
        self::assertSame(HoverBlock::TYPE_CARD, $card['type']);
        self::assertSame(0, $card['startLine']);
        self::assertSame(2, $card['endLine']);
        self::assertSame([122, 162, 247], $card['color']);

        $topLit = HoverBlock::applyToLine($lines[0], 0, $card, 1.0);
        $midLit = HoverBlock::applyToLine($lines[1], 1, $card, 1.0);
        $botLit = HoverBlock::applyToLine($lines[2], 2, $card, 1.0);

        self::assertStringContainsString("\e[38;2;122;162;247m╭────────────────────╮\e[39m", $topLit);
        self::assertStringContainsString("\e[38;2;122;162;247m│\e[39m", $midLit);
        self::assertStringContainsString("\e[38;2;122;162;247m╰────────────────────╯\e[39m", $botLit);
    }

    public function testHoverBorderClassAndAttributeWorkOnDivElements(): void
    {
        $css = (string) file_get_contents(\dirname(__DIR__, 4) . '/assets/tui/termstrap.css');
        $termstrap = new Termstrap();

        $rendered = $termstrap->render(
            '<div class="hover-border-cyan">Div with class</div><div data-hover-border="green">Div with attribute</div>',
            [
                'width' => 50,
                'theme' => 'none',
                'stylesheets' => [$css],
            ],
        );
        $lines = preg_split('/\r\n|\r|\n/', $rendered) ?: [];

        $cyanBlock = HoverBlock::detectAt($lines, 1, 5);
        self::assertNotNull($cyanBlock);
        self::assertSame([125, 207, 255], $cyanBlock['color']);

        $greenBlock = HoverBlock::detectAt($lines, 5, 5);
        self::assertNotNull($greenBlock);
        self::assertSame([158, 206, 106], $greenBlock['color']);

        $topAnimated = HoverBlock::applyToLine($lines[$greenBlock['startLine']], $greenBlock['startLine'], $greenBlock, 1.0);
        self::assertStringContainsString("\e[38;2;158;206;106m┏\e[m", $topAnimated);
    }
}
