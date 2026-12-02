<?php

declare(strict_types=1);

namespace App\UI\Ssh\Setup;

use App\Shared\Infrastructure\Config\ServerSettings;
use App\UI\Terminal\ScriptTemplateRenderer;
use App\UI\Terminal\TerminalFormHandler;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Termstrap\Termstrap;

/**
 * Service generating client onboarding and configuration scripts (Bash, PowerShell, or raw config).
 */
final class SetupScriptGenerator
{
    private readonly ScriptTemplateRenderer $renderer;
    private readonly TerminalFormHandler $terminalFormHandler;

    public function __construct(
        ServerSettings $serverSettings,
        #[Autowire('%kernel.environment%')]
        string $environment = 'prod',
        ?TerminalFormHandler $terminalFormHandler = null,
        ?ScriptTemplateRenderer $renderer = null,
    ) {
        $this->terminalFormHandler = $terminalFormHandler ?? new TerminalFormHandler();
        $this->renderer = $renderer ?? new ScriptTemplateRenderer($serverSettings, $environment, $this->terminalFormHandler);
    }

    public function isProd(): bool
    {
        return $this->renderer->isProd();
    }

    /**
     * @return array{0: string, 1: int}
     */
    public function resolveHostAndPort(): array
    {
        return $this->renderer->resolveHostAndPort();
    }

    public function renderHeaderCard(string $username, string $host, bool $isSignup = false): string
    {
        $safeUsername = htmlspecialchars(self::validateUsername($username, allowEmpty: true), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $multiplexText = $this->isProd() ? 'Multiplexing 5ms &bull; ' : '';
        $userBadge = '' !== $safeUsername ? " (@{$safeUsername})" : '';
        $title = $isSignup
            ? "🚀 gickers.sh &mdash; Inscription & Configuration{$userBadge}"
            : "🚀 gickers.sh &mdash; Configuration & Onboarding{$userBadge}";
        $html = <<<HTML
<div class="border rounded p-1 mb-1" style="background-color: #1f2335;">
  <div class="text-cyan font-bold">{$title}</div>
  <div class="text-muted">Optimisation SSH : {$multiplexText}Auto-TTY &bull; Profils multi-comptes</div>
</div>
HTML;

        return Termstrap::toAnsi($html, [
            'width' => 68,
            'theme' => 'tokyonight',
        ]);
    }

    public function renderSuccessCard(string $username, string $host): string
    {
        $safeHost = htmlspecialchars(self::validateHost($host), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $validatedUser = self::validateUsername($username, allowEmpty: true);
        $userParam = '' !== $validatedUser ? htmlspecialchars($validatedUser, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8') : '${USERNAME}';
        $html = <<<HTML
<div class="border rounded p-1" style="background-color: #1f2335;">
  <div class="text-success font-bold">&check; Inscription et configuration termin&eacute;es avec succ&egrave;s !</div>
  <div class="text-muted">Votre machine est pr&ecirc;te &agrave; interagir avec gickers.sh :</div>
  <ul class="mb-0">
    <li><code>git clone ssh://{$userParam}@{$safeHost}/mon-repo.git</code></li>
    <li><code>ssh {$userParam}@{$safeHost} wiki show home</code></li>
    <li><code>ssh {$userParam}@{$safeHost} web login</code></li>
  </ul>
</div>
HTML;

        return Termstrap::toAnsi($html, [
            'width' => 68,
            'theme' => 'tokyonight',
        ]);
    }

    public function generateRawConfig(string $host, int $port, string $username, ?string $keyPath): string
    {
        $host = self::validateHost($host);
        $username = self::validateUsername($username, allowEmpty: false);
        $keyPath = self::validateKeyPath($keyPath);

        $portLine = 22 !== $port ? sprintf("    Port %d\n", $port) : '';
        $resolvedKeyPath = $keyPath ?? sprintf('~/.ssh/gickers_sh_%s', $username);

        $controlMasterSection = '';
        if ($this->isProd()) {
            $controlMasterSection = <<<CONF
    ControlMaster auto
    ControlPath ~/.ssh/cm-%r@%h:%p
    ControlPersist 10m

CONF;
        }

        return <<<CONF
# Base gickers.sh configuration
Host {$host}
    HostName {$host}
{$portLine}    IdentitiesOnly yes
    RequestTTY auto
    SendEnv COLUMNS LINES TERM COLORTERM TERM_PROGRAM LC_TERMINAL KITTY_WINDOW_ID TERMSTRAP_IMAGE_PROTOCOL
{$controlMasterSection}    ServerAliveInterval 30
    ServerAliveCountMax 3

# Account profile for @{$username}
Match host {$host} user {$username}
    IdentityFile {$resolvedKeyPath}

CONF;
    }

    public function generateBashScript(
        string $host,
        int $port,
        string $username,
        ?string $keyPath,
        string $connectedKeyData,
        ?string $connectedFingerprint,
        string $connectedComment,
        bool $isSignup = false,
        bool $alreadyRegistered = true,
        ?string $claimToken = null,
    ): string {
        $host = self::validateHost($host);
        $username = self::validateUsername($username, allowEmpty: true);
        $keyPath = self::validateKeyPath($keyPath);
        $connectedKeyData = self::validateKeyData($connectedKeyData);
        $connectedFingerprint = self::validateFingerprint($connectedFingerprint);

        $portOpt = 22 !== $port ? sprintf(' -p %d', $port) : '';
        $portLine = 22 !== $port ? sprintf("    Port %d\n", $port) : '';
        $defaultKeyPath = $keyPath ?? ('' !== $username ? sprintf('$HOME/.ssh/gickers_sh_%s', $username) : '$HOME/.ssh/gickers_sh_${USERNAME}');
        $testCmd = '' !== $username ? sprintf('ssh%s %s@%s info', $portOpt, $username, $host) : sprintf('ssh%s ${USERNAME}@%s info', $portOpt, $host);
        $headerCard = $this->renderHeaderCard($username, $host, $isSignup);
        $successCard = $this->renderSuccessCard($username, $host);

        return $this->renderer->renderFile('templates/ssh/setup.sh', [
            '__GUM_LIB__' => $this->terminalFormHandler->getBashLibrary(),
            '__HOST__' => $host,
            '__PORT__' => (string) $port,
            '__PORT_OPT__' => $portOpt,
            '__PORT_LINE__' => $portLine,
            '__USERNAME__' => $username,
            '__DEFAULT_KEY_PATH__' => $defaultKeyPath,
            '__TEST_CMD__' => $testCmd,
            '__HEADER_CARD__' => $headerCard,
            '__SUCCESS_CARD__' => $successCard,
            '__CONNECTED_KEY_DATA__' => $connectedKeyData,
            '__CONNECTED_FINGERPRINT__' => $connectedFingerprint,
            '__IS_PROD__' => $this->isProd() ? '1' : '0',
            '__IS_SIGNUP__' => $isSignup ? '1' : '0',
            '__ALREADY_REGISTERED__' => $alreadyRegistered ? '1' : '0',
            '__CLAIM_TOKEN__' => (string) ($claimToken ?? ''),
        ]);
    }

    public function generatePowerShellScript(
        string $host,
        int $port,
        string $username,
        ?string $keyPath,
        string $connectedKeyData,
        ?string $connectedFingerprint,
        string $connectedComment,
        bool $isSignup = false,
        bool $alreadyRegistered = true,
        ?string $claimToken = null,
    ): string {
        $host = self::validateHost($host);
        $username = self::validateUsername($username, allowEmpty: true);
        $keyPath = self::validateKeyPath($keyPath);
        $connectedKeyData = self::validateKeyData($connectedKeyData);
        $connectedFingerprint = self::validateFingerprint($connectedFingerprint);

        $portOpt = 22 !== $port ? sprintf(' -p %d', $port) : '';
        $portLine = 22 !== $port ? sprintf("    Port %d\n", $port) : '';
        $defaultKeyPath = $keyPath ?? ('' !== $username ? sprintf('$HOME\\.ssh\\gickers_sh_%s', $username) : '$HOME\\.ssh\\gickers_sh_$username');
        $testCmd = '' !== $username ? sprintf('ssh%s %s@%s info', $portOpt, $username, $host) : sprintf('ssh%s $username@%s info', $portOpt, $host);
        $headerCard = $this->renderHeaderCard($username, $host, $isSignup);
        $successCard = $this->renderSuccessCard($username, $host);

        return $this->renderer->renderFile('templates/ssh/setup.ps1', [
            '__GUM_LIB__' => $this->terminalFormHandler->getPowerShellLibrary(),
            '__HOST__' => $host,
            '__PORT__' => (string) $port,
            '__PORT_OPT__' => $portOpt,
            '__PORT_LINE__' => $portLine,
            '__USERNAME__' => $username,
            '__DEFAULT_KEY_PATH__' => $defaultKeyPath,
            '__TEST_CMD__' => $testCmd,
            '__HEADER_CARD__' => $headerCard,
            '__SUCCESS_CARD__' => $successCard,
            '__CONNECTED_KEY_DATA__' => $connectedKeyData,
            '__CONNECTED_FINGERPRINT__' => $connectedFingerprint,
            '__IS_PROD__' => $this->isProd() ? '1' : '0',
            '__IS_SIGNUP__' => $isSignup ? '1' : '0',
            '__ALREADY_REGISTERED__' => $alreadyRegistered ? '1' : '0',
            '__CLAIM_TOKEN__' => (string) ($claimToken ?? ''),
        ]);
    }

    public static function validateUsername(string $username, bool $allowEmpty = false): string
    {
        return TerminalFormHandler::validateUsername($username, $allowEmpty);
    }

    public static function validateHost(string $host): string
    {
        return TerminalFormHandler::validateHost($host);
    }

    public static function validateKeyPath(?string $keyPath): ?string
    {
        return TerminalFormHandler::validatePath($keyPath, 256);
    }

    private static function validateKeyData(string $keyData): string
    {
        return TerminalFormHandler::validateKeyData($keyData);
    }

    private static function validateFingerprint(?string $fingerprint): string
    {
        return TerminalFormHandler::validateFingerprint($fingerprint);
    }
}
