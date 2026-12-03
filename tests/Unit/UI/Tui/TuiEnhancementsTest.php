<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Tui;

use App\UI\Tui\AsyncLoader;
use App\UI\Tui\Render\TermstrapRenderer;
use App\UI\Tui\TuiLinkRouter;
use App\UI\Tui\Widget\DocumentWidget;
use App\UI\Tui\Widget\LinesWidget;
use App\UI\Tui\Widget\ScrollWidget;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

final class TuiEnhancementsTest extends TestCase
{
    public function testInlineCodeInsideLinkInheritsLinkStyleWithoutKittySprite(): void
    {
        $renderer = new TermstrapRenderer();
        $out = $renderer->renderDocument('test.md', '[SSH Keys & `ssh-add`](/wiki/ssh-keys)', 80);

        self::assertStringNotContainsString("\x1b_G", $out);
        self::assertStringNotContainsString('224;175;104', $out);
        self::assertStringContainsString('SSH Keys & ', $out);
        self::assertStringContainsString('ssh-add', $out);
    }

    public function testMarkdownHorizontalRuleRendersSingleSeparator(): void
    {
        $renderer = new TermstrapRenderer();
        $out = $renderer->renderDocument('test.md', "Above\n\n---\n\nBelow", 40);

        $ruleLines = 0;
        foreach (explode("\n", $out) as $line) {
            if (str_contains(AnsiUtils::stripAnsiCodes($line), '────')) {
                ++$ruleLines;
            }
        }

        self::assertSame(1, $ruleLines);
    }

    public function testMarkdownCodeBlockHasMicroSpacingAboveAndBelow(): void
    {
        $renderer = new TermstrapRenderer();
        $out = $renderer->renderDocument('test.md', "Deploy:\n```bash\necho ok\n```\nNext:", 50);
        $lines = explode("\n", $out);

        $deployIdx = null;
        $nextIdx = null;
        foreach ($lines as $i => $line) {
            $plain = trim(AnsiUtils::stripAnsiCodes($line));
            if ('Deploy:' === $plain) {
                $deployIdx = $i;
            }
            if ('Next:' === $plain) {
                $nextIdx = $i;
            }
        }

        self::assertNotNull($deployIdx);
        self::assertNotNull($nextIdx);
        // Immediately after "Deploy:" should be the top cap (▄), no blank line
        self::assertStringContainsString('▄', AnsiUtils::stripAnsiCodes($lines[$deployIdx + 1]));
        // Immediately before "Next:" should be the bottom cap (▀), no blank line
        self::assertStringContainsString('▀', AnsiUtils::stripAnsiCodes($lines[$nextIdx - 1]));
    }

    public function testLinesWidgetClickAndHover(): void
    {
        $widget = new LinesWidget(fn (int $cols): array => [
            "  \e]8;;tui://tab/wiki\e\\Wiki\e]8;;\e\\ / \e]8;;tui://tab/wiki?filter=Login\e\\Login\e]8;;\e\\",
        ]);

        $clicked = null;
        $widget->onClickLine(function (int $line, int $col) use ($widget, &$clicked): bool {
            $clicked = DocumentWidget::linkAt($widget->lines()[$line] ?? '', $col);

            return null !== $clicked;
        });
        $widget->onHoverSpan(function (int $line, int $col) use ($widget): ?array {
            $span = DocumentWidget::linkSpanAt($widget->lines()[$line] ?? '', $col);

            return null === $span ? null : [$span['start'], $span['end']];
        });

        $widget->render(new RenderContext(80, 2));

        self::assertTrue($widget->hover(0, 3));
        self::assertFalse($widget->hover(0, 7));
        self::assertTrue($widget->click(0, 3, false));
        self::assertSame('tui://tab/wiki', $clicked);
        self::assertTrue($widget->click(0, 10, false));
        self::assertSame('tui://tab/wiki?filter=Login', $clicked);
    }

    public function testDocumentWidgetScrollToAnchor(): void
    {
        $tui = new Tui(null, new VirtualTerminal(80, 24));
        $doc = new DocumentWidget(new TermstrapRenderer(), new AsyncLoader($tui));
        $lines = [
            '# Title',
            '',
            'Intro',
            '',
            '## Quick Navigation: Core Guides',
            'Body',
        ];
        for ($i = 0; $i < 25; ++$i) {
            $lines[] = 'Line ' . $i;
        }
        $doc->setLines($lines);

        self::assertTrue($doc->scrollToAnchor('quick-navigation-core-guides'));
        self::assertSame(4, $doc->scrollWidget()->scroll());

        self::assertTrue($doc->scrollToAnchor('#top'));
        self::assertSame(0, $doc->scrollWidget()->scroll());
    }

    public function testScrollWidgetShowsCopyTooltipBelowMouseOnCodeBlock(): void
    {
        $renderer = new TermstrapRenderer();
        $renderedDoc = $renderer->renderDocument('test.md', "```bash\nssh gickers.sh install\necho done\n```\nAfter code", 80);
        $lines = preg_split('/\r\n|\r|\n/', rtrim($renderedDoc, "\n")) ?: [];

        $scroll = new ScrollWidget();
        $scroll->enableHoverBlocks();
        $scroll->onClickLine(static fn (int $line, int $col, bool $nav): bool => true);
        $scroll->setLines($lines);

        // Hover first code line: foreground highlight + simple "Click to copy" tooltip
        self::assertTrue($scroll->hover(1, 5));
        $rendered = $scroll->render(new RenderContext(80, 6));
        self::assertStringContainsString('38;2;125;207;255m', $rendered[1]);
        $tooltipLine = AnsiUtils::stripAnsiCodes($rendered[2]);
        self::assertStringContainsString('Click to copy', $tooltipLine);
        self::assertStringNotContainsString('ssh gickers.sh install', $tooltipLine);

        // Multi-line selection: Shift+click line 1, hover line 2
        self::assertTrue($scroll->click(1, 5, true));
        self::assertTrue($scroll->hover(2, 5));
        $renderedMulti = $scroll->render(new RenderContext(80, 6));
        $multiTooltip = AnsiUtils::stripAnsiCodes($renderedMulti[3]);
        self::assertStringContainsString('Click to copy (2 lines)', $multiTooltip);
    }

    public function testSmartCodeRangeResolvesShellContinuationsAndHtmlTags(): void
    {
        $renderer = new TermstrapRenderer();

        $shellDoc = $renderer->renderDocument('test.md', "```bash\nssh gickers.sh deploy \\\n  --port 80\necho done\n```", 80);
        $shellLines = preg_split('/\r\n|\r|\n/', rtrim($shellDoc, "\n")) ?: [];
        // Line 1 is "ssh gickers.sh deploy \", line 2 is "  --port 80"
        self::assertSame([1, 2], ScrollWidget::resolveSmartCodeRange($shellLines, 1));
        self::assertSame([1, 2], ScrollWidget::resolveSmartCodeRange($shellLines, 2));
        self::assertSame([3, 3], ScrollWidget::resolveSmartCodeRange($shellLines, 3));

        $htmlDoc = $renderer->renderDocument('test.md', "```html\n<div class=\"card\">\n  <span>ok</span>\n</div>\n```", 80);
        $htmlLines = preg_split('/\r\n|\r|\n/', rtrim($htmlDoc, "\n")) ?: [];
        // Line 1 is <div class="card">, line 3 is </div>
        self::assertSame([1, 3], ScrollWidget::resolveSmartCodeRange($htmlLines, 1));
        self::assertSame([1, 3], ScrollWidget::resolveSmartCodeRange($htmlLines, 3));
    }

    public function testScrollWidgetShowsNavigateToTooltipOnLinkHover(): void
    {
        $scroll = new ScrollWidget();
        $scroll->onClickLine(static fn (int $line, int $col, bool $nav): bool => true);
        $scroll->onHoverSpan(static function (int $line, int $col): ?array {
            return 0 === $line && $col >= 0 && $col < 8 ? [0, 8] : null;
        });
        $scroll->setLines([
            "\e]8;;/wiki/ssh-keys\e\\SSH Keys\e]8;;\e\\",
            'Second line',
        ]);

        self::assertTrue($scroll->hover(0, 2));
        $rendered = $scroll->render(new RenderContext(60, 4));
        $tooltipLine = AnsiUtils::stripAnsiCodes($rendered[1]);
        self::assertStringContainsString('Navigate to', $tooltipLine);
        self::assertStringContainsString('/wiki/ssh-keys', $tooltipLine);
    }
}
