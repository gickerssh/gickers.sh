<?php

declare(strict_types=1);

namespace App\UI\Http\Controller;

use App\Access\Application\ServerPolicy;
use App\Identity\Domain\Model\User;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\Repo\Domain\RepoStore;
use App\Shared\Infrastructure\Config\HostResolver;
use App\Shared\Infrastructure\Config\ServerSettings;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `GET /`: landing and onboarding page for gickers.sh.
 * Highlights SSH onboarding commands (`ssh gickers.sh`, `ssh gickers.sh signup`),
 * interactive TUI usage, web magic link authentication, and prominent links to documentation and repositories.
 */
final readonly class HomeController
{
    public function __construct(
        private RepoStore $repoStore,
        private ServerSettings $settings,
        private Security $security,
        private \Twig\Environment $twig,
        private ServerPolicy $serverPolicy,
        private ?HostResolver $hostResolver = null,
    ) {}

    #[Route('/', methods: ['GET'])]
    public function __invoke(?Request $request = null): Response
    {
        $user = $this->domainUser();
        $resolver = $this->hostResolver ?? new HostResolver($this->settings);
        $host = $resolver->resolveHost($request);
        $sshPrefix = $resolver->sshPrefix($request);
        $sshSignupCommand = $sshPrefix . ' signup | bash';
        $sshSignupIexCommand = $sshPrefix . ' signup | iex';
        $port = $resolver->resolvePort();
        $portOpt = null !== $port ? " -p {$port}" : '';
        $sshUserExample = "ssh{$portOpt} <username>@{$host}";
        $sshSignupUserExample = "ssh{$portOpt} <username>@{$host} signup | bash";

        $html = $this->twig->render('home.html.twig', [
            'serverName' => $this->settings->name ?: $host,
            'currentUsername' => $user?->username(),
            'sshPrefix' => $sshPrefix,
            'sshSignupCommand' => $sshSignupCommand,
            'sshSignupIexCommand' => $sshSignupIexCommand,
            'sshUserExample' => $sshUserExample,
            'sshSignupUserExample' => $sshSignupUserExample,
            'publicRepositoriesCount' => $this->publicRepositoriesCount(),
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
     * Counts all public (non-private, non-hidden) repositories.
     */
    private function publicRepositoriesCount(): int
    {
        if (null === $this->domainUser() && !$this->serverPolicy->anonAccess()->canRead()) {
            return 0;
        }

        $count = 0;
        foreach ($this->repoStore->all() as $repo) {
            if (!$repo->isPrivate() && !$repo->isHidden()) {
                ++$count;
            }
        }

        return $count;
    }

    private function domainUser(): ?User
    {
        $securityUser = $this->security->getUser();

        return $securityUser instanceof SecurityUser ? $securityUser->user() : null;
    }
}
