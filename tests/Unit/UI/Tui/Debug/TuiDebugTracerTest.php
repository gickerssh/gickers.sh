<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Tui\Debug;

use App\UI\Tui\Debug\TuiDebugTracer;
use PHPUnit\Framework\TestCase;

final class TuiDebugTracerTest extends TestCase
{
    protected function tearDown(): void
    {
        TuiDebugTracer::disable();
    }

    public function testWritesJsonlEventsWhenEnabledAndNoopsWhenDisabled(): void
    {
        $tmpFile = sys_get_temp_dir() . '/tui-debug-test-' . uniqid('', true) . '.jsonl';
        @unlink($tmpFile);

        TuiDebugTracer::disable();
        TuiDebugTracer::log('ignored.event', ['foo' => 'bar']);
        self::assertFileDoesNotExist($tmpFile);

        TuiDebugTracer::enable($tmpFile);
        TuiDebugTracer::log('hover.detect', ['line' => 12, 'col' => 70]);

        self::assertFileExists($tmpFile);
        $lines = file($tmpFile, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        self::assertCount(1, $lines);

        $decoded = json_decode($lines[0], true);
        self::assertIsArray($decoded);
        self::assertSame('hover.detect', $decoded['event']);
        self::assertSame(['line' => 12, 'col' => 70], $decoded['data']);

        @unlink($tmpFile);
    }
}
