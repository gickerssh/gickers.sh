<?php

declare(strict_types=1);

namespace App\UI\Terminal;

use App\Shared\Infrastructure\Config\ServerSettings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Shared renderer for SSH-streamed onboarding, setup, and installation scripts.
 *
 * Centralizes environment detection, SSH public host/port resolution, and single-file
 * or multi-part script template rendering across InstallScriptGenerator and SetupScriptGenerator.
 */
final class ScriptTemplateRenderer
{
    private readonly TerminalFormHandler $terminalFormHandler;
    private readonly string $projectRoot;

    public function __construct(
        private readonly ServerSettings $serverSettings,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment = 'prod',
        ?TerminalFormHandler $terminalFormHandler = null,
    ) {
        $this->terminalFormHandler = $terminalFormHandler ?? new TerminalFormHandler();
        $this->projectRoot = \dirname(__DIR__, 3);
    }

    public function isProd(): bool
    {
        return 'prod' === $this->environment;
    }

    public function terminalFormHandler(): TerminalFormHandler
    {
        return $this->terminalFormHandler;
    }

    /**
     * @return array{0: string, 1: int}
     */
    public function resolveHostAndPort(): array
    {
        $parsed = parse_url($this->serverSettings->sshPublicUrl);
        $host = 'gickers.sh';
        $port = 22;

        if (false !== $parsed) {
            if (isset($parsed['host']) && '' !== trim($parsed['host'])) {
                $host = trim($parsed['host']);
            }
            if (isset($parsed['port']) && (int) $parsed['port'] > 0) {
                $port = (int) $parsed['port'];
            }
        }

        return [$host, $port];
    }

    /**
     * @param array<string, string> $replacements
     */
    public function renderFile(string $relativeTemplatePath, array $replacements): string
    {
        $fullPath = $this->projectRoot . '/' . ltrim($relativeTemplatePath, '/');
        $content = file_get_contents($fullPath);
        if (false === $content) {
            throw new \RuntimeException(sprintf('Failed to load script template file: %s', $fullPath));
        }

        return strtr($content, $replacements);
    }

    /**
     * @param list<string>          $relativePartPaths
     * @param array<string, string> $replacements
     */
    public function renderParts(array $relativePartPaths, array $replacements): string
    {
        $chunks = [];
        foreach ($relativePartPaths as $relativePath) {
            $fullPath = $this->projectRoot . '/' . ltrim($relativePath, '/');
            $content = file_get_contents($fullPath);
            if (false === $content) {
                throw new \RuntimeException(sprintf('Failed to load script template part: %s', $fullPath));
            }
            $chunks[] = rtrim($content, "\r\n");
        }

        return strtr(implode("\n\n", $chunks) . "\n", $replacements);
    }
}
