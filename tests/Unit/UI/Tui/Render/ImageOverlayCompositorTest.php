<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Tui\Render;

use App\UI\Tui\Render\ImageOverlayCompositor;
use PHPUnit\Framework\TestCase;
use Termstrap\Image\ImageOverlay;

final class ImageOverlayCompositorTest extends TestCase
{
    public function testCompositeInjectsCellDimensionsAndReservesRows(): void
    {
        $overlay = new ImageOverlay(
            row: 1,
            col: 0,
            width: 40,
            height: 1,
            escape: "\x1b_Ga=T,f=100,q=2,s=320,v=160,m=0;AAAA\x1b\\",
        );

        // 40 cols * (160 / 320) / 2.0 = 10 rows -> 9 extra blank rows spliced after row 1
        $result = ImageOverlayCompositor::composite("Header\n\nFooter", [$overlay], 80, true);
        $lines = explode("\n", $result);

        self::assertCount(12, $lines);
        self::assertSame('Header', $lines[0]);
        // Centered: (80 - 40) / 2 = 20 spaces
        self::assertMatchesRegularExpression(
            '/^' . str_repeat(' ', 20) . '\x1b_Ga=T,f=100,q=2,s=320,v=160,i=\d+,p=1,c=40,r=10,C=1,m=0;AAAA\x1b\\\\$/',
            $lines[1],
        );
        for ($i = 2; $i <= 10; ++$i) {
            self::assertSame('', $lines[$i]);
        }
        self::assertSame('Footer', $lines[11]);
    }

    public function testExtractKittyImagePlacementsSkipsSingleRowBorders(): void
    {
        $lines = [
            "\x1b_Ga=T,f=100,q=2,s=12,v=24,c=1,r=1,C=1;BORDER\x1b\\ ",
            '    ' . "\x1b_Ga=T,f=100,q=2,s=320,v=160,c=40,r=10,C=1,m=1;AAA\x1b\\\x1b_Gm=0;BBB\x1b\\",
            '',
        ];

        $placements = ImageOverlayCompositor::extractKittyImagePlacements($lines);

        self::assertCount(1, $placements);
        self::assertSame(1, $placements[0]['startRow']);
        self::assertSame(10, $placements[0]['rows']);
        self::assertSame(40, $placements[0]['cols']);
        self::assertSame(320, $placements[0]['pxW']);
        self::assertSame(160, $placements[0]['pxH']);
        self::assertSame(4, $placements[0]['padCol']);
        self::assertStringEndsWith("\x1b_Gm=0;BBB\x1b\\", $placements[0]['escape']);
    }

    public function testCropKittyEscapeTopAndBottom(): void
    {
        $escape = "\x1b_Ga=T,f=100,q=2,s=320,v=200,c=40,r=10,C=1,m=0;PAYLOAD\x1b\\";

        // Top 2 rows clipped, 5 rows visible (rows 2..6 out of 10 -> y=40..140, h=100)
        $cropped = ImageOverlayCompositor::cropKittyEscape($escape, 320, 200, 40, 10, 2, 5, 40);

        self::assertSame(
            "\x1b_Ga=T,f=100,q=2,s=320,v=200,y=40,h=100,c=40,r=5,C=1,m=0;PAYLOAD\x1b\\",
            $cropped,
        );
    }

    public function testCropKittyEscapeHorizontal(): void
    {
        $escape = "\x1b_Ga=T,f=100,q=2,s=400,v=200,c=40,r=10,C=1,m=0;PAYLOAD\x1b\\";

        $cropped = ImageOverlayCompositor::cropKittyEscape($escape, 400, 200, 40, 10, 0, 10, 20);

        self::assertSame(
            "\x1b_Ga=T,f=100,q=2,s=400,v=200,x=0,w=200,y=0,h=200,c=20,r=10,C=1,m=0;PAYLOAD\x1b\\",
            $cropped,
        );
    }
}
