# ==============================================================================
#  gickers.sh — Standalone PowerShell Installer Bootstrapper
#  Works both offline from a local checkout and remotely via `irm ... | iex`
# ==============================================================================
$ErrorActionPreference = "Stop"
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8

$baseUrl = if ($env:GICKERS_RAW_BASE) { $env:GICKERS_RAW_BASE } else { "https://raw.githubusercontent.com/gickerssh/gickers.sh/main" }

$gumParts = @(
    "00_ui.ps1",
    "10_runner.ps1"
)

$installParts = @(
    "00_prelude.ps1",
    "10_instance_manager.ps1",
    "20_wizard.ps1",
    "30_deploy.ps1"
)

$localRoot = ""
if ($PSCommandPath) {
    $candidateRoot = Split-Path (Split-Path $PSCommandPath -Parent) -Parent
    if (Test-Path (Join-Path $candidateRoot "templates/ssh/install/ps1/00_prelude.ps1")) {
        $localRoot = $candidateRoot
    }
}
if (-not $localRoot -and (Test-Path (Join-Path (Get-Location).Path "templates/ssh/install/ps1/00_prelude.ps1"))) {
    $localRoot = (Get-Location).Path
}

function Get-GickersPart {
    param([string]$RelPath)
    if ($localRoot) {
        $fullPath = Join-Path $localRoot $RelPath
        if (Test-Path $fullPath) {
            return Get-Content -Path $fullPath -Raw -Encoding UTF8
        }
    }
    return Invoke-RestMethod -Uri "$baseUrl/$RelPath"
}

$gumContent = ($gumParts | ForEach-Object { Get-GickersPart "templates/ssh/lib/gum_ps1/$_" }) -join "`n"
$rawContent = ($installParts | ForEach-Object { Get-GickersPart "templates/ssh/install/ps1/$_" }) -join "`n"

$headerCard = @"
🚀 Gickers.sh — Installation & Déploiement One-Shot [Production VPS & Local]
  Cible : gickers.sh • Git Forge & Containers Isolés • Caddy SSL Auto

"@

$replacements = [ordered]@{
    "__GUM_LIB__"           = $gumContent
    "__HEADER_CARD__"       = $headerCard
    "__DOMAIN__"            = "gickers.sh"
    "__SOURCE_HOST__"       = if ($env:GICKERS_SOURCE_HOST) { $env:GICKERS_SOURCE_HOST } else { "" }
    "__APP_NAME__"          = "Gickers.sh"
    "__ACME_EMAIL__"        = ""
    "__MODE__"              = "docker"
    "__SSH_PORT__"          = "22"
    "__HTTP_PORT__"         = "80"
    "__HTTPS_PORT__"        = "443"
    "__INSTALL_DIR__"       = ""
    "__SYSTEM_USER__"       = ""
    "__ADMIN_KEY__"         = ""
    "__ADMIN_USER__"        = "admin"
    "__POSTGRES_USER__"     = "gickers"
    "__POSTGRES_DB__"       = "gickers"
    "__POSTGRES_PASSWORD__" = ""
    "__ANON_ACCESS__"       = "read-only"
    "__ALLOW_SIGNUP__"      = "true"
    "__ALLOW_KEYLESS__"     = "true"
    "__LFS_ENABLED__"       = "true"
    "__NON_INTERACTIVE__"   = "0"
    "__DRY_RUN__"           = "0"
    "__STEP_DOCKER__"       = "auto"
    "__STEP_FIREWALL__"     = "auto"
    "__HARD_RESET__"        = "0"
}

$assembled = $rawContent
foreach ($entry in $replacements.GetEnumerator()) {
    $assembled = $assembled.Replace($entry.Key, $entry.Value)
}

$tmpScript = Join-Path ([System.IO.Path]::GetTempPath()) ("gickers-install-" + [guid]::NewGuid().ToString("N") + ".ps1")
try {
    [System.IO.File]::WriteAllText($tmpScript, $assembled, [System.Text.UTF8Encoding]::new($false))
    & $tmpScript @args
} finally {
    if (Test-Path $tmpScript) {
        Remove-Item -Path $tmpScript -Force -ErrorAction SilentlyContinue
    }
}
