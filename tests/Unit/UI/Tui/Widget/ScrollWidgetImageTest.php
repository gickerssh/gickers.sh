<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Tui\Widget;

use App\UI\Tui\Widget\ScrollWidget;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;

final class ScrollWidgetImageTest extends TestCase
{
    public function testScrollTopClipsImageAndUsesLightweightPutWithoutReTransmittingPng(): void
    {
        $scroll = new ScrollWidget();
        // Image spans lines 2..11 (10 rows), 320x200 px, 40 cols, 4 spaces left pad, id=12345
        $lines = [
            'Line 0',
            'Line 1',
            '    ' . "\x1b_Ga=T,f=100,q=2,s=320,v=200,i=12345,p=1,c=40,r=10,C=1,m=0;IMGDATA\x1b\\",
            '', '', '', '', '', '', '', '', '',
            'Line 12',
            'Line 13',
        ];
        $scroll->setLines($lines);

        // First render at scroll=0, viewport=10 rows: transmits PNG via a=T
        $out0 = $scroll->render(new RenderContext(80, 10));
        self::assertSame(
            '    ' . "\x1b_Ga=T,f=100,q=2,s=320,v=200,y=0,h=160,i=12345,p=1,c=40,r=8,C=1,m=0;IMGDATA\x1b\\",
            $out0[2],
        );

        // Re-render at same scroll=0: identical line (zero diff for ScreenWriter)
        $out0Again = $scroll->render(new RenderContext(80, 10));
        self::assertSame($out0[2], $out0Again[2]);

        // Scroll down 4 lines (scroll=4): top 2 rows off-screen, 8 rows visible -> uses lightweight a=p
        $scroll->setScroll(4);
        $out4 = $scroll->render(new RenderContext(80, 10));
        self::assertSame(
            '    ' . "\x1b_Ga=p,i=12345,p=1,q=2,x=0,y=40,w=320,h=160,c=40,r=8,C=1\x1b\\",
            $out4[0],
        );
        self::assertSame('Line 12', $out4[8]);
    }

    public function testScrollBottomClipsImageToViewport(): void
    {
        $scroll = new ScrollWidget();
        $lines = [
            'Line 0',
            'Line 1',
            "\x1b_Ga=T,f=100,q=2,s=320,v=200,i=12345,p=1,c=40,r=10,C=1,m=0;IMGDATA\x1b\\",
            '', '', '', '', '', '', '', '', '',
            'Line 12',
        ];
        $scroll->setLines($lines);

        // Viewport has only 6 rows: lines 0..5 are visible, so image (lines 2..11) has only 4 rows visible
        $out = $scroll->render(new RenderContext(80, 6));
        self::assertSame(
            "\x1b_Ga=T,f=100,q=2,s=320,v=200,y=0,h=80,i=12345,p=1,c=40,r=4,C=1,m=0;IMGDATA\x1b\\",
            $out[2],
        );
    }

    public function testScrollPastImageEmitsInlineDeleteAndResetReTransmits(): void
    {
        $scroll = new ScrollWidget();
        $lines = [
            "\x1b_Ga=T,f=100,q=2,s=320,v=200,i=12345,p=1,c=40,r=4,C=1,m=0;IMGDATA\x1b\\",
            '', '', '',
            'After 1',
            'After 2',
        ];
        $scroll->setLines($lines);
        $first = $scroll->render(new RenderContext(80, 4));
        self::assertStringContainsString('a=T,', $first[0]);

        // Scroll past image: emits d=i,i=12345 inline on first rendered row
        $scroll->render(new RenderContext(80, 2));
        $scroll->setScroll(4);
        $out = $scroll->render(new RenderContext(80, 2));
        self::assertSame(["\x1b_Ga=d,d=i,i=12345,q=2\x1b\\After 1", 'After 2'], $out);

        // Scroll back to 0: re-transmits via a=T since d=i deleted the image
        $scroll->setScroll(0);
        $back = $scroll->render(new RenderContext(80, 4));
        self::assertStringContainsString('a=T,', $back[0]);

        // Explicit resetImageState() also forces re-transmission
        $scroll->resetImageState();
        $afterReset = $scroll->render(new RenderContext(80, 4));
        self::assertStringContainsString('a=T,', $afterReset[0]);
    }
}
