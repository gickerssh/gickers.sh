<?php

declare(strict_types=1);

namespace App\Wiki\Application;

/**
 * Manifest and loader for default wiki documentation pages stored under templates/wiki/.
 */
final class DefaultWikiPages
{
    /**
     * @var list<array{slug: string, title: string, category: string, position: int}>
     */
    private const PAGES = [
        [
            'slug' => 'home',
            'title' => 'Server Documentation & Knowledge Base',
            'category' => 'Overview',
            'position' => 0,
        ],
        [
            'slug' => 'signup',
            'title' => 'Self-Service SSH Signup & Account Registration',
            'category' => 'Signup',
            'position' => 10,
        ],
        [
            'slug' => 'ssh-keys',
            'title' => 'SSH Keys & Permanent Agent Storage (ssh-add & Keychain)',
            'category' => 'Login',
            'position' => 20,
        ],
        [
            'slug' => 'web-login',
            'title' => 'Passwordless Web Login & Personal Access Tokens',
            'category' => 'Login',
            'position' => 21,
        ],
        [
            'slug' => 'repo-management',
            'title' => 'Git Repositories: Creation, Fork, Mirror & Inspection',
            'category' => 'Repo',
            'position' => 30,
        ],
        [
            'slug' => 'branch-governance',
            'title' => 'Branches, Tags, Protections, Signatures & Webhooks',
            'category' => 'Repo',
            'position' => 35,
        ],
        [
            'slug' => 'webhooks',
            'title' => 'Repository Webhooks & Integrations (Packagist, CI/CD)',
            'category' => 'Repo',
            'position' => 36,
        ],
        [
            'slug' => 'deploy-guide',
            'title' => 'Container Deployment Engine & Custom Domains',
            'category' => 'Deploy',
            'position' => 40,
        ],
        [
            'slug' => 'collaboration',
            'title' => 'Collaboration, Permissions & Key Governance',
            'category' => 'Collab',
            'position' => 50,
        ],
        [
            'slug' => 'server-admin',
            'title' => 'Server Installation, Settings, Users & Wiki Administration',
            'category' => 'Admin',
            'position' => 60,
        ],
        [
            'slug' => 'workflows-pipes',
            'title' => 'CLI Workflows, Pipes, APIs & Automations',
            'category' => 'Workflows',
            'position' => 70,
        ],
    ];

    /**
     * @return list<array{slug: string, title: string, category: string, position: int, content: string}>
     */
    public static function all(): array
    {
        $pages = [];
        foreach (self::PAGES as $page) {
            $pages[] = [
                'slug' => $page['slug'],
                'title' => $page['title'],
                'category' => $page['category'],
                'position' => $page['position'],
                'content' => self::loadMarkdown($page['slug']),
            ];
        }

        return $pages;
    }

    /**
     * Lightweight title/category metadata index keyed by slug for linking
     * commands in CLI, TUI, and Web docs without extra database queries.
     *
     * @return array<string, array{title: string, category: string}>
     */
    public static function metadata(): array
    {
        $map = [];
        foreach (self::PAGES as $page) {
            $map[$page['slug']] = [
                'title' => $page['title'],
                'category' => $page['category'],
            ];
        }

        return $map;
    }

    private static function loadMarkdown(string $slug): string
    {
        $path = \dirname(__DIR__, 3) . '/templates/wiki/' . $slug . '.md.twig';
        $content = file_get_contents($path);
        if (false === $content) {
            throw new \RuntimeException(sprintf('Failed to load default wiki page: %s', $path));
        }

        return rtrim($content, "\r\n");
    }
}
