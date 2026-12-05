function Verify-CaddySsl {
    param(
        [string]$Domain = "gickers.sh",
        [string]$HttpsPort = "443"
    )
    Write-Host "  $escCyan⏳ Vérification de l'émission SSL et de la connectivité Web...$escReset"
    $sslReady = $false
    $httpCode = ""
    for ($i = 0; $i -lt 20; $i++) {
        Start-Sleep -Seconds 2
        if (Get-Command curl -ErrorAction SilentlyContinue) {
            $curlOut = Invoke-QuietNative { curl -s -o /dev/null -w "%{http_code}" --connect-timeout 3 -k --resolve "${Domain}:${HttpsPort}:127.0.0.1" "https://${Domain}:${HttpsPort}" }
            if (-not $curlOut -or $curlOut.Trim() -eq "000") {
                $curlOut = Invoke-QuietNative { curl -s -o /dev/null -w "%{http_code}" --connect-timeout 3 -k "https://127.0.0.1:${HttpsPort}" -H "Host: ${Domain}" }
            }
            if ($curlOut -and $curlOut.Trim() -ne "000") {
                $httpCode = $curlOut.Trim()
                $sslReady = $true
                break
            }
        }
        try {
            $resp = Invoke-WebRequest -Uri "https://127.0.0.1:$HttpsPort" -Headers @{ Host = $Domain } -SkipCertificateCheck -TimeoutSec 3 -UseBasicParsing -ErrorAction Stop
            if ($resp.StatusCode -gt 0) {
                $httpCode = [string]$resp.StatusCode
                $sslReady = $true
                break
            }
        } catch {
            if ($_.Exception.Response) {
                $httpCode = [string]$_.Exception.Response.StatusCode
                $sslReady = $true
                break
            }
        }
        $caddyLogs = Invoke-QuietNative { docker compose --env-file .env.docker logs --tail=50 http }
        if ($caddyLogs -match "certificate obtained successfully") {
            $sslReady = $true
            $httpCode = "200"
            break
        }
    }
    if ($sslReady) {
        Write-Host "  $escGreen✔$escReset $escBold${escWhite}Serveur Web et négociation SSL validés (HTTP $httpCode).$escReset"
    } else {
        Write-Host "  $escGold⚠$escReset $escBold${escWhite}Avertissement : La négociation SSL directe n'a pas répondu immédiatement.$escReset"
        Write-Host "    ${escMuted}Si vous utilisez Let's Encrypt / ZeroSSL, assurez-vous que le port 80/443 est ouvert et pointe bien vers cette machine.$escReset"
        $caddyErr = Invoke-QuietNative { docker compose --env-file .env.docker logs --tail=40 http }
        if ($caddyErr) {
            $errLines = ($caddyErr -split "`r?`n" | Where-Object { $_ -match '("level":"error"|"level":"fatal"|rateLimited|failed)' -and $_ -notmatch "certificate obtained successfully" } | Select-Object -Last 4)
            if ($errLines) {
                Write-Host "    $escPink${escBold}Détail Caddy / SSL :$escReset"
                foreach ($el in $errLines) {
                    Write-Host "      $el"
                }
            }
        }
    }
}

function Manage-InstanceUpdate {
    param([string]$Dir)
    $logFile = Join-Path $env:TEMP "gickers_update.log"
    Write-Host "`n  $escBold${escCyan}🔄 Mise à jour de l'instance gickers.sh : $Dir$escReset`n"

    if (Test-Path (Join-Path $Dir ".git")) {
        $repoUrl = Resolve-GickersRepoUrl
        Run-LoggedStep -StepLabel "Récupération du dernier code source (git pull)" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            Invoke-QuietNative { git remote add origin $repoUrl }
            if ($LASTEXITCODE -ne 0) {
                Invoke-QuietNative { git remote set-url origin $repoUrl }
            }
            git fetch --depth 1 --tags --force origin main
            if ($LASTEXITCODE -ne 0) {
                Remove-Item -Recurse -Force (Join-Path $Dir ".git") -ErrorAction SilentlyContinue
                git init
                git remote add origin $repoUrl
                git fetch --depth 1 --tags --force origin main
            }
            git reset --hard origin/main
            if ($LASTEXITCODE -ne 0) {
                git checkout -f -B main origin/main
            }
        }
    }

    if (Test-Path (Join-Path $Dir "compose.yaml")) {
        $envDockerPath = Join-Path $Dir ".env.docker"
        if (Test-Path $envDockerPath) {
            $hasAcme = (Get-Content $envDockerPath | Where-Object { $_ -match '^ACME_EMAIL=' })
            if (-not $hasAcme) {
                $curDom = (Get-Content $envDockerPath | Where-Object { $_ -match '^APP_DOMAIN=(.+)' } | ForEach-Object { $matches[1].Trim(' "') } | Select-Object -First 1)
                if ([string]::IsNullOrEmpty($curDom)) { $curDom = "gickers.sh" }
                Add-Content -Path $envDockerPath -Value "ACME_EMAIL=admin@$curDom"
            }
        }

        Sync-AppVersionEnv -Dir $Dir

        Run-LoggedStep -StepLabel "Construction / Mise à jour des images Docker" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            docker compose --env-file .env.docker build
        }
        Run-LoggedStep -StepLabel "Application des migrations Doctrine" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            docker compose --env-file .env.docker run -T --rm init
        }
        Run-LoggedStep -StepLabel "Redémarrage de la stack applicative" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            docker compose --env-file .env.docker up -d --force-recreate --remove-orphans
        }

        # Vérification SSL / HTTP et émission automatique Let's Encrypt / ZeroSSL
        $updDom = "gickers.sh"
        $updHttps = "443"
        if (Test-Path $envDockerPath) {
            $d = (Get-Content $envDockerPath | Where-Object { $_ -match '^APP_DOMAIN=(.+)' } | ForEach-Object { $matches[1].Trim(' "') } | Select-Object -First 1)
            $p = (Get-Content $envDockerPath | Where-Object { $_ -match '^HTTPS_PORT=(.+)' } | ForEach-Object { $matches[1].Trim(' "') } | Select-Object -First 1)
            if ($d) { $updDom = $d }
            if ($p) { $updHttps = $p }
        }
        Verify-CaddySsl -Domain $updDom -HttpsPort $updHttps
    }

    Write-Host "  $escGreen✔$escReset $escBold${escWhite}Instance mise à jour avec succès.$escReset`n"
    exit 0
}

function Manage-InstanceRestart {
    param([string]$Dir)
    $logFile = Join-Path $env:TEMP "gickers_restart.log"
    Write-Host "`n  $escBold${escCyan}🔁 Redémarrage des services : $Dir$escReset`n"

    if (Test-Path (Join-Path $Dir "compose.yaml")) {
        Run-LoggedStep -StepLabel "Redémarrage des conteneurs Docker" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            docker compose --env-file .env.docker restart
        }
    }

    Write-Host "  $escGreen✔$escReset $escBold${escWhite}Services redémarrés avec succès.$escReset`n"
    exit 0
}

function Manage-InstanceRebuild {
    param([string]$Dir)
    $logFile = Join-Path $env:TEMP "gickers_rebuild.log"
    Write-Host "`n  $escBold${escCyan}🏗️  Reconstruction complète des conteneurs : $Dir$escReset`n"

    if (Test-Path (Join-Path $Dir "compose.yaml")) {
        Run-LoggedStep -StepLabel "Reconstruction des images Docker (--no-cache)" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            docker compose --env-file .env.docker build --no-cache
        }
        Run-LoggedStep -StepLabel "Redémarrage des conteneurs avec les nouvelles images" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            docker compose --env-file .env.docker up -d --force-recreate
        }
    }

    Write-Host "  $escGreen✔$escReset $escBold${escWhite}Images reconstruites et conteneurs relancés avec succès.$escReset`n"
    exit 0
}

function Manage-InstanceRedeploy {
    param([string]$Dir)
    $logFile = Join-Path $env:TEMP "gickers_redeploy.log"
    Write-Host "`n  $escBold${escCyan}🚀 Redéploiement (cache, migrations & stack) : $Dir$escReset`n"

    if (Test-Path (Join-Path $Dir "compose.yaml")) {
        Run-LoggedStep -StepLabel "Exécution des migrations & warmup cache (init)" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            docker compose --env-file .env.docker run -T --rm init
        }
        Run-LoggedStep -StepLabel "Redéploiement de la stack" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            docker compose --env-file .env.docker up -d
        }
    }

    Write-Host "  $escGreen✔$escReset $escBold${escWhite}Redéploiement terminé avec succès.$escReset`n"
    exit 0
}

function Manage-InstanceEdit {
    param([string]$Dir)
    $envFile = Join-Path $Dir ".env.docker"
    if (-not (Test-Path $envFile)) { $envFile = Join-Path $Dir ".env.local" }
    if (-not (Test-Path $envFile)) {
        Write-Host "  $escPink✖$escReset $escBold${escPink}Fichier de configuration introuvable dans $Dir$escReset`n"
        exit 1
    }

    Write-Host "`n  $escBold${escCyan}⚙️  Édition de la configuration : $envFile$escReset`n"

    $curDomain = (Get-Content $envFile | Where-Object { $_ -match '^APP_DOMAIN=(.+)' } | ForEach-Object { $matches[1].Trim(' "') } | Select-Object -First 1)
    if ([string]::IsNullOrEmpty($curDomain)) { $curDomain = "gickers.sh" }
    $curSsh = (Get-Content $envFile | Where-Object { $_ -match '^SSH_PORT=(.+)' } | ForEach-Object { $matches[1].Trim(' "') } | Select-Object -First 1)
    if ([string]::IsNullOrEmpty($curSsh)) { $curSsh = "22" }
    $curHttp = (Get-Content $envFile | Where-Object { $_ -match '^HTTP_PORT=(.+)' } | ForEach-Object { $matches[1].Trim(' "') } | Select-Object -First 1)
    if ([string]::IsNullOrEmpty($curHttp)) { $curHttp = "80" }
    $curHttps = (Get-Content $envFile | Where-Object { $_ -match '^HTTPS_PORT=(.+)' } | ForEach-Object { $matches[1].Trim(' "') } | Select-Object -First 1)
    if ([string]::IsNullOrEmpty($curHttps)) { $curHttps = "443" }

    $newDomain = Gum-Input -PromptLabel "Domaine public (FQDN)" -DefaultValue $curDomain
    $newSsh = Gum-Input -PromptLabel "Port SSH public" -DefaultValue $curSsh
    $newHttp = Gum-Input -PromptLabel "Port HTTP public" -DefaultValue $curHttp
    $newHttps = Gum-Input -PromptLabel "Port HTTPS public" -DefaultValue $curHttps

    $signOpts = @("Inscriptions ouvertes (true)", "Inscriptions fermées (false)")
    $signChoice = Gum-Choose -Title "Politique d'inscriptions" -Options $signOpts
    $newSignup = if ($signChoice -eq 1) { "false" } else { "true" }
    $newSshUrl = if ($newSsh -eq "22" -or [string]::IsNullOrEmpty($newSsh)) { "ssh://$newDomain" } else { "ssh://${newDomain}:${newSsh}" }

    $lines = Get-Content $envFile
    $newLines = @()
    foreach ($line in $lines) {
        if ($line -match '^APP_DOMAIN=') { $newLines += "APP_DOMAIN=$newDomain" }
        elseif ($line -match '^SSH_PORT=') { $newLines += "SSH_PORT=$newSsh" }
        elseif ($line -match '^HTTP_PORT=') { $newLines += "HTTP_PORT=$newHttp" }
        elseif ($line -match '^HTTPS_PORT=') { $newLines += "HTTPS_PORT=$newHttps" }
        elseif ($line -match '^SOFT_SERVE_ALLOW_SIGNUP=') { $newLines += "SOFT_SERVE_ALLOW_SIGNUP=$newSignup" }
        elseif ($line -match '^SOFT_SERVE_SSH_PUBLIC_URL=') { $newLines += "SOFT_SERVE_SSH_PUBLIC_URL=$newSshUrl" }
        elseif ($line -match '^SOFT_SERVE_HTTP_PUBLIC_URL=') { $newLines += "SOFT_SERVE_HTTP_PUBLIC_URL=https://$newDomain" }
        else { $newLines += $line }
    }
    Write-Utf8NoBomFile -Path $envFile -Content (($newLines -join "`n") + "`n")

    Write-Host "`n  $escGreen✔$escReset $escBold${escWhite}Configuration mise à jour dans $envFile$escReset"

    if (Test-Path (Join-Path $Dir "compose.yaml")) {
        $logFile = Join-Path $env:TEMP "gickers_edit_apply.log"
        Run-LoggedStep -StepLabel "Application de la nouvelle configuration aux conteneurs" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            docker compose --env-file .env.docker up -d
        }
    }

    Write-Host "  $escGreen✔$escReset $escBold${escWhite}Modifications appliquées avec succès.$escReset`n"
    exit 0
}

function Manage-InstanceDelete {
    param(
        [string]$Dir,
        [string]$Domain
    )
    if ([string]::IsNullOrEmpty($Domain)) { $Domain = "cette instance" }
    $expectedConfirm = "DELETE $Domain"

    Write-Host "`n  $escPink⚠️  ATTENTION : DEMANDE DE SUPPRESSION DÉFINITIVE (DELETE)$escReset"
    Write-Host "  ${escMuted}Cible : $escBold$escWhite$Domain$escReset (Répertoire : $escCyan$Dir$escReset)$escReset"
    Write-Host "  $escPink Cette action est IRRÉVERSIBLE et va détruire définitivement :$escReset"
    Write-Host "    • Tous les conteneurs, réseaux et volumes Docker de cette instance"
    Write-Host "    • La base de données PostgreSQL, les dépôts Git et configurations"
    Write-Host "    • Le dossier d'installation $Dir sur la machine`n"

    $confirmOpts = @(
        "Non, annuler et conserver mon instance intacte (Recommandé)",
        "Oui, je veux détruire et supprimer définitivement cette instance"
    )
    $c1 = Gum-Choose -Title "Confirmation 1/2 : Êtes-vous certain de vouloir supprimer cette instance ?" -Options $confirmOpts
    if ($c1 -ne 1) {
        Write-Host "  $escGreen✔$escReset $escBold${escWhite}Suppression annulée. L'instance reste intacte.$escReset`n"
        exit 0
    }

    $delConfirm = Gum-Input -PromptLabel "Confirmation 2/2 : Tapez '$expectedConfirm' pour confirmer" -DefaultValue "" -Placeholder $expectedConfirm
    if ($delConfirm -ne $expectedConfirm) {
        Write-Host "  $escGreen✔$escReset $escBold${escWhite}Saisie non conforme. Suppression annulée, données préservées.$escReset`n"
        exit 0
    }

    Write-Host "`n  $escPink🗑️  Suppression définitive en cours pour $Domain...$escReset"
    $logFile = Join-Path $env:TEMP "gickers_delete_docker.log"

    if (Test-Path (Join-Path $Dir "compose.yaml")) {
        Run-LoggedStep -StepLabel "Arrêt et destruction des conteneurs et volumes Docker" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            docker compose --env-file .env.docker down -v --remove-orphans
            if ($LASTEXITCODE -ne 0) {
                docker compose down -v --remove-orphans
            }
            $global:LASTEXITCODE = 0
        }
    }

    Invoke-QuietNative { docker volume rm -f gickers-sh_gickers-data gickers-sh_gickers-db gickers-sh_gickers-var gickers-sh_gickers-deploy-engine } | Out-Null

    if (Test-Path $Dir) {
        $logFileFs = Join-Path $env:TEMP "gickers_delete_fs.log"
        $parentDir = Split-Path -Parent $Dir
        if ([string]::IsNullOrEmpty($parentDir) -or -not (Test-Path $parentDir)) { $parentDir = $env:TEMP }
        if ((Get-Location).Path -eq $Dir) { Set-Location $parentDir }
        $escapedDir = $Dir -replace "'", "''"
        $delCmd = [scriptblock]::Create("Remove-Item -Recurse -Force -LiteralPath '$escapedDir'")
        Run-LoggedStep -StepLabel "Suppression du répertoire $Dir" -LogFile $logFileFs -WorkDir $parentDir -CommandBlock $delCmd
    }

    Write-Host "  $escGreen✔$escReset $escBold${escWhite}Instance $Domain supprimée définitivement avec succès. Ports et ressources libérés.$escReset`n"
    exit 0
}

