<?php

declare(strict_types=1);

namespace App\UI\Tui\View\Repo\Settings;

use App\Shared\Domain\Exception\AccessDenied;
use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\InvalidInput;
use App\Shared\Domain\Exception\NotFound;
use App\UI\Tui\Format\Chrome;
use App\UI\Tui\Render\Theme;
use App\UI\Tui\View\Repo\RepoScreen;
use App\UI\Tui\View\Repo\RepoViews;
use App\UI\Tui\Widget\LinesWidget;
use App\UI\Tui\Widget\ListWidget;
use Symfony\Component\Tui\Event\CancelEvent;
use Symfony\Component\Tui\Event\SubmitEvent;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Style\Align;
use Symfony\Component\Tui\Style\Border;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\VerticalAlign;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\EditorWidget;
use Symfony\Component\Tui\Widget\InputWidget;

final class SettingsEditView extends RepoScreen
{
    private readonly InputWidget $projectNameInput;
    private readonly EditorWidget $descEditor;
    private readonly ListWidget $privateToggle;
    private readonly ListWidget $hiddenToggle;
    private readonly LinesWidget $errorLine;
    private readonly ContainerWidget $box;

    private bool $isPrivate;
    private bool $isHidden;
    private ?string $error = null;

    public function __construct(RepoViews $repo)
    {
        parent::__construct($repo);

        $db = $repo->state->db;
        $this->isPrivate = $db?->isPrivate() ?? false;
        $this->isHidden = $db?->isHidden() ?? false;

        $body = new ContainerWidget();
        $body->setStyle(new Style(align: Align::Center, verticalAlign: VerticalAlign::Center));
        $body->expandVertically(true);

        $this->box = new ContainerWidget();
        $this->box->setStyle(new Style(border: Border::all(1, 'rounded')));

        $badge = Chrome::badge('EDITING', '#1a1b26', '#ff9e64', bold: true);
        $header = '  ' . Theme::style('Repository settings', Theme::BLUE, bold: true) . '  ' . $badge;
        $this->box->add(new LinesWidget(['', $header, '']));

        $this->box->add(new LinesWidget(['  ' . Theme::style('Project name', Theme::BLUE, bold: true)]));
        $this->projectNameInput = new InputWidget();
        $this->projectNameInput->setPrompt('    > ');
        $this->projectNameInput->setValue($db?->projectName() ?? '');
        $this->projectNameInput->onInput(fn(string $data): bool => $this->handleProjectNameInput($data));
        $this->box->add($this->projectNameInput);

        $this->box->add(new LinesWidget(['', '  ' . Theme::style('Description', Theme::BLUE, bold: true)]));
        $this->descEditor = new EditorWidget();
        $this->descEditor->setMinVisibleLines(3);
        $this->descEditor->setMaxVisibleLines(5);
        $initialDesc = $db?->description() ?? '';
        $this->descEditor->setText($initialDesc);
        $this->descEditor->handleInput("\e[F"); // End of line
        $this->descEditor->onInput(fn(string $data): bool => $this->handleDescInput($data));
        $this->box->add($this->descEditor);

        $this->box->add(new LinesWidget(['', '  ' . Theme::style('Visibility & Access', Theme::BLUE, bold: true)]));

        $privateToggle = new ListWidget(function (mixed $item, bool $selected, int $cols) use (&$privateToggle): array {
            $focused = null !== $privateToggle && $privateToggle->isFocused();
            $cursor = $focused ? Theme::style('› ', Theme::BLUE, bold: true) : '  ';
            $box = $this->isPrivate ? '[x]' : '[ ]';
            $boxSt = $focused ? Theme::style($box, Theme::BLUE, bold: true) : $box;
            $labelSt = $focused ? Theme::style('Private', Theme::BLUE, bold: true) : Theme::style('Private', Theme::MUTED);

            return [sprintf('  %s%s %s  %s', $cursor, $boxSt, $labelSt, Theme::style('(restricted to authorized collaborators)', Theme::MUTED, italic: true))];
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
        $this->box->add($this->privateToggle);

        $hiddenToggle = new ListWidget(function (mixed $item, bool $selected, int $cols) use (&$hiddenToggle): array {
            $focused = null !== $hiddenToggle && $hiddenToggle->isFocused();
            $cursor = $focused ? Theme::style('› ', Theme::BLUE, bold: true) : '  ';
            $box = $this->isHidden ? '[x]' : '[ ]';
            $boxSt = $focused ? Theme::style($box, Theme::BLUE, bold: true) : $box;
            $labelSt = $focused ? Theme::style('Hidden', Theme::BLUE, bold: true) : Theme::style('Hidden', Theme::MUTED);

            return [sprintf('  %s%s %s  %s', $cursor, $boxSt, $labelSt, Theme::style('(hidden from public repository lists)', Theme::MUTED, italic: true))];
        });
        $this->hiddenToggle = $hiddenToggle;
        $this->hiddenToggle->expandVertically(false);
        $this->hiddenToggle->setItems(['toggle']);
        $this->hiddenToggle->onSelect(function (): void {
            if ($this->hiddenToggle->isFocused()) {
                $this->isHidden = !$this->isHidden;
                $this->hiddenToggle->invalidate();
            } else {
                $this->focus($this->hiddenToggle);
            }
        });
        $this->box->add($this->hiddenToggle);

        $this->errorLine = new LinesWidget(function (int $cols): array {
            if (null !== $this->error) {
                return ['', '    ' . "\e[31;1m" . $this->error . "\e[0m"];
            }

            return ['', '  ' . Theme::style('tab/↓ move • space/enter toggle • ctrl+s save • esc cancel', Theme::MUTED, italic: true)];
        });
        $this->box->add($this->errorLine);

        $body->add($this->box);
        $this->add($repo->frame($this, $body, 7));

        $this->listen($this->projectNameInput, SubmitEvent::class, fn() => $this->focus($this->descEditor));
        $this->listen($this->projectNameInput, CancelEvent::class, fn() => $this->cancel());
        $this->listen($this->descEditor, CancelEvent::class, fn() => $this->cancel());
    }

    public function title(): string
    {
        return 'Edit repository settings';
    }

    public function statusValue(): string
    {
        return 'settings [EDIT]';
    }

    public function statusInfo(): string
    {
        return '';
    }

    public function shortcuts(): array
    {
        return [
            'save' => ['ctrl+s'],
            'cancel' => [Key::ESCAPE],
            'toggle' => [Key::SPACE],
            'next' => [Key::DOWN, Key::TAB],
            'prev' => [Key::UP, 'shift+tab'],
        ];
    }

    public function handleShortcut(string $action): bool
    {
        return match ($action) {
            'save' => $this->save(),
            'cancel' => $this->cancel(),
            'toggle' => $this->toggleActive(),
            'next' => $this->focusNextField(),
            'prev' => $this->focusPrevField(),
            default => false,
        };
    }

    public function beforeRender(): void
    {
        $cols = $this->getContext()?->getTerminalColumns() ?? 80;
        $cardWidth = min(74, max(28, $cols - 4));
        $this->box->setStyle(new Style(maxColumns: $cardWidth, border: Border::all(1, 'rounded')));
    }

    protected function onActivate(): void
    {
        $this->focus($this->projectNameInput);
    }

    private function handleProjectNameInput(string $data): bool
    {
        if ("\x13" === $data || "\e[115;5u" === $data || "\e[83;5u" === $data) {
            return $this->save();
        }
        if ("\e[B" === $data) { // DOWN
            $this->focus($this->descEditor);

            return true;
        }

        return false;
    }

    private function handleDescInput(string $data): bool
    {
        if ("\x13" === $data || "\e[115;5u" === $data || "\e[83;5u" === $data) {
            return $this->save();
        }
        if ("\r" === $data || "\n" === $data) {
            $this->focus($this->privateToggle);

            return true;
        }

        return false;
    }

    private function toggleActive(): bool
    {
        if ($this->privateToggle->isFocused()) {
            $this->isPrivate = !$this->isPrivate;
            $this->privateToggle->invalidate();

            return true;
        }
        if ($this->hiddenToggle->isFocused()) {
            $this->isHidden = !$this->isHidden;
            $this->hiddenToggle->invalidate();

            return true;
        }

        return false;
    }

    private function focusNextField(): bool
    {
        if ($this->privateToggle->isFocused()) {
            $this->focus($this->hiddenToggle);

            return true;
        }
        if ($this->hiddenToggle->isFocused()) {
            $this->focus($this->projectNameInput);

            return true;
        }

        return false;
    }

    private function focusPrevField(): bool
    {
        if ($this->hiddenToggle->isFocused()) {
            $this->focus($this->privateToggle);

            return true;
        }
        if ($this->privateToggle->isFocused()) {
            $this->focus($this->descEditor);

            return true;
        }

        return false;
    }

    private function cancel(): bool
    {
        $this->repo->navigator()->pop();

        return true;
    }

    private function save(): bool
    {
        $db = $this->repo->state->db;
        if (null === $db) {
            $this->cancel();

            return true;
        }

        try {
            ($this->repo->views->updateSettings)(
                $this->repo->state->actor,
                $db->name(),
                trim($this->descEditor->getText()),
                trim($this->projectNameInput->getValue()),
                $this->isPrivate,
                $this->isHidden,
            );
        } catch (AccessDenied | NotFound | Conflict | InvalidInput $e) {
            $this->error = $e->getMessage();
            $this->errorLine->refresh();

            return true;
        }

        $this->repo->flash = 'Settings saved.';
        $this->repo->navigator()->pop();

        return true;
    }
}
