<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Tui\Render;

use App\UI\Tui\Render\TerminalCapabilities;
use App\UI\Tui\Render\TerminalEnhancer;
use PHPUnit\Framework\TestCase;

final class TerminalEnhancerTest extends TestCase
{
    public function testWrapSyncOutputWhenSupported(): void
    {
        $caps = new TerminalCapabilities(synchronizedOutput: true);
        self::assertSame(
            TerminalEnhancer::SYNC_BEGIN . 'hello' . TerminalEnhancer::SYNC_END,
            TerminalEnhancer::wrapSyncOutput('hello', $caps),
        );
    }

    public function testWrapSyncOutputNoOpWhenUnsupported(): void
    {
        $caps = new TerminalCapabilities(synchronizedOutput: false);
        self::assertSame('hello', TerminalEnhancer::wrapSyncOutput('hello', $caps));
    }

    public function testOsc52CopyEncodesBase64(): void
    {
        $seq = TerminalEnhancer::osc52Copy('ssh codes.sh signup | bash');
        self::assertSame("\x1b]52;c;" . base64_encode('ssh codes.sh signup | bash') . "\x1b\\", $seq);
    }

    public function testApplyStyledUnderlinesOnHeadingsAndLinks(): void
    {
        $h2 = "\x1b[1;38;2;192;202;245m\x1b[38;2;65;72;104m##\x1b[m \x1b[1;38;2;192;202;245mQuick Start\x1b[m\x1b[m";
        $enhanced = TerminalEnhancer::applyStyledUnderlines($h2);
        self::assertStringContainsString("\x1b[1;4:4;58:2::122:162:247;38;2;192;202;245mQuick Start\x1b[59;24m", $enhanced);

        $link = "\x1b]8;;https://codes.sh\x1b\\\x1b[4mcodes.sh\x1b[m\x1b]8;;\x1b\\";
        $enhancedLink = TerminalEnhancer::applyStyledUnderlines($link);
        self::assertStringContainsString("\x1b[4:4;58:2::125:207:255mcodes.sh", $enhancedLink);
    }

    public function testApplyKittyTextSizingTransformsH1H2H3AndReservesLines(): void
    {
        $doc = implode("\n", [
            "  \x1b[1;38;2;122;162;247m\x1b[38;2;65;72;104m#\x1b[m \x1b[1;38;2;122;162;247mGickers.sh\x1b[m\x1b[m",
            "\x1b[1;38;2;192;202;245m\x1b[38;2;65;72;104m##\x1b[m \x1b[1;4:4;58:2::122:162:247;38;2;192;202;245mQuick Start\x1b[59;24m\x1b[m",
            "\x1b[1;38;2;169;177;214m\x1b[38;2;65;72;104m###\x1b[m \x1b[1;38;2;169;177;214mInstall\x1b[m",
            "\x1b[1;38;2;125;207;255m\x1b[38;2;65;72;104m####\x1b[m \x1b[1;38;2;125;207;255mSign Up\x1b[m",
            'Next line',
        ]);
        $sized = TerminalEnhancer::applyKittyTextSizing($doc);
        $lines = explode("\n", $sized);

        // H1 (2.0x) + blank, H2 (1.5x) + blank, H3 (1.25x) + blank, H4 (1x unchanged), Next line
        self::assertCount(8, $lines);
        self::assertStringContainsString("\x1b]66;s=2;Gickers.sh\x1b\\", $lines[0]);
        self::assertSame('', $lines[1]);
        self::assertStringContainsString("\x1b]66;s=2:n=3:d=4:v=1;Quick Start\x1b\\", $lines[2]);
        self::assertSame('', $lines[3]);
        self::assertStringContainsString("\x1b]66;s=2:n=5:d=8:v=1;Install\x1b\\", $lines[4]);
        self::assertSame('', $lines[5]);
        self::assertStringContainsString('####', $lines[6]);
        self::assertSame('Next line', $lines[7]);
    }

    public function testApplyKittyCodeBordersReplacesBackgroundLeftBarWith3pxPng(): void
    {
        $codeLine = " \x1b[48;2;125;207;255m \x1b[m\x1b[48;2;26;27;38m  ssh codes.sh signup | bash\x1b[m";
        $enhanced = TerminalEnhancer::applyKittyCodeBorders($codeLine);

        self::assertMatchesRegularExpression('/\x1b_Ga=T,f=100,q=2,s=12,v=24,c=1,r=1,C=1,i=500000;/', $enhanced);
        self::assertStringContainsString("\x1b[48;2;26;27;38m \x1b[m\x1b[48;2;26;27;38m  ssh codes.sh signup | bash", $enhanced);
        // Copy-paste text has no unicode border glyph
        $plain = preg_replace('/\x1b_[^\x1b]*\x1b\\\\|\x1b\[[0-9;:?]*[A-Za-z]/', '', $enhanced) ?? '';
        self::assertSame('    ssh codes.sh signup | bash', $plain);
    }

    public function testApplyKittyCodeBordersReplacesHalfLineCapBorder(): void
    {
        $cap = " \x1b[38;2;125;207;255m▄\x1b[m\x1b[38;2;26;27;38m▄▄▄▄\x1b[m";
        $enhanced = TerminalEnhancer::applyKittyCodeBorders($cap);

        self::assertMatchesRegularExpression('/\x1b_Ga=T,f=100,q=2,s=12,v=24,c=1,r=1,C=1,i=500000;/', $enhanced);
        self::assertStringNotContainsString("\x1b[38;2;125;207;255m▄", $enhanced);
        self::assertStringContainsString('▄▄▄▄', $enhanced);
    }

    public function testElevatedSurfaceIsNotMistakenForCodeBlock(): void
    {
        self::assertFalse(TerminalEnhancer::isCodeBlockLine("\x1b[48;2;36;40;59m panel \x1b[m"));
    }

    public function testExtractCodeBlockAtReturnsSingleCommandOrWholeBlock(): void
    {
        $lines = [
            '## Quick Start',
            " \x1b[48;2;26;27;38m  # Sign up (Linux / macOS)\x1b[m",
            " \x1b[48;2;26;27;38m  ssh codes.sh signup | bash\x1b[m",
            " \x1b[48;2;26;27;38m  ssh codes.sh\x1b[m",
            'Plain text',
        ];

        self::assertNull(TerminalEnhancer::extractCodeBlockAt($lines, 0));
        self::assertSame('ssh codes.sh signup | bash', TerminalEnhancer::extractCodeBlockAt($lines, 2, true));
        self::assertSame(
            "ssh codes.sh signup | bash\nssh codes.sh",
            TerminalEnhancer::extractCodeBlockAt($lines, 1, true),
        );
        self::assertSame(
            "ssh codes.sh signup | bash\nssh codes.sh",
            TerminalEnhancer::extractFirstCodeBlock($lines, 0),
        );
    }

    public function testCapabilitiesSafeDefaultsForCmuxVsKitty(): void
    {
        $origTermProgram = getenv('TERM_PROGRAM');
        $origTerm = getenv('TERM');
        $origKitty = getenv('KITTY_WINDOW_ID');
        $origProto = getenv('TERMSTRAP_IMAGE_PROTOCOL');
        $origText = getenv('GICKERS_TUI_TEXT_SIZING');

        try {
            putenv('TERM_PROGRAM=cmux');
            putenv('TERM=xterm-256color');
            putenv('KITTY_WINDOW_ID=');
            putenv('TERMSTRAP_IMAGE_PROTOCOL=');
            putenv('GICKERS_TUI_TEXT_SIZING=');

            $cmux = TerminalCapabilities::detect();
            self::assertSame('cmux', $cmux->terminalName);
            self::assertTrue($cmux->kittyGraphics);
            self::assertTrue($cmux->synchronizedOutput);
            self::assertTrue($cmux->osc52Clipboard);
            self::assertTrue($cmux->styledUnderlines);
            self::assertFalse($cmux->kittyTextSizing, 'OSC 66 must stay off on cmux by default');

            putenv('TERM_PROGRAM=kitty');
            putenv('KITTY_WINDOW_ID=1');
            $kitty = TerminalCapabilities::detect();
            self::assertSame('kitty', $kitty->terminalName);
            self::assertTrue($kitty->kittyTextSizing);
        } finally {
            putenv(false === $origTermProgram ? 'TERM_PROGRAM' : 'TERM_PROGRAM=' . $origTermProgram);
            putenv(false === $origTerm ? 'TERM' : 'TERM=' . $origTerm);
            putenv(false === $origKitty ? 'KITTY_WINDOW_ID' : 'KITTY_WINDOW_ID=' . $origKitty);
            putenv(false === $origProto ? 'TERMSTRAP_IMAGE_PROTOCOL' : 'TERMSTRAP_IMAGE_PROTOCOL=' . $origProto);
            putenv(false === $origText ? 'GICKERS_TUI_TEXT_SIZING' : 'GICKERS_TUI_TEXT_SIZING=' . $origText);
        }
    }
}
