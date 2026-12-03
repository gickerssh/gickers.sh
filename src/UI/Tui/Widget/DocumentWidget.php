<?php

declare(strict_types=1);

namespace App\UI\Tui\Widget;

use App\UI\Tui\AsyncLoader;
use App\UI\Tui\Format\Ansi;
use App\UI\Tui\Render\RemoteImageCache;
use App\UI\Tui\Render\TerminalEnhancer;
use App\UI\Tui\Render\TermstrapRenderer;
use Symfony\Component\Process\Process;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\LoaderWidget;

/**
 * A Termstrap-rendered document (README, Markdown file, PR description) in a
 * {@see ScrollWidget}, rendered asynchronously at the current width.
 *
 * While the source is loading ({@see showLoading()}) or being rendered, a
 * {@see LoaderWidget} replaces the text. Clicking an OSC 8 hyperlink calls the
 * {@see onLink()} callback (there is no browser in a TUI session).
 */
final class DocumentWidget extends ContainerWidget
{
    private readonly ScrollWidget $scroll;
    private readonly LoaderWidget $loader;
    private ?string $filename = null;
    private string $content = '';
    private string $message = 'Loading...';
    /** Rendered-lines cache key: filename|md5(content)|width|overrides. */
    private ?string $key = null;
    private ?string $pendingKey = null;
    private ?string $prefetchedContentKey = null;
    private ?string $pendingAnchor = null;
    private int $chromeColumns = 2 * Ansi::MARGIN;
    /** @var \Closure(string): void|null */
    private ?\Closure $onLink = null;
    /** @var \Closure(string): void|null */
    private ?\Closure $onCopyCode = null;

    public function __construct(
        private readonly TermstrapRenderer $renderer,
        private readonly AsyncLoader $async,
    ) {
        $this->loader = new LoaderWidget($this->message);
        $this->loader->addStyleClass('indent')->addStyleClass('hidden');
        $this->scroll = new ScrollWidget();
        $this->scroll->enableHoverBlocks();
        $this->scroll->onClickLine(function (int $line, int $col, bool $nav): bool {
            $lines = $this->scroll->lines();
            $url = self::linkAt($lines[$line] ?? '', $col);
            if (null !== $url && null !== $this->onLink) {
                ($this->onLink)($url);

                return true;
            }
            if (null !== $this->onCopyCode) {
                $range = $this->scroll->consumePendingCopyRange();
                if (null !== $range) {
                    $selected = [];
                    for ($r = $range[0]; $r <= $range[1]; ++$r) {
                        if (isset($lines[$r]) && TerminalEnhancer::isCodeBlockLine($lines[$r])) {
                            $selected[] = ScrollWidget::extractCodeLineText($lines[$r]);
                        }
                    }
                    if ([] !== $selected) {
                        ($this->onCopyCode)(implode("\n", $selected));

                        return true;
                    }
                }
                if (isset($lines[$line]) && TerminalEnhancer::isCodeBlockLine($lines[$line])) {
                    [$start, $end] = ScrollWidget::resolveSmartCodeRange($lines, $line);
                    $selected = [];
                    for ($r = $start; $r <= $end; ++$r) {
                        if (isset($lines[$r]) && TerminalEnhancer::isCodeBlockLine($lines[$r])) {
                            $selected[] = ScrollWidget::extractCodeLineText($lines[$r]);
                        }
                    }
                    if ([] !== $selected) {
                        ($this->onCopyCode)(implode("\n", $selected));

                        return true;
                    }
                }
                $code = TerminalEnhancer::extractCodeBlockAt($lines, $line, true);
                if (null !== $code) {
                    ($this->onCopyCode)($code);

                    return true;
                }
            }

            return false;
        });
        $this->scroll->onHoverSpan(function (int $line, int $col): ?array {
            if (null === $this->onLink) {
                return null;
            }
            $span = self::linkSpanAt($this->scroll->lines()[$line] ?? '', $col);

            return null === $span ? null : [$span['start'], $span['end']];
        });
        $this->add($this->loader);
        $this->add($this->scroll);
        $this->expandVertically(true);
    }

    public function scrollWidget(): ScrollWidget
    {
        return $this->scroll;
    }

    /**
     * Columns of the terminal not available to the document (page margins, borders).
     */
    public function setChromeColumns(int $columns): static
    {
        $this->chromeColumns = max(0, $columns);

        return $this;
    }

    /**
     * @param \Closure(string $url): void $fn
     */
    public function onLink(\Closure $fn): static
    {
        $this->onLink = $fn;

        return $this;
    }

    /**
     * Called when the user clicks a line inside a rendered code block.
     *
     * @param \Closure(string $code): void $fn
     */
    public function onCopyCode(\Closure $fn): static
    {
        $this->onCopyCode = $fn;

        return $this;
    }

    public function hasKittyGraphics(): bool
    {
        foreach ($this->scroll->lines() as $line) {
            if (str_contains($line, "\x1b_G")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Show the spinner with $message until {@see setDocument()} or {@see setLines()};
     * the same message is kept while the document renders.
     */
    public function showLoading(string $message): void
    {
        $this->message = $message;
        $this->filename = null;
        $this->key = null;
        $this->cancelRender();
        $this->setLoading(true);
    }

    public function isLoading(): bool
    {
        return $this->loader->isRunning();
    }

    public function setDocument(string $filename, string $content): void
    {
        if ($filename === $this->filename && $content === $this->content && null !== $this->key) {
            return;
        }
        $this->cancelRender();
        if ($filename !== $this->filename || $content !== $this->content) {
            $this->prefetchedContentKey = null;
            $this->pendingAnchor = null;
        }
        $this->filename = $filename;
        $this->content = $content;
        $this->key = null;
        $this->invalidate();
    }

    /**
     * Show pre-formatted lines as-is (no rendering).
     *
     * @param list<string> $lines
     */
    public function setLines(array $lines): void
    {
        $this->cancelRender();
        $this->filename = null;
        $this->key = null;
        $this->setLoading(false);
        $this->scroll->setLines($lines);
        $this->applyPendingAnchor();
    }

    /**
     * Scroll to a heading or section matching `#anchor` (or `#top`). If the
     * document is still rendering asynchronously, the anchor is queued and
     * applied as soon as lines arrive.
     */
    public function scrollToAnchor(string $anchor): bool
    {
        $anchor = ltrim(trim($anchor), '#');
        if ('' === $anchor || 'top' === strtolower($anchor)) {
            $this->pendingAnchor = null;
            $this->scroll->setScroll(0);

            return true;
        }

        if ($this->isLoading() || [] === $this->scroll->lines()) {
            $this->pendingAnchor = $anchor;

            return false;
        }

        $line = self::findAnchorLine($this->scroll->lines(), $anchor);
        if (null !== $line) {
            $this->pendingAnchor = null;
            $this->scroll->setScroll($line);

            return true;
        }

        return false;
    }

    public function beforeRender(): void
    {
        $filename = $this->filename;
        if (null === $filename) {
            return;
        }
        $width = max(1, ($this->getContext()?->getTerminalColumns() ?? 80) - $this->chromeColumns);
        $renderWidth = max(20, $width - 2);
        $contentSig = $filename . '|' . md5($this->content);

        $imageCache = $this->renderer->remoteImageCache();
        $urls = RemoteImageCache::extractRemoteImageUrls($this->content);
        $imageState = [] !== $urls ? $imageCache->inspect($urls) : ['overrides' => [], 'missing' => []];
        $overrides = $imageState['overrides'];
        $missingUrls = $imageState['missing'];

        $renderOptions = [
            'text_sizing' => 'none',
            'remote_images' => 'placeholder',
            'image_path_overrides' => $overrides,
        ];

        $docCache = $this->renderer->documentCache();
        $docCacheKey = $docCache->buildKey($filename, $this->content, $renderWidth, $renderOptions);
        $key = $contentSig . '|' . $width . '|' . $docCacheKey;
        if ($key === $this->key || $key === $this->pendingKey) {
            return;
        }

        $cachedLines = $docCache->get($docCacheKey);
        if (null !== $cachedLines) {
            $this->cancelRender();
            $this->key = $key;
            $this->setLoading(false);
            $this->scroll->setLines($cachedLines);
            $this->applyPendingAnchor();
            $this->maybePrefetchRemoteImages($contentSig, $missingUrls);

            return;
        }

        $raw = self::rawLines($this->content);
        if (!$this->renderer->isAvailable()) {
            $this->key = $key;
            $this->setLoading(false);
            $this->scroll->setLines($raw);

            return;
        }

        $this->cancelRender();
        $this->pendingKey = $key;
        if ([] === $this->scroll->lines()) {
            $this->setLoading(true);
        }

        try {
            $this->renderer->renderDocumentAsync(
                $this,
                $this->async,
                $filename,
                $this->content,
                $renderWidth,
                $renderOptions,
                function (bool $ok, string $output) use ($key, $filename, $renderWidth, $renderOptions, $docCache, $docCacheKey, $raw, $contentSig, $missingUrls): void {
                    if ($key !== $this->pendingKey) {
                        return;
                    }
                    $this->pendingKey = null;
                    $this->key = $key;
                    $this->setLoading(false);

                    if ($ok) {
                        $lines = preg_split('/\r\n|\r|\n/', rtrim($output, "\n")) ?: [];
                        $docCache->put($docCacheKey, $lines);
                        $this->scroll->setLines($lines);
                    } else {
                        try {
                            $rendered = $this->renderer->renderDocument($filename, $this->content, $renderWidth, $renderOptions);
                            $lines = preg_split('/\r\n|\r|\n/', rtrim($rendered, "\n")) ?: [];
                            $docCache->put($docCacheKey, $lines);
                            $this->scroll->setLines($lines);
                        } catch (\Throwable) {
                            $this->scroll->setLines($raw);
                        }
                    }

                    $this->applyPendingAnchor();
                    $this->maybePrefetchRemoteImages($contentSig, $missingUrls);
                },
            );
        } catch (\Throwable) {
            $this->pendingKey = null;
            $this->key = $key;
            $this->setLoading(false);
            try {
                $rendered = $this->renderer->renderDocument($filename, $this->content, $renderWidth, $renderOptions);
                $lines = preg_split('/\r\n|\r|\n/', rtrim($rendered, "\n")) ?: [];
                $docCache->put($docCacheKey, $lines);
                $this->scroll->setLines($lines);
            } catch (\Throwable) {
                $this->scroll->setLines($raw);
            }
            $this->applyPendingAnchor();
            $this->maybePrefetchRemoteImages($contentSig, $missingUrls);
        }
    }

    protected function onDetach(): void
    {
        $this->cancelRender();
    }

    /**
     * Find the OSC 8 hyperlink under visible column $targetCol in a rendered
     * line: its target and visible column span (end exclusive), or null when no
     * link covers it. Skips CSI/OSC escapes while counting visible columns so the
     * mapping matches what the terminal shows.
     *
     * @return array{url: string, start: int, end: int}|null
     */
    public static function linkSpanAt(string $line, int $targetCol): ?array
    {
        $len = \strlen($line);
        $i = 0;
        $col = 0;
        $url = null;
        $start = 0;
        while ($i < $len) {
            $c = $line[$i];
            if ("\e" === $c && $i + 1 < $len) {
                $n = $line[$i + 1];
                if (']' === $n) {
                    $j = $i + 2;
                    $osc = '';
                    $end = null;
                    while ($j < $len) {
                        if ("\x07" === $line[$j]) {
                            $end = $j + 1;
                            break;
                        }
                        if ("\e" === $line[$j] && $j + 1 < $len && '\\' === $line[$j + 1]) {
                            $end = $j + 2;
                            break;
                        }
                        $osc .= $line[$j];
                        ++$j;
                    }
                    if (null === $end) {
                        break;
                    }
                    if (str_starts_with($osc, '8;')) {
                        $rest = substr($osc, 2);
                        $semi = strpos($rest, ';');
                        $uri = false === $semi ? '' : substr($rest, $semi + 1);
                        if ('' === $uri) {
                            if (null !== $url && $targetCol >= $start && $targetCol < $col) {
                                return ['url' => $url, 'start' => $start, 'end' => $col];
                            }
                            $url = null;
                        } else {
                            $url = $uri;
                            $start = $col;
                        }
                    }
                    $i = $end;
                    continue;
                }
                if ('[' === $n) {
                    $j = $i + 2;
                    while ($j < $len && (\ord($line[$j]) < 0x40 || \ord($line[$j]) > 0x7E)) {
                        ++$j;
                    }
                    $i = $j + 1;
                    continue;
                }
                $i += 2;
                continue;
            }
            $o = \ord($c);
            $i += $o < 0x80 ? 1 : ($o < 0xE0 ? 2 : ($o < 0xF0 ? 3 : 4));
            ++$col;
        }
        if (null !== $url && $targetCol >= $start && $targetCol < $col) {
            return ['url' => $url, 'start' => $start, 'end' => $col];
        }

        return null;
    }

    /**
     * Find the OSC 8 hyperlink target under visible column $targetCol in a
     * rendered line, or null when no link covers it.
     */
    public static function linkAt(string $line, int $targetCol): ?string
    {
        return self::linkSpanAt($line, $targetCol)['url'] ?? null;
    }

    /**
     * @return list<string>
     */
    private static function rawLines(string $content): array
    {
        return preg_split('/\r\n|\r|\n/', rtrim($content, "\n")) ?: [];
    }

    /**
     * @param list<string> $missingUrls
     */
    private function maybePrefetchRemoteImages(string $contentSig, array $missingUrls): void
    {
        if ([] === $missingUrls || $this->prefetchedContentKey === $contentSig) {
            return;
        }
        $this->prefetchedContentKey = $contentSig;

        try {
            $proc = $this->renderer->remoteImageCache()->startPrefetchProcess($missingUrls);
        } catch (\Throwable) {
            return;
        }

        $this->async->watch($this, $proc, function (Process $p) use ($contentSig): void {
            if (!$p->isSuccessful() || (int) trim($p->getOutput()) <= 0) {
                return;
            }
            if (null === $this->filename) {
                return;
            }
            $currentSig = $this->filename . '|' . md5($this->content);
            if ($currentSig === $contentSig) {
                $this->key = null;
                $this->invalidate();
            }
        });
    }

    private function applyPendingAnchor(): void
    {
        if (null === $this->pendingAnchor) {
            return;
        }
        $anchor = $this->pendingAnchor;
        $this->pendingAnchor = null;
        $line = self::findAnchorLine($this->scroll->lines(), $anchor);
        if (null !== $line) {
            $this->scroll->setScroll($line);
        }
    }

    /**
     * @param list<string> $lines
     */
    private static function findAnchorLine(array $lines, string $anchor): ?int
    {
        $target = self::slugifyAnchor($anchor);
        if ('' === $target) {
            return null;
        }

        $headings = [];
        foreach ($lines as $i => $line) {
            $plain = trim(AnsiUtils::stripAnsiCodes($line));
            if (1 === preg_match('/^#{1,6}\s+(.+)$/', $plain, $m)) {
                $slug = self::slugifyAnchor($m[1]);
                if ($slug === $target) {
                    return $i;
                }
                $headings[$i] = $slug;
            }
        }

        foreach ($headings as $i => $slug) {
            if ('' !== $slug && (str_contains($slug, $target) || str_contains($target, $slug))) {
                return $i;
            }
        }

        return null;
    }

    private static function slugifyAnchor(string $text): string
    {
        $text = strtolower(trim($text));
        $text = preg_replace('/[^a-z0-9\s-]/', '', $text) ?? $text;
        $text = preg_replace('/[\s-]+/', '-', $text) ?? $text;

        return trim($text, '-');
    }

    private function cancelRender(): void
    {
        $this->pendingKey = null;
        $this->renderer->cancelWorkerJobs($this);
        $this->async->cancel($this);
    }

    private function setLoading(bool $loading): void
    {
        if ($loading) {
            $this->loader->setMessage($this->message);
            $this->loader->removeStyleClass('hidden');
            $this->scroll->addStyleClass('hidden');
            $this->loader->start();
        } else {
            $this->loader->stop();
            $this->loader->addStyleClass('hidden');
            $this->scroll->removeStyleClass('hidden');
        }
    }
}
