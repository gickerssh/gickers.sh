<?php

declare(strict_types=1);

namespace App\Wiki\Application;

final class WikiContentInterpolator
{
    /**
     * Interpolates wiki Markdown content so that:
     * 1. Dynamic Twig variables like `{{ username }}`, `{{ username|default('alice') }}`,
     *    `{{ host }}`, `{{ ssh }}`, `{{ http }}`, `{{ app }}`, `{{ server_name }}` are resolved.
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

        // 1. Resolve Twig-style dynamic variables: {{ var }} and {{ var|default('...') }}
        $twigPattern = '/\{\{\s*([a-zA-Z0-9_\-]+)(?:\s*\|\s*default\(\s*(?:([\'"])(.*?)\2|([^)\'"]*))\s*\))?\s*\}\}/';
        $content = (string) preg_replace_callback($twigPattern, static function (array $matches) use ($activeUser, $cleanHost, $cleanSshPrefix, $cleanSshBase, $cleanHttpPrefix, $cleanServerName): string {
            $var = strtolower($matches[1]);
            $default = (isset($matches[2]) && '' !== $matches[2] && isset($matches[3])) ? $matches[3] : (isset($matches[4]) && '' !== trim($matches[4]) ? trim($matches[4]) : null);

            return match ($var) {
                'username', 'user' => null !== $activeUser ? $activeUser : ($default ?? 'username'),
                'host', 'domain', 'app_domain' => $cleanHost,
                'ssh', 'sshprefix', 'ssh_prefix' => $cleanSshPrefix,
                'ssh-base', 'ssh_base', 'sshbase' => $cleanSshBase,
                'http', 'httpprefix', 'http_prefix' => $cleanHttpPrefix,
                'app', 'app_name', 'appname' => 'gickers.sh',
                'server_name', 'servername' => $cleanServerName,
                default => $matches[0],
            };
        }, $content);

        // Resolve {{ ssh:user }}
        $content = (string) preg_replace_callback('/\{\{\s*ssh:([^\}\s]+)\s*\}\}/', static function (array $m) use ($cleanHost, $port): string {
            $user = $m[1];
            $portOpt = (null !== $port && 22 !== $port) ? " -p {$port}" : '';

            return "ssh{$portOpt} {$user}@{$cleanHost}";
        }, $content);

        // 2. Resolve explicit backward-compatible placeholders
        $content = str_replace(
            ['{ssh-base}', '{ssh}', '{host}', '{http}', '{username}', '{app}', '{server_name}'],
            [$cleanSshBase, $cleanSshPrefix, $cleanHost, $cleanHttpPrefix, null !== $activeUser ? $activeUser : 'username', 'gickers.sh', $cleanServerName],
            $content
        );

        $content = (string) preg_replace_callback('/\{ssh:([^}]+)\}/', static function (array $m) use ($cleanHost, $port): string {
            $user = $m[1];
            $portOpt = (null !== $port && 22 !== $port) ? " -p {$port}" : '';

            return "ssh{$portOpt} {$user}@{$cleanHost}";
        }, $content);

        // 3. Ensure signup commands without pipe in code lines have `| bash`
        // Matches e.g.:
        //   ssh gickers.sh signup alice
        //   ssh -p 2223 localhost signup alice
        //   ssh alice@gickers.sh signup
        //   ssh gickers.sh signup alice -k "..."
        // but ignores if already piped (| bash, | iex) or automated (--register, --raw, --help),
        // and does NOT match settings allow-signup.
        $content = (string) preg_replace_callback(
            '/^(\s*(?:>\s*)?ssh(?:\s+-[a-zA-Z0-9]+(?:\s+[^\s]+)?)*\s+(?:[^\s]+@)?[^\s]+\s+(?:signup|setup)\b[^\n|]*?)(?=\s*(?:#|$))/m',
            static function (array $matches): string {
                $line = $matches[1];
                // If it already contains pipe or flags like --register or --raw, don't touch
                if (preg_match('/\|\s*(bash|sh|iex|powershell)\b/i', $line) || preg_match('/--(register|raw|help)\b/', $line)) {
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
