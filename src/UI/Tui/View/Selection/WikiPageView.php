<?php

declare(strict_types=1);

namespace App\UI\Tui\View\Selection;

use App\Shared\Infrastructure\Config\HostResolver;
use App\UI\Tui\Format\Ansi;
use App\UI\Tui\Format\Chrome;
use App\UI\Tui\Format\Time;
use App\UI\Tui\Render\TerminalCapabilities;
use App\UI\Tui\Render\TerminalEnhancer;
use App\UI\Tui\Render\Theme;
use App\UI\Tui\TuiLinkRouter;
use App\UI\Tui\View\View;
use App\UI\Tui\Views;
use App\UI\Tui\Widget\ChromeWidget;
use App\UI\Tui\Widget\DocumentWidget;
use App\UI\Tui\Widget\LinesWidget;
use App\Wiki\Application\WikiContentInterpolator;
use App\Wiki\Domain\Model\WikiPage;
use Revolt\EventLoop;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;

final class WikiPageView extends View
{
    private ChromeWidget $chrome;
    private readonly LinesWidget $crumb;
    private readonly DocumentWidget $doc;
    private readonly AbstractWidget $indicator;
    private ?string $lastIndicatorKey = null;
    private ?WikiPage $page = null;
    private ?string $flash = null;
    private ?string $flashTimer = null;
    private bool $loaded = false;

    public function __construct(
        private readonly Views $views,
        private readonly string $slug,
        private readonly ?string $initialAnchor = null,
    ) {
        $this->expandVertically(true);

        $this->crumb = new LinesWidget(function (int $cols): array {
            $page = $this->page;
            $cat = null !== $page ? $page->category() : 'Wiki';
            $title = null !== $page ? $page->title() : $this->slug;
            $updated = null !== $page ? ' · Updated '.Time::ago($page->updatedAt()) : '';

            $line = '  '.Theme::style('Wiki', Theme::MUTED)
                .Theme::style(' / ', Theme::BORDER2)
                .Theme::style($cat, Theme::CYAN)
                .Theme::style(' / ', Theme::BORDER2)
                .Theme::style($title, Theme::BLUE, bold: true)
                .Theme::style(' ('.$this->slug.')'.$updated, Theme::MUTED);

            return [Ansi::fit($line, $cols), Chrome::rule($cols)];
        });
        $this->crumb->onClickLine(function (int $line, int $col, bool $nav): bool {
            $hit = $this->crumbTargetAt($line, $col);
            if (null === $hit) {
                return false;
            }

            return TuiLinkRouter::open(
                $this->views,
                $hit['url'],
                null,
                function (string $external): void {
                    $this->setFlash('🔗 ' . $external);
                },
                fn (string $anchor) => $this->doc->scrollToAnchor($anchor),
            );
        });
        $this->crumb->onHoverSpan(function (int $line, int $col): ?array {
            $hit = $this->crumbTargetAt($line, $col);

            return null === $hit ? null : [$hit['start'], $hit['end']];
        });

        $this->doc = new DocumentWidget($this->views->renderer, $this->views->async());
        $this->doc->expandVertically(true);
        $this->doc->onLink(function (string $url): void {
            TuiLinkRouter::open(
                $this->views,
                $url,
                null,
                function (string $external): void {
                    $this->setFlash('🔗 ' . $external);
                },
                fn (string $anchor) => $this->doc->scrollToAnchor($anchor),
            );
        });
        $this->doc->onCopyCode(function (string $code): void {
            if (TerminalCapabilities::detect()->osc52Clipboard) {
                $this->views->app->tui()->getTerminal()->write(TerminalEnhancer::osc52Copy($code));
            }
            $preview = preg_replace('/\s+/', ' ', trim($code)) ?? trim($code);
            if (\strlen($preview) > 60) {
                $preview = substr($preview, 0, 57).'...';
            }
            $this->setFlash('📋 Copied: '.$preview);
        });

        $this->indicator = new class($this->doc) extends AbstractWidget {
            public function __construct(private readonly DocumentWidget $doc)
            {
            }

            public function render(RenderContext $context): array
            {
                if ($this->doc->isLoading()) {
                    return [''];
                }

                $scrollWidget = $this->doc->scrollWidget();
                $lineCount = \count($scrollWidget->lines());
                if (0 === $lineCount) {
                    return [''];
                }

                $cols = max(1, $context->getColumns());
                $rows = max(1, $context->getRows());
                $scroll = $scrollWidget->scroll();
                $maxScroll = max(0, $lineCount - max(1, $rows - 1));
                $pct = $maxScroll > 0 ? (int) round(($scroll / $maxScroll) * 100) : 100;
                $pct = min(100, max(0, $pct));

                $text = Theme::style(\sprintf('☰ %d%%', $pct), Theme::MUTED);
                $width = Ansi::width($text);
                $pad = max(0, $cols - $width - 1);

                return [str_repeat(' ', $pad).$text];
            }
        };

        $body = new ContainerWidget();
        $body->expandVertically(true);
        $body->add($this->crumb);
        $body->add($this->doc);
        $body->add($this->indicator);

        $this->chrome = new ChromeWidget(null, $body);
        $this->chrome->setHeader(fn (int $cols): array => [
            ' '.Chrome::serverBadge('' !== $this->views->settings->name ? $this->views->settings->name : 'Soft Serve'),
            '',
        ]);
        $this->chrome->setStatus(function (int $cols): array {
            if (null !== $this->flash) {
                return [Chrome::flashLine($this->flash, $cols)];
            }

            return [Chrome::helpLine($this->keyHints(), $cols)];
        });

        $this->add($this->chrome);
    }

    public function title(): string
    {
        return null !== $this->page ? $this->page->title() : $this->slug;
    }

    public function findChrome(): ChromeWidget
    {
        return $this->chrome;
    }

    public function shortcuts(): array
    {
        return [
            'back' => ['q', Key::ESCAPE, Key::BACKSPACE, Key::LEFT, 'h'],
            'up' => [Key::UP, 'k'],
            'down' => [Key::DOWN, 'j'],
            'page_up' => [Key::PAGE_UP, 'ctrl+u', 'ctrl+b', 'b'],
            'page_down' => [Key::PAGE_DOWN, 'ctrl+d', 'ctrl+f', Key::SPACE, 'f'],
            'half_up' => ['u'],
            'half_down' => ['d'],
            'top' => [Key::HOME, 'g'],
            'bottom' => [Key::END, 'shift+g'],
            'copy' => ['c'],
            'reload' => ['r'],
        ];
    }

    public function handleShortcut(string $action): bool
    {
        if ('back' === $action) {
            if ($this->doc->hasKittyGraphics()) {
                $this->doc->scrollWidget()->resetImageState();
                $this->views->app->tui()->getTerminal()->write(TerminalEnhancer::KITTY_CLEAR);
            }
            $this->views->navigator()->pop();

            return true;
        }

        if ($this->doc->isLoading()) {
            return false;
        }

        if ('copy' === $action) {
            return $this->doc->copySelection() || $this->doc->copyHoveredCode();
        }

        $scroll = $this->doc->scrollWidget();
        $rows = max(1, $scroll->rows());

        $handled = match ($action) {
            'up' => $scroll->setScroll($scroll->scroll() - 1),
            'down' => $scroll->setScroll($scroll->scroll() + 1),
            'page_up' => $scroll->setScroll($scroll->scroll() - max(1, $rows - 2)),
            'page_down' => $scroll->setScroll($scroll->scroll() + max(1, $rows - 2)),
            'half_up' => $scroll->setScroll($scroll->scroll() - (int) round($rows / 2)),
            'half_down' => $scroll->setScroll($scroll->scroll() + (int) round($rows / 2)),
            'top' => $scroll->setScroll(0),
            'bottom' => $scroll->setScroll(\count($scroll->lines())),
            'reload' => $this->reload(),
            default => null,
        };

        if (null !== $handled) {
            $this->indicator->invalidate();

            return true;
        }

        return false;
    }

    public function onAnyKey(string $data): bool
    {
        if (null !== $this->flash) {
            $this->setFlash(null);

            return true;
        }

        return false;
    }

    public function keyHints(): array
    {
        return [
            ['↑↓', 'scroll'],
            ['f/b', 'page down/up'],
            ['g/G', 'top/bottom'],
            ['c', 'copy command'],
            ['r', 'refresh'],
            ['esc', 'back to wiki'],
            ['?', 'toggle help'],
        ];
    }

    public function helpColumns(): array
    {
        return [
            [['↑/k', 'scroll up'], ['↓/j', 'scroll down']],
            [['f/space', 'page down'], ['b', 'page up']],
            [['g/home', 'go to start'], ['G/end', 'go to end']],
            [['r', 'refresh'], ['esc/q', 'back to wiki'], ['?', 'toggle help']],
        ];
    }

    public function beforeRender(): void
    {
        $scrollWidget = $this->doc->scrollWidget();
        $key = ($this->doc->isLoading() ? '1' : '0') . ':' . $scrollWidget->scroll() . ':' . \count($scrollWidget->lines());
        if ($key !== $this->lastIndicatorKey) {
            $this->lastIndicatorKey = $key;
            $this->indicator->invalidate();
        }
    }

    protected function onActivate(): void
    {
        if (!$this->loaded) {
            $this->loadPage();
        }
        $this->focus($this->doc->scrollWidget());
    }

    private function reload(): bool
    {
        $this->loadPage();
        $this->setFlash('Refreshed '.$this->slug);

        return true;
    }

    private function setFlash(?string $message): void
    {
        if (null !== $this->flashTimer) {
            EventLoop::cancel($this->flashTimer);
            $this->flashTimer = null;
        }

        $this->flash = $message;
        $this->chrome->refresh();

        if (null !== $message) {
            $this->flashTimer = EventLoop::delay(5.0, function (): void {
                $this->flashTimer = null;
                $this->flash = null;
                $this->chrome->refresh();
            });
        }
    }

    private function loadPage(): void
    {
        $this->loaded = true;
        $actor = $this->views->session()->actor;
        if (null === $actor && !$this->views->serverPolicy->anonAccess()->canRead()) {
            $this->doc->setLines(['', '  '.Theme::style('Wiki unavailable.', Theme::MUTED)]);

            return;
        }

        $query = $this->views->wikiQuery;
        if (null === $query) {
            $this->doc->setLines(['', '  '.Theme::style('Wiki unavailable.', Theme::MUTED)]);

            return;
        }

        $page = $query->find($this->slug);
        if (null === $page) {
            $this->doc->setLines(['', '  '.Theme::style('Wiki page not found.', Theme::MUTED)]);

            return;
        }

        $this->page = $page;
        $this->crumb->refresh();

        $content = $page->content();
        $resolver = new HostResolver($this->views->settings);
        $host = $resolver->resolveHost();
        $sshCmd = $resolver->sshPrefix();
        $port = $resolver->resolvePort();
        $interpolator = new WikiContentInterpolator();
        $username = $this->views->session()->actor?->username();
        $content = $interpolator->interpolate($content, $host, $sshCmd, $port, $username, $this->views->settings->name ?: $host);
        $content = self::decorateCodeBlocksForTui($content, $page->category());

        $this->doc->setDocument($page->slugString().'.md', $content);
        if (null !== $this->initialAnchor) {
            $this->doc->scrollToAnchor($this->initialAnchor);
        }
        $this->chrome->refresh();
    }

    /**
     * @return array{url: string, start: int, end: int}|null
     */
    private function crumbTargetAt(int $line, int $col): ?array
    {
        if (0 !== $line) {
            return null;
        }

        $page = $this->page;
        $cat = null !== $page ? $page->category() : 'Wiki';
        $title = null !== $page ? $page->title() : $this->slug;

        $wikiStart = 2;
        $wikiEnd = $wikiStart + Ansi::width('Wiki');
        $catStart = $wikiEnd + 3;
        $catEnd = $catStart + Ansi::width($cat);
        $titleStart = $catEnd + 3;
        $titleEnd = $titleStart + Ansi::width($title);

        if ($col >= $wikiStart && $col < $wikiEnd) {
            return ['url' => 'tui://tab/wiki', 'start' => $wikiStart, 'end' => $wikiEnd];
        }
        if ($col >= $catStart && $col < $catEnd) {
            return ['url' => 'tui://tab/wiki?filter='.rawurlencode($cat), 'start' => $catStart, 'end' => $catEnd];
        }
        if ($col >= $titleStart && $col < $titleEnd) {
            return ['url' => '#top', 'start' => $titleStart, 'end' => $titleEnd];
        }

        return null;
    }

    /**
     * Convert top-level fenced code blocks into `<pre class="code-* hover-border-*">`
     * colored by the current section's subject (or page category) for TUI rendering.
     */
    private static function decorateCodeBlocksForTui(string $markdown, string $category): string
    {
        $defaultColor = self::categoryAccentColor($category);
        $currentColor = $defaultColor;
        $lines = preg_split('/\r\n|\r|\n/', $markdown) ?: [];
        $out = [];
        $count = \count($lines);

        for ($i = 0; $i < $count; ++$i) {
            $line = $lines[$i];
            if (1 === preg_match('/^#{1,6}\s+(.+)$/', $line, $hm)) {
                $currentColor = self::headingAccentColor($hm[1]) ?? $defaultColor;
                $out[] = $line;
                continue;
            }

            if (1 === preg_match('/^```([a-zA-Z0-9_-]*)\s*$/', $line, $fm)) {
                $lang = $fm[1];
                $codeLines = [];
                $closed = false;
                for ($j = $i + 1; $j < $count; ++$j) {
                    if (1 === preg_match('/^```\s*$/', $lines[$j])) {
                        $closed = true;
                        $i = $j;
                        break;
                    }
                    $codeLines[] = $lines[$j];
                }
                if ($closed) {
                    $escaped = htmlspecialchars(implode("\n", $codeLines), \ENT_NOQUOTES, 'UTF-8');
                    $codeAttr = '' !== $lang ? ' class="language-'.$lang.'"' : '';
                    $out[] = '<pre class="code-'.$currentColor.' hover-border-'.$currentColor.'"><code'.$codeAttr.'>'.$escaped.'</code></pre>';
                    continue;
                }
            }

            $out[] = $line;
        }

        return implode("\n", $out);
    }

    private static function categoryAccentColor(string $category): string
    {
        return match (strtolower(trim($category))) {
            'overview', 'workflows' => 'cyan',
            'signup' => 'purple',
            'login' => 'warning',
            'repo' => 'blue',
            'deploy' => 'green',
            'collab' => 'teal',
            'admin' => 'orange',
            default => 'blue',
        };
    }

    private static function headingAccentColor(string $heading): ?string
    {
        $h = strtolower($heading);
        if (str_contains($h, 'deploy') || str_contains($heading, '🚢')) {
            return 'green';
        }
        if (str_contains($h, 'signup') || str_contains($heading, '🚀')) {
            return 'purple';
        }
        if (str_contains($h, 'login') || str_contains($h, 'ssh-add') || str_contains($h, 'magic') || str_contains($heading, '🔑')) {
            return 'warning';
        }
        if (str_contains($h, 'collab') || str_contains($heading, '👥')) {
            return 'teal';
        }
        if (str_contains($h, 'admin') || str_contains($heading, '⚙️')) {
            return 'orange';
        }
        if (str_contains($h, 'repo') || str_contains($h, 'branch') || str_contains($heading, '📦') || str_contains($heading, '🛡️')) {
            return 'blue';
        }
        if (str_contains($h, 'install') || str_contains($h, 'cheat-sheet') || str_contains($h, 'workflow') || str_contains($heading, '⚡') || str_contains($heading, '🔗')) {
            return 'cyan';
        }

        return null;
    }
}
