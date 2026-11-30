<?php

declare(strict_types=1);

namespace App\Wiki\Infrastructure\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Twig extension providing custom helpers and filters for Wiki and technical documentation.
 */
final class WikiContextExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('wiki_ssh_cmd', [$this, 'sshCommand']),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('clean_host', [$this, 'cleanHost']),
        ];
    }

    public function sshCommand(string $host, ?int $port = null, ?string $user = null): string
    {
        $portOpt = (null !== $port && 22 !== $port) ? " -p {$port}" : '';
        $userOpt = (null !== $user && '' !== trim($user)) ? trim($user) . '@' : '';

        return "ssh{$portOpt} {$userOpt}{$host}";
    }

    public function cleanHost(string $host): string
    {
        $host = trim($host);

        return '' !== $host ? $host : 'gickers.sh';
    }
}
