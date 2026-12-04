<?php

declare(strict_types=1);

namespace App\Wiki\Application\Query;

use App\Wiki\Application\DefaultWikiPages;
use App\Wiki\Domain\Model\WikiPage;
use App\Wiki\Domain\WikiSlug;
use App\Wiki\Domain\WikiStore;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class WikiQuery
{
    public function __construct(
        private WikiStore $wikiStore,
        #[Autowire('%kernel.environment%')]
        private string $appEnv = 'prod',
    ) {
    }

    /**
     * @return list<WikiPage>
     */
    public function all(?string $category = null): array
    {
        $pages = $this->mergedPages();
        if (null === $category || '' === trim($category)) {
            return $pages;
        }

        $needle = strtolower(trim($category));

        return array_values(array_filter(
            $pages,
            static fn (WikiPage $p): bool => strtolower($p->category()) === $needle,
        ));
    }

    public function find(WikiSlug|string $slug): ?WikiPage
    {
        $slugObj = $slug instanceof WikiSlug ? $slug : WikiSlug::fromInput($slug);
        $defaults = $this->defaultPagesBySlug();

        if ('dev' === $this->appEnv && isset($defaults[$slugObj->value])) {
            return $defaults[$slugObj->value];
        }

        return $this->wikiStore->bySlug($slugObj) ?? ($defaults[$slugObj->value] ?? null);
    }

    /**
     * Groups all wiki pages by category while preserving order.
     *
     * @return array<string, list<WikiPage>>
     */
    public function groupedByCategory(): array
    {
        $groups = [];
        foreach ($this->all() as $page) {
            $groups[$page->category()][] = $page;
        }

        return $groups;
    }

    /**
     * Searches wiki pages across title, slug, category, and content, returning
     * matched pages with a brief context snippet.
     *
     * @return list<array{page: WikiPage, snippet: string}>
     */
    public function search(string $query): array
    {
        $q = trim($query);
        if ('' === $q) {
            return [];
        }

        $lowerQ = mb_strtolower($q);
        $results = [];

        foreach ($this->all() as $page) {
            $inTitle = str_contains(mb_strtolower($page->title()), $lowerQ);
            $inSlug = str_contains(mb_strtolower($page->slugString()), $lowerQ);
            $inCat = str_contains(mb_strtolower($page->category()), $lowerQ);
            $inContent = str_contains(mb_strtolower($page->content()), $lowerQ);

            if (!$inTitle && !$inSlug && !$inCat && !$inContent) {
                continue;
            }

            $results[] = [
                'page' => $page,
                'snippet' => self::extractSnippet($page->content(), $lowerQ),
            ];
        }

        return $results;
    }

    private static function extractSnippet(string $content, string $lowerQuery): string
    {
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $trimmed = trim($line);
            if ('' !== $trimmed && str_contains(mb_strtolower($trimmed), $lowerQuery)) {
                return mb_strlen($trimmed) > 120 ? mb_substr($trimmed, 0, 117).'...' : $trimmed;
            }
        }

        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $trimmed = trim(ltrim($line, '#*>- '));
            if ('' !== $trimmed) {
                return mb_strlen($trimmed) > 120 ? mb_substr($trimmed, 0, 117).'...' : $trimmed;
            }
        }

        return '';
    }

    /**
     * @return list<WikiPage>
     */
    private function mergedPages(): array
    {
        $bySlug = [];
        foreach ($this->defaultPagesBySlug() as $slug => $page) {
            $bySlug[$slug] = $page;
        }

        foreach ($this->wikiStore->all() as $page) {
            $slug = $page->slugString();
            if ('dev' === $this->appEnv && isset($bySlug[$slug])) {
                continue;
            }
            $bySlug[$slug] = $page;
        }

        $pages = array_values($bySlug);
        usort(
            $pages,
            static fn (WikiPage $a, WikiPage $b): int => $a->position() <=> $b->position() ?: strcmp($a->title(), $b->title()),
        );

        return $pages;
    }

    /**
     * @return array<string, WikiPage>
     */
    private function defaultPagesBySlug(): array
    {
        $now = new \DateTimeImmutable();
        $pages = [];
        foreach (DefaultWikiPages::all() as $seed) {
            $pages[$seed['slug']] = new WikiPage(
                slug: new WikiSlug($seed['slug']),
                title: $seed['title'],
                content: $seed['content'],
                category: $seed['category'],
                position: $seed['position'],
                author: null,
                createdAt: $now,
            );
        }

        return $pages;
    }
}
