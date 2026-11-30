# ==============================================================================
#  gickers.sh — One-Shot Production Installer & Deployment Wizard (Windows PowerShell)
#  Inspired by Charmbracelet Gum (TokyoNight High Contrast Theme)
# ==============================================================================
$ErrorActionPreference = "Stop"

$env:GIT_CONFIG_COUNT = "1"
$env:GIT_CONFIG_KEY_0 = "safe.directory"
$env:GIT_CONFIG_VALUE_0 = "*"

$esc = [char]27
$escCyan = "$esc[1;38;2;125;207;255m"      # #7dcfff
$escPink = "$esc[1;38;2;247;118;142m"      # #f7768e
$escGreen = "$esc[1;38;2;115;218;202m"     # #73daca
$escGold = "$esc[1;38;2;224;175;104m"      # #e0af68
$escWhite = "$esc[1;38;2;192;202;245m"     # #c0caf5
$escMuted = "$esc[38;2;169;177;214m"       # #a9b1d6
$escDim = "$esc[38;2;86;95;137m"           # #565f89
$escBold = "$esc[1m"
$escReset = "$esc[0m"

# TokyoNight Background Styling
$escSelect = "$esc[48;2;41;46;66m"        # #292e42
$escInput = "$esc[48;2;36;40;59m"          # #24283b
$escBadge = "$esc[48;2;59;66;97m"          # #3b4261

function Gum-Choose {
    param(
        [string]$Title,
        [string[]]$Options,
        [int]$DefaultIndex = 0
    )
    $idx = $DefaultIndex
    $count = $Options.Length

    $isInteractive = $true
    try {
        $null = [Console]::KeyAvailable
    } catch {
        $isInteractive = $false
    }

    if (-not $isInteractive) {
        for ($i = 0; $i -lt $count; $i++) {
            Write-Host "  [$($i + 1)] $($Options[$i])"
        }
        $choice = Read-Host "  Votre choix [1]"
        if ($choice -eq "2") { return 1 }
        if ($choice -eq "3") { return 2 }
        if ($choice -eq "4") { return 3 }
        if ($choice -eq "5") { return 4 }
        if ($choice -eq "6") { return 5 }
        return 0
    }

    Write-Host "`n  $escPink?$escReset $escBold$escWhite$Title$escReset"

    function Draw-Items {
        for ($i = 0; $i -lt $count; $i++) {
            if ($i -eq $idx) {
                Write-Host -NoNewline "    $escSelect $escPink❯ $escBold$escCyan$($Options[$i]) $escReset`n"
            } else {
                Write-Host -NoNewline "      $escMuted$($Options[$i])$escReset`n"
            }
        }
    }

    Write-Host -NoNewline "$esc[?25l"
    Draw-Items

    while ($true) {
        $key = [System.Console]::ReadKey($true)
        if ($key.Key -eq [System.ConsoleKey]::UpArrow -or $key.Key -eq [System.ConsoleKey]::K) {
            $idx = ($idx - 1 + $count) % $count
            Write-Host -NoNewline "$esc[$($count)A"
            Draw-Items
        } elseif ($key.Key -eq [System.ConsoleKey]::DownArrow -or $key.Key -eq [System.ConsoleKey]::J) {
            $idx = ($idx + 1) % $count
            Write-Host -NoNewline "$esc[$($count)A"
            Draw-Items
        } elseif ($key.Key -eq [System.ConsoleKey]::Enter) {
            break
        } elseif ($key.KeyChar -eq '1' -and $count -ge 1) {
            $idx = 0; break
        } elseif ($key.KeyChar -eq '2' -and $count -ge 2) {
            $idx = 1; break
        } elseif ($key.KeyChar -eq '3' -and $count -ge 3) {
            $idx = 2; break
        } elseif ($key.KeyChar -eq '4' -and $count -ge 4) {
            $idx = 3; break
        } elseif ($key.KeyChar -eq '5' -and $count -ge 5) {
            $idx = 4; break
        } elseif ($key.KeyChar -eq '6' -and $count -ge 6) {
            $idx = 5; break
        }
    }

    $totalLines = $count + 1
    Write-Host -NoNewline "`r$esc[$($totalLines)A$esc[J"
    Write-Host -NoNewline "$esc[?25h"
    Write-Host "  $escGreen✔$escReset $escBold$escWhite$Title$escReset : $escBadge $escBold$escCyan$($Options[$idx]) $escReset"

    return $idx
}

function Gum-Input {
    param(
        [string]$PromptLabel,
        [string]$DefaultValue = "",
        [string]$Placeholder = ""
    )
    if ([string]::IsNullOrEmpty($Placeholder)) { $Placeholder = $DefaultValue }

    $isInteractive = $true
    try { $null = [Console]::KeyAvailable } catch { $isInteractive = $false }
    if (-not $isInteractive) {
        $in = Read-Host "  $PromptLabel [$DefaultValue]"
        if ([string]::IsNullOrWhiteSpace($in)) { return $DefaultValue }
        return $in
    }

    $inputStr = ""
    function Redraw-Input {
        Write-Host -NoNewline "`r$esc[2K  $escPink❯$escReset $escBold$escWhite$PromptLabel$escReset : "
        if ([string]::IsNullOrEmpty($inputStr)) {
            Write-Host -NoNewline "$escInput $escDim$Placeholder $escReset$esc[$($Placeholder.Length + 2)D"
        } else {
            Write-Host -NoNewline "$escInput $escGold$inputStr $escReset"
        }
    }

    Redraw-Input
    while ($true) {
        $k = [System.Console]::ReadKey($true)
        if ($k.Key -eq [System.ConsoleKey]::Enter) {
            break
        } elseif ($k.Key -eq [System.ConsoleKey]::Backspace) {
            if ($inputStr.Length -gt 0) {
                $inputStr = $inputStr.Substring(0, $inputStr.Length - 1)
            }
            Redraw-Input
        } elseif ($k.KeyChar -ge 32) {
            $inputStr += $k.KeyChar
            Redraw-Input
        }
    }

    $final = if ([string]::IsNullOrWhiteSpace($inputStr)) { $DefaultValue } else { $inputStr }
    Write-Host "`r$esc[2K  $escGreen✔$escReset $escBold$escWhite$PromptLabel$escReset : $escBadge $escGold$final $escReset"
    return $final
}

function Gum-Password {
    param(
        [string]$PromptLabel,
        [string]$Placeholder = "(optionnelle, laisser vide)"
    )

    $isInteractive = $true
    try { $null = [Console]::KeyAvailable } catch { $isInteractive = $false }
    if (-not $isInteractive) {
        $sec = Read-Host -AsSecureString "  $PromptLabel"
        $b = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($sec)
        return [System.Runtime.InteropServices.Marshal]::PtrToStringAuto($b)
    }

    $inputStr = ""
    function Redraw-Pw {
        Write-Host -NoNewline "`r$esc[2K  $escPink❯$escReset $escBold$escWhite$PromptLabel$escReset : "
        if ([string]::IsNullOrEmpty($inputStr)) {
            Write-Host -NoNewline "$escInput $escDim$Placeholder $escReset$esc[$($Placeholder.Length + 2)D"
        } else {
            $bullets = "•" * $inputStr.Length
            Write-Host -NoNewline "$escInput $escPink$bullets $escReset"
        }
    }

    Redraw-Pw
    while ($true) {
        $k = [System.Console]::ReadKey($true)
        if ($k.Key -eq [System.ConsoleKey]::Enter) {
            break
        } elseif ($k.Key -eq [System.ConsoleKey]::Backspace) {
            if ($inputStr.Length -gt 0) {
                $inputStr = $inputStr.Substring(0, $inputStr.Length - 1)
            }
            Redraw-Pw
        } elseif ($k.KeyChar -ge 32) {
            $inputStr += $k.KeyChar
            Redraw-Pw
        }
    }

    $disp = if ([string]::IsNullOrEmpty($inputStr)) { "$escDim(aucune)" } else { "$escPink" + ("•" * $inputStr.Length) }
    Write-Host "`r$esc[2K  $escGreen✔$escReset $escBold$escWhite$PromptLabel$escReset : $escBadge $disp $escReset"
    return $inputStr
}

function Gum-Confirm {
    param(
        [string]$PromptLabel,
        [bool]$DefaultYes = $true
    )
    $opts = @("Oui, continuer", "Non, annuler")
    $defIdx = 0
    if (-not $DefaultYes) {
        $opts = @("Non, annuler", "Oui, continuer")
        $defIdx = 0
    }
    $chosen = Gum-Choose -Title $PromptLabel -Options $opts -DefaultIndex $defIdx
    if ($DefaultYes) {
        return ($chosen -eq 0)
    } else {
        return ($chosen -eq 1)
    }
}

function Gum-Spin {
    param(
        [System.Diagnostics.Process]$Proc,
        [string]$Message
    )
    $chars = @('⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏')
    $i = 0
    Write-Host -NoNewline "$esc[?25l"
    while (-not $Proc.HasExited) {
        Write-Host -NoNewline "`r  $escPink$($chars[$i])$escReset $escBold$escWhite$Message$escReset"
        $i = ($i + 1) % 10
        Start-Sleep -Milliseconds 70
    }
    Write-Host -NoNewline "$esc[?25h"
    Write-Host "`r$esc[2K  $escGreen✔$escReset $escBold$escWhite$Message$escReset"
}

function Prompt-Password-With-Confirm {
    param(
        [string]$Label
    )
    while ($true) {
        $p1 = Gum-Password -PromptLabel $Label -Placeholder "(optionnelle, laisser vide)"
        if ([string]::IsNullOrEmpty($p1)) {
            return ""
        }
        $p2 = Gum-Password -PromptLabel "Confirmation du mot de passe" -Placeholder "(retapez votre mot de passe)"
        if ($p1 -eq $p2) {
            return $p1
        }
        Write-Host "  $escPink✖$escReset $escBold${escPink}Les mots de passe ne correspondent pas. Veuillez réessayer.$escReset"
    }
}

function Gum-PasswordWithConfirm {
    param([string]$PromptLabel)
    while ($true) {
        $p1 = Gum-Password -PromptLabel $PromptLabel -Placeholder "(optionnelle, laisser vide)"
        if ([string]::IsNullOrEmpty($p1)) {
            return ""
        }
        $p2 = Gum-Password -PromptLabel "Confirmation de la passphrase" -Placeholder "(retapez votre passphrase)"
        if ($p1 -eq $p2) {
            return $p1
        }
        Write-Host "  $escPink✖$escReset $escBold$escPink Les passphrases ne correspondent pas. Veuillez réessayer.$escReset"
    }
}


function Gum-PastePubkey {
    while ($true) {
        Write-Host -NoNewline "  $escPink❯$escReset $escBold$escWhite Collez votre clé publique SSH (.pub)$escReset : "
        $pasted = (Read-Host).Trim()

        if ([string]::IsNullOrWhiteSpace($pasted)) {
            Write-Host "  $escPink✖$escReset $escBold$escPink Aucune clé collée. Veuillez réessayer.$escReset"
            continue
        }
        if ($pasted -notmatch '^(ssh-ed25519|ssh-rsa|ecdsa-sha2-|sk-ssh-ed25519|sk-ecdsa-)') {
            Write-Host "  $escPink✖$escReset $escBold$escPink Format invalide (doit commencer par ssh-ed25519, ssh-rsa, etc.). Réessayez :$escReset"
            continue
        }
        $parts = $pasted -split '\s+'
        $summary = $parts[0]
        if ($parts.Length -ge 3) { $summary += " ($($parts[2]))" }
        Write-Host "  $escGreen✔$escReset $escBold$escWhite Clé publique SSH reçue$escReset : $escBadge $escGold$summary $escReset"
        return $pasted
    }
}

function Select-Menu { Gum-Choose @args }

function Invoke-QuietNative {
    param([scriptblock]$CommandBlock)
    $prevEap = $ErrorActionPreference
    $ErrorActionPreference = "Continue"
    $global:LASTEXITCODE = 0
    try {
        return (& $CommandBlock 2>$null)
    } catch {
        $global:LASTEXITCODE = 1
        return $null
    } finally {
        $ErrorActionPreference = $prevEap
    }
}

function Write-Utf8NoBomFile {
    param(
        [string]$Path,
        [string]$Content
    )
    $utf8NoBom = New-Object System.Text.UTF8Encoding($false)
    [System.IO.File]::WriteAllText($Path, $Content, $utf8NoBom)
}

# Step counter management
$global:STEP_INDEX = 0
$global:STEP_TOTAL = 0

function Set-StepTotal {
    param([int]$Total)
    $global:STEP_TOTAL = $Total
    $global:STEP_INDEX = 0
}

function Get-StepBadge {
    if ($global:STEP_TOTAL -gt 0) {
        return "[$($global:STEP_INDEX)/$($global:STEP_TOTAL)]"
    } elseif ($global:STEP_INDEX -gt 0) {
        return "[$($global:STEP_INDEX)]"
    }
    return ""
}

function Run-LoggedStep {
    param(
        [string]$StepLabel,
        [string]$LogFile,
        [string]$WorkDir,
        [scriptblock]$CommandBlock
    )

    $global:STEP_INDEX++
    $stepBadge = Get-StepBadge
    $badgePrefix = if (-not [string]::IsNullOrEmpty($stepBadge)) { "$escCyan$stepBadge$escReset " } else { "" }

    $chars = @('⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏')
    $sw = [System.Diagnostics.Stopwatch]::StartNew()
    $logDir = Split-Path -Parent $LogFile
    if (-not [string]::IsNullOrEmpty($logDir) -and -not (Test-Path $logDir)) {
        New-Item -ItemType Directory -Force -Path $logDir | Out-Null
    }

    $cmdStr = $CommandBlock.ToString().Trim()
    $cmdDisplay = ($cmdStr -split "`r?`n" | Where-Object { -not [string]::IsNullOrWhiteSpace($_) } | Select-Object -First 1)
    if ($cmdDisplay.Length -gt 70) {
        $cmdDisplay = $cmdDisplay.Substring(0, 67) + "..."
    }

    while ($true) {
        $env:GIT_CONFIG_COUNT = "1"
        $env:GIT_CONFIG_KEY_0 = "safe.directory"
        $env:GIT_CONFIG_VALUE_0="*"
        $env:FORCE_COLOR = "1"
        $env:CLICOLOR_FORCE = "1"
        $sw.Restart()
        $prevPwd = (Get-Location).Path
        if (-not [string]::IsNullOrEmpty($WorkDir) -and (Test-Path $WorkDir)) {
            Set-Location $WorkDir
        }

        # Clear log file
        Set-Content -Path $LogFile -Value $null -Force

        # Run via background job to allow live streaming viewport
        Write-Host -NoNewline "$esc[?25l"
        $job = Start-Job -ScriptBlock {
            param($cmdText, $dir, $log)
            $ErrorActionPreference = "Continue"
            $env:FORCE_COLOR = "1"
            $env:CLICOLOR_FORCE = "1"
            $env:GIT_CONFIG_COUNT = "1"
            $env:GIT_CONFIG_KEY_0 = "safe.directory"
            $env:GIT_CONFIG_VALUE_0 = "*"
            if (-not [string]::IsNullOrEmpty($dir) -and (Test-Path $dir)) {
                Set-Location $dir
            }
            $global:LASTEXITCODE = 0
            try {
                $sb = [scriptblock]::Create($cmdText)
                & $sb 2>&1 | ForEach-Object { "$_" } | Out-File -FilePath $log -Encoding UTF8
                if ($null -ne $LASTEXITCODE -and $LASTEXITCODE -ne 0) {
                    return [int]$LASTEXITCODE
                }
                return 0
            } catch {
                $_ | Out-String | Out-File -FilePath $log -Append -Encoding UTF8
                return 1
            }
        } -ArgumentList $cmdStr, (Get-Location).Path, $LogFile

        $prevRenderedLines = 0
        $spinIdx = 0

        while ($job.State -eq 'Running') {
            $elapsedSec = [math]::Floor($sw.Elapsed.TotalSeconds)
            $timeStr = if ($elapsedSec -ge 60) {
                "$([math]::Floor($elapsedSec / 60))m $(($elapsedSec % 60).ToString('D2'))s"
            } else {
                "${elapsedSec}s"
            }

            # Window dimensions
            $termHeight = 24
            try {
                $termHeight = $Host.UI.RawUI.WindowSize.Height
            } catch {}
            $maxLogLines = [math]::Max(3, [math]::Min(35, $termHeight - 5))

            # 1. Read dynamic log tail FIRST into array while previous frame remains on screen
            $logLines = @()
            if (Test-Path $LogFile) {
                try {
                    $logLines = @(Get-Content -Path $LogFile -Tail $maxLogLines -ErrorAction SilentlyContinue)
                } catch {}
            }

            # 2. Build full frame in string buffer (atomic output without blanking)
            $frameBuf = [System.Text.StringBuilder]::new()
            $currentRendered = 0

            if ($prevRenderedLines -gt 0) {
                [void]$frameBuf.Append("$esc[${prevRenderedLines}A")
            }

            [void]$frameBuf.Append("$esc[?7l")

            # Line 1: Spinner + badge + title + duration
            $spinner = $chars[$spinIdx]
            [void]$frameBuf.Append("`r$esc[2K  $escPink$spinner$escReset $badgePrefix$escBold$escWhite$StepLabel...$escReset $escDim[$timeStr]$escReset`n")
            $currentRendered++

            # Line 2: Executed command
            if (-not [string]::IsNullOrEmpty($cmdDisplay)) {
                [void]$frameBuf.Append("`r$esc[2K    $escCyan`$$escReset $escMuted$cmdDisplay$escReset`n")
                $currentRendered++
            }

            # Lines 3..N: Streaming stdout/stderr
            foreach ($ll in $logLines) {
                [void]$frameBuf.Append("`r$esc[2K    $ll$escReset`n")
                $currentRendered++
            }

            # Clear leftover bottom lines if previous frame was taller
            if ($prevRenderedLines -gt $currentRendered) {
                $diff = $prevRenderedLines - $currentRendered
                for ($l = 0; $l -lt $diff; $l++) {
                    [void]$frameBuf.Append("`r$esc[2K`n")
                }
                [void]$frameBuf.Append("$esc[${diff}A")
            }

            [void]$frameBuf.Append("$esc[?7h")
            Write-Host -NoNewline $frameBuf.ToString()

            $prevRenderedLines = $currentRendered
            $spinIdx = ($spinIdx + 1) % 10
            Start-Sleep -Milliseconds 100
        }

        # Clear viewport
        if ($prevRenderedLines -gt 0) {
            Write-Host -NoNewline "$esc[${prevRenderedLines}A"
            for ($l = 0; $l -lt $prevRenderedLines; $l++) {
                Write-Host -NoNewline "`r$esc[2K`n"
            }
            Write-Host -NoNewline "$esc[${prevRenderedLines}A"
        }

        Write-Host -NoNewline "$esc[?25h"

        $jobResult = Receive-Job -Job $job
        $exitCode = 0
        if ($job.State -eq 'Failed') {
            $exitCode = 1
        } elseif ($null -ne $jobResult) {
            $lastVal = @($jobResult)[-1]
            if ($lastVal -is [int] -or $lastVal -is [long]) {
                $exitCode = [int]$lastVal
            }
        }
        Remove-Job -Job $job -Force

        Set-Location $prevPwd
        $sw.Stop()
        $elapsedSec = [math]::Floor($sw.Elapsed.TotalSeconds)
        $timeStr = if ($elapsedSec -ge 60) {
            "$([math]::Floor($elapsedSec / 60))m $(($elapsedSec % 60).ToString('D2'))s"
        } else {
            "${elapsedSec}s"
        }

        if ($exitCode -eq 0) {
            Write-Host "`r$esc[2K  $escGreen✔$escReset $badgePrefix$escBold$escWhite$StepLabel$escReset $escDim($timeStr)$escReset"
            return 0
        }

        Write-Host "`r$esc[2K  $escPink✖$escReset $badgePrefix$escBold$escWhite$StepLabel$escReset $escPink(Échec, code $exitCode après $timeStr)$escReset"
        if (-not [string]::IsNullOrEmpty($cmdDisplay)) {
            Write-Host "    $escCyan`$$escReset $escMuted$cmdDisplay$escReset"
        }
        Write-Host ""
        Write-Host "  $escBold${escCyan}Dernières lignes du journal ($LogFile) :$escReset"
        if (Test-Path $LogFile) {
            Get-Content -Path $LogFile -Tail 35 | ForEach-Object {
                Write-Host "      $escDim$_$escReset"
            }
        }
        Write-Host ""

        $errOpts = @(
            "Réessayer cette étape maintenant (Recommandé)",
            "Afficher l'intégralité du journal de log",
            "Ignorer cette étape et continuer quand même",
            "Abandonner l'installation"
        )
        $retryStep = $false
        while ($true) {
            $errChoice = Gum-Choose -Title "Action en cas d'erreur sur '$StepLabel'" -Options $errOpts
            if ($errChoice -eq 0) {
                $retryStep = $true
                break
            } elseif ($errChoice -eq 1) {
                if (Test-Path $LogFile) {
                    Get-Content -Path $LogFile | Out-Host -Paging
                }
            } elseif ($errChoice -eq 2) {
                Write-Host "  $escGold!$escReset $escBold${escWhite}Étape ignorée par l'administrateur.$escReset`n"
                return 0
            } else {
                Write-Host "`n  $escPink✖$escReset $escBold${escPink}Installation interrompue par l'administrateur.$escReset`n"
                exit $exitCode
            }
        }
        if ($retryStep) { continue }
    }
}

function Manage-InstanceUpdate {
    param([string]$Dir)
    $logFile = Join-Path $env:TEMP "gickers_update.log"
    Write-Host "`n  $escBold${escCyan}🔄 Mise à jour de l'instance gickers.sh : $Dir$escReset`n"

    if (Test-Path (Join-Path $Dir ".git")) {
        Run-LoggedStep -StepLabel "Récupération du dernier code source (git pull)" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            Invoke-QuietNative { git remote add origin https://github.com/gickerssh/gickers.sh.git }
            if ($LASTEXITCODE -ne 0) {
                Invoke-QuietNative { git remote set-url origin https://github.com/gickerssh/gickers.sh.git }
            }
            git fetch --depth 1 origin main
            if ($LASTEXITCODE -ne 0) {
                Remove-Item -Recurse -Force (Join-Path $Dir ".git") -ErrorAction SilentlyContinue
                git init
                git remote add origin https://github.com/gickerssh/gickers.sh.git
                git fetch --depth 1 origin main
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

        Run-LoggedStep -StepLabel "Construction / Mise à jour des images Docker" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            docker compose --env-file .env.docker build
        }
        Run-LoggedStep -StepLabel "Application des migrations Doctrine" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            docker compose --env-file .env.docker run -T --rm init
        }
        Run-LoggedStep -StepLabel "Redémarrage de la stack applicative" -LogFile $logFile -WorkDir $Dir -CommandBlock {
            docker compose --env-file .env.docker up -d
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
        Write-Host "  $escCyan⏳ Vérification de l'émission SSL et de la connectivité Web...$escReset"
        $updSslReady = $false
        $updCode = ""
        for ($i = 0; $i -lt 20; $i++) {
            Start-Sleep -Seconds 2
            if (Get-Command curl -ErrorAction SilentlyContinue) {
                $curlOut = Invoke-QuietNative { curl -s -o /dev/null -w "%{http_code}" --connect-timeout 3 -k --resolve "${updDom}:${updHttps}:127.0.0.1" "https://${updDom}:${updHttps}" }
                if (-not $curlOut -or $curlOut.Trim() -eq "000") {
                    $curlOut = Invoke-QuietNative { curl -s -o /dev/null -w "%{http_code}" --connect-timeout 3 -k "https://127.0.0.1:${updHttps}" -H "Host: ${updDom}" }
                }
                if ($curlOut -and $curlOut.Trim() -ne "000") {
                    $updCode = $curlOut.Trim()
                    $updSslReady = $true
                    break
                }
            }
            try {
                $resp = Invoke-WebRequest -Uri "https://127.0.0.1:$updHttps" -Headers @{ Host = $updDom } -SkipCertificateCheck -TimeoutSec 3 -UseBasicParsing -ErrorAction Stop
                if ($resp.StatusCode -gt 0) {
                    $updCode = [string]$resp.StatusCode
                    $updSslReady = $true
                    break
                }
            } catch {
                if ($_.Exception.Response) {
                    $updCode = [string]$_.Exception.Response.StatusCode
                    $updSslReady = $true
                    break
                }
            }
            $caddyLogs = Invoke-QuietNative { docker compose --env-file .env.docker logs --tail=50 http }
            if ($caddyLogs -match "certificate obtained successfully") {
                $updSslReady = $true
                $updCode = "200"
                break
            }
        }
        if ($updSslReady) {
            Write-Host "  $escGreen✔$escReset $escBold${escWhite}Serveur Web et négociation SSL validés (HTTP $updCode).$escReset"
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



# Display Termstrap Header
@'
🚀 Gickers.sh — Installation & Déploiement One-Shot [Production VPS &     
Local]                                                                    
[38;2;86;95;137m[38;2;86;95;137mCible : gickers.sh • Git Forge & Containers Isolés • Caddy SSL Auto[m[m       
                                                                          
'@ | Write-Host

$domain = "gickers.sh"
$appName = "Gickers.sh"
$acmeEmail = ""
$mode = "docker"
$sshPort = "22"
$httpPort = "80"
$httpsPort = "443"
$installDir = ""
$systemUser = ""
$adminSshKey = ""
$adminUser = "admin"
$postgresUser = "gickers"
$postgresDb = "gickers"
$postgresPassword = ""
$anonAccess = "read-only"
$allowSignup = "true"
$allowKeyless = "true"
$lfsEnabled = "true"
$nonInteractive = ("0" -eq "1")
$dryRun = ("0" -eq "1")
$stepDocker = "auto"
$stepFirewall = "auto"
$hardReset = ("0" -eq "1")
$doUpdate = $false

# Parse CLI arguments if passed
for ($idx = 0; $idx -lt $args.Count; $idx++) {
    $arg = $args[$idx]
    switch -Regex ($arg) {
        '^(--domain|-Domain)$' { $domain = $args[++$idx] }
        '^(--dir|-Dir)$' { $installDir = $args[++$idx] }
        '^(--mode|-m|-Mode)$' { $mode = $args[++$idx] }
        '^(--ssh-port|-SshPort)$' { $sshPort = $args[++$idx] }
        '^(--http-port|-HttpPort)$' { $httpPort = $args[++$idx] }
        '^(--https-port|-HttpsPort)$' { $httpsPort = $args[++$idx] }
        '^(--app-name|-AppName)$' { $appName = $args[++$idx] }
        '^(--acme-email|-AcmeEmail)$' { $acmeEmail = $args[++$idx] }
        '^(--admin-key|-AdminKey)$' { $adminSshKey = $args[++$idx] }
        '^(--admin-user|-AdminUser)$' { $adminUser = $args[++$idx] }
        '^(--db-user|-DbUser)$' { $postgresUser = $args[++$idx] }
        '^(--db-name|-DbName)$' { $postgresDb = $args[++$idx] }
        '^(--db-password|-DbPassword)$' { $postgresPassword = $args[++$idx] }
        '^(--anon-access|-AnonAccess)$' { $anonAccess = $args[++$idx] }
        '^(--allow-signup|-AllowSignup)$' { $allowSignup = $args[++$idx] }
        '^(--allow-keyless|-AllowKeyless)$' { $allowKeyless = $args[++$idx] }
        '^(--lfs|-Lfs)$' { $lfsEnabled = $args[++$idx] }
        '^(--yes|-y|-Yes)$' { $nonInteractive = $true }
        '^(--dry-run|-DryRun)$' { $dryRun = $true }
        '^(--hard-reset|-HardReset)$' { $hardReset = $true }
        '^(--update|-Update)$' { $doUpdate = $true }
    }
}

# Default system user
if ([string]::IsNullOrEmpty($systemUser)) {
    $systemUser = $env:USERNAME
}

if ([string]::IsNullOrEmpty($installDir)) {
    if (Test-Path "compose.yaml") {
        $installDir = (Get-Location).Path
    } else {
        $installDir = Join-Path $HOME "gickers.sh"
    }
}

# Auto-detect existing Docker
$dockerInstalled = 0
$dockerVerOut = Invoke-QuietNative { docker --version }
if ($LASTEXITCODE -eq 0 -and -not [string]::IsNullOrWhiteSpace(($dockerVerOut | Out-String))) {
    $dockerInstalled = 1
}

# Auto-detect Windows Package Manager (winget, choco, scoop)
$winPkgMgr = "unknown"
if (Get-Command winget -ErrorAction SilentlyContinue) {
    $winPkgMgr = "winget"
} elseif (Get-Command choco -ErrorAction SilentlyContinue) {
    $winPkgMgr = "choco"
} elseif (Get-Command scoop -ErrorAction SilentlyContinue) {
    $winPkgMgr = "scoop"
}

# Auto-detect existing Admin SSH key
if ([string]::IsNullOrEmpty($adminSshKey)) {
    $edKey = Join-Path $HOME ".ssh\id_ed25519.pub"
    $rsaKey = Join-Path $HOME ".ssh\id_rsa.pub"
    if (Test-Path $edKey) {
        $adminSshKey = (Get-Content $edKey -Raw).Trim()
    } elseif (Test-Path $rsaKey) {
        $adminSshKey = (Get-Content $rsaKey -Raw).Trim()
    }
}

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
Write-Host "  $escCyan⏳ Vérification de l'émission SSL et de la connectivité Web...$escReset"
$sslReady = $false
$httpCode = ""
for ($i = 0; $i -lt 20; $i++) {
    Start-Sleep -Seconds 2
    # 1. Test curl with SNI --resolve if curl is present
    if (Get-Command curl -ErrorAction SilentlyContinue) {
        $curlOut = Invoke-QuietNative { curl -s -o /dev/null -w "%{http_code}" --connect-timeout 3 -k --resolve "${domain}:${httpsPort}:127.0.0.1" "https://${domain}:${httpsPort}" }
        if (-not $curlOut -or $curlOut.Trim() -eq "000") {
            $curlOut = Invoke-QuietNative { curl -s -o /dev/null -w "%{http_code}" --connect-timeout 3 -k "https://127.0.0.1:${httpsPort}" -H "Host: ${domain}" }
        }
        if ($curlOut -and $curlOut.Trim() -ne "000") {
            $httpCode = $curlOut.Trim()
            $sslReady = $true
            break
        }
    }
    # 2. Test Invoke-WebRequest fallback
    try {
        $resp = Invoke-WebRequest -Uri "https://127.0.0.1:$httpsPort" -Headers @{ Host = $domain } -SkipCertificateCheck -TimeoutSec 3 -UseBasicParsing -ErrorAction Stop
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
    # 3. Direct Caddy logs check for successful issuance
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
