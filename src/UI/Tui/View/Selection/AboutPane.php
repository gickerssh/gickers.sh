<?php

declare(strict_types=1);

namespace App\UI\Tui\View\Selection;

use App\Shared\Infrastructure\Config\HostResolver;
use App\UI\Tui\Format\Ansi;
use App\UI\Tui\Render\TerminalCapabilities;
use App\UI\Tui\Render\TerminalEnhancer;
use App\UI\Tui\Render\Theme;
use App\UI\Tui\TuiLinkRouter;
use App\UI\Tui\View\View;
use App\UI\Tui\Views;
use App\UI\Tui\Widget\DocumentWidget;
use Symfony\Component\Process\Process;
use Symfony\Component\Tui\Input\Key;

final class AboutPane extends View
{
    private const KITTY_CLEAR_SEQUENCE = "\x1b_Ga=d,q=2\x1b\\";

    private readonly DocumentWidget $doc;
    private bool $loaded = false;
    private bool $showingDefault = false;
    private bool $hasKittyGraphics = false;
    private int $lastDefaultWidth = 0;

    /** @var (\Closure(): void)|null */
    private ?\Closure $onStatusChange = null;
    /** @var (\Closure(string): void)|null */
    private ?\Closure $onFlash = null;

    /**
     * @param (\Closure(string): void)|null $onFlash
     */
    public function __construct(
        private readonly Views $views,
        ?\Closure $onFlash = null,
    ) {
        $this->onFlash = $onFlash;
        $this->expandVertically(true);

        $this->doc = new DocumentWidget($this->views->renderer, $this->views->async());
        $this->doc->expandVertically(true);
        $this->doc->onLink(function (string $url): void {
            TuiLinkRouter::open(
                $this->views,
                $url,
                fn () => $this->clearKittyGraphics(),
                function (string $external): void {
                    if (null !== $this->onFlash) {
                        ($this->onFlash)('🔗 ' . $external);
                    }
                },
                fn (string $anchor) => $this->doc->scrollToAnchor($anchor),
            );
        });
        $this->doc->onCopyCode(fn (string $code) => $this->copyToClipboard($code));

        $this->add($this->doc);
    }

    /**
     * @param \Closure(): void $fn
     */
    public function onStatusChange(\Closure $fn): void
    {
        $this->onStatusChange = $fn;
    }

    public function title(): string
    {
        return 'About';
    }

    public function scrollIndicator(): ?string
    {
        if ($this->doc->isLoading()) {
            return null;
        }

        $scrollWidget = $this->doc->scrollWidget();
        $lineCount = \count($scrollWidget->lines());
        if (0 === $lineCount) {
            return null;
        }

        $rows = max(1, $scrollWidget->rows());
        $scroll = $scrollWidget->scroll();
        $maxScroll = max(0, $lineCount - max(1, $rows));
        $pct = $maxScroll > 0 ? (int) round(($scroll / $maxScroll) * 100) : 100;
        $pct = min(100, max(0, $pct));

        return Theme::style(\sprintf('☰ %d%%', $pct), Theme::MUTED);
    }

    public function shortcuts(): array
    {
        return [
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
        if ($this->doc->isLoading()) {
            return false;
        }

        if ('copy' === $action) {
            $scroll = $this->doc->scrollWidget();
            if ($this->doc->copySelection()) {
                return true;
            }
            $code = $this->doc->hoveredCode()
                ?? TerminalEnhancer::extractFirstCodeBlock($scroll->lines(), $scroll->scroll())
                ?? TerminalEnhancer::extractFirstCodeBlock($scroll->lines(), 0);
            if (null !== $code) {
                $this->copyToClipboard($code);
            }

            return true;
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
            'reload' => $this->refresh(),
            default => null,
        };

        if (null !== $handled) {
            if (null !== $this->onStatusChange) {
                ($this->onStatusChange)();
            }

            return true;
        }

        return false;
    }

    public function keyHints(): array
    {
        return [
            ['↑↓', 'navigate'],
            ['tab', 'section'],
            ['c', 'copy cmd'],
            ['m', 'select'],
            ['r', 'refresh'],
            ['q', 'quit'],
            ['?', 'help'],
        ];
    }

    public function refresh(): bool
    {
        $this->clearKittyGraphics();
        $this->loaded = false;
        $this->showingDefault = false;
        $this->lastDefaultWidth = 0;
        $this->loadAbout();

        return true;
    }

    public function leave(): void
    {
        $this->clearKittyGraphics();
    }

    public function deactivate(): void
    {
        $this->clearKittyGraphics();
        parent::deactivate();
    }

    public function beforeRender(): void
    {
        if ($this->showingDefault) {
            $width = $this->resolveBodyWidth();
            if ($width !== $this->lastDefaultWidth) {
                $this->clearKittyGraphics();
                $this->showNone();
            }
        }
    }

    protected function onActivate(): void
    {
        if (!$this->loaded) {
            $this->loadAbout();
        }
        $this->focus($this->doc->scrollWidget());
        if (null !== $this->onStatusChange) {
            ($this->onStatusChange)();
        }
    }

    private function loadAbout(): void
    {
        $this->loaded = true;
        $this->showingDefault = false;
        $this->hasKittyGraphics = false;
        $this->doc->showLoading('Loading README...');

        try {
            $softRepo = $this->views->repoQuery->get($this->views->session()->actor, '.soft-serve');
            $gitPath = $this->views->repoDirectory->pathFor($softRepo->name());
            $git = $this->views->reader->openRepository($gitPath);

            $treeProcess = $this->views->reader->startTreeProcess($git, 'HEAD', '');
            $this->views->async()->watch($this, $treeProcess, function (Process $p) use ($git): void {
                if (!$p->isSuccessful()) {
                    $this->showNone();

                    return;
                }

                try {
                    $entries = $this->views->reader->parseTreeOutput($p->getOutput());
                    $readmeEntry = $this->views->reader->findReadmeEntry($entries);
                    if (null === $readmeEntry) {
                        $this->showNone();

                        return;
                    }

                    $blobProcess = $this->views->reader->startBlobProcess($git, 'HEAD', $readmeEntry->path);
                    $this->views->async()->watch($this, $blobProcess, function (Process $bp) use ($readmeEntry): void {
                        if (!$bp->isSuccessful()) {
                            $this->showNone();

                            return;
                        }
                        $this->doc->setDocument($readmeEntry->path, $bp->getOutput());
                        if (null !== $this->onStatusChange) {
                            ($this->onStatusChange)();
                        }
                    });
                } catch (\Throwable) {
                    $this->showNone();
                }
            });
        } catch (\Throwable) {
            $this->showNone();
        }
    }

    private function showNone(): void
    {
        $this->showingDefault = true;

        if (null !== $this->views->twigTui) {
            $resolver = new HostResolver($this->views->settings);
            $actor = $this->views->session()->actor;
            $host = $resolver->resolveHost();
            $sampleOwner = null !== $actor ? $actor->username() : 'alice';
            $width = $this->resolveBodyWidth();
            $this->lastDefaultWidth = $width;

            $lines = $this->views->twigTui->renderLines('@tui/pages/about/index.html.twig', [
                'server_name' => '' !== $this->views->settings->name ? $this->views->settings->name : $host,
                'description' => 'Manage, browse, collaborate on Git repositories, and deploy containers straight from your terminal. Zero passwords, pure SSH.',
                'host' => $host,
                'ssh_prefix' => $resolver->sshPrefix(),
                'sample_clone_url' => $resolver->cloneUrl($sampleOwner.'/my-app'),
                'http_url' => trim($this->views->settings->httpPublicUrl),
                'username' => $actor?->username(),
                'is_admin' => $actor?->isAdmin() ?? false,
                'allow_signup' => $this->views->serverPolicy->allowSignup(),
                'show_tui_hints' => true,
            ], $width, ['theme' => 'tokyonight', 'text_sizing' => 'none']);

            $this->hasKittyGraphics = false;
            foreach ($lines as $line) {
                if (str_contains($line, "\x1b_G")) {
                    $this->hasKittyGraphics = true;
                    break;
                }
            }

            $this->doc->setLines($lines);
            if (null !== $this->onStatusChange) {
                ($this->onStatusChange)();
            }

            return;
        }

        $this->doc->setLines([
            '',
            Theme::style('No readme found.', Theme::MUTED),
            '',
            Theme::style('Create a `.soft-serve` repository and add a README.md file to display readme.', Theme::MUTED),
        ]);
        if (null !== $this->onStatusChange) {
            ($this->onStatusChange)();
        }
    }

    private function resolveBodyWidth(): int
    {
        $termCols = $this->views->app->tui()->getTerminal()->getColumns();
        if ($termCols <= 0) {
            $termCols = $this->getContext()?->getTerminalColumns() ?? 84;
        }

        return max(40, $termCols - (2 * Ansi::MARGIN));
    }

    private function clearKittyGraphics(): void
    {
        $this->doc->scrollWidget()->resetImageState();
        if (!$this->hasKittyGraphics && !$this->doc->hasKittyGraphics()) {
            return;
        }

        $this->views->app->tui()->getTerminal()->write(self::KITTY_CLEAR_SEQUENCE);
    }

    private function copyToClipboard(string $code): void
    {
        $caps = TerminalCapabilities::detect();
        if ($caps->osc52Clipboard) {
            $this->views->app->tui()->getTerminal()->write(TerminalEnhancer::osc52Copy($code));
        }

        if (null !== $this->onFlash) {
            $preview = preg_replace('/\s+/', ' ', trim($code)) ?? trim($code);
            if (\strlen($preview) > 60) {
                $preview = substr($preview, 0, 57) . '...';
            }
            ($this->onFlash)('📋 Copied: ' . $preview);
        }
    }
}
