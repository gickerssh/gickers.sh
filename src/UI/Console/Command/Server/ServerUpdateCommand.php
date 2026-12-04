<?php

declare(strict_types=1);

namespace App\UI\Console\Command\Server;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

#[AsCommand(
    name: 'server:update',
    description: 'Update and upgrade the gickers.sh server installation and Docker stack',
    aliases: ['host:update', 'server:upgrade', 'host:upgrade'],
)]
final class ServerUpdateCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('pull-only', null, InputOption::VALUE_NONE, 'Only pull latest Git commits and upstream Docker images without building or restarting')
            ->addOption('no-pull', null, InputOption::VALUE_NONE, 'Skip git pull and docker compose pull (rebuild and restart from local working tree)')
            ->addOption('env-file', null, InputOption::VALUE_REQUIRED, 'Docker Compose env file (used automatically if present)', '.env.docker')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Display the update operations without executing them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('⚡ Gickers.sh Server Update');

        $dryRun = (bool) $input->getOption('dry-run');
        $pullOnly = (bool) $input->getOption('pull-only');
        $noPull = (bool) $input->getOption('no-pull');
        $envFileOption = $input->getOption('env-file');
        $envFile = is_string($envFileOption) ? trim($envFileOption) : '';

        $composeBase = ['docker', 'compose'];
        if ('' !== $envFile && is_file($envFile)) {
            $composeBase[] = '--env-file';
            $composeBase[] = $envFile;
        }

        $steps = $this->buildSteps($composeBase, $pullOnly, $noPull);

        if ($dryRun) {
            $io->note('Mode DRY-RUN : les commandes suivantes seraient exécutées :');
            $io->listing(array_map(
                static fn (array $step): string => sprintf('%s : %s', $step['title'], implode(' ', $step['cmd'])),
                $steps,
            ));

            return Command::SUCCESS;
        }

        foreach ($steps as $step) {
            $io->section($step['title']);
            if ($step['title'] === 'Docker Build (app + gickers-ssh + deploy-dockerd)') {
                $this->syncAppVersionEnv($io);
            }
            $process = new Process($step['cmd']);
            $process->setTimeout(600);
            $process->run(static function (string $type, string $buffer) use ($output): void {
                $output->write($buffer);
            });

            if (!$process->isSuccessful()) {
                if ($step['allowFailure']) {
                    $io->warning(sprintf(
                        'L\'étape optionnelle "%s" a retourné le code %d, poursuite...',
                        $step['title'],
                        (int) $process->getExitCode(),
                    ));
                    continue;
                }

                $io->error(sprintf(
                    'L\'étape "%s" a échoué avec le code %d.',
                    $step['title'],
                    (int) $process->getExitCode(),
                ));

                return Command::FAILURE;
            }
        }

        $io->success('Mise à jour du serveur et des conteneurs terminée.');

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $composeBase
     *
     * @return list<array{title: string, cmd: list<string>, allowFailure: bool}>
     */
    private function buildSteps(array $composeBase, bool $pullOnly, bool $noPull): array
    {
        $steps = [];

        if (!$noPull) {
            $steps[] = [
                'title' => 'Git Fetch',
                'cmd' => ['git', 'fetch', '--all', '--prune', '--tags', '--force'],
                'allowFailure' => false,
            ];
            $steps[] = [
                'title' => 'Git Pull (fast-forward)',
                'cmd' => ['git', 'pull', '--ff-only'],
                'allowFailure' => false,
            ];
            $steps[] = [
                'title' => 'Docker Pull (base images)',
                'cmd' => [...$composeBase, 'pull', '--ignore-pull-failures'],
                'allowFailure' => true,
            ];
        }

        if ($pullOnly) {
            return $steps;
        }

        $buildCmd = [...$composeBase, 'build'];
        if (!$noPull) {
            $buildCmd[] = '--pull';
        }
        $buildCmd[] = 'init';
        $buildCmd[] = 'deploy-dockerd';

        $steps[] = [
            'title' => 'Docker Build (app + gickers-ssh + deploy-dockerd)',
            'cmd' => $buildCmd,
            'allowFailure' => false,
        ];
        $steps[] = [
            'title' => 'PostgreSQL',
            'cmd' => [...$composeBase, 'up', '-d', 'postgres'],
            'allowFailure' => false,
        ];
        $steps[] = [
            'title' => 'Init (migrations, cache warmup, bootstrap)',
            'cmd' => [...$composeBase, 'run', '--rm', '-T', 'init'],
            'allowFailure' => false,
        ];
        $steps[] = [
            'title' => 'Restart Stack (http, ssh, worker, deploy-dockerd)',
            'cmd' => [...$composeBase, 'up', '-d', '--no-build', '--remove-orphans'],
            'allowFailure' => false,
        ];
        $steps[] = [
            'title' => 'Stack Status',
            'cmd' => [...$composeBase, 'ps'],
            'allowFailure' => true,
        ];

        return $steps;
    }

    private function syncAppVersionEnv(SymfonyStyle $io): void
    {
        $envFile = getcwd() . '/.env.docker';
        if (!is_file($envFile) || !is_dir(getcwd() . '/.git')) {
            return;
        }

        $ver = $this->runGitOutput(['git', 'describe', '--tags', '--exact-match', 'HEAD']);
        if ('' === $ver) {
            $shortHash = $this->runGitOutput(['git', 'rev-parse', '--short', 'HEAD']);
            $tagsRaw = $this->runGitOutput(['git', 'tag', '--sort=-v:refname']);
            $latestTag = '' !== $tagsRaw ? trim(explode("\n", $tagsRaw)[0]) : '';
            if ('' !== $latestTag && '' !== $shortHash) {
                $ver = $latestTag . '-' . $shortHash;
            } elseif ('' !== $shortHash) {
                $ver = $shortHash;
            } else {
                $ver = 'dev';
            }
        }

        $content = file_get_contents($envFile);
        if (false === $content) {
            return;
        }

        if (1 === preg_match('/^APP_VERSION=.*$/m', $content)) {
            $updated = preg_replace('/^APP_VERSION=.*$/m', 'APP_VERSION=' . $ver, $content);
        } else {
            $updated = rtrim($content, "\r\n") . "\nAPP_VERSION=" . $ver . "\n";
        }

        if (is_string($updated)) {
            file_put_contents($envFile, $updated);
            $io->text(sprintf('Version gickers.sh synchronisée dans .env.docker : %s', $ver));
        }
    }

    /**
     * @param list<string> $cmd
     */
    private function runGitOutput(array $cmd): string
    {
        $process = new Process($cmd);
        $process->run();

        return $process->isSuccessful() ? trim($process->getOutput()) : '';
    }
}
