<?php

declare(strict_types=1);

namespace App\UI\Tui;

use App\UI\Tui\View\Selection\SelectionView;
use App\UI\Tui\View\Selection\WikiPageView;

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
     */
    public static function open(
        Views $views,
        string $url,
        ?\Closure $beforeNavigate = null,
        ?\Closure $onExternal = null,
    ): bool {
        $url = trim($url);
        if ('' === $url) {
            return false;
        }

        // 1. Wiki pages: /wiki/<slug> or tui://wiki/<slug>
        $wikiSlug = self::extractWikiSlug($url);
        if (null !== $wikiSlug) {
            if (null !== $beforeNavigate) {
                $beforeNavigate();
            }
            $views->navigator()->push(new WikiPageView($views, $wikiSlug));

            return true;
        }

        // 2. Top-level selection tabs: tui://tab/<name>
        if (str_starts_with($url, 'tui://tab/')) {
            $tabKey = strtolower(trim(substr($url, \strlen('tui://tab/')), '/'));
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

    private static function extractWikiSlug(string $url): ?string
    {
        if (str_starts_with($url, '/wiki/')) {
            $slug = trim(substr($url, 6), '/');

            return '' !== $slug ? $slug : 'home';
        }
        if ('/wiki' === $url || 'tui://wiki' === $url || 'tui://wiki/' === $url) {
            return 'home';
        }
        if (str_starts_with($url, 'tui://wiki/')) {
            $slug = trim(substr($url, \strlen('tui://wiki/')), '/');

            return '' !== $slug ? $slug : 'home';
        }

        return null;
    }
}
