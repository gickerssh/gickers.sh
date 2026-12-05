<?php

declare(strict_types=1);

namespace App\Wiki\Application;

use App\Access\Application\AccessGuard;
use App\Identity\Domain\Model\User;
use App\Shared\Domain\Exception\InvalidInput;
use App\Wiki\Domain\Model\WikiPage;
use App\Wiki\Domain\WikiSlug;
use App\Wiki\Domain\WikiStore;
use Psr\Clock\ClockInterface;

final readonly class SaveWikiPage
{
    public function __construct(
        private WikiStore $wikiStore,
        private AccessGuard $accessGuard,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param string|list<string>|null $category
     */
    public function __invoke(
        ?User $actor,
        WikiSlug|string $slug,
        ?string $title,
        ?string $content = null,
        string|array|null $category = null,
        ?int $position = null,
    ): WikiPage {
        $this->accessGuard->assertServerAdmin($actor);

        $slugObj = $slug instanceof WikiSlug ? $slug : WikiSlug::fromInput($slug);
        $existing = $this->wikiStore->bySlug($slugObj);

        $resolvedContent = null !== $content && '' !== trim($content)
            ? $content
            : $existing?->content();

        if (null === $resolvedContent || '' === trim($resolvedContent)) {
            throw new InvalidInput('wiki page content cannot be empty.');
        }

        $resolvedTitle = null !== $title && '' !== trim($title)
            ? trim($title)
            : ($existing?->title() ?? self::extractTitleOrDefault($resolvedContent, $slugObj->value));

        if (mb_strlen($resolvedTitle) > 255) {
            throw new InvalidInput('wiki page title cannot exceed 255 characters');
        }

        $resolvedCategories = self::resolveCategories($category, $existing);
        foreach ($resolvedCategories as $cat) {
            if (mb_strlen($cat) > 128) {
                throw new InvalidInput('wiki category cannot exceed 128 characters');
            }
        }

        $resolvedPosition = $position ?? ($existing?->position() ?? 0);
        $now = $this->clock->now();

        if (null !== $existing) {
            $existing->update(
                title: $resolvedTitle,
                content: $resolvedContent,
                category: $resolvedCategories[0],
                position: $resolvedPosition,
                author: $actor,
                now: $now,
                categories: $resolvedCategories,
            );
            $this->wikiStore->save($existing);

            return $existing;
        }

        $page = new WikiPage(
            slug: $slugObj,
            title: $resolvedTitle,
            content: $resolvedContent,
            category: $resolvedCategories[0],
            position: $resolvedPosition,
            author: $actor,
            createdAt: $now,
            categories: $resolvedCategories,
        );
        $this->wikiStore->save($page);

        return $page;
    }

    /**
     * Resolves categories from string or list input, supporting comma-separated values
     * as well as `+Cat` / `-Cat` incremental modifiers on existing pages.
     *
     * @param string|list<string>|null $category
     *
     * @return list<string>
     */
    private static function resolveCategories(string|array|null $category, ?WikiPage $existing): array
    {
        $rawList = null === $category ? [] : (\is_array($category) ? $category : [$category]);
        $tokens = [];
        foreach ($rawList as $entry) {
            $cleanedEntry = str_starts_with($entry, '=') ? substr($entry, 1) : $entry;
            foreach (explode(',', $cleanedEntry) as $part) {
                $trimmed = trim($part);
                if ('' !== $trimmed) {
                    $tokens[] = $trimmed;
                }
            }
        }

        if ([] === $tokens) {
            return $existing?->categories() ?? ['General'];
        }

        $hasPlain = false;
        foreach ($tokens as $token) {
            if (!str_starts_with($token, '+') && !str_starts_with($token, '-')) {
                $hasPlain = true;
                break;
            }
        }

        // Start from existing categories if only +/- modifiers were given; otherwise replace.
        $current = $hasPlain ? [] : ($existing?->categories() ?? []);
        $map = [];
        foreach ($current as $cat) {
            $map[mb_strtolower($cat)] = $cat;
        }

        foreach ($tokens as $token) {
            if (str_starts_with($token, '+')) {
                $name = trim(substr($token, 1));
                if ('' !== $name) {
                    $key = mb_strtolower($name);
                    $map[$key] ??= $name;
                }
                continue;
            }

            if (str_starts_with($token, '-')) {
                $name = trim(substr($token, 1));
                if ('' !== $name) {
                    unset($map[mb_strtolower($name)]);
                }
                continue;
            }

            $key = mb_strtolower($token);
            $map[$key] ??= $token;
        }

        $resolved = array_values($map);

        return [] !== $resolved ? $resolved : ['General'];
    }

    private static function extractTitleOrDefault(string $content, string $slug): string
    {
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $trimmed = trim($line);
            if (1 === preg_match('/^#\s+(.+)$/', $trimmed, $m)) {
                return trim($m[1]);
            }
        }

        $base = basename($slug);

        return ucwords(str_replace(['-', '_', '.'], ' ', $base));
    }
}
