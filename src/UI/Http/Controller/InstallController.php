<?php

declare(strict_types=1);

namespace App\UI\Http\Controller;

use App\UI\Installer\InstallScriptGenerator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Exposes the one-shot gickers.sh installer script over HTTP/HTTPS:
 * - `curl -fsSL https://<host>/install | bash` (Linux / macOS)
 * - `irm https://<host>/install | iex` (Windows PowerShell)
 * - Explicit endpoints: `/install.sh` and `/install.ps1`.
 */
final readonly class InstallController
{
    public function __construct(
        private InstallScriptGenerator $scriptGenerator,
    ) {
    }

    #[Route('/install', name: 'app_install', methods: ['GET'], priority: 20)]
    #[Route('/install.sh', name: 'app_install_bash', methods: ['GET'], priority: 20)]
    #[Route('/install.ps1', name: 'app_install_ps1', methods: ['GET'], priority: 20)]
    public function __invoke(Request $request): Response
    {
        $options = $this->extractOptions($request);
        $isPowerShell = $this->shouldServePowerShell($request);

        $script = $isPowerShell
            ? $this->scriptGenerator->generatePowerShellScript($options)
            : $this->scriptGenerator->generateBashScript($options);

        return new Response(
            $script,
            Response::HTTP_OK,
            [
                'Content-Type' => 'text/plain; charset=utf-8',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store',
                'Vary' => 'User-Agent',
            ],
        );
    }

    private function shouldServePowerShell(Request $request): bool
    {
        $route = (string) $request->attributes->get('_route', '');
        if ('app_install_ps1' === $route) {
            return true;
        }
        if ('app_install_bash' === $route) {
            return false;
        }

        if ($this->isTruthyQuery($request, 'ps1')) {
            return true;
        }
        if ($this->isTruthyQuery($request, 'bash')) {
            return false;
        }

        $target = strtolower(trim((string) (
            $request->query->get('format')
            ?? $request->query->get('shell')
            ?? $request->query->get('os')
            ?? ''
        )));

        if (\in_array($target, ['ps1', 'powershell', 'windows', 'win'], true)) {
            return true;
        }
        if (\in_array($target, ['bash', 'sh', 'linux', 'macos', 'darwin'], true)) {
            return false;
        }

        $userAgent = (string) $request->headers->get('User-Agent', '');

        return 1 === preg_match('/powershell|windowspowershell/i', $userAgent);
    }

    /**
     * @return array<string, string|int|bool|null>
     */
    private function extractOptions(Request $request): array
    {
        $options = [];

        $requestHost = trim($request->getHost());
        if ('' !== $requestHost) {
            $options['source_host'] = $requestHost;
        }

        $stringMappings = [
            'mode' => ['mode'],
            'domain' => ['domain'],
            'dir' => ['dir'],
            'app_name' => ['app-name', 'app_name'],
            'system_user' => ['system-user', 'system_user'],
            'acme_email' => ['acme-email', 'acme_email'],
            'step_docker' => ['step-docker', 'step_docker'],
            'step_sshd' => ['step-sshd', 'step_sshd'],
            'source_host' => ['source-host', 'source_host'],
            'step_firewall' => ['step-firewall', 'step_firewall'],
            'step_systemd' => ['step-systemd', 'step_systemd'],
        ];

        foreach ($stringMappings as $optionKey => $queryKeys) {
            $value = $this->firstNonEmptyQuery($request, $queryKeys);
            if (null !== $value) {
                $options[$optionKey] = $value;
            }
        }

        $intMappings = [
            'ssh_port' => ['ssh-port', 'ssh_port'],
            'http_port' => ['http-port', 'http_port'],
            'https_port' => ['https-port', 'https_port'],
        ];

        foreach ($intMappings as $optionKey => $queryKeys) {
            $value = $this->firstNonEmptyQuery($request, $queryKeys);
            if (null !== $value && ctype_digit($value)) {
                $options[$optionKey] = (int) $value;
            }
        }

        $boolMappings = [
            'non_interactive' => ['yes', 'y', 'non-interactive', 'non_interactive'],
            'dry_run' => ['dry-run', 'dry_run'],
            'sudo' => ['sudo'],
            'skip_docker' => ['skip-docker', 'skip_docker'],
            'skip_sshd_switch' => ['skip-sshd-switch', 'skip_sshd_switch'],
            'skip_firewall' => ['skip-firewall', 'skip_firewall'],
            'skip_systemd' => ['skip-systemd', 'skip_systemd'],
            'hard_reset' => ['hard-reset', 'hard_reset'],
        ];

        foreach ($boolMappings as $optionKey => $queryKeys) {
            foreach ($queryKeys as $queryKey) {
                if ($request->query->has($queryKey)) {
                    $options[$optionKey] = $this->isTruthyQuery($request, $queryKey);
                    break;
                }
            }
        }

        return $options;
    }

    /**
     * @param list<string> $keys
     */
    private function firstNonEmptyQuery(Request $request, array $keys): ?string
    {
        foreach ($keys as $key) {
            $raw = $request->query->get($key);
            if (is_string($raw) && '' !== trim($raw)) {
                return trim($raw);
            }
        }

        return null;
    }

    private function isTruthyQuery(Request $request, string $key): bool
    {
        if (!$request->query->has($key)) {
            return false;
        }

        $raw = strtolower(trim((string) $request->query->get($key, '')));

        return '' === $raw || \in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }
}
