<?php

declare(strict_types=1);

namespace App\Repo\Application;

use App\Identity\Domain\Model\User;
use App\Repo\Domain\RepoName;
use App\Shared\Domain\Exception\AccessDenied;

/**
 * Enforces repository namespace isolation:
 * - Dot-prefixed repository names or segments (e.g. `.soft-serve`) are reserved for server admins.
 * - Server admins may claim dot-prefixed names, root-level names without `/`, or names under `<username>/...`.
 * - Non-admin users must create, import, fork, and rename repositories strictly under `<username>/...`.
 */
final readonly class RepoNamespacePolicy
{
    public function assertCanClaimName(User $actor, RepoName $name): void
    {
        $prefix = $actor->username().'/';
        $inOwnNamespace = str_starts_with(strtolower($name->value), $prefix)
            && \strlen($name->value) > \strlen($prefix);

        if ($actor->isAdmin()) {
            $isDotPrefixed = str_starts_with($name->value, '.');
            $isRootLevel = !str_contains($name->value, '/');
            if ($isDotPrefixed || $isRootLevel || $inOwnNamespace) {
                return;
            }

            throw new AccessDenied(sprintf(
                'admin repository name must be root-level, dot-prefixed, or under your namespace "%s/..."',
                $actor->username(),
            ));
        }

        foreach (explode('/', $name->value) as $segment) {
            if (str_starts_with($segment, '.')) {
                throw new AccessDenied('repository names starting with "." are reserved for server administrators');
            }
        }

        if (!$inOwnNamespace) {
            throw new AccessDenied(sprintf('repository name must be under your namespace "%s/..."', $actor->username()));
        }
    }
}
