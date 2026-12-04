<?php

declare(strict_types=1);

namespace App\Shared\Version;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Resolves the application version from APP_VERSION env var or `git describe --tags --always --dirty`.
 */
final class AppVersion
{
    private ?string $cached = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function get(): string
    {
        return $this->cached ??= self::resolve($this->projectDir);
    }

    public static function resolve(string $projectDir): string
    {
        $env = $_ENV['APP_VERSION'] ?? $_SERVER['APP_VERSION'] ?? getenv('APP_VERSION');
        if (\is_string($env)) {
            $env = trim($env);
            if ('' !== $env) {
                return $env;
            }
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open(
            ['git', 'describe', '--tags', '--always', '--dirty'],
            $descriptors,
            $pipes,
            $projectDir,
        );

        if (\is_resource($process)) {
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            if (0 === $exitCode && \is_string($stdout)) {
                $tag = trim($stdout);
                if ('' !== $tag) {
                    return $tag;
                }
            }
        }

        return 'dev';
    }
}
