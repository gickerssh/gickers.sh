<?php

declare(strict_types=1);

namespace App\UI\Tui\View\Repo;

use App\UI\Tui\View\Repo\Commits\CommitsPane;
use App\UI\Tui\View\Repo\Deployments\DeploymentsPane;
use App\UI\Tui\View\Repo\Files\FilesPane;
use App\UI\Tui\View\Repo\Profile\ProfilePane;
use App\UI\Tui\View\Repo\Readme\ReadmePane;
use App\UI\Tui\View\Repo\Refs\RefsPane;
use App\UI\Tui\View\Repo\Settings\SettingsPane;
use App\UI\Tui\View\Selection\WikiPageView;
use App\UI\Tui\View\View;
use App\UI\Tui\Widget\ChromeWidget;
use Symfony\Component\Tui\Input\Key;

final class RepoView extends RepoScreen
{
    private const TAB_COUNT = 8;

    private int $activeTab = 0;
    /** @var array<int, RepoScreen> */
    private array $panes = [];
    private ChromeWidget $chrome;

    public function __construct(RepoViews $repo)
    {
        parent::__construct($repo);
        $repo->bindRoot($this);

        $this->chrome = $this->buildFrame($this->activeTab);
        $this->add($this->chrome);
    }

    public function title(): string
    {
        return $this->repo->state->name;
    }

    public function findChrome(): ChromeWidget
    {
        return $this->chrome;
    }

    public function activeTab(): int
    {
        return $this->activeTab;
    }

    public function activeChild(): View
    {
        return $this->pane($this->activeTab);
    }

    public function shortcuts(): array
    {
        return [
            'next_tab' => [Key::TAB],
            'prev_tab' => ['shift+tab'],
            'wiki' => ['w'],
            'back' => ['q', Key::ESCAPE],
            'tab_1' => ['1'],
            'tab_2' => ['2'],
            'tab_3' => ['3'],
            'tab_4' => ['4'],
            'tab_5' => ['5'],
            'tab_6' => ['6'],
            'tab_7' => ['7'],
            'tab_8' => ['8'],
        ];
    }

    public function handleShortcut(string $action): bool
    {
        return match ($action) {
            'next_tab' => $this->cycleTab(1),
            'prev_tab' => $this->cycleTab(-1),
            'wiki' => $this->openContextualWiki(),
            'back' => $this->back(),
            'tab_1' => $this->jumpTab(0),
            'tab_2' => $this->jumpTab(1),
            'tab_3' => $this->jumpTab(2),
            'tab_4' => $this->jumpTab(3),
            'tab_5' => $this->jumpTab(4),
            'tab_6' => $this->jumpTab(5),
            'tab_7' => $this->jumpTab(6),
            'tab_8' => $this->jumpTab(7),
            default => false,
        };
    }

    public function selectTab(int $index): void
    {
        if ($index < 0 || $index >= self::TAB_COUNT || $index === $this->activeTab) {
            return;
        }

        if (isset($this->panes[$this->activeTab])) {
            $this->panes[$this->activeTab]->deactivate();
        }

        $this->activeTab = $index;
        $pane = $this->pane($index);

        if (method_exists($pane, 'resetNavigation')) {
            $pane->resetNavigation();
        }

        $this->clear();
        $this->chrome = $this->buildFrame($index);
        $this->add($this->chrome);

        $pane->activate();
        $this->chrome->refresh();
    }

    public function refreshChrome(): void
    {
        $this->chrome->refresh();
    }

    public function helpColumns(): array
    {
        $extra = [['w', 'wiki guide']];
        $tabActions = match ($this->activeTab) {
            1, 2, 3, 4 => [['/', 'fuzzy search']],
            5 => [['/', 'fuzzy search'], ['r', 'refresh']],
            default => [],
        };

        return [
            [['esc', 'back to menu'], ['tab', 'switch tab'], ['1–8', 'jump to tab']],
            [['↑/k', 'up'], ['↓/j', 'down'], ['g/G', 'top / bottom']],
            [['enter', 'open'], ['f/b', 'page down / up'], ['?', 'toggle help']],
            array_merge($extra, $tabActions),
        ];
    }

    public function contextualWikiSlug(): string
    {
        return match ($this->activeTab) {
            3, 4 => 'branch-governance',
            5 => 'deploy-guide',
            7 => 'collaboration',
            default => 'repo-management',
        };
    }

    private function openContextualWiki(): bool
    {
        $this->repo->views->navigator()->push(
            new WikiPageView($this->repo->views, $this->contextualWikiSlug()),
        );

        return true;
    }

    public function statusValue(): string
    {
        return $this->pane($this->activeTab)->statusValue();
    }

    public function statusInfo(): string
    {
        return $this->pane($this->activeTab)->statusInfo();
    }

    public function statusBranch(): ?string
    {
        return $this->pane($this->activeTab)->statusBranch();
    }

    public function deactivate(): void
    {
        foreach ($this->panes as $pane) {
            $this->repo->async()->cancel($pane);
            $pane->deactivate();
        }
        $this->repo->cancel();
    }

    protected function onActivate(): void
    {
        $this->pane($this->activeTab)->activate();
    }

    private function buildFrame(int $tab): ChromeWidget
    {
        $pane = $this->pane($tab);

        return $this->repo->frame($this, $pane, $tab);
    }

    private function pane(int $tab): RepoScreen
    {
        return $this->panes[$tab] ??= match ($tab) {
            0 => new ReadmePane($this->repo),
            1 => new FilesPane($this->repo),
            2 => new CommitsPane($this->repo),
            3 => new RefsPane($this->repo, true),
            4 => new RefsPane($this->repo, false),
            5 => new DeploymentsPane($this->repo),
            6 => new ProfilePane($this->repo),
            7 => new SettingsPane($this->repo),
            default => new ReadmePane($this->repo),
        };
    }

    private function cycleTab(int $dir): bool
    {
        $target = ($this->activeTab + $dir) % self::TAB_COUNT;
        if ($target < 0) {
            $target += self::TAB_COUNT;
        }

        $this->selectTab($target);

        return true;
    }

    private function jumpTab(int $tab): bool
    {
        $this->selectTab($tab);

        return true;
    }

    private function back(): bool
    {
        $this->repo->views->back();

        return true;
    }
}
