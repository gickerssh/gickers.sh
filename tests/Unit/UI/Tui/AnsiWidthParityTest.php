<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Tui;

use App\UI\Tui\Format\Ansi;
use App\UI\Tui\Format\Rows;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;

final class AnsiWidthParityTest extends TestCase
{
    public function testFitAndTruncateNeverExceedAnsiUtilsVisibleWidth(): void
    {
        $samples = [
            "a\tb\tc",
            str_repeat("x\t", 80),
            "*\x86H\x86\xf7=0\x82\x01\x0b0\x09U\x04\x06US1\x0b0\x09U\x04\x08New York",
            str_repeat("\xff\xfe\x80a", 80),
            "\e[31mred\ttext\e[0m",
            "\e[32m".str_repeat("\xffa\t", 80)."\e[0m",
        ];

        foreach ($samples as $sample) {
            foreach ([20, 80, 222] as $width) {
                $truncated = Ansi::truncate($sample, $width);
                self::assertLessThanOrEqual($width, AnsiUtils::visibleWidth($truncated));

                $fitted = Ansi::fit($sample, $width);
                self::assertLessThanOrEqual($width, AnsiUtils::visibleWidth($fitted));
            }
        }
    }

    public function testRowsCodeNeverExceedsAvailableWidthWithTabsOrInvalidUtf8(): void
    {
        $lines = [
            "plain line",
            "\tindented\twith\ttabs",
            "*\x86H\x86\xf7=0\x82\x01\x0b0\x09U\x04\x06US1\x0b0\x09U\x04\x08New York",
            str_repeat("long\tcode\t", 40),
        ];

        $rendered = Rows::code($lines, 0, 10, 222);
        self::assertCount(10, $rendered);

        foreach ($rendered as $row) {
            self::assertLessThanOrEqual(222, AnsiUtils::visibleWidth($row));
        }
    }
}
