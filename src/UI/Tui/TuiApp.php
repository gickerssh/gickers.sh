<?php

declare(strict_types=1);

namespace App\UI\Tui;

use App\UI\Tui\Render\TerminalEnhancer;
use App\UI\Tui\View\View;
use Psr\Log\LoggerInterface;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Tui;

/**
 * Per-session TUI runtime: the {@see Tui} loop, the view {@see Navigator}, the
 * {@see AsyncLoader} and the single {@see InputRouter}.
 */
final class TuiApp
{
    private const ENTER_SEQUENCE = "\x1b[?1049h\x1b]11;#24283b\x1b\\\x1b[?1000h\x1b[?1003h\x1b[?1006h";
    private const MOUSE_ENABLE_SEQUENCE = "\x1b[?1007l\x1b[?1000h\x1b[?1003h\x1b[?1006h";
    private const MOUSE_DISABLE_SEQUENCE = "\x1b[?1006l\x1b[?1003l\x1b[?1002l\x1b[?1000l\x1b[?1007h\x1b]22;default\x1b\\";
    private const RESTORE_SEQUENCE = "\x1b[?1007l\x1b[?1006l\x1b[?1003l\x1b[?1002l\x1b[?1000l\x1b]111\x1b\\\x1b[?1049l\x1b]22;default\x1b\\";

    private readonly Tui $tui;
    private readonly Navigator $navigator;
    private readonly AsyncLoader $async;
    private readonly Views $views;
    private readonly Renderer $renderer;
    private readonly HitTester $hitTester;
    private bool $restored = false;
    private bool $mouseEnabled = true;

    /**
     * @param \Closure(TuiApp): Views $viewsFactory
     */
    public function __construct(
        TerminalInterface $terminal,
        private readonly Session $session,
        \Closure $viewsFactory,
        ?LoggerInterface $logger = null,
    ) {
        $this->renderer = new Renderer(GickersStyleSheet::create());
        $keybindings = new Keybindings([
            'focus_next' => [Key::TAB, Key::F6],
            'focus_previous' => ['shift+tab', 'shift+f6'],
        ]);
        $this->tui = new Tui(terminal: $terminal, keybindings: $keybindings, renderer: $this->renderer);
        $this->async = new AsyncLoader($this->tui, $logger);
        $this->navigator = new Navigator($this->tui, $this->async);
        $this->tui->onTick(fn (): bool => $this->async->poll());
        $this->views = $viewsFactory($this);
        $this->hitTester = new HitTester($this->renderer, $this->navigator, $this->tui, $this->async);
        new InputRouter($this, $this->hitTester, $keybindings->getParser());
    }

    public function tui(): Tui
    {
        return $this->tui;
    }

    public function renderer(): Renderer
    {
        return $this->renderer;
    }

    public function hitTester(): HitTester
    {
        return $this->hitTester;
    }

    public function views(): Views
    {
        return $this->views;
    }

    public function navigator(): Navigator
    {
        return $this->navigator;
    }

    public function async(): AsyncLoader
    {
        return $this->async;
    }

    public function session(): Session
    {
        return $this->session;
    }

    /**
     * Remove inline code-border graphics before text viewport navigation.
     * Kitty graphics are not affected by ordinary ANSI row erases.
     */
    public function clearCodeBorderImages(): void
    {
        $this->tui->getTerminal()->write(TerminalEnhancer::KITTY_BORDER_CLEAR);
    }

    /**
     * Enter the alternate screen with SGR mouse reporting and mount $first.
     */
    public function start(View $first): void
    {
        $this->restored = false;
        $this->mouseEnabled = true;
        Widget\ChromeWidget::setSelectMode(false);
        // Alternate screen buffer (1049), button + drag mouse tracking (1000/1002),
        // SGR encoding (1006): wheel events reach the app instead of scrolling history.
        $this->tui->getTerminal()->write(self::ENTER_SEQUENCE);
        $this->navigator->reset($first);
    }

    public function isMouseEnabled(): bool
    {
        return $this->mouseEnabled;
    }

    /**
     * Toggle between TUI mouse mode (clickable tabs/links/blocks) and native
     * terminal text-selection mode (drag-to-select without Shift; wheel still
     * scrolls via Alternate Scroll Mode DEC 1007).
     */
    public function toggleMouse(): bool
    {
        $this->mouseEnabled = !$this->mouseEnabled;
        Widget\ChromeWidget::setSelectMode(!$this->mouseEnabled);
        $this->tui->getTerminal()->write(
            $this->mouseEnabled ? self::MOUSE_ENABLE_SEQUENCE : self::MOUSE_DISABLE_SEQUENCE
        );

        return $this->mouseEnabled;
    }

    public function run(View $first): void
    {
        $this->start($first);
        try {
            $this->tui->run();
        } finally {
            $this->restore();
        }
    }

    public function quit(): void
    {
        $this->async->cancelAll();
        $this->restore();
        $this->tui->stop();
    }

    private function restore(): void
    {
        if ($this->restored) {
            return;
        }
        $this->restored = true;
        $this->mouseEnabled = true;
        $this->views->renderer->shutdownWorker();
        Widget\ChromeWidget::setSelectMode(false);
        $this->tui->getTerminal()->write(self::RESTORE_SEQUENCE);
    }
}
