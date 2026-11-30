<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Config;

use Symfony\Component\HttpFoundation\Request;

final readonly class HostResolver
{
    public function __construct(
        private ServerSettings $settings,
        private string $appDomain = '',
        private int $sshPort = 0,
    ) {
    }

    /**
     * Resolves the effective public host (FQDN, dynamic domain, or hostname).
     *
     * Precedence:
     * 1. Active HTTP Request Host header (if not loopback localhost/127.0.0.1 and not default placeholders).
     *    This ensures that when an app runs on a VPS with dynamic DNS/domain, web visitors immediately
     *    see instructions for the domain they are currently visiting.
     * 2. APP_DOMAIN parameter (if set and not a placeholder).
     * 3. Configured SSH Public URL (if host is not loopback or default placeholder).
     * 4. Configured HTTP Public URL (if host is not loopback or default placeholder).
     * 5. Server name (if formatted as a FQDN and not a placeholder).
     * 6. Fallback: Request host (even if localhost) or APP_DOMAIN or 'gickers.sh'.
     */
    public function resolveHost(?Request $request = null): string
    {
        // 1. Prefer HTTP Request Host header if valid external domain (dynamic VPS domain)
        if (null !== $request) {
            $reqHost = trim($request->getHost());
            if ($this->isExternalDomain($reqHost)) {
                return $reqHost;
            }
        }

        // 2. Check injected appDomain
        $appDomain = trim($this->appDomain);
        if ($this->isExternalDomain($appDomain)) {
            return $appDomain;
        }

        // 3. Check sshPublicUrl (if not placeholder)
        $sshHost = $this->extractHost($this->settings->sshPublicUrl);
        if ('' !== $sshHost && 'gickers.sh' !== strtolower($sshHost)) {
            return $sshHost;
        }

        // 4. Check httpPublicUrl (if not placeholder)
        $httpHost = $this->extractHost($this->settings->httpPublicUrl);
        if ('' !== $httpHost && 'gickers.sh' !== strtolower($httpHost)) {
            return $httpHost;
        }

        // 5. Server Name if FQDN and not placeholder
        $name = strtolower(trim($this->settings->name));
        if (str_contains($name, '.') && !str_contains($name, ' ') && 'gickers.sh' !== $name) {
            return $name;
        }

        // 6. If request has a host (even localhost/127.0.0.1), use it
        if (null !== $request && '' !== trim($request->getHost()) && 'gickers.sh' !== strtolower(trim($request->getHost()))) {
            return trim($request->getHost());
        }

        if ('' !== $sshHost) {
            return $sshHost;
        }

        return 'gickers.sh';
    }

    public function resolvePort(): ?int
    {
        $raw = trim($this->settings->sshPublicUrl);
        if ('' !== $raw) {
            $url = str_contains($raw, '://') ? $raw : 'ssh://' . $raw;
            $parsed = parse_url($url);
            if (false !== $parsed && isset($parsed['port']) && 22 !== (int) $parsed['port']) {
                return (int) $parsed['port'];
            }
        }

        if ($this->sshPort > 0 && 22 !== $this->sshPort) {
            return $this->sshPort;
        }

        return null;
    }

    public function sshPrefix(?Request $request = null): string
    {
        $host = $this->resolveHost($request);
        $port = $this->resolvePort();
        $user = null;

        $raw = trim($this->settings->sshPublicUrl);
        if ('' !== $raw) {
            $url = str_contains($raw, '://') ? $raw : 'ssh://' . $raw;
            $parsed = parse_url($url);
            if (false !== $parsed && isset($parsed['user']) && '' !== trim($parsed['user'])) {
                $user = trim($parsed['user']);
            }
        }

        $target = null !== $user && '' !== $user ? "{$user}@{$host}" : $host;

        return null !== $port ? "ssh -p {$port} {$target}" : "ssh {$target}";
    }

    public function cloneUrl(string $repoName, ?Request $request = null): string
    {
        $host = $this->resolveHost($request);
        $port = $this->resolvePort();
        $user = null;

        $raw = trim($this->settings->sshPublicUrl);
        if ('' !== $raw) {
            $url = str_contains($raw, '://') ? $raw : 'ssh://' . $raw;
            $parsed = parse_url($url);
            if (false !== $parsed && isset($parsed['user']) && '' !== trim($parsed['user'])) {
                $user = trim($parsed['user']);
            }
        }

        $cleanRepo = ltrim($repoName, '/');
        $userPrefix = null !== $user && '' !== $user ? "{$user}@" : '';
        $portSuffix = null !== $port ? ":{$port}" : '';

        return "ssh://{$userPrefix}{$host}{$portSuffix}/{$cleanRepo}.git";
    }

    private function isExternalDomain(string $host): bool
    {
        if ('' === $host) {
            return false;
        }

        $lower = strtolower($host);

        return 'localhost' !== $lower
            && '127.0.0.1' !== $lower
            && '::1' !== $lower
            && 'gickers.sh' !== $lower;
    }

    private function extractHost(string $url): string
    {
        $raw = trim($url);
        if ('' === $raw) {
            return '';
        }

        $full = str_contains($raw, '://') ? $raw : 'ssh://' . $raw;
        $parsed = parse_url($full);

        return false !== $parsed && isset($parsed['host']) ? trim($parsed['host']) : '';
    }
}
