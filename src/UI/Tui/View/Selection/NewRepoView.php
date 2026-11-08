<?php

declare(strict_types=1);

namespace App\UI\Tui\View\Selection;

use App\Repo\Domain\Model\Repo;
use App\UI\Tui\Format\Chrome;
use App\UI\Tui\Render\Theme;
use App\UI\Tui\View\View;
use App\UI\Tui\Views;
use App\UI\Tui\Widget\ChromeWidget;
use App\UI\Tui\Widget\LinesWidget;
use App\UI\Tui\Widget\ListWidget;
use Symfony\Component\Tui\Event\CancelEvent;
use Symfony\Component\Tui\Event\SubmitEvent;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Style\Align;
use Symfony\Component\Tui\Style\Border;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\VerticalAlign;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\InputWidget;

final class NewRepoView extends View
{
    private readonly InputWidget $nameInput;
    private readonly InputWidget $descInput;
    private readonly ListWidget $privateToggle;
    private readonly LinesWidget $footerLines;
    private readonly ContainerWidget $box;
    private bool $isPrivate = false;
    private ?string $errorText = null;

    /**
     * @param \Closure(AbstractWidget): ChromeWidget $frame
     * @param \Closure(Repo): void                   $onCreated
     */
    public function __construct(
        private readonly Views $views,
        private readonly \Closure $frame,
        private readonly \Closure $onCreated,
    ) {
        $this->expandVertically(true);

        $body = new ContainerWidget();
        $body->setStyle(new Style(align: Align::Center, verticalAlign: VerticalAlign::Center));
        $body->expandVertically(true);

        $this->box = new ContainerWidget();
        $this->box->setStyle(new Style(border: Border::all(1, 'rounded')));

        $this->box->add(new LinesWidget([' ' . Theme::style('New repository', Theme::FG, bold: true), '']));

        $this->nameInput = new InputWidget();
        $this->nameInput->setPrompt(sprintf('%-12s ', 'Name'));
        $this->nameInput->onInput(fn(string $data): bool => $this->handleNameInput($data));

        $this->descInput = new InputWidget();
        $this->descInput->setPrompt(sprintf('%-12s ', 'Description'));
        $this->descInput->onInput(fn(string $data): bool => $this->handleDescInput($data));

        $privateToggle = new ListWidget(function (mixed $item, bool $selected, int $cols) use (&$privateToggle): array {
            $check = $this->isPrivate ? '[x]' : '[ ]';
            $focused = null !== $privateToggle && $privateToggle->isFocused();
            $hint = $focused ? '  (space to toggle)' : '';
            $text = sprintf('%-12s %s%s', 'Private', $check, $hint);

            return [$focused ? Theme::style($text, Theme::FG, bold: true) : Theme::style($text, Theme::FG)];
        });
        $this->privateToggle = $privateToggle;
        $this->privateToggle->expandVertically(false);
        $this->privateToggle->setItems(['toggle']);
        $this->privateToggle->onSelect(function (): void {
            if ($this->privateToggle->isFocused()) {
                $this->isPrivate = !$this->isPrivate;
                $this->privateToggle->invalidate();
            } else {
                $this->focus($this->privateToggle);
            }
        });

        $this->footerLines = new LinesWidget(function (int $cols): array {
            if (null !== $this->errorText) {
                return ['', "\e[31m! " . $this->errorText . "\e[0m"];
            }

            return ['', Theme::style('Tab/↑/↓: field · Space: toggle · Ctrl+S/Enter: create · Esc: cancel', Theme::MUTED, italic: true)];
        });

        $this->box->add($this->nameInput);
        $this->box->add($this->descInput);
        $this->box->add($this->privateToggle);
        $this->box->add($this->footerLines);

        $body->add($this->box);

        $chrome = ($this->frame)($body);
        $chrome->setStatus(static fn(int $cols): array => [
            Chrome::helpLine([
                ['tab/↑/↓', 'field'],
                ['space', 'toggle'],
                ['ctrl+s/enter', 'create'],
                ['esc', 'cancel'],
            ], $cols),
        ]);

        $this->add($chrome);

        $this->listen($this->nameInput, SubmitEvent::class, fn() => $this->focus($this->descInput));
        $this->listen($this->nameInput, CancelEvent::class, fn() => $this->views->navigator()->pop());
        $this->listen($this->descInput, SubmitEvent::class, fn() => $this->focus($this->privateToggle));
        $this->listen($this->descInput, CancelEvent::class, fn() => $this->views->navigator()->pop());
    }

    public function title(): string
    {
        return 'New repository';
    }

    public function shortcuts(): array
    {
        return [
            'submit' => [Key::ENTER, 'ctrl+s'],
            'cancel' => [Key::ESCAPE],
            'toggle' => [Key::SPACE, Key::LEFT, Key::RIGHT],
            'next' => [Key::DOWN],
            'prev' => [Key::UP],
        ];
    }

    public function handleShortcut(string $action): bool
    {
        if (!$this->privateToggle->isFocused()) {
            return false;
        }

        return match ($action) {
            'submit' => $this->submit(),
            'cancel' => $this->pop(),
            'toggle' => $this->togglePrivate(),
            'next' => $this->focusField($this->nameInput),
            'prev' => $this->focusField($this->descInput),
            default => false,
        };
    }

    public function beforeRender(): void
    {
        $cols = $this->getContext()?->getTerminalColumns() ?? 80;
        $inner = max(20, $cols - 4);
        $w = min(60, max(20, $inner - 4));
        $this->box->setStyle(new Style(maxColumns: $w + 2, border: Border::all(1, 'rounded')));
    }

    protected function onActivate(): void
    {
        $this->focus($this->nameInput);
    }

    private function handleNameInput(string $data): bool
    {
        if ("\x13" === $data || "\e[115;5u" === $data || "\e[83;5u" === $data) {
            $this->submit();

            return true;
        }
        if ("\e[B" === $data) { // DOWN
            $this->focus($this->descInput);

            return true;
        }
        if ("\e[A" === $data) { // UP
            $this->focus($this->privateToggle);

            return true;
        }

        return false;
    }

    private function handleDescInput(string $data): bool
    {
        if ("\x13" === $data || "\e[115;5u" === $data || "\e[83;5u" === $data) {
            $this->submit();

            return true;
        }
        if ("\e[B" === $data) { // DOWN
            $this->focus($this->privateToggle);

            return true;
        }
        if ("\e[A" === $data) { // UP
            $this->focus($this->nameInput);

            return true;
        }

        return false;
    }

    private function togglePrivate(): bool
    {
        $this->isPrivate = !$this->isPrivate;
        $this->privateToggle->invalidate();

        return true;
    }

    private function pop(): bool
    {
        $this->views->navigator()->pop();

        return true;
    }

    private function focusField(object $widget): bool
    {
        if ($widget instanceof AbstractWidget) {
            $this->focus($widget);

            return true;
        }

        return false;
    }

    private function submit(): bool
    {
        $name = trim($this->nameInput->getValue());
        if ('' === $name) {
            $this->errorText = 'Name is required.';
            $this->footerLines->refresh();

            return true;
        }

        $desc = trim($this->descInput->getValue());
        $actor = $this->views->session()->actor;

        try {
            $repo = ($this->views->createRepo)($actor, $name, $this->isPrivate, false, $desc, '');
            $this->views->navigator()->pop();
            ($this->onCreated)($repo);

            return true;
        } catch (\Throwable $e) {
            $this->errorText = $e->getMessage();
            $this->footerLines->refresh();

            return true;
        }
    }
}
