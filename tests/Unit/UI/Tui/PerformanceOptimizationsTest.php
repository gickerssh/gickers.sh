<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Tui;

use App\UI\Tui\AsyncLoader;
use App\UI\Tui\Format\Chrome;
use App\UI\Tui\Format\Rows;
use App\UI\Tui\GickersStyleSheet;
use App\UI\Tui\Render\DocumentCache;
use App\UI\Tui\Render\PersistentRenderWorker;
use App\UI\Tui\Render\RemoteImageCache;
use App\UI\Tui\Render\TerminalEnhancer;
use App\UI\Tui\Render\TwigTuiRenderer;
use App\UI\Tui\Terminal\BufferedTerminal;
use App\UI\Tui\Twig\TuiTwigExtension;
use App\UI\Tui\Widget\ChromeWidget;
use App\UI\Tui\Widget\LinesWidget;
use App\UI\Tui\Widget\ScrollWidget;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Tui;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class PerformanceOptimizationsTest extends TestCase
{
    protected function tearDown(): void
    {
        Rows::setDefaultRenderer(null);
        Chrome::setDefaultRenderer(null);
    }

    public function testBufferedTerminalCoalescesSynchronizedFrameIntoSingleWrite(): void
    {
        $inner = new class implements TerminalInterface {
            /** @var list<string> */
            public array $writes = [];

            public function start(callable $onInput, callable $onResize, callable $onKittyProtocolActivated): void {}
            public function stop(): void {}
            public function write(string $data): void { $this->writes[] = $data; }
            public function getColumns(): int { return 80; }
            public function getRows(): int { return 24; }
            public function isKittyProtocolActive(): bool { return false; }
            public function moveBy(int $lines): void {}
            public function hideCursor(): void {}
            public function showCursor(): void {}
            public function clearLine(): void {}
            public function clearFromCursor(): void {}
            public function clearScreen(): void {}
            public function setTitle(string $title): void {}
            public function bell(): void {}
            public function isVirtual(): bool { return true; }
        };

        $buffered = new BufferedTerminal($inner);
        $buffered->write('immediate');
        self::assertSame(['immediate'], $inner->writes);

        $buffered->write(TerminalEnhancer::SYNC_BEGIN . 'row1');
        $buffered->write('row2');
        self::assertCount(1, $inner->writes);

        $buffered->write('row3' . TerminalEnhancer::SYNC_END);
        self::assertSame([
            'immediate',
            TerminalEnhancer::SYNC_BEGIN . 'row1row2row3' . TerminalEnhancer::SYNC_END,
        ], $inner->writes);
    }

    public function testDocumentCacheRoundTrip(): void
    {
        $dir = sys_get_temp_dir() . '/gickers_test_doc_cache_' . getmypid();
        $cache = new DocumentCache($dir);
        $key = $cache->buildKey('README.md', '# Hi', 80, ['text_sizing' => 'none']);

        try {
            self::assertNull($cache->get($key));
            $cache->put($key, ['Line 1', 'Line 2']);
            self::assertSame(['Line 1', 'Line 2'], $cache->get($key));
        } finally {
            @unlink($dir . '/' . $key . '.json');
            @rmdir($dir);
        }
    }

    public function testRemoteImageCacheRewritesPlaceholdersAndLocalOverrides(): void
    {
        $tmpPng = sys_get_temp_dir() . '/gickers_test_override_' . getmypid() . '.png';
        file_put_contents($tmpPng, 'PNGDATA');

        try {
            $md = "# Demo\n\n[![CI](https://example.com/badge.png)](https://ci.example.com)\n\n"
                . '<img src="https://example.com/hero.png" alt="HeroBanner">' . "\n\n"
                . '![Cached](https://example.com/cached.png)';

            $urls = RemoteImageCache::extractRemoteImageUrls($md);
            self::assertSame([
                'https://example.com/hero.png',
                'https://example.com/badge.png',
                'https://example.com/cached.png',
            ], $urls);

            $rewritten = RemoteImageCache::rewriteInputRemoteImages($md, true, [
                'https://example.com/cached.png' => $tmpPng,
            ]);

            self::assertStringContainsString('[[CI]](https://ci.example.com)', $rewritten);
            self::assertStringContainsString('<a href="https://example.com/hero.png">Image: HeroBanner → https://example.com/hero.png</a>', $rewritten);
            self::assertStringContainsString('![Cached](' . $tmpPng . ')', $rewritten);
        } finally {
            @unlink($tmpPng);
        }
    }

    public function testPersistentRenderWorkerProcessesDocAndHighlight(): void
    {
        $terminal = new class implements TerminalInterface {
            public function start(callable $onInput, callable $onResize, callable $onKittyProtocolActivated): void {}
            public function stop(): void {}
            public function write(string $data): void {}
            public function getColumns(): int { return 80; }
            public function getRows(): int { return 24; }
            public function isKittyProtocolActive(): bool { return false; }
            public function moveBy(int $lines): void {}
            public function hideCursor(): void {}
            public function showCursor(): void {}
            public function clearLine(): void {}
            public function clearFromCursor(): void {}
            public function clearScreen(): void {}
            public function setTitle(string $title): void {}
            public function bell(): void {}
            public function isVirtual(): bool { return true; }
        };

        $tui = new Tui(terminal: $terminal);
        $async = new AsyncLoader($tui);
        $worker = new PersistentRenderWorker();
        $owner = new \stdClass();

        $docOk = false;
        $docOut = '';
        $hlOk = false;
        $hlLines = null;

        try {
            $worker->requestDocument($owner, $async, 'test.md', "# Title\n\nBody", 60, ['text_sizing' => 'none'], static function (bool $ok, string $out) use (&$docOk, &$docOut): void {
                $docOk = $ok;
                $docOut = $out;
            });
            $worker->requestHighlight($owner, $async, 'example.php', "<?php\necho 1;", static function (bool $ok, ?array $lines) use (&$hlOk, &$hlLines): void {
                $hlOk = $ok;
                $hlLines = $lines;
            });

            $deadline = microtime(true) + 10.0;
            while ((!$docOk || !$hlOk) && microtime(true) < $deadline) {
                $worker->poll();
                usleep(5000);
            }

            self::assertTrue($docOk);
            self::assertStringContainsString('Title', $docOut);
            self::assertTrue($hlOk);
            self::assertIsArray($hlLines);
            self::assertCount(2, $hlLines);
        } finally {
            $worker->shutdown();
        }
    }

    public function testScrollWidgetDeduplicatesCodeBorderSpritesAcrossScrolls(): void
    {
        $b64 = base64_encode('BORDERTILE');
        $lines = [
            " \x1b_Ga=T,f=100,q=2,s=12,v=24,c=1,r=1,C=1,i=500000;{$b64}\x1b\\\x1b[48;2;26;27;38m  echo 1\x1b[m",
            " \x1b_Ga=T,f=100,q=2,s=12,v=24,c=1,r=1,C=1,i=500001;{$b64}\x1b\\\x1b[48;2;26;27;38m  echo 2\x1b[m",
            " \x1b_Ga=T,f=100,q=2,s=12,v=24,c=1,r=1,C=1,i=500002;{$b64}\x1b\\\x1b[48;2;26;27;38m  echo 3\x1b[m",
            'After',
        ];

        $scroll = new ScrollWidget();
        $scroll->setLines($lines);

        $first = $scroll->render(new RenderContext(80, 2));
        self::assertCount(2, $first);
        self::assertSame(1, substr_count(implode("\n", $first), $b64), 'Sprite should be transmitted once via a=T on first cell');
        self::assertStringContainsString("\x1b_Ga=T,f=100,q=2,s=12,v=24,c=1,r=1,C=1,i=500000;{$b64}\x1b\\", $first[0]);
        self::assertStringContainsString("\x1b_Ga=p,i=500000,p=2,c=1,r=1,C=1,q=2\x1b\\", $first[1]);

        $scroll->setScroll(1);
        $second = $scroll->render(new RenderContext(80, 2));
        self::assertSame(0, substr_count(implode("\n", $second), $b64), 'Subsequent scroll must reuse transmitted sprite via a=p only');
        self::assertStringContainsString(TerminalEnhancer::KITTY_BORDER_CLEAR, $second[0]);
        self::assertStringContainsString("\x1b_Ga=p,i=500000,p=3,c=1,r=1,C=1,q=2\x1b\\", $second[1]);
    }

    public function testChromeWidgetBeforeRenderSkipsInvalidationWhenUnchanged(): void
    {
        $counter = 0;
        $chrome = new ChromeWidget(null, new LinesWidget(['body']));
        $chrome->setHeader(static fn (int $cols): array => ['Header']);
        $chrome->setStatus(static function (int $cols) use (&$counter): array {
            return ['Count ' . $counter];
        });

        $renderer = new Renderer(GickersStyleSheet::create());
        $renderer->renderWidget($chrome, new RenderContext(60, 10));
        $rev1 = $chrome->getRenderRevision();

        $chrome->beforeRender();
        self::assertSame($rev1, $chrome->getRenderRevision(), 'Unchanged header/status must not invalidate ChromeWidget');

        $counter = 1;
        $chrome->beforeRender();
        self::assertGreaterThan($rev1, $chrome->getRenderRevision(), 'Changed status output must invalidate ChromeWidget');
    }

    public function testDirectAnsiTwigPreservesAngleBracketsAndEntities(): void
    {
        $templatesDir = \dirname(__DIR__, 4) . '/templates/tui';
        $twig = new Environment(new FilesystemLoader([$templatesDir]));
        /** @var FilesystemLoader $loader */
        $loader = $twig->getLoader();
        $loader->addPath($templatesDir, 'tui');
        $twig->addExtension(new TuiTwigExtension());

        $renderer = new TwigTuiRenderer($twig);
        Rows::setDefaultRenderer($renderer);
        Chrome::setDefaultRenderer($renderer);

        $rows = Rows::commit('Fix <tag> & "quotes"', 'Alice — 1m ago', 'abc1234', true, 80);
        $plain = implode("\n", array_map(static fn (string $r): string => (string) preg_replace('/\e\[[0-9;]*m/', '', $r), $rows));

        self::assertStringContainsString('Fix <tag> & "quotes"', $plain);
        self::assertStringContainsString('abc1234', $plain);
        self::assertStringContainsString('┃', $plain);
    }
}
