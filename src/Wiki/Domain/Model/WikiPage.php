<?php

declare(strict_types=1);

namespace App\Wiki\Domain\Model;

use App\Identity\Domain\Model\User;
use App\Wiki\Domain\WikiSlug;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'wiki_pages')]
#[ORM\UniqueConstraint(name: 'UNIQ_WP_SLUG', columns: ['slug'])]
#[ORM\Index(name: 'IDX_WP_CAT_POS', columns: ['category', 'position'])]
class WikiPage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 128, unique: true)]
    private string $slug;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(length: 128)]
    private string $category;

    /** @var list<string> */
    #[ORM\Column(type: 'json', options: ['default' => '[]'])]
    private array $categories = [];

    public function __construct(
        WikiSlug $slug,
        #[ORM\Column(length: 255)]
        private string $title,
        #[ORM\Column(type: 'text')]
        private string $content,
        string $category,
        #[ORM\Column]
        private int $position,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'author_id', nullable: true, onDelete: 'SET NULL')]
        private ?User $author,
        #[ORM\Column]
        private \DateTimeImmutable $createdAt,
        array $categories = [],
    ) {
        $this->slug = $slug->value;
        $this->updatedAt = $createdAt;
        $normalized = self::normalizeCategories([] !== $categories ? $categories : [$category]);
        $this->category = $normalized[0];
        $this->categories = $normalized;
    }

    public function id(): int
    {
        return $this->id ?? throw new \LogicException('WikiPage is not persisted yet.');
    }

    public function slug(): WikiSlug
    {
        return new WikiSlug($this->slug);
    }

    public function slugString(): string
    {
        return $this->slug;
    }

    public function title(): string
    {
        return $this->title;
    }

    public function content(): string
    {
        return $this->content;
    }

    public function category(): string
    {
        return $this->categories()[0];
    }

    /**
     * @return list<string>
     */
    public function categories(): array
    {
        if ([] === $this->categories) {
            return [$this->category];
        }

        return self::normalizeCategories($this->categories);
    }

    public function hasCategory(string $category): bool
    {
        $needle = mb_strtolower(trim($category));
        if ('' === $needle) {
            return false;
        }

        foreach ($this->categories() as $cat) {
            if (mb_strtolower($cat) === $needle) {
                return true;
            }
        }

        return false;
    }

    public function position(): int
    {
        return $this->position;
    }

    public function author(): ?User
    {
        return $this->author;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @param list<string>|null $categories
     */
    public function update(
        string $title,
        string $content,
        string $category,
        int $position,
        ?User $author,
        \DateTimeImmutable $now,
        ?array $categories = null,
    ): void {
        $this->title = $title;
        $this->content = $content;
        $normalized = self::normalizeCategories(null !== $categories && [] !== $categories ? $categories : [$category]);
        $this->category = $normalized[0];
        $this->categories = $normalized;
        $this->position = $position;
        $this->author = $author;
        $this->updatedAt = $now;
    }

    /**
     * @param array<array-key, mixed> $raw
     *
     * @return list<string>
     */
    private static function normalizeCategories(array $raw): array
    {
        $result = [];
        $seen = [];
        foreach ($raw as $item) {
            if (!\is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ('' === $trimmed) {
                continue;
            }
            $key = mb_strtolower($trimmed);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = $trimmed;
        }

        return [] !== $result ? $result : ['General'];
    }
}
