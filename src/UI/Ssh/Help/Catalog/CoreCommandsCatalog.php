<?php

declare(strict_types=1);

namespace App\UI\Ssh\Help\Catalog;

use App\UI\Ssh\Help\CommandSpec;
use App\UI\Ssh\Help\CommandSpecFactory;
use App\UI\Ssh\Help\FieldSpec;
use App\UI\Ssh\Help\FlagSpec;

/**
 * Core public, onboarding, installer, and web authentication SSH commands.
 */
final readonly class CoreCommandsCatalog
{
    public function __construct(
        private CommandSpecFactory $factory,
    ) {
    }

    public function aboutSpec(): CommandSpec
    {
        $aboutLong = <<<'DESC'
Displays the server about / README document (from the .soft-serve repository) rendered in the terminal using Termstrap.

Scope:
  Public (accessible to all authenticated and anonymous callers).

Output:
  Renders Markdown to ANSI using the Termstrap terminal engine.
DESC;
        $aboutExample = <<<'EX'
  # Display server about page
  {ssh} about
EX;

        return $this->factory->leaf('about', 'Show the server README (About)', $aboutLong, [], [
            new FlagSpec('w', 'width', 'int', 'terminal width in columns (0 = auto-detect)'),
        ], $aboutExample)->withUi(
            category: 'explore',
            title: 'About Server',
            tier: 'read',
            description: 'Show the server README (About)',
            baseTemplate: 'about',
            fields: [FieldSpec::opt('width', 'Terminal width', '-w', '80')],
            scope: 'global',
            order: 2,
        );
    }

    public function signupSpec(): CommandSpec
    {
        $signupLong = <<<'DESC'
Registers your SSH key as a new user account on the server, or configures your client OpenSSH setup (~/.ssh/config).

Enables automatic TTY allocation (RequestTTY auto) for proper terminal width, connection multiplexing (5ms execution), and per-user key binding.

Note:
  This command generates an onboarding script and must be piped to bash (Linux/macOS) or iex (Windows PowerShell).

Scope:
  Public (all SSH keys, registered or unregistered).

Arguments:
  USERNAME    Desired unique username for your account (optional, prompts interactively if omitted).

Flags:
      --bash              force Bash installer script
  -k, --key string        register a specific public key instead of the key you connected with
      --key-path string   predefined private key path
      --ps1               force PowerShell installer script
  -r, --raw               print raw ~/.ssh/config snippet only
DESC;
        $signupExample = <<<'EX'
  # Unified self-service signup & client onboarding (recommended)
  {ssh} signup | bash             # Linux / macOS
  {ssh} signup | iex              # Windows (PowerShell)

  # Custom handle signup
  {ssh} signup <username> | bash  # Linux / macOS
  {ssh} signup <username> | iex   # Windows (PowerShell)

  # Shortcut: target handle in SSH connection
  {ssh:<username>} signup | bash

  # Configure client for an existing user
  {ssh} setup | bash

  # Output raw ~/.ssh/config block
  {ssh} setup --raw >> ~/.ssh/config
EX;

        return $this->factory->leaf('signup USERNAME', 'Register yourself as a new user with your SSH key', $signupLong, ['setup', 'config'], [
            new FlagSpec('', 'bash', 'bool', 'force Bash installer script'),
            new FlagSpec('k', 'key', 'string', 'register a specific public key instead of the key you connected with'),
            new FlagSpec('', 'key-path', 'string', 'predefined private key path'),
            new FlagSpec('', 'ps1', 'bool', 'force PowerShell installer script'),
            new FlagSpec('r', 'raw', 'bool', 'print raw ~/.ssh/config snippet only'),
        ], $signupExample)->withWiki('signup')->withUi(
            category: 'identity',
            title: 'Sign Up',
            tier: 'read',
            description: 'Register yourself as a new user with your SSH key',
            baseTemplate: 'signup | bash',
            fields: [FieldSpec::arg('username', 'Desired username', 'alice', false)],
            scope: 'global',
            order: 12,
        );
    }

    public function installSpec(): CommandSpec
    {
        $installLong = <<<'DESC'
Generates a self-contained one-shot installer & deployment wizard for gickers.sh on your local machine or remote VPS.

Configures domain, Docker CE & Compose stack, OpenSSH transition to port 2222, UFW firewall, systemd service, and PostgreSQL.

Scope:
  Public (all SSH keys and callers).

Flags:
      --admin-key string    initial admin SSH public key
      --admin-user string   initial admin username
      --allow-keyless bool  allow keyless SSH connections (true/false)
      --allow-signup bool   allow public self-service signup (true/false)
      --anon-access string  anonymous access policy (read-only, no-access, public)
      --app-name string     application branding name
      --bash                force Bash installer script
      --db-name string      Postgres database name
      --db-password string  Postgres database password
      --db-user string      Postgres database user
      --dir string          installation directory
      --domain string       target public domain name (FQDN)
      --dry-run             simulate deployment without modifying system
      --http-port int       public HTTP port (default: 80)
      --https-port int      public HTTPS port (default: 443)
      --lfs bool            enable Git LFS (true/false)
      --ps1                 force PowerShell installer script
      --skip-docker         skip Docker CE installation
      --skip-sshd-switch    do not switch host OpenSSH port from 22
  -y, --yes                 non-interactive mode with defaults
DESC;
        $installExample = <<<'EX'
  # One-shot installation & deployment (interactive wizard)
  {ssh} install | bash            # Linux / macOS
  {ssh} install | iex             # Windows (PowerShell)

  # Automated non-interactive deployment
  {ssh} install --domain code.example.com --yes | bash
EX;

        return $this->factory->leaf('install', 'One-shot installer and deployment wizard for gickers.sh', $installLong, ['installer'], [
            new FlagSpec('', 'admin-key', 'string', 'initial admin SSH public key'),
            new FlagSpec('', 'admin-user', 'string', 'initial admin username'),
            new FlagSpec('', 'allow-keyless', 'bool', 'allow keyless SSH connections (true/false)'),
            new FlagSpec('', 'allow-signup', 'bool', 'allow public self-service signup (true/false)'),
            new FlagSpec('', 'anon-access', 'string', 'anonymous access policy (read-only, no-access, public)'),
            new FlagSpec('', 'app-name', 'string', 'application branding name'),
            new FlagSpec('', 'bash', 'bool', 'force Bash installer script'),
            new FlagSpec('', 'db-name', 'string', 'Postgres database name'),
            new FlagSpec('', 'db-password', 'string', 'Postgres database password'),
            new FlagSpec('', 'db-user', 'string', 'Postgres database user'),
            new FlagSpec('', 'dir', 'string', 'installation directory'),
            new FlagSpec('', 'domain', 'string', 'target public domain name (FQDN)'),
            new FlagSpec('', 'dry-run', 'bool', 'simulate deployment without modifying system'),
            new FlagSpec('', 'http-port', 'int', 'public HTTP port (default: 80)'),
            new FlagSpec('', 'https-port', 'int', 'public HTTPS port (default: 443)'),
            new FlagSpec('', 'lfs', 'bool', 'enable Git LFS (true/false)'),
            new FlagSpec('', 'ps1', 'bool', 'force PowerShell installer script'),
            new FlagSpec('', 'skip-docker', 'bool', 'skip Docker CE installation'),
            new FlagSpec('', 'skip-sshd-switch', 'bool', 'do not switch host OpenSSH port from 22'),
            new FlagSpec('y', 'yes', 'bool', 'non-interactive mode with defaults'),
        ], $installExample)->withWiki('server-admin')->withUi(
            category: 'system',
            title: 'Install & Deploy',
            tier: 'read',
            description: 'Generates one-shot installer script for local machine or remote VPS',
            baseTemplate: 'install',
            fields: [],
            scope: 'global',
            order: 8,
        );
    }

    public function recoverSpec(): CommandSpec
    {
        $recoverLong = <<<'DESC'
Recovers account access when an SSH key has been lost, using your backup password. Associates the incoming SSH key with your existing user account so you can immediately resume using gickers.sh.

Scope:
  Unregistered or recovery SSH keys. Requires a backup password to have been configured on the account.

Arguments:
  USERNAME    Your username.
DESC;
        $recoverExample = <<<'EX'
  # Recover your account and register this machine's SSH key
  {ssh-t} recover alice
EX;

        return $this->factory->leaf('recover USERNAME', 'Recover account access with your backup password', $recoverLong, [], [
            new FlagSpec('k', 'key', 'string', 'public key to register instead of the one you connected with'),
        ], $recoverExample)->withWiki('signup')->withUi(
            category: 'identity',
            title: 'Recover Account',
            tier: 'read',
            description: 'Recover account access with your backup password',
            baseTemplate: 'recover',
            fields: [FieldSpec::arg('username', 'Target username', 'alice', true)],
            scope: 'global',
            order: 13,
        );
    }

    public function web(): CommandSpec
    {
        $webLong = <<<'DESC'
Authenticate your browser against the web interface using a single-use SSH magic link.

Scope:
  Any authenticated user.
DESC;
        $webExample = <<<'EX'
  # Print a magic link to sign your browser in
  {ssh} web login

  # Revoke every active browser session
  {ssh} web logout
EX;
        $web = $this->factory->group('web', 'Authenticate the web interface', [], $webLong, $webExample)->withWiki('web-login');
        $web->addChild($this->factory->leaf(
            'login',
            'Log your browser in and open the web interface',
            "Mints a single-use magic login link (valid 10 min) and copies it to your clipboard.\n\nScope:\n  Any authenticated user.",
            [],
            [],
            "  # Print and copy a single-use web login URL\n  {ssh} web login",
        )->withUi(
            category: 'identity',
            title: 'SSH Web Login',
            tier: 'read',
            description: 'Zero password authentication. Mint a magic link with your SSH key to sign in.',
            baseTemplate: 'web login',
            fields: [],
            scope: 'global',
            order: 10,
        ));
        $web->addChild($this->factory->leaf(
            'logout',
            'Sign out of every active browser session',
            "Revokes all active web session cookies associated with your account.\n\nScope:\n  Any authenticated user.",
            [],
            [],
            "  # Invalidate every active browser session\n  {ssh} web logout",
        )->withUi(
            category: 'identity',
            title: 'SSH Web Logout',
            tier: 'read',
            description: 'Sign out of every active browser session',
            baseTemplate: 'web logout',
            fields: [],
            scope: 'global',
            order: 11,
        ));

        return $web;
    }
}
