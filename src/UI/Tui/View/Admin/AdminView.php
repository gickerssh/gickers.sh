<?php

declare(strict_types=1);

namespace App\UI\Tui\View\Admin;

use App\Access\Domain\AccessLevel;
use App\UI\Tui\Format\Ansi;
use App\UI\Tui\Format\Chrome;
use App\UI\Tui\Render\Theme;
use App\UI\Tui\View\View;
use App\UI\Tui\Views;
use App\UI\Tui\Widget\ChromeWidget;
use App\UI\Tui\Widget\LinesWidget;
use Symfony\Component\Tui\Event\SettingChangeEvent;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\SettingItem;
use Symfony\Component\Tui\Widget\SettingsListWidget;

final class AdminView extends View
{
    private readonly ChromeWidget $chrome;
    private ?string $flash = null;
    private ?SettingsListWidget $settingsWidget = null;
    private readonly bool $isAdmin;

    public function __construct(private readonly Views $views)
    {
        $this->expandVertically(true);

        $actor = $this->views->session()->actor;
        $this->isAdmin = $actor?->isAdmin() ?? false;

        $body = new ContainerWidget();
        $body->expandVertically(true);

        $this->chrome = new ChromeWidget(null, $body);

        if (!$this->isAdmin) {
            $body->add(new LinesWidget(static fn (int $cols): array => Chrome::messageBody('Access denied: administrator privileges required.', $cols)));
        } else {
            /** @var list<string> $anonLevels */
            $anonLevels = array_map(static fn (AccessLevel $l): string => $l->toString(), AccessLevel::cases());
            $currentAnon = $this->views->serverPolicy->anonAccess()->toString();

            $currentKeyless = $this->views->serverPolicy->allowKeyless() ? '[x]' : '[ ]';

            $settings = [
                new SettingItem('anon-access', 'Anonymous access', $currentAnon, null, $anonLevels),
                new SettingItem('allow-keyless', 'Allow keyless', $currentKeyless, null, ['[ ]', '[x]']),
            ];

            $this->settingsWidget = new SettingsListWidget($settings);

            $this->listen($this->settingsWidget, SettingChangeEvent::class, function (SettingChangeEvent $e): void {
                $id = $e->getId();
                $val = $e->getValue();

                if ('anon-access' === $id) {
                    $level = AccessLevel::tryFromString($val);
                    if (null !== $level) {
                        $this->views->serverPolicy->setAnonAccess($level);
                        $this->flash = 'Anonymous access: '.$level->toString();
                        $this->chrome->refresh();
                    }
                } elseif ('allow-keyless' === $id) {
                    $enabled = '[x]' === $val;
                    $this->views->serverPolicy->setAllowKeyless($enabled);
                    $this->flash = 'Keyless access: '.($enabled ? 'enabled' : 'disabled');
                    $this->chrome->refresh();
                }
            });

            $body->add($this->settingsWidget);

            $body->add(new LinesWidget(function (int $cols): array {
                $users = $this->views->userStore->all();
                $lines = [
                    '',
                    Theme::style(\sprintf('Users (%d):', \count($users)), Theme::MUTED),
                ];
                foreach ($users as $u) {
                    $lines[] = '  '.Theme::style($u->username(), Theme::FG);
                }

                return $lines;
            }));
        }

        $this->chrome->setHeader(fn (int $cols): array => [
            ' '.Chrome::serverBadge('' !== $this->views->settings->name ? $this->views->settings->name : 'Soft Serve'),
            '',
            ' '.Chrome::serverBadge('Server administration'),
            '',
        ]);

        $this->chrome->setStatus(function (int $cols): array {
            if (null !== $this->flash) {
                return [Ansi::fit(Theme::style(' '.$this->flash, Theme::MUTED, italic: true), $cols)];
            }

            if (!$this->isAdmin) {
                return [Ansi::fit(Theme::style('esc back', Theme::MUTED, italic: true), $cols)];
            }

            return [Ansi::fit(Theme::style('↑/↓ field • ←/→ change access • space toggle • esc back', Theme::MUTED, italic: true), $cols)];
        });

        $this->add($this->chrome);
    }

    public function title(): string
    {
        return 'Server administration';
    }

    public function shortcuts(): array
    {
        return [
            'back' => ['q', Key::ESCAPE],
            'cycle_anon' => ['a'],
            'toggle_keyless' => ['k'],
        ];
    }

    public function handleShortcut(string $action): bool
    {
        return match ($action) {
            'back' => $this->back(),
            'cycle_anon' => $this->cycleAnon(),
            'toggle_keyless' => $this->toggleKeyless(),
            default => false,
        };
    }

    public function onAnyKey(string $data): bool
    {
        if (null !== $this->flash) {
            $this->flash = null;
            $this->chrome->refresh();
        }

        return false;
    }

    protected function onActivate(): void
    {
        if (null !== $this->settingsWidget) {
            $this->focus($this->settingsWidget);
        }
    }

    private function back(): bool
    {
        $this->views->back();

        return true;
    }

    private function cycleAnon(): bool
    {
        if (!$this->isAdmin || null === $this->settingsWidget) {
            return false;
        }

        $cases = AccessLevel::cases();
        $current = $this->views->serverPolicy->anonAccess();
        $idx = array_search($current, $cases, true);
        $next = $cases[(false !== $idx ? (int) $idx + 1 : 0) % \count($cases)];

        $this->views->serverPolicy->setAnonAccess($next);
        $this->settingsWidget->updateValue('anon-access', $next->toString());
        $this->flash = 'Anonymous access: '.$next->toString();
        $this->chrome->refresh();

        return true;
    }

    private function toggleKeyless(): bool
    {
        if (!$this->isAdmin || null === $this->settingsWidget) {
            return false;
        }

        $current = $this->views->serverPolicy->allowKeyless();
        $new = !$current;
        $this->views->serverPolicy->setAllowKeyless($new);
        $val = $new ? '[x]' : '[ ]';
        $this->settingsWidget->updateValue('allow-keyless', $val);
        $this->flash = 'Keyless access: '.($new ? 'enabled' : 'disabled');
        $this->chrome->refresh();

        return true;
    }
}
