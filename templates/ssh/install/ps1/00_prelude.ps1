# ==============================================================================
#  gickers.sh — One-Shot Production Installer & Deployment Wizard (Windows PowerShell)
#  Inspired by Charmbracelet Gum (TokyoNight High Contrast Theme)
# ==============================================================================
$ErrorActionPreference = "Stop"

__GUM_LIB__

# Display Termstrap Header
@'
__HEADER_CARD__
'@ | Write-Host

$domain = "__DOMAIN__"
$appName = "__APP_NAME__"
$acmeEmail = "__ACME_EMAIL__"
$mode = "__MODE__"
$sshPort = "__SSH_PORT__"
$httpPort = "__HTTP_PORT__"
$httpsPort = "__HTTPS_PORT__"
$installDir = "__INSTALL_DIR__"
$systemUser = "__SYSTEM_USER__"
$adminSshKey = "__ADMIN_KEY__"
$adminUser = "__ADMIN_USER__"
$postgresUser = "__POSTGRES_USER__"
$postgresDb = "__POSTGRES_DB__"
$postgresPassword = "__POSTGRES_PASSWORD__"
$anonAccess = "__ANON_ACCESS__"
$allowSignup = "__ALLOW_SIGNUP__"
$allowKeyless = "__ALLOW_KEYLESS__"
$lfsEnabled = "__LFS_ENABLED__"
$nonInteractive = ("__NON_INTERACTIVE__" -eq "1")
$dryRun = ("__DRY_RUN__" -eq "1")
$stepDocker = "__STEP_DOCKER__"
$stepFirewall = "__STEP_FIREWALL__"
$hardReset = ("__HARD_RESET__" -eq "1")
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

