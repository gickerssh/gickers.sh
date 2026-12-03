<?php

declare(strict_types=1);

namespace App\Wiki\Application;

use App\Wiki\Infrastructure\Twig\SandboxedMarkdownTwigRenderer;

final class WikiContentInterpolator
{
    private readonly SandboxedMarkdownTwigRenderer $twigRenderer;

    public function __construct(?SandboxedMarkdownTwigRenderer $twigRenderer = null)
    {
        $this->twigRenderer = $twigRenderer ?? new SandboxedMarkdownTwigRenderer();
    }

    /**
     * Interpolates wiki Markdown content so that:
     * 1. Dynamic Twig variables like `{{ username }}`, `{{ username|default('alice') }}`,
     *    `{{ host }}`, `{{ ssh }}`, `{{ http }}`, `{{ app }}`, `{{ server_name }}` are resolved
     *    via the sandboxed Twig engine.
     * 2. Placeholders like `{ssh}`, `{host}`, `{http}`, `{username}`, `{ssh-base}` are resolved.
     * 3. Any signup command examples that were missing the required pipe (`| bash` / `| iex`)
     *    are corrected with `| bash`.
     *
     * Note: Does NOT blanket-replace the application name `gickers.sh` in text or prose.
     * Dynamic host/domain interpolation is strictly driven by explicit variables (`{{ host }}`, `{{ ssh }}`).
     */
    public function interpolate(
        string $content,
        string $host,
        string $sshPrefix,
        ?int $port = null,
        ?string $username = null,
        ?string $serverName = null,
    ): string {
        $cleanHost = trim($host);
        if ('' === $cleanHost) {
            $cleanHost = 'gickers.sh';
        }

        $cleanSshPrefix = trim($sshPrefix);
        if ('' === $cleanSshPrefix) {
            $cleanSshPrefix = 'ssh ' . $cleanHost;
        }

        $cleanHttpPrefix = 'https://' . $cleanHost;
        $cleanServerName = (null !== $serverName && '' !== trim($serverName)) ? trim($serverName) : $cleanHost;

        // Derive base SSH prefix without user (e.g. `ssh -p 2222 host` or `ssh host`)
        if (1 === preg_match('/^(.*?\bssh(?:\s+-[a-zA-Z0-9]+(?:\s+[^\s]+)?)*)\s+(?:([^@\s]+)@)?([^\s]+)$/', $cleanSshPrefix, $m)) {
            $cleanSshBase = $m[1] . ' ' . $m[3];
        } else {
            $cleanSshBase = $cleanSshPrefix;
        }

        $activeUser = (null !== $username && '' !== trim($username)) ? trim($username) : null;

        // Backward compatibility: resolve {{ ssh:user }} or {ssh:user}
        $content = (string) preg_replace_callback('/\{\{\s*ssh:([^\}\s]+)\s*\}\}/', static function (array $m) use ($cleanHost, $port): string {
            $user = $m[1];
            $portOpt = (null !== $port && 22 !== $port) ? " -p {$port}" : '';

            return "ssh{$portOpt} {$user}@{$cleanHost}";
        }, $content);

        // Pre-handle anonymous username in Twig expressions so {{ username }} outputs 'username'
        // while {{ username|default('alice') }} evaluates to 'alice'
        if (null === $activeUser) {
            $twigUsernamePattern = '/\{\{\s*(username|user)(?:\s*\|\s*default\(\s*(?:([\'"])(.*?)\2|([^)\'"]*))\s*\))?\s*\}\}/';
            $content = (string) preg_replace_callback($twigUsernamePattern, static function (array $m): string {
                $hasFilter = (isset($m[2]) && '' !== $m[2]) || isset($m[4]);
                if ($hasFilter) {
                    return (isset($m[2]) && isset($m[3])) ? $m[3] : (isset($m[4]) ? trim($m[4]) : '');
                }

                return 'username';
            }, $content);
        }

        $cleanSshT = preg_replace('/\bssh\b/', 'ssh -t', $cleanSshPrefix, 1) ?? $cleanSshPrefix;

        // 1. Evaluate through Sandboxed Twig renderer
        $twigContext = [
            'host' => $cleanHost,
            'domain' => $cleanHost,
            'app_domain' => $cleanHost,
            'ssh' => $cleanSshPrefix,
            'ssh_t' => $cleanSshT,
            'ssht' => $cleanSshT,
            'sshprefix' => $cleanSshPrefix,
            'ssh_prefix' => $cleanSshPrefix,
            'ssh_base' => $cleanSshBase,
            'sshbase' => $cleanSshBase,
            'http' => $cleanHttpPrefix,
            'httpprefix' => $cleanHttpPrefix,
            'http_prefix' => $cleanHttpPrefix,
            'app' => 'gickers.sh',
            'app_name' => 'gickers.sh',
            'appname' => 'gickers.sh',
            'server_name' => $cleanServerName,
            'servername' => $cleanServerName,
        ];

        if (null !== $activeUser) {
            $twigContext['username'] = $activeUser;
            $twigContext['user'] = $activeUser;
        }

        $content = $this->twigRenderer->renderString($content, $twigContext);

        // 2. Resolve explicit backward-compatible placeholders {var}
        $content = str_replace(
            ['{ssh-base}', '{ssh-t}', '{ssh}', '{host}', '{http}', '{username}', '{app}', '{server_name}'],
            [$cleanSshBase, $cleanSshT, $cleanSshPrefix, $cleanHost, $cleanHttpPrefix, null !== $activeUser ? $activeUser : 'username', 'gickers.sh', $cleanServerName],
            $content
        );

        $content = (string) preg_replace_callback('/\{ssh:([^}]+)\}/', static function (array $m) use ($cleanHost, $port): string {
            $user = $m[1];
            $portOpt = (null !== $port && 22 !== $port) ? " -p {$port}" : '';

            return "ssh{$portOpt} {$user}@{$cleanHost}";
        }, $content);

        // 3. Ensure signup commands without pipe in code lines have `| bash`
        $content = (string) preg_replace_callback(
            '/^(\s*(?:>\s*)?ssh(?:\s+-[a-zA-Z0-9]+(?:\s+[^\s]+)?)*\s+(?:[^\s]+@)?[^\s]+\s+(?:signup|setup)\b[^\n|]*?)(?=\s*(?:#|$))/m',
            static function (array $matches): string {
                $line = $matches[1];
                if (preg_match('/\|\s*(bash|sh|iex|powershell)\b/i', $line) || preg_match('/--(register|raw|help)\b/', $line) || str_contains($line, 'allow-signup')) {
                    return $line;
                }

                return rtrim($line) . ' | bash';
            },
            $content
        );

        // Also fix "Claim this username with: ssh ..." line in text blocks if present
        $content = (string) preg_replace(
            '/(Claim this username with:\s*ssh\s+[^\n|]+?\s+signup)(?!\s*\|)/',
            '$1 | bash',
            $content
        );

        return $content;
    }
}
