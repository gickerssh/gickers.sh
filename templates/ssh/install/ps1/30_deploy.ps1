
# Règles pare-feu si sélectionné en mode auto
if ($stepFirewall -eq "auto") {
    try {
        New-NetFirewallRule -DisplayName "Gickers HTTP" -Direction Inbound -LocalPort [int]$httpPort -Protocol TCP -Action Allow -ErrorAction SilentlyContinue | Out-Null
        New-NetFirewallRule -DisplayName "Gickers HTTPS" -Direction Inbound -LocalPort [int]$httpsPort -Protocol TCP -Action Allow -ErrorAction SilentlyContinue | Out-Null
        New-NetFirewallRule -DisplayName "Gickers Git SSH" -Direction Inbound -LocalPort [int]$sshPort -Protocol TCP -Action Allow -ErrorAction SilentlyContinue | Out-Null
        Write-Host "  $escGreen✔$escReset $escBold$escWhite Règles du pare-feu Windows appliquées.$escReset"
    } catch {
        Write-Host "  $escGold!$escReset $escMuted Impossible d'ajouter automatiquement les règles de pare-feu (droits administrateur requis).$escReset"
    }
}

New-Item -ItemType Directory -Force -Path $installDir | Out-Null
Set-Location $installDir

if ($hardReset) {
    Write-Host "  $escPink⚙$escReset $escBold${escWhite}Exécution du Hard Reset (suppression des conteneurs, volumes et bases de données)...$escReset"
    Invoke-QuietNative { docker compose --env-file .env.docker down -v --remove-orphans } | Out-Null
    Invoke-QuietNative { docker compose down -v --remove-orphans } | Out-Null
    Invoke-QuietNative { docker volume rm -f gickers-sh_gickers-data gickers-sh_gickers-db gickers-sh_gickers-var gickers-sh_gickers-deploy-engine } | Out-Null
    if (Test-Path ".env.docker") {
        Move-Item ".env.docker" ".env.docker.reset.bak" -Force -ErrorAction SilentlyContinue
    }
    Remove-Item -Recurse -Force ".data", "var/cache", "var/log" -ErrorAction SilentlyContinue
    $appSecret = ""
    $postgresPassword = ""
    $adminClaimToken = ""
    $adminSshKey = ""
    Write-Host "  $escGreen✔$escReset $escBold${escWhite}Hard reset terminé. L'environnement est maintenant vierge.$escReset`n"
}

$deployLog = Join-Path $env:TEMP "gickers_deploy.log"

Invoke-QuietNative { git config --global --add safe.directory $installDir }

if (Test-Path ".git") {
    Run-LoggedStep -StepLabel "Mise à jour du projet gickers.sh vers la dernière version" -LogFile $deployLog -WorkDir $installDir -CommandBlock {
        Invoke-QuietNative { git remote add origin https://github.com/gickerssh/gickers.sh.git }
        if ($LASTEXITCODE -ne 0) {
            Invoke-QuietNative { git remote set-url origin https://github.com/gickerssh/gickers.sh.git }
        }
        git fetch --depth 1 origin main
        if ($LASTEXITCODE -ne 0) {
            Remove-Item -Recurse -Force ".git" -ErrorAction SilentlyContinue
            git init
            git remote add origin https://github.com/gickerssh/gickers.sh.git
            git fetch --depth 1 origin main
        }
        git reset --hard origin/main
        if ($LASTEXITCODE -ne 0) {
            git checkout -f -B main origin/main
        }
        if (-not (Test-Path "compose.yaml")) {
            throw "compose.yaml introuvable après mise à jour"
        }
    }
} elseif (-not (Test-Path "compose.yaml")) {
    Run-LoggedStep -StepLabel "Téléchargement du projet gickers.sh" -LogFile $deployLog -WorkDir $installDir -CommandBlock {
        if (-not (Get-Command git -ErrorAction SilentlyContinue)) {
            Write-Host "  $escPink!$escReset ${escBold}Git n'est pas installé. Tentative d'installation automatique...$escReset"
            if ($winPkgMgr -eq "winget") {
                winget install -e --id Git.Git --accept-package-agreements --accept-source-agreements --silent
            } elseif ($winPkgMgr -eq "choco") {
                choco install -y git
            } elseif ($winPkgMgr -eq "scoop") {
                scoop install git
            }
            $env:Path = [System.Environment]::GetEnvironmentVariable("Path","Machine") + ";" + [System.Environment]::GetEnvironmentVariable("Path","User")
            if (-not (Get-Command git -ErrorAction SilentlyContinue)) {
                throw "Git n'est pas installé ou introuvable dans le PATH système. Installez Git via winget, choco ou scoop."
            }
        }
        git config --global --add safe.directory $installDir
        if (Test-Path ".git") {
            git fetch --depth 1 origin main
            git reset --hard origin/main
        } else {
            git clone --depth 1 https://github.com/gickerssh/gickers.sh.git . 2>$null
            if ($LASTEXITCODE -ne 0 -or -not (Test-Path "compose.yaml")) {
                git init
                git config --global --add safe.directory $installDir
                git remote add origin https://github.com/gickerssh/gickers.sh.git 2>$null
                if ($LASTEXITCODE -ne 0) {
                    git remote set-url origin https://github.com/gickerssh/gickers.sh.git
                }
                git fetch --depth 1 origin main
                git checkout -f -B main origin/main
            }
        }
        if (-not (Test-Path "compose.yaml")) {
            throw "Échec du téléchargement Git de gickers.sh ($LASTEXITCODE)"
        }
    }
}

New-Item -ItemType Directory -Force -Path ".data", ".data/caddy/sites", "var", "var/cache", "var/log" | Out-Null

if ([string]::IsNullOrEmpty($appSecret)) {
    $appSecret = [System.Guid]::NewGuid().ToString("N")
}
if ([string]::IsNullOrEmpty($postgresPassword)) {
    $postgresPassword = [System.Guid]::NewGuid().ToString("N").Substring(0, 24)
}

$adminClaimToken = ""
if ([string]::IsNullOrEmpty($adminSshKey)) {
    $adminClaimToken = [System.Guid]::NewGuid().ToString("N")
}

if ((-not $hardReset) -and (Test-Path ".env.docker")) {
    $existingSecret = (Get-Content ".env.docker" | Where-Object { $_ -match '^APP_SECRET=(.+)' } | ForEach-Object { $matches[1] } | Select-Object -First 1)
    $existingPass = (Get-Content ".env.docker" | Where-Object { $_ -match '^POSTGRES_PASSWORD=(.+)' } | ForEach-Object { $matches[1] } | Select-Object -First 1)
    $existingToken = (Get-Content ".env.docker" | Where-Object { $_ -match '^SOFT_SERVE_INITIAL_ADMIN_TOKEN=(.+)' } | ForEach-Object { $matches[1].Trim('"') } | Select-Object -First 1)
    $existingKeys = (Get-Content ".env.docker" | Where-Object { $_ -match '^SOFT_SERVE_INITIAL_ADMIN_KEYS=(.+)' } | ForEach-Object { $matches[1].Trim('"') } | Select-Object -First 1)
    $existingAcmeEmail = (Get-Content ".env.docker" | Where-Object { $_ -match '^ACME_EMAIL=(.+)' } | ForEach-Object { $matches[1].Trim('"') } | Select-Object -First 1)
    $existingAcmeCa = (Get-Content ".env.docker" | Where-Object { $_ -match '^ACME_CA=(.+)' } | ForEach-Object { $matches[1].Trim('"') } | Select-Object -First 1)
    if ($existingSecret) { $appSecret = $existingSecret }
    if ($existingPass) { $postgresPassword = $existingPass }
    if ($existingToken -and [string]::IsNullOrEmpty($adminSshKey)) { $adminClaimToken = $existingToken }
    if ($existingKeys -and [string]::IsNullOrEmpty($adminSshKey)) { $adminSshKey = $existingKeys }
    if ($existingAcmeEmail -and [string]::IsNullOrEmpty($acmeEmail)) { $acmeEmail = $existingAcmeEmail }
    if ($existingAcmeCa) { $acmeCa = $existingAcmeCa }
}

$sshUrl = if ($sshPort -eq "22") { "ssh://$domain" } else { "ssh://${domain}:${sshPort}" }

if ([string]::IsNullOrEmpty($acmeEmail)) {
    $acmeEmail = "admin@$domain"
}
$acmeCa = if (-not [string]::IsNullOrEmpty($acmeCa)) { $acmeCa } else { "https://acme-v02.api.letsencrypt.org/directory" }

$envContent = @"
# Production Environment for Gickers.sh (Domain: $domain)
APP_ENV=prod
APP_DEBUG=0
APP_SECRET=$appSecret
POSTGRES_USER=$postgresUser
POSTGRES_PASSWORD=$postgresPassword
POSTGRES_DB=$postgresDb
HTTP_PORT=$httpPort
HTTPS_PORT=$httpsPort
SSH_PORT=$sshPort
APP_DOMAIN=$domain
SOFT_SERVE_HTTP_PUBLIC_URL=https://$domain
SOFT_SERVE_SSH_PUBLIC_URL=$sshUrl
CADDY_TLS=""
ACME_EMAIL=$acmeEmail
ACME_CA=$acmeCa
SOFT_SERVE_NAME=$appName
SOFT_SERVE_LFS_ENABLED=$lfsEnabled
SOFT_SERVE_ANON_ACCESS=$anonAccess
SOFT_SERVE_ALLOW_KEYLESS=$allowKeyless
SOFT_SERVE_INITIAL_ADMIN_KEYS="$adminSshKey"
SOFT_SERVE_INITIAL_ADMIN_TOKEN="$adminClaimToken"
SOFT_SERVE_ALLOW_SIGNUP=$allowSignup
DOCKER_HOST=tcp://deploy-dockerd:2375
DEPLOY_GATEWAY_HOST=deploy-dockerd
DEPLOY_DOCKER_RUNTIME=runsc
DEPLOY_GVISOR_PLATFORM=systrap
"@

Write-Utf8NoBomFile -Path (Join-Path (Get-Location).Path ".env.docker") -Content ($envContent + "`n")

Write-Host "  $escGreen✔$escReset $escBold$escWhite Configuration .env.docker initialisée.$escReset"

Run-LoggedStep -StepLabel "Construction des conteneurs Docker (PHP, gickers-ssh, FrankenPHP)" -LogFile $deployLog -WorkDir $installDir -CommandBlock {
    docker compose --env-file .env.docker build
}
Run-LoggedStep -StepLabel "Démarrage de PostgreSQL" -LogFile $deployLog -WorkDir $installDir -CommandBlock {
    docker compose --env-file .env.docker up -d postgres
}

Run-LoggedStep -StepLabel "Attente de disponibilité de PostgreSQL" -LogFile $deployLog -WorkDir $installDir -CommandBlock {
    $retry = 0
    $maxRetry = 30
    while ($retry -lt $maxRetry) {
        Invoke-QuietNative { docker compose --env-file .env.docker exec -T postgres pg_isready -U $postgresUser -d $postgresDb }
        if ($LASTEXITCODE -eq 0) {
            break
        }
        Start-Sleep -Seconds 1
        $retry++
    }
}

Run-LoggedStep -StepLabel "Exécution des migrations Doctrine & initialisation du serveur" -LogFile $deployLog -WorkDir $installDir -CommandBlock {
    docker compose --env-file .env.docker run -T --rm init
}
Run-LoggedStep -StepLabel "Démarrage complet de la stack (HTTP, SSH, Worker, Deploy-Engine)" -LogFile $deployLog -WorkDir $installDir -CommandBlock {
    docker compose --env-file .env.docker up -d
}


# E. Vérification de disponibilité SSL / HTTP et détection d'erreurs TLS Caddy
Verify-CaddySsl -Domain $domain -HttpsPort $httpsPort

Write-Host ""
$finalSshUrl = if ($sshPort -ne "22" -and -not [string]::IsNullOrEmpty($sshPort)) { "ssh://${domain}:${sshPort}" } else { "ssh://${domain}" }
$finalSshCmd = if ($sshPort -ne "22" -and -not [string]::IsNullOrEmpty($sshPort)) { "ssh -p $sshPort $domain" } else { "ssh $domain" }

Write-Host "  $escBold${escGreen}✓ Installation et déploiement de $appName terminés avec succès !$escReset"
Write-Host "  ${escMuted}Votre forge Git et plateforme de conteneurs est opérationnelle :$escReset"
Write-Host "    • Interface Web :   https://$domain"
Write-Host "    • Clone SSH :       git clone $finalSshUrl/<user>/<repo>.git"
Write-Host "    • Clone HTTP :      https://$domain/<user>/<repo>.git"
Write-Host "    • Accès CLI / TUI : $finalSshCmd"
Write-Host "    • Info serveur :    $finalSshCmd info`n"

if (-not [string]::IsNullOrEmpty($adminClaimToken)) {
    $sshPortOpt = if ($sshPort -ne "22") { "-p $sshPort " } else { "" }
    Write-Host "  $escBold${escGreen}🔑 Initialisation Administrateur (Token sécurisé à usage unique)$escReset"
    Write-Host "  ${escMuted}Initialisez votre compte administrateur depuis votre poste client :$escReset`n"
    Write-Host "    $escCyan${escBold}ssh $sshPortOpt$domain signup --token $adminClaimToken | iex$escReset`n"
    Write-Host "  ${escMuted}Sur Linux / macOS (Bash) :$escReset"
    Write-Host "    $escCyan${escBold}ssh $sshPortOpt$domain signup --token $adminClaimToken | bash$escReset`n"
}
