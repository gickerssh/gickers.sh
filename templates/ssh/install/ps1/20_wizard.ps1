# ==============================================================================
# INVENTAIRE EN AMONT DES INSTANCES GICKERS.SH & CHOIX D'ACTION
# ==============================================================================
$existingInstall = $false
$existingDomain = ""
$createNewInstance = $false

$detectedDirs = [System.Collections.Generic.List[string]]::new()
$candidatePaths = [System.Collections.Generic.List[string]]::new()

if (-not [string]::IsNullOrEmpty($installDir)) { $candidatePaths.Add($installDir) }
$candidatePaths.Add((Get-Location).Path)
$candidatePaths.Add((Join-Path $HOME "gickers.sh"))
$candidatePaths.Add("C:\gickers")
$candidatePaths.Add("C:\gickers.sh")

# Détection Docker Compose via labels de conteneurs et images officielles
if ($dockerInstalled -eq 1) {
    $dockerDirs = Invoke-QuietNative { docker ps -a --filter "ancestor=gickers-sh:latest" --format '{{ index .Labels "com.docker.compose.project.working_dir" }}' }
    if ($dockerDirs) {
        foreach ($d in ($dockerDirs -split "`r?`n")) {
            if (-not [string]::IsNullOrWhiteSpace($d) -and (Test-Path $d)) {
                $candidatePaths.Add($d.Trim())
            }
        }
    }
    $dockerDirs2 = Invoke-QuietNative { docker ps -a --filter "label=com.docker.compose.project=gickers-sh" --format '{{ index .Labels "com.docker.compose.project.working_dir" }}' }
    if ($dockerDirs2) {
        foreach ($d in ($dockerDirs2 -split "`r?`n")) {
            if (-not [string]::IsNullOrWhiteSpace($d) -and (Test-Path $d)) {
                $candidatePaths.Add($d.Trim())
            }
        }
    }
}

# Filtrage et déduplication
foreach ($cDir in $candidatePaths) {
    if ([string]::IsNullOrWhiteSpace($cDir) -or -not (Test-Path $cDir)) { continue }
    $hasCompose = (Test-Path (Join-Path $cDir "compose.yaml")) -or (Test-Path (Join-Path $cDir "docker-compose.yml"))
    $hasEnv = (Test-Path (Join-Path $cDir ".env.docker")) -or (Test-Path (Join-Path $cDir ".env.local"))
    if ($hasCompose -or $hasEnv) {
        $fullPath = (Get-Item $cDir).FullName
        if (-not $detectedDirs.Contains($fullPath)) {
            $detectedDirs.Add($fullPath)
        }
    }
}

# Collecte des métadonnées et runtime state pour chaque instance
$detectedDomains = [System.Collections.Generic.List[string]]::new()
$detectedLabels = [System.Collections.Generic.List[string]]::new()

foreach ($dPath in $detectedDirs) {
    $instDom = ""
    $envDocker = Join-Path $dPath ".env.docker"
    $envLocal = Join-Path $dPath ".env.local"
    if (Test-Path $envDocker) {
        $m = (Get-Content $envDocker | Where-Object { $_ -match '^APP_DOMAIN=(.+)' } | ForEach-Object { $matches[1].Trim(' "') } | Select-Object -First 1)
        if ($m) { $instDom = $m }
    } elseif (Test-Path $envLocal) {
        $m = (Get-Content $envLocal | Where-Object { $_ -match '^APP_DOMAIN=(.+)' } | ForEach-Object { $matches[1].Trim(' "') } | Select-Object -First 1)
        if ($m) { $instDom = $m }
    }
    if ([string]::IsNullOrEmpty($instDom)) { $instDom = "domaine non spécifié" }
    $detectedDomains.Add($instDom)

    $instState = "Arrêté"
    if ($dockerInstalled -eq 1) {
        $cList = Invoke-QuietNative { docker ps -a --filter "label=com.docker.compose.project.working_dir=$dPath" -q }
        if ($cList) {
            $totalCnt = ($cList -split "`r?`n" | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }).Count
            $rList = Invoke-QuietNative { docker ps --filter "label=com.docker.compose.project.working_dir=$dPath" -q }
            $runningCnt = if ($rList) { ($rList -split "`r?`n" | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }).Count } else { 0 }
            if ($totalCnt -gt 0) {
                if ($runningCnt -gt 0) {
                    $instState = "Docker actif (${runningCnt}/${totalCnt} UP)"
                } else {
                    $instState = "Docker arrêté (0/${totalCnt})"
                }
            }
        }
    }

    $instSsh = "22"
    if (Test-Path $envDocker) {
        $s = (Get-Content $envDocker | Where-Object { $_ -match '^SSH_PORT=(.+)' } | ForEach-Object { $matches[1].Trim(' "') } | Select-Object -First 1)
        if ($s) { $instSsh = $s }
    }

    $detectedLabels.Add("$dPath • $instDom [$instState] (SSH: $instSsh)")
}

# Mise à jour directe si --update est passé en argument
if ($doUpdate -and $detectedDirs.Count -gt 0) {
    Manage-InstanceUpdate -Dir $detectedDirs[0]
    exit 0
}

if ($detectedDirs.Count -gt 0 -and -not $nonInteractive) {
    $targetIndex = 0
    if ($detectedDirs.Count -gt 1) {
        $instPickerOpts = @()
        for ($i = 0; $i -lt $detectedDirs.Count; $i++) {
            if ($i -eq 0) {
                $instPickerOpts += "Gérer l'instance : $($detectedLabels[$i]) [Recommandé]"
            } else {
                $instPickerOpts += "Gérer l'instance : $($detectedLabels[$i])"
            }
        }
        $instPickerOpts += "Créer et déployer une NOUVELLE instance gickers.sh indépendante"

        $targetIndex = Gum-Choose -Title "Instances gickers.sh détectées sur cette machine" -Options $instPickerOpts
        if ($targetIndex -ge $detectedDirs.Count) {
            $existingInstall = $false
            $createNewInstance = $true
            $installDir = ""
        } else {
            $existingInstall = $true
            $installDir = $detectedDirs[$targetIndex]
            $existingDomain = $detectedDomains[$targetIndex]
            $domain = $existingDomain
        }
    } else {
        $existingInstall = $true
        $installDir = $detectedDirs[0]
        $existingDomain = $detectedDomains[0]
        $domain = $existingDomain
    }

    if ($existingInstall) {
        $actionOpts = @(
            "Mettre à jour l'application (Update) [Recommandé]",
            "Redémarrer les services (Restart)",
            "Reconstruire les conteneurs (Rebuild)",
            "Redéployer / Réappliquer migrations & cache (Redeploy)",
            "Éditer la configuration (.env.docker / domaine / ports)",
            "Réinitialisation complète / Hard Reset (⚠️  Supprime base de données et dépôts)",
            "Supprimer définitivement cette instance / Delete (⚠️  Détruit conteneurs, volumes et dossier)",
            "Créer et déployer une NOUVELLE instance gickers.sh indépendante"
        )
        $actionTitle = "Gestion de l'instance : $existingDomain ($installDir)"
        $actionSel = Gum-Choose -Title $actionTitle -Options $actionOpts
        $selectedAction = $actionOpts[$actionSel]

        if ($selectedAction -match "Update") {
            Manage-InstanceUpdate -Dir $installDir
        } elseif ($selectedAction -match "Restart") {
            Manage-InstanceRestart -Dir $installDir
        } elseif ($selectedAction -match "Rebuild") {
            Manage-InstanceRebuild -Dir $installDir
        } elseif ($selectedAction -match "Redeploy") {
            Manage-InstanceRedeploy -Dir $installDir
        } elseif ($selectedAction -match "Éditer") {
            Manage-InstanceEdit -Dir $installDir
        } elseif ($selectedAction -match "Hard Reset") {
            $hardReset = $true
        } elseif ($selectedAction -match "Delete") {
            Manage-InstanceDelete -Dir $installDir -Domain $existingDomain
        } elseif ($selectedAction -match "NOUVELLE instance") {
            $existingInstall = $false
            $createNewInstance = $true
            $installDir = ""
            $existingDomain = ""
        }
    }
}

if ($hardReset -and -not $nonInteractive) {
    $targetResetDomain = if (-not [string]::IsNullOrEmpty($existingDomain)) { $existingDomain } else { $domain }
    $expectedConfirmPhrase = "HARD RESET $targetResetDomain"

    Write-Host "`n  $escPink⚠️  ATTENTION : DEMANDE DE RÉINITIALISATION COMPLÈTE (HARD RESET)$escReset"
    Write-Host "  ${escMuted}Cible : $escBold$escWhite$targetResetDomain$escReset (Répertoire : $escCyan$installDir$escReset)$escReset"
    Write-Host "  $escPink Cette action est IRRÉVERSIBLE et va détruire définitivement :$escReset"
    Write-Host "    • Tous les dépôts Git hébergés et objets Git LFS de cette instance"
    Write-Host "    • La base PostgreSQL (utilisateurs, comptes, clés SSH, tickets)"
    Write-Host "    • Les conteneurs et volumes Docker associés à cette instance"
    Write-Host "    • La configuration de production .env.docker actuelle`n"

    $confirmOpts = @(
        "Non, annuler et conserver mes données intactes (Recommandé)",
        "Oui, je comprends les risques et souhaite réinitialiser"
    )
    $confirm1 = Gum-Choose -Title "Confirmation 1/2 : Êtes-vous sûr de vouloir supprimer TOUTES les données de $targetResetDomain ?" -Options $confirmOpts
    if ($confirm1 -ne 1) {
        Write-Host "  $escGreen✔$escReset $escBold${escWhite}Réinitialisation annulée. Vos données sont préservées intactes.$escReset`n"
        $hardReset = $false
        exit 0
    } else {
        $resetConfirm = Gum-Input -PromptLabel "Confirmation 2/2 : Tapez '$expectedConfirmPhrase' pour confirmer" -DefaultValue "" -Placeholder $expectedConfirmPhrase
        if ($resetConfirm -eq $expectedConfirmPhrase) {
            $hardReset = $true
            Write-Host "  $escPink✔$escReset $escBold${escWhite}Double confirmation validée. Hard reset enclenché pour $targetResetDomain.$escReset`n"
        } else {
            Write-Host "  $escGreen✔$escReset $escBold${escWhite}Saisie non conforme ('$resetConfirm' != '$expectedConfirmPhrase'). Réinitialisation annulée, données préservées.$escReset`n"
            $hardReset = $false
            exit 0
        }
    }
}

if (-not $nonInteractive) {
    # 0. User & Isolation choice
    $userOpts = @(
        "Utiliser l'utilisateur Windows actuel ($env:USERNAME) [Recommandé]",
        "Spécifier un compte ou utilisateur de service dédié..."
    )
    $userChoice = Gum-Choose -Title "Compte d'exécution pour gickers.sh" -Options $userOpts
    if ($userChoice -eq 1) {
        $systemUser = Gum-Input -PromptLabel "Nom du compte utilisateur" -DefaultValue "gickers"
    }

    # 1. Étape Docker
    if ($dockerInstalled -eq 1) {
        Write-Host "  $escGreen✔$escReset $escBold${escWhite}Docker Desktop / Engine déjà installé et actif.$escReset"
    } else {
        $installAutoLabel = switch ($winPkgMgr) {
            "winget" { "[Auto-Install] Installer Docker Desktop via winget (Recommandé)" }
            "choco"  { "[Auto-Install] Installer Docker Desktop via Chocolatey (Recommandé)" }
            "scoop"  { "[Auto-Install] Installer Docker Desktop via Scoop (Recommandé)" }
            default  { "[Auto-Install] Télécharger et installer Docker Desktop" }
        }
        $dockerOpts = @(
            $installAutoLabel,
            "[Afficher les commandes] Voir les commandes d'installation (winget, choco, scoop)",
            "[Ignorer cette étape] J'installerai Docker plus tard manuellement"
        )
        $dockerChoice = Gum-Choose -Title "Docker non détecté sur cette machine" -Options $dockerOpts
        if ($dockerChoice -eq 0) {
            Run-LoggedStep -StepLabel "Installation automatique de Docker Desktop" -LogFile (Join-Path $env:TEMP "gickers_win_docker.log") -WorkDir $installDir -CommandBlock {
                if ($winPkgMgr -eq "winget") {
                    winget install -e --id Docker.DockerDesktop --accept-package-agreements --accept-source-agreements --silent
                } elseif ($winPkgMgr -eq "choco") {
                    choco install -y docker-desktop
                } elseif ($winPkgMgr -eq "scoop") {
                    scoop bucket add extras 2>$null
                    scoop install docker-desktop
                } else {
                    Write-Host "Aucun gestionnaire (winget/choco/scoop) détecté. Veuillez installer Docker Desktop manuellement."
                }
            }
        } elseif ($dockerChoice -eq 1) {
            Write-Host "`n  $escBold${escCyan}Commandes d'installation selon votre gestionnaire préféré :$escReset"
            Write-Host "    $escGold• winget :  winget install -e --id Docker.DockerDesktop$escReset"
            Write-Host "    $escGold• choco  :  choco install -y docker-desktop$escReset"
            Write-Host "    $escGold• scoop  :  scoop bucket add extras && scoop install docker-desktop$escReset"
            Write-Host "    ou téléchargez l'installateur officiel : https://www.docker.com/products/docker-desktop/`n"
        }
    }

    # 2. Pare-feu Windows
    $fwOpts = @(
        "[Exécution automatique] Ouvrir les ports Web ($httpPort, $httpsPort) et Git SSH ($sshPort) dans le pare-feu Windows",
        "[Ignorer cette étape] Je gère mes règles de pare-feu moi-même",
        "[Afficher les commandes] Voir les commandes PowerShell de configuration du pare-feu"
    )
    $fwChoice = Gum-Choose -Title "Pare-feu Windows Defender" -Options $fwOpts
    if ($fwChoice -eq 2) {
        Write-Host "`n  $escBold${escCyan}Commandes PowerShell du pare-feu Windows :$escReset"
        Write-Host "    New-NetFirewallRule -DisplayName 'Gickers HTTP' -Direction Inbound -LocalPort $httpPort -Protocol TCP -Action Allow"
        Write-Host "    New-NetFirewallRule -DisplayName 'Gickers HTTPS' -Direction Inbound -LocalPort $httpsPort -Protocol TCP -Action Allow"
        Write-Host "    New-NetFirewallRule -DisplayName 'Gickers Git SSH' -Direction Inbound -LocalPort $sshPort -Protocol TCP -Action Allow`n"
        $stepFirewall = "show"
    } elseif ($fwChoice -eq 1) {
        $stepFirewall = "skip"
    } else {
        $stepFirewall = "auto"
    }

    # 3. Paramètres applicatifs
    $domain = Gum-Input -PromptLabel "Domaine public (FQDN)" -DefaultValue $domain -Placeholder "ex: gickers.sh ou code.mon-domaine.com"
    $domain = $domain.Trim()

    $appName = Gum-Input -PromptLabel "Nom d'usage de la forge" -DefaultValue $appName -Placeholder "ex: Gickers.sh"

    if ([string]::IsNullOrEmpty($installDir)) {
        $installDir = Join-Path $HOME "gickers.sh"
    }
    $installDir = Gum-Input -PromptLabel "Répertoire d'installation" -DefaultValue $installDir

    $sshOpts = @(
        "Port 22 (Standard Git)",
        "Port 2223 (Port alternatif)",
        "Port personnalisé..."
    )
    $sshChoice = Gum-Choose -Title "Port SSH public pour Git" -Options $sshOpts
    if ($sshChoice -eq 0) { $sshPort = "22" }
    elseif ($sshChoice -eq 1) { $sshPort = "2223" }
    else { $sshPort = Gum-Input -PromptLabel "Numéro de port SSH" -DefaultValue "2222" }

    $adminUser = Gum-Input -PromptLabel "Nom d'utilisateur administrateur" -DefaultValue $adminUser

    # 4. Variables d'environnement & Secrets (Valeurs Intelligentes)
    $existingEnvPath = Join-Path $installDir ".env.docker"
    if ((-not $hardReset) -and (Test-Path $existingEnvPath)) {
        $prevSecret = (Get-Content $existingEnvPath | Where-Object { $_ -match '^APP_SECRET=(.+)' } | ForEach-Object { $matches[1] } | Select-Object -First 1)
        $prevPass = (Get-Content $existingEnvPath | Where-Object { $_ -match '^POSTGRES_PASSWORD=(.+)' } | ForEach-Object { $matches[1] } | Select-Object -First 1)
        if ($prevSecret) { $appSecret = $prevSecret }
        if ($prevPass) { $postgresPassword = $prevPass }
    }
    if ([string]::IsNullOrEmpty($appSecret)) {
        $appSecret = [System.Guid]::NewGuid().ToString("N")
    }
    if ([string]::IsNullOrEmpty($postgresPassword)) {
        $postgresPassword = [System.Guid]::NewGuid().ToString("N").Substring(0, 24)
    }

    $envOpts = @(
        "Conserver ces valeurs recommandées (Automatique & Sécurisé - Entrée rapide)",
        "Personnaliser les variables d'environnement (Secret, Base de données)..."
    )
    $envChoice = Gum-Choose -Title "Variables d'environnement & Secrets" -Options $envOpts
    if ($envChoice -eq 1) {
        $appSecret = Gum-Input -PromptLabel "Clé APP_SECRET (Symfony)" -DefaultValue $appSecret
        $postgresUser = Gum-Input -PromptLabel "Utilisateur PostgreSQL" -DefaultValue $postgresUser
        $postgresPassword = Gum-Input -PromptLabel "Mot de passe PostgreSQL" -DefaultValue $postgresPassword
        $postgresDb = Gum-Input -PromptLabel "Nom de la base PostgreSQL" -DefaultValue $postgresDb
    }

    # 5. Summary & Confirmation
    Write-Host "`n  $escBold${escCyan}Configuration finale du déploiement :$escReset"
    Write-Host "    • Utilisateur :   $escBold$escGreen$systemUser$escReset"
    Write-Host "    • Domaine :       $escBold$escWhite$domain$escReset"
    Write-Host "    • Application :   $escBold$escWhite$appName$escReset"
    Write-Host "    • Répertoire :    $escGold$installDir$escReset"
    Write-Host "    • Port SSH :      $escCyan$sshPort$escReset"
    Write-Host "    • Administrateur: $escGreen@$adminUser$escReset`n"

    $confirmed = Gum-Confirm -PromptLabel "Lancer l'installation et le déploiement sur cette machine ?" -DefaultYes $true
    if (-not $confirmed) {
        Write-Host "`n  $escCyanℹ$escReset $escMuted Déploiement annulé.$escReset`n"
        exit 0
    }
}

if ($dryRun) {
    Write-Host "`n  $escGreen✔$escReset $escBold${escGreen}[DRY-RUN] Validation réussie. Aucune modification.$escReset`n"
    exit 0
}
