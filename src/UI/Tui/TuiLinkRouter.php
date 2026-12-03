<?php

declare(strict_types=1);

namespace App\UI\Tui;

use App\UI\Tui\View\Selection\SelectionView;
use App\UI\Tui\View\Selection\WikiPageView;
use App\UI\Tui\View\Selection\WikiPane;

/**
 * Resolves clickable OSC 8 links inside TUI documents into in-TUI navigation:
 *
 * - `/wiki/<slug>` or `tui://wiki/<slug>` -> pushes {@see WikiPageView}
 * - `tui://tab/<about|feed|repos|profile|wiki>` -> switches {@see SelectionView} tab
 * - `tui://repo/<name>` -> opens the repository via {@see Views::openRepo()}
 *
 * Returns true when the link was handled as internal navigation, false for
 * external URLs (http/https/mailto) so the caller can display a flash hint.
 */
final class TuiLinkRouter
{
    private const TAB_ALIASES = [
        'about' => 0,
        'feed' => 1,
        'repos' => 2,
        'repositories' => 2,
        'my-repositories' => 2,
        'profile' => 3,
        'wiki' => 4,
    ];

    /**
     * @param (\Closure(): void)|null       $beforeNavigate optional cleanup (e.g. clear Kitty graphics)
     * @param (\Closure(string): void)|null $onExternal     fallback for external URLs
     * @param (\Closure(string): void)|null $onAnchor       handler for same-page `#anchor` links
     */
    public static function open(
        Views $views,
        string $url,
        ?\Closure $beforeNavigate = null,
        ?\Closure $onExternal = null,
        ?\Closure $onAnchor = null,
    ): bool {
        $url = trim($url);
        if ('' === $url) {
            return false;
        }

        // 0. Same-page anchor: #section
        if (str_starts_with($url, '#')) {
            if (null !== $onAnchor) {
                $onAnchor(substr($url, 1));

                return true;
            }

            return false;
        }

        // 1. Wiki pages: /wiki/<slug>[#anchor] or tui://wiki/<slug>[#anchor]
        $wikiTarget = self::extractWikiTarget($url);
        if (null !== $wikiTarget) {
            if (null !== $beforeNavigate) {
                $beforeNavigate();
            }
            $views->navigator()->push(new WikiPageView($views, $wikiTarget['slug'], $wikiTarget['anchor']));

            return true;
        }

        // 2. Top-level selection tabs: tui://tab/<name>[?filter=...]
        if (str_starts_with($url, 'tui://tab/')) {
            $rest = substr($url, \strlen('tui://tab/'));
            [$tabPath, $queryStr] = array_pad(explode('?', $rest, 2), 2, '');
            $tabKey = strtolower(trim($tabPath, '/'));
            if (isset(self::TAB_ALIASES[$tabKey])) {
                if (null !== $beforeNavigate) {
                    $beforeNavigate();
                }
                $nav = $views->navigator();
                while (!$nav->top() instanceof SelectionView && $nav->depth() > 1) {
                    $nav->pop();
                }
                $top = $nav->top();
                if ($top instanceof SelectionView) {
                    $top->selectTab(self::TAB_ALIASES[$tabKey]);
                    if ('' !== $queryStr) {
                        parse_str($queryStr, $params);
                        $filter = $params['filter'] ?? null;
                        $active = $top->activeChild();
                        if (\is_string($filter) && '' !== $filter && $active instanceof WikiPane) {
                            $active->filterBy($filter);
                        }
                    }

                    return true;
                }
            }
        }

        // 3. Repository view: tui://repo/<name>
        if (str_starts_with($url, 'tui://repo/')) {
            $repoName = trim(substr($url, \strlen('tui://repo/')), '/');
            if ('' !== $repoName) {
                if (null !== $beforeNavigate) {
                    $beforeNavigate();
                }
                $views->openRepo($repoName);

                return true;
            }
        }

        if (null !== $onExternal) {
            $onExternal($url);
        }

        return false;
    }

    /**
     * @return array{slug: string, anchor: ?string}|null
     */
    private static function extractWikiTarget(string $url): ?array
    {
        [$path, $anchor] = array_pad(explode('#', $url, 2), 2, null);
        $anchor = (null !== $anchor && '' !== trim($anchor)) ? trim($anchor) : null;

        if (str_starts_with($path, '/wiki/')) {
            $slug = trim(substr($path, 6), '/');

            return ['slug' => '' !== $slug ? $slug : 'home', 'anchor' => $anchor];
        }
        if ('/wiki' === $path || 'tui://wiki' === $path || 'tui://wiki/' === $path) {
            return ['slug' => 'home', 'anchor' => $anchor];
        }
        if (str_starts_with($path, 'tui://wiki/')) {
            $slug = trim(substr($path, \strlen('tui://wiki/')), '/');

            return ['slug' => '' !== $slug ? $slug : 'home', 'anchor' => $anchor];
        }

        return null;
    }
}
