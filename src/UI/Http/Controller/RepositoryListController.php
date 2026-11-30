<?php

declare(strict_types=1);

namespace App\UI\Http\Controller;

use App\Access\Application\ServerPolicy;
use App\Identity\Domain\Model\User;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\Repo\Domain\RepoStore;
use App\Shared\Domain\Exception\AccessDenied;
use App\Shared\Infrastructure\Config\HostResolver;
use App\Shared\Infrastructure\Config\ServerSettings;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public repositories page: `GET /repos` (and `GET /repositories`) lists all public
 * repositories hosted on this server.
 */
final readonly class RepositoryListController
{
    public function __construct(
        private RepoStore $repoStore,
        private ServerSettings $settings,
        private Security $security,
        private \Twig\Environment $twig,
        private ServerPolicy $serverPolicy,
        private ?HostResolver $hostResolver = null,
    ) {}

    #[Route('/repos', name: 'public_repositories', methods: ['GET'])]
    #[Route('/repositories', name: 'public_repositories_alias', methods: ['GET'])]
    public function __invoke(?Request $request = null): Response
    {
        $user = $this->domainUser();
        if (null === $user && !$this->serverPolicy->anonAccess()->canRead()) {
            throw new AccessDenied('unauthorized');
        }

        $resolver = $this->hostResolver ?? new HostResolver($this->settings);
        $host = $resolver->resolveHost($request);
        $sshPrefix = $resolver->sshPrefix($request);

        $html = $this->twig->render('repositories.html.twig', [
            'serverName' => $this->settings->name ?: $host,
            'currentUsername' => $user?->username(),
            'sshPrefix' => $sshPrefix,
            'repositories' => $this->publicRepositories(),
        ]);

        return new Response(
            $html,
            Response::HTTP_OK,
            [
                'Content-Type' => 'text/html; charset=utf-8',
                'Content-Security-Policy' => "default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; img-src 'self' data:; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    /**
     * Public repositories (non-private, non-hidden) sorted by name.
     *
     * @return list<array{name: string, description: string, owner: string}>
     */
    private function publicRepositories(): array
    {
        $items = [];
        foreach ($this->repoStore->all() as $repo) {
            if ($repo->isPrivate() || $repo->isHidden()) {
                continue;
            }
            $items[] = [
                'name' => $repo->nameString(),
                'description' => $repo->description(),
                'owner' => $repo->owner()->username(),
            ];
        }

        usort($items, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $items;
    }

    private function domainUser(): ?User
    {
        $securityUser = $this->security->getUser();

        return $securityUser instanceof SecurityUser ? $securityUser->user() : null;
    }
}
