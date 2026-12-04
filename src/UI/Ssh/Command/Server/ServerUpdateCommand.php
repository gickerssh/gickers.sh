<?php

declare(strict_types=1);

namespace App\UI\Ssh\Command\Server;

use App\Access\Application\AccessGuard;
use App\UI\Ssh\Command\AbstractSshCommand;
use App\UI\Ssh\SshSession;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class ServerUpdateCommand extends AbstractSshCommand
{
    public static function sshName(): string
    {
        return 'server:update';
    }

    /**
     * @return list<string>
     */
    public static function sshAliases(): array
    {
        return [
            'host:update',
            'server:upgrade',
            'host:upgrade',
        ];
    }

    public function __construct(
        SshSession $sshSession,
        private readonly AccessGuard $accessGuard,
    ) {
        parent::__construct($sshSession);
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Generate self-contained update and upgrade script for the host server')
            ->addOption('bash', null, InputOption::VALUE_NONE, 'Generate Bash update script')
            ->addOption('ps1', null, InputOption::VALUE_NONE, 'Generate PowerShell update script')
            ->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Installation directory on the host')
            ->addOption('pull-only', null, InputOption::VALUE_NONE, 'Only pull Git commits and Docker images without rebuilding or restarting');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->accessGuard->assertServerAdmin($this->actor());

        $isPs1 = (bool) $input->getOption('ps1');
        $pullOnly = (bool) $input->getOption('pull-only');
        $dir = $this->nullableStringOption($input, 'dir');

        $script = $isPs1
            ? $this->buildPowerShellScript($dir, $pullOnly)
            : $this->buildBashScript($dir, $pullOnly);

        $output->write($script, false, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }

    private function buildBashScript(?string $dir, bool $pullOnly): string
    {
        $cdBlock = '';
        if (null !== $dir && '' !== trim($dir)) {
            $escapedDir = str_replace("'", "'\"'\"'", trim($dir));
            $cdBlock = "cd '{$escapedDir}'\n\n";
        }

        $pullOnlyFlag = $pullOnly ? '1' : '0';

        return <<<BASH
#!/usr/bin/env bash
# ==============================================================================
#  ⚡ Gickers.sh — Script de Mise à Jour & Migration du Serveur
# ==============================================================================
set -euo pipefail

{$cdBlock}PULL_ONLY={$pullOnlyFlag}

if [ ! -f "compose.yaml" ] && [ ! -f "bin/console" ]; then
    echo "❌ Répertoire gickers.sh introuvable (compose.yaml et bin/console absents de \$PWD)." >&2
    echo "   Placez-vous dans le dossier d'installation ou utilisez --dir=/chemin/vers/gickers." >&2
    exit 1
fi

echo "==> [1/4] Récupération des dernières modifications Git..."
if [ -d ".git" ]; then
    git fetch --all --prune --tags --force
    git pull --ff-only
else
    echo "ℹ️  Aucun dépôt .git détecté à la racine d'installation."
fi

if [ -f ".env.docker" ] && [ -d ".git" ] && command -v git >/dev/null 2>&1; then
    APP_VER=\$(git describe --tags --exact-match HEAD 2>/dev/null | tr -d '\r\n' || true)
    if [ -z "\$APP_VER" ]; then
        SHORT_HASH=\$(git rev-parse --short HEAD 2>/dev/null | tr -d '\r\n' || true)
        LATEST_TAG=\$(git tag --sort=-v:refname 2>/dev/null | head -n 1 | tr -d '\r\n' || true)
        if [ -n "\$LATEST_TAG" ] && [ -n "\$SHORT_HASH" ]; then
            APP_VER="\${LATEST_TAG}-\${SHORT_HASH}"
        elif [ -n "\$SHORT_HASH" ]; then
            APP_VER="\$SHORT_HASH"
        fi
    fi
    [ -z "\$APP_VER" ] && APP_VER="dev"
    if grep -q '^APP_VERSION=' .env.docker 2>/dev/null; then
        sed -i.bak "s|^APP_VERSION=.*|APP_VERSION=\${APP_VER}|" .env.docker && rm -f .env.docker.bak
    else
        echo "APP_VERSION=\${APP_VER}" >> .env.docker
    fi
    echo "ℹ Version gickers.sh : \$APP_VER"
fi

if [ -f "compose.yaml" ] && command -v docker >/dev/null 2>&1; then
    DC=(docker compose)
    if [ -f ".env.docker" ]; then
        DC+=(--env-file .env.docker)
    fi

    echo "==> [2/4] Mise à jour des images Docker (app, gickers-ssh, deploy-dockerd)..."
    "\${DC[@]}" pull --ignore-pull-failures || true

    if [ "\$PULL_ONLY" = "1" ]; then
        echo "✔ Mode --pull-only : téléchargement terminé (build et redémarrage ignorés)."
        exit 0
    fi

    "\${DC[@]}" build --pull init deploy-dockerd || "\${DC[@]}" build init deploy-dockerd

    echo "==> [3/4] Initialisation (migrations Doctrine, warmup du cache, bootstrap)..."
    "\${DC[@]}" up -d postgres
    "\${DC[@]}" run --rm -T init

    echo "==> [4/4] Recréation et démarrage de la stack (http, ssh, worker, deploy-dockerd)..."
    "\${DC[@]}" up -d --no-build --remove-orphans
    "\${DC[@]}" ps
else
    if [ "\$PULL_ONLY" = "1" ]; then
        echo "✔ Mode --pull-only : mise à jour Git terminée."
        exit 0
    fi

    echo "==> [2/4] Installation des dépendances et compilation (mode natif)..."
    if command -v composer >/dev/null 2>&1; then
        composer install --no-dev --no-interaction --optimize-autoloader
    fi
    if [ -d "cmd/gickers-ssh" ] && command -v go >/dev/null 2>&1; then
        (cd cmd/gickers-ssh && go build -o ../../bin/gickers-ssh .)
    fi

    echo "==> [3/4] Exécution des migrations Doctrine et nettoyage du cache..."
    if [ -f "bin/console" ]; then
        php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
        php bin/console cache:clear --no-interaction
    fi

    echo "==> [4/4] Redémarrage du service systemd..."
    if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet gickers.service 2>/dev/null; then
        sudo systemctl restart gickers.service
    fi
fi

echo "✔ Mise à jour terminée avec succès !"

BASH;
    }

    private function buildPowerShellScript(?string $dir, bool $pullOnly): string
    {
        $cdBlock = '';
        if (null !== $dir && '' !== trim($dir)) {
            $escapedDir = str_replace("'", "''", trim($dir));
            $cdBlock = "Set-Location '{$escapedDir}'\n\n";
        }

        $pullOnlyVal = $pullOnly ? '$true' : '$false';

        return <<<PS1
# ==============================================================================
#  ⚡ Gickers.sh — Server Update & Migration Script (PowerShell)
# ==============================================================================
\$ErrorActionPreference = 'Stop'

{$cdBlock}\$PullOnly = {$pullOnlyVal}

if (-not (Test-Path 'compose.yaml')) {
    throw "compose.yaml introuvable dans \$PWD. Placez-vous dans le dossier d'installation ou utilisez --dir."
}

Write-Host "==> [1/4] Récupération des dernières modifications Git..."
if (Test-Path '.git') {
    git fetch --all --prune --tags --force
    git pull --ff-only
}

if ((Test-Path '.env.docker') -and (Test-Path '.git')) {
    \$appVer = (git describe --tags --exact-match HEAD 2>\$null | Out-String).Trim()
    if ([string]::IsNullOrWhiteSpace(\$appVer)) {
        \$shortHash = (git rev-parse --short HEAD 2>\$null | Out-String).Trim()
        \$latestTag = (git tag --sort=-v:refname 2>\$null | Select-Object -First 1 | Out-String).Trim()
        if (\$latestTag -and \$shortHash) {
            \$appVer = "\$latestTag-\$shortHash"
        } elseif (\$shortHash) {
            \$appVer = \$shortHash
        } else {
            \$appVer = 'dev'
        }
    }
    \$envLines = Get-Content '.env.docker' -ErrorAction SilentlyContinue
    if (\$envLines -match '^APP_VERSION=') {
        \$envLines = \$envLines -replace '^APP_VERSION=.*', "APP_VERSION=\$appVer"
    } else {
        \$envLines += "APP_VERSION=\$appVer"
    }
    Set-Content -Path '.env.docker' -Value \$envLines
    Write-Host "ℹ Version gickers.sh : \$appVer"
}

\$dcArgs = @('compose')
if (Test-Path '.env.docker') {
    \$dcArgs += @('--env-file', '.env.docker')
}

Write-Host "==> [2/4] Mise à jour des images Docker (app, gickers-ssh, deploy-dockerd)..."
try { & docker @dcArgs pull --ignore-pull-failures } catch { }

if (\$PullOnly) {
    Write-Host "✔ Mode --pull-only : téléchargement terminé."
    exit 0
}

& docker @dcArgs build --pull init deploy-dockerd

Write-Host "==> [3/4] Initialisation (migrations Doctrine, warmup du cache, bootstrap)..."
& docker @dcArgs up -d postgres
& docker @dcArgs run --rm -T init

Write-Host "==> [4/4] Recréation et démarrage de la stack..."
& docker @dcArgs up -d --no-build --remove-orphans
& docker @dcArgs ps

Write-Host "✔ Mise à jour terminée avec succès !"

PS1;
    }
}
