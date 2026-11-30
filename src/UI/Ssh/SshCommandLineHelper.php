<?php

declare(strict_types=1);

namespace App\UI\Ssh;

use Symfony\Component\Console\Input\StringInput;

/**
 * Reusable stateless parser and classifier for incoming SSH command lines.
 *
 * Shared by SshEntrypointCommand (real SSH sessions) and ConsoleDebugController
 * (developer web console emulator).
 */
final class SshCommandLineHelper
{
    /**
     * Strips a trailing shell pipe (e.g. `| bash`, `| iex`) and maps it to a script format flag.
     *
     * @param list<string> $allowedTargets
     *
     * @return array{command: string, pipeTarget: ?string, scriptOption: ?string}
     */
    public static function stripShellPipe(string $commandLine, array $allowedTargets = ['bash', 'sh', 'iex', 'powershell']): array
    {
        $pattern = '/\s*\|\s*(' . implode('|', array_map(static fn (string $t): string => preg_quote($t, '/'), $allowedTargets)) . ')(?:\s+.*)?$/i';
        if (1 !== preg_match($pattern, $commandLine, $matches)) {
            return ['command' => $commandLine, 'pipeTarget' => null, 'scriptOption' => null];
        }

        $target = strtolower($matches[1]);
        $stripped = trim((string) preg_replace($pattern, '', $commandLine));
        $scriptOption = match ($target) {
            'iex', 'powershell' => '--ps1',
            'bash', 'sh' => '--bash',
            default => null,
        };

        return [
            'command' => $stripped,
            'pipeTarget' => $target,
            'scriptOption' => $scriptOption,
        ];
    }

    /**
     * Unwraps an optional `ssh [flags] [user@]host[:port] <cmd>` wrapper into target user + inner command.
     *
     * @return array{command: string, targetUser: ?string}
     */
    public static function unwrapSshCommand(string $commandLine): array
    {
        if (1 !== preg_match('/^ssh(?:\s+-[a-zA-Z0-9]+(?:\s+[^\s]+)?)*\s+(?:([a-zA-Z0-9_.-]+)@)?[a-zA-Z0-9_.-]+(?::\d+)?(?:\s+(.*))?$/s', $commandLine, $m)) {
            return ['command' => $commandLine, 'targetUser' => null];
        }

        return [
            'command' => isset($m[2]) ? trim($m[2]) : '',
            'targetUser' => !empty($m[1]) ? trim($m[1]) : null,
        ];
    }

    /**
     * Extracts a personal access token from option, env value, or `--token` CLI flag.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function extractToken(string $commandLine, ?string $optionToken, ?string $envToken): array
    {
        // For self-registration / claim commands, `--token` is the bootstrap claim token, not a PAT.
        if (1 === preg_match('/^\s*(signup|setup|config|claim)\b/i', $commandLine)) {
            return [$commandLine, null];
        }

        if (null !== $optionToken && '' !== trim($optionToken)) {
            return [$commandLine, trim($optionToken)];
        }

        if (null !== $envToken && '' !== trim($envToken)) {
            return [$commandLine, trim($envToken)];
        }

        foreach (['/(?:^|\s)--token=(?:"([^"]+)"|\'([^\']+)\'|(\S+))/', '/(?:^|\s)--token\s+(?:"([^"]+)"|\'([^\']+)\'|(\S+))/'] as $pattern) {
            if (1 === preg_match($pattern, $commandLine, $matches, \PREG_OFFSET_CAPTURE)) {
                $val = '';
                for ($i = 1; $i <= 3; ++$i) {
                    if (isset($matches[$i]) && '' !== $matches[$i][0]) {
                        $val = $matches[$i][0];
                        break;
                    }
                }
                $clean = substr_replace($commandLine, '', $matches[0][1], \strlen($matches[0][0]));

                return [trim($clean), trim($val)];
            }
        }

        return [$commandLine, null];
    }

    /**
     * Normalizes unquoted SSH public key tokens passed to -k or --key so that keys containing
     * spaces (e.g. `ssh-ed25519 AAA... user@host`) are recombined into a single option value.
     *
     * @param list<string> $tokens
     *
     * @return list<string>
     */
    public static function normalizeKeyOptionTokens(array $tokens): array
    {
        $count = \count($tokens);
        $normalized = [];

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];

            if (('-k' === $token || '--key' === $token) && isset($tokens[$i + 1])) {
                $keyType = $tokens[$i + 1];
                if (self::isSshKeyType($keyType)
                    && isset($tokens[$i + 2])
                    && 1 === preg_match('/^[A-Za-z0-9+\/]{16,}={0,3}$/', $tokens[$i + 2])
                ) {
                    $keyParts = [$keyType, $tokens[$i + 2]];
                    $advance = 2;
                    while (isset($tokens[$i + 1 + $advance]) && !str_starts_with($tokens[$i + 1 + $advance], '-')) {
                        $keyParts[] = $tokens[$i + 1 + $advance];
                        ++$advance;
                    }

                    $normalized[] = $token;
                    $normalized[] = implode(' ', $keyParts);
                    $i += $advance;
                    continue;
                }
            }

            if (str_starts_with($token, '--key=') || str_starts_with($token, '-k=')) {
                $eqPos = (int) strpos($token, '=');
                $prefix = substr($token, 0, $eqPos + 1);
                $keyType = substr($token, $eqPos + 1);
                if (self::isSshKeyType($keyType)
                    && isset($tokens[$i + 1])
                    && 1 === preg_match('/^[A-Za-z0-9+\/]{16,}={0,3}$/', $tokens[$i + 1])
                ) {
                    $keyParts = [$keyType, $tokens[$i + 1]];
                    $advance = 1;
                    while (isset($tokens[$i + 1 + $advance]) && !str_starts_with($tokens[$i + 1 + $advance], '-')) {
                        $keyParts[] = $tokens[$i + 1 + $advance];
                        ++$advance;
                    }

                    $normalized[] = $prefix . implode(' ', $keyParts);
                    $i += $advance;
                    continue;
                }
            }

            $normalized[] = $token;
        }

        return $normalized;
    }

    public static function isSshKeyType(string $val): bool
    {
        return 1 === preg_match('/^(?:ssh-(?:rsa|dss|ed25519)|ecdsa-sha2-[a-z0-9]+|sk-(?:ssh|ecdsa)[a-z0-9@.-]+)$/i', $val);
    }

    /**
     * @param list<string> $tokens
     */
    public static function parseTuiRepo(array $tokens): ?string
    {
        if ([] === $tokens) {
            return null;
        }

        if (str_starts_with($tokens[0], '-t=')) {
            return substr($tokens[0], 3);
        }

        if (('tui' === $tokens[0] || '-t' === $tokens[0] || '--target' === $tokens[0]) && isset($tokens[1])) {
            return $tokens[1];
        }

        return null;
    }

    public static function isInstallCommandLine(string $commandLine): bool
    {
        $tokens = self::safeRawTokens($commandLine);
        if ([] === $tokens) {
            return false;
        }

        $first = strtolower($tokens[0]);
        if (\in_array($first, ['install', 'installer', 'deploy'], true)) {
            return true;
        }

        return \in_array($first, ['server', 'host'], true) && isset($tokens[1]) && 'install' === strtolower($tokens[1]);
    }

    public static function isRecoverCommandLine(string $commandLine): bool
    {
        $tokens = self::safeRawTokens($commandLine);
        if ([] === $tokens) {
            return false;
        }

        if ('recover' === $tokens[0]) {
            return true;
        }

        return 'help' === $tokens[0] && isset($tokens[1]) && 'recover' === $tokens[1];
    }

    public static function isClaimTokenCommandLine(string $commandLine): bool
    {
        $tokens = self::safeRawTokens($commandLine);
        if ([] === $tokens) {
            return false;
        }

        $cleanFirst = strtolower((string) preg_replace('/\s*\|\s*(bash|sh|iex|powershell)\b.*$/i', '', $tokens[0]));
        if ('claim' === $cleanFirst) {
            return true;
        }

        if (\in_array($cleanFirst, ['signup', 'setup', 'config'], true)) {
            foreach ($tokens as $token) {
                if (str_starts_with($token, '--token') || str_starts_with($token, '-t')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $tokens
     */
    public static function isAllowedForUnknownKey(array $tokens, bool $canAnonRead): bool
    {
        if ([] === $tokens) {
            return false;
        }

        if ($canAnonRead && (str_starts_with($tokens[0], 'wiki:') || \in_array($tokens[0], ['about', 'wiki'], true))) {
            return true;
        }

        if (\in_array($tokens[0], ['signup', 'setup', 'config', 'recover', 'install', 'installer', 'deploy', 'claim'], true)) {
            return true;
        }

        if (\count($tokens) >= 2 && \in_array($tokens[0], ['server', 'host'], true) && 'install' === $tokens[1]) {
            return true;
        }

        $filtered = array_values(array_filter(
            $tokens,
            static fn (string $t): bool => !\in_array($t, ['--color', '--color=always', '--color=never', '--no-color', '--raw'], true)
        ));

        if (['help'] === $filtered || ['-h'] === $filtered || ['--help'] === $filtered) {
            return true;
        }

        if (\count($filtered) >= 2 && 'help' === $filtered[0]) {
            $helpTarget = $filtered[1];

            if ($canAnonRead && (\in_array($helpTarget, ['about', 'wiki'], true) || str_starts_with($helpTarget, 'wiki'))) {
                return true;
            }

            return \in_array($helpTarget, ['signup', 'setup', 'config', 'recover', 'install', 'installer', 'deploy', 'claim'], true);
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function safeRawTokens(string $commandLine): array
    {
        if ('' === $commandLine) {
            return [];
        }

        try {
            return (new StringInput($commandLine))->getRawTokens(false);
        } catch (\Throwable) {
            return [];
        }
    }
}
