<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Tui;

use App\UI\Tui\Format\HoverBlock;
use App\UI\Tui\Render\HoverBorderHtmlInjector;
use App\UI\Tui\Render\TerminalEnhancer;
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

    public function testHoverBorderClassAndAttributeWorkOnAnyElementWithoutBreakingBorders(): void
    {
        $css = (string) file_get_contents(\dirname(__DIR__, 4) . '/assets/tui/termstrap.css');
        $themeCss = (string) file_get_contents(\dirname(__DIR__, 4) . '/assets/tui/theme.css');
        $termstrap = new Termstrap();

        $html = HoverBorderHtmlInjector::inject(
            '<div class="border rounded p-1 hover-border-purple" style="border-color: #3d59a1;">'
            . '<div class="mb-1"><span class="badge bg-primary">GIT</span> <strong class="text-primary">Git Forge</strong></div>'
            . '<div>Body</div>'
            . '</div>'
            . '<div class="border p-1" data-hover-border="cyan">Square box</div>'
            . '<pre class="code-cyan hover-border-purple">echo hello</pre>'
        );

        $rendered = $termstrap->render($html, [
            'width' => 50,
            'theme' => 'none',
            'stylesheets' => [$themeCss, $css],
        ]);
        $lines = preg_split('/\r\n|\r|\n/', $rendered) ?: [];

        // 1. Rounded card keeps its rounded border and animates in purple (#bb9af7), overriding the blue GIT badge
        $cardLine = null;
        foreach ($lines as $i => $line) {
            if (str_contains($line, 'Git Forge')) {
                $cardLine = $i;
                break;
            }
        }
        self::assertNotNull($cardLine);
        $card = HoverBlock::detectAt($lines, $cardLine, 5);
        self::assertNotNull($card);
        self::assertSame(HoverBlock::TYPE_CARD, $card['type']);
        self::assertSame([187, 154, 247], $card['color']);
        $topCard = HoverBlock::applyToLine($lines[$card['startLine']], $card['startLine'], $card, 1.0);
        self::assertStringContainsString("\e[38;2;187;154;247m╭", $topCard);

        // 2. Square-bordered div with data-hover-border="cyan"
        $squareLine = null;
        foreach ($lines as $i => $line) {
            if (str_contains($line, 'Square box')) {
                $squareLine = $i;
                break;
            }
        }
        self::assertNotNull($squareLine);
        $square = HoverBlock::detectAt($lines, $squareLine, 5);
        self::assertNotNull($square);
        self::assertSame(HoverBlock::TYPE_CARD, $square['type']);
        self::assertSame([125, 207, 255], $square['color']);
        $topSquare = HoverBlock::applyToLine($lines[$square['startLine']], $square['startLine'], $square, 1.0);
        self::assertStringContainsString("\e[38;2;125;207;255m┌", $topSquare);

        // 3. Code block with code-cyan + hover-border-purple animates in purple and extracts cleanly
        $preLine = null;
        foreach ($lines as $i => $line) {
            if (str_contains($line, 'hello')) {
                $preLine = $i;
                break;
            }
        }
        self::assertNotNull($preLine);
        $pre = HoverBlock::detectAt($lines, $preLine, 5);
        self::assertNotNull($pre);
        self::assertSame(HoverBlock::TYPE_CODE, $pre['type']);
        self::assertSame([187, 154, 247], $pre['color']);
        self::assertSame('echo hello', TerminalEnhancer::extractCodeBlockAt($lines, $preLine, true));
    }
}
