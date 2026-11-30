<?php

declare(strict_types=1);

namespace App\Wiki\Application;

final class WikiContentInterpolator
{
    /**
     * Interpolates wiki Markdown content so that:
     * 1. Code examples referencing the legacy/placeholder host (`gickers.sh`) dynamically
     *    use the deployment host and SSH prefix.
     * 2. Any signup command examples that were missing the required pipe (`| bash` / `| iex`)
     *    are corrected with `| bash`.
     * 3. Placeholders like `{ssh}`, `{host}`, `{http}` are resolved.
     */
    public function interpolate(string $content, string $host, string $sshPrefix, ?int $port = null): string
    {
        $cleanHost = trim($host);
        if ('' === $cleanHost) {
            $cleanHost = 'codes.sh';
        }

        $cleanSshPrefix = trim($sshPrefix);
        if ('' === $cleanSshPrefix) {
            $cleanSshPrefix = 'ssh ' . $cleanHost;
        }

        // 1. Ensure signup commands without pipe in code lines have `| bash`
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

        // 2. Resolve explicit placeholders if present
        $cleanHttpPrefix = 'https://' . $cleanHost;
        $content = str_replace(
            ['{ssh}', '{host}', '{http}'],
            [$cleanSshPrefix, $cleanHost, $cleanHttpPrefix],
            $content
        );

        // 3. Dynamic SSH command interpolation for gickers.sh
        // Replace `ssh gickers.sh` with the target SSH prefix
        $content = (string) preg_replace('/\bssh\s+gickers\.sh\b/', $cleanSshPrefix, $content);

        // Replace Git clone/push SSH URLs: `ssh://git@gickers.sh/...` or `ssh://gickers.sh/...`
        $content = (string) preg_replace_callback(
            '#ssh://([a-zA-Z0-9_\-]+@)?gickers\.sh(?::\d+)?(/|\b)#',
            static function (array $m) use ($cleanHost, $port): string {
                $user = $m[1];
                $portSuffix = (null !== $port && 22 !== $port) ? ":{$port}" : '';
                $slash = $m[2];

                return "ssh://{$user}{$cleanHost}{$portSuffix}{$slash}";
            },
            $content
        );

        // Replace `ssh [user]@gickers.sh` with `ssh [-p port] [user]@host`
        $content = (string) preg_replace_callback(
            '/\bssh\s+([a-zA-Z0-9_\-]+)@gickers\.sh\b/',
            static function (array $m) use ($cleanHost, $port): string {
                $user = $m[1];
                $portOpt = (null !== $port && 22 !== $port) ? " -p {$port}" : '';

                return "ssh{$portOpt} {$user}@{$cleanHost}";
            },
            $content
        );

        // Replace `[user]@gickers.sh`
        $content = (string) preg_replace('/([a-zA-Z0-9_\-]+)@gickers\.sh\b/', '$1@' . $cleanHost, $content);

        // Replace `Host gickers.sh` and `HostName gickers.sh` (SSH config)
        $content = (string) preg_replace('/\bHost\s+gickers\.sh\b/', 'Host ' . $cleanHost, $content);
        $content = (string) preg_replace('/\bHostName\s+gickers\.sh\b/', 'HostName ' . $cleanHost, $content);

        // Replace DNS record examples: `gickers.sh.` -> `host.`
        $content = (string) preg_replace('/\bgickers\.sh\.\b/', $cleanHost . '.', $content);

        // Replace HTTP(S) links: `https://[auth@]gickers.sh` -> `https://[auth@]host`
        $content = (string) preg_replace(
            '#https?://([a-zA-Z0-9_:\-~%+${}.]+@)?gickers\.sh\b#',
            'https://$1' . $cleanHost,
            $content
        );

        // Replace any remaining `codes.sh` legacy placeholders if host is different
        if ('codes.sh' !== $cleanHost && 'localhost' !== $cleanHost && '127.0.0.1' !== $cleanHost) {
            $content = str_replace('codes.sh', $cleanHost, $content);
        }

        // Finally, replace any remaining `gickers.sh` (code spans, prose) if host is different
        if ('gickers.sh' !== $cleanHost && 'localhost' !== $cleanHost && '127.0.0.1' !== $cleanHost) {
            $content = str_replace('gickers.sh', $cleanHost, $content);
        }

        return $content;
    }
}
