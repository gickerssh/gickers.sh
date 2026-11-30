<?php

declare(strict_types=1);

namespace App\UI\Http\Controller;

use App\Access\Application\ServerPolicy;
use App\Identity\Domain\Model\User;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\Shared\Domain\Exception\AccessDenied;
use App\Shared\Infrastructure\Config\ServerSettings;
use App\UI\Ssh\Help\CommandDocumentationRegistry;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `GET /docs` and `GET /help`: Interactive Web CLI documentation.
 * Centralizes all command specifications, synopsis, arguments, flags,
 * and copyable commands for browser users.
 */
final readonly class DocController
{
    public function __construct(
        private CommandDocumentationRegistry $docRegistry,
        private ServerSettings $settings,
        private Security $security,
        private \Twig\Environment $twig,
        private ServerPolicy $serverPolicy,
    ) {}

    #[Route('/docs', name: 'app_docs_index', methods: ['GET'], priority: 20)]
    #[Route('/help', methods: ['GET'], priority: 20)]
    public function __invoke(Request $request): Response
    {
        $user = $this->domainUser();
        if (null === $user && !$this->serverPolicy->anonAccess()->canRead()) {
            throw new AccessDenied('unauthorized');
        }

        $isAdmin = $user?->isAdmin() ?? false;
        $host = $this->resolveHost($request);
        $sshPrefix = $this->sshPrefix($request);

        $commands = $this->docRegistry->allCommands($isAdmin, $sshPrefix);

        $html = $this->twig->render('docs/index.html.twig', [
            'serverName' => $this->settings->name ?: $host,
            'currentUsername' => $user?->username(),
            'isAdmin' => $isAdmin,
            'sshPrefix' => $sshPrefix,
            'commands' => $commands,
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

    #[Route('/docs/{path}', name: 'app_docs_show', requirements: ['path' => '.+'], methods: ['GET'], priority: 20)]
    #[Route('/help/{path}', requirements: ['path' => '.+'], methods: ['GET'], priority: 20)]
    public function show(Request $request, string $path): Response
    {
        $user = $this->domainUser();
        if (null === $user && !$this->serverPolicy->anonAccess()->canRead()) {
            throw new AccessDenied('unauthorized');
        }

        $isAdmin = $user?->isAdmin() ?? false;
        $host = $this->resolveHost($request);
        $sshPrefix = $this->sshPrefix($request);

        $cmd = $this->docRegistry->findCommand($path, $isAdmin, $sshPrefix);
        if (null === $cmd) {
            throw new NotFoundHttpException(sprintf('Command "%s" not found.', $path));
        }

        $html = $this->twig->render('docs/command.html.twig', [
            'serverName' => $this->settings->name ?: $host,
            'currentUsername' => $user?->username(),
            'isAdmin' => $isAdmin,
            'sshPrefix' => $sshPrefix,
            'cmd' => $cmd,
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

    private function domainUser(): ?User
    {
        $securityUser = $this->security->getUser();

        return $securityUser instanceof SecurityUser ? $securityUser->user() : null;
    }

    private function resolveHost(?Request $request = null): string
    {
        $raw = trim($this->settings->sshPublicUrl);
        if ('' !== $raw) {
            $url = str_contains($raw, '://') ? $raw : 'ssh://' . $raw;
            $parsed = parse_url($url);
            if (false !== $parsed && isset($parsed['host']) && '' !== trim($parsed['host'])) {
                $host = trim($parsed['host']);
                if ('localhost' !== $host && '127.0.0.1' !== $host) {
                    return $host;
                }
            }
        }

        $rawHttp = trim($this->settings->httpPublicUrl);
        if ('' !== $rawHttp) {
            $parsed = parse_url($rawHttp);
            if (false !== $parsed && isset($parsed['host']) && '' !== trim($parsed['host'])) {
                $host = trim($parsed['host']);
                if ('localhost' !== $host && '127.0.0.1' !== $host) {
                    return $host;
                }
            }
        }

        if (null !== $request) {
            $reqHost = $request->getHost();
            if ('' !== $reqHost && 'localhost' !== $reqHost && '127.0.0.1' !== $reqHost) {
                return $reqHost;
            }
        }

        $name = strtolower(trim($this->settings->name));
        if (str_contains($name, '.') && !str_contains($name, ' ')) {
            return $name;
        }

        if (null !== $request && '' !== $request->getHost()) {
            return $request->getHost();
        }

        return 'codes.sh';
    }

    private function sshPrefix(?Request $request = null): string
    {
        $host = $this->resolveHost($request);
        $port = null;
        $user = null;

        $raw = trim($this->settings->sshPublicUrl);
        if ('' !== $raw) {
            $url = str_contains($raw, '://') ? $raw : 'ssh://' . $raw;
            $parsed = parse_url($url);
            if (false !== $parsed) {
                if (isset($parsed['port']) && 22 !== (int) $parsed['port']) {
                    $port = (int) $parsed['port'];
                }
                if (isset($parsed['user']) && '' !== trim($parsed['user'])) {
                    $user = trim($parsed['user']);
                }
            }
        }

        $target = null !== $user && '' !== $user ? "{$user}@{$host}" : $host;

        return null !== $port ? "ssh -p {$port} {$target}" : "ssh {$target}";
    }
}
