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

