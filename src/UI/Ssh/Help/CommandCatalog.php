<?php

declare(strict_types=1);

namespace App\UI\Ssh\Help;

use App\UI\Ssh\Help\Catalog\CoreCommandsCatalog;
use App\UI\Ssh\Help\Catalog\IdentityCatalog;
use App\UI\Ssh\Help\Catalog\RepoCoreCatalog;
use App\UI\Ssh\Help\Catalog\RepoDeployCatalog;
use App\UI\Ssh\Help\Catalog\RepoGovernanceCatalog;
use App\UI\Ssh\Help\Catalog\ServerAdminCatalog;
use App\UI\Ssh\Help\Catalog\WikiCatalog;

/**
 * Builds the SSH command tree used for `help`/`--help` rendering.
 *
 * Delegates domain subtrees to focused catalog builders under {@see Catalog}
 * while preserving the public lookup and restricted-root entrypoints.
 */
final class CommandCatalog
{
    private CommandSpec $root;
    private CommandSpec $userRoot;
    private CommandSpecFactory $factory;
    private CoreCommandsCatalog $core;
    private IdentityCatalog $identity;
    private ServerAdminCatalog $serverAdmin;
    private WikiCatalog $wikiCatalog;
    private RepoCoreCatalog $repoCatalog;

    public function __construct(
        ?CommandSpecFactory $factory = null,
        ?CoreCommandsCatalog $core = null,
        ?IdentityCatalog $identity = null,
        ?ServerAdminCatalog $serverAdmin = null,
        ?WikiCatalog $wikiCatalog = null,
        ?RepoCoreCatalog $repoCatalog = null,
    ) {
        $this->factory = $factory ?? new CommandSpecFactory();
        $this->core = $core ?? new CoreCommandsCatalog($this->factory);
        $this->identity = $identity ?? new IdentityCatalog($this->factory);
        $this->serverAdmin = $serverAdmin ?? new ServerAdminCatalog($this->factory);
        $this->wikiCatalog = $wikiCatalog ?? new WikiCatalog($this->factory);
        $this->repoCatalog = $repoCatalog ?? new RepoCoreCatalog(
            $this->factory,
            new RepoGovernanceCatalog($this->factory),
            new RepoDeployCatalog($this->factory),
        );

        $this->root = $this->build(true);
        $this->userRoot = $this->build(false);
    }

    public function root(bool $isAdmin = true): CommandSpec
    {
        return $isAdmin ? $this->root : $this->userRoot;
    }

    /**
     * Restricted root command tree for unauthenticated SSH keys when self-service
     * signup is enabled: only `signup` is exposed.
     */
    public function restrictedRootForUnknownKey(bool $canAnonRead = false): CommandSpec
    {
        $rootLong = <<<'DESC'
Gickers.sh is a self-hostable Git server for the command line. Your SSH key is not yet recognized. If self-service registration is enabled on this server, register yourself with the 'signup' command below to start creating and hosting repositories.
DESC;
        $example = <<<'EX'
  # Unified self-service signup & client onboarding (recommended)
  {ssh} signup | bash             # Linux / macOS
  {ssh} signup | iex              # Windows (PowerShell)

  # Signup with a desired username in the installer wizard
  {ssh:<username>} signup | bash

  # Recover existing account with backup password
  {ssh-t} recover <username>
EX;
        if ($canAnonRead) {
            $example .= <<<'EX'


  # Read server about / README
  {ssh} about

  # Browse the server wiki
  {ssh} wiki list
EX;
        }

        $root = new CommandSpec('', '', '', $rootLong, [], [], false, example: $example);
        if ($canAnonRead) {
            $root->withWiki('home');
            $root->addChild($this->core->aboutSpec());
        }
        $root->addChild($this->core->signupSpec());
        $root->addChild($this->core->recoverSpec());
        $root->addChild($this->core->installSpec());
        if ($canAnonRead) {
            $root->addChild($this->wikiCatalog->build(false));
        } else {
            foreach ($root->children as $child) {
                $child->wikiSlug = '';
            }
        }

        return $root;
    }

    /**
     * Resolve a help/usage target from raw tokens (names or aliases). Returns
     * null when the path does not match a known command.
     *
     * @param list<string> $tokens
     */
    public function resolve(array $tokens, bool $isAdmin = true): ?CommandSpec
    {
        return $this->root($isAdmin)->find($tokens);
    }

    /**
     * Greedily descend the command tree by name/alias, mirroring cobra's
     * Command.Find: traversal stops at the first token that is a flag or is not
     * a known subcommand (that token and the rest are positional arguments).
     *
     * @param list<string> $tokens
     *
     * @return array{0: CommandSpec, 1: int} the deepest matched command and the number of tokens consumed
     */
    public function resolvePrefix(array $tokens, bool $isAdmin = true): array
    {
        $node = $this->root($isAdmin);
        $consumed = 0;
        foreach ($tokens as $token) {
            if (str_starts_with($token, '-')) {
                break;
            }
            $next = null;
            foreach ($node->children as $child) {
                if ($child->name === $token || in_array($token, $child->aliases, true)) {
                    $next = $child;
                    break;
                }
            }
            if (null === $next) {
                break;
            }
            $node = $next;
            ++$consumed;
        }

        return [$node, $consumed];
    }

    private function build(bool $includeAdmin = true): CommandSpec
    {
        $rootLong = <<<'DESC'
Gickers.sh is a self-hostable Git server (inspired by Soft Serve) for the command line. It provides Git repository hosting, fine-grained access control, branch protections, commit signature enforcement, and webhooks driven entirely via SSH, HTTP, and an interactive TUI.
DESC;
        $rootExample = <<<'EX'
  # Clone a repository over SSH
  git clone {ssh}/my-repo.git

  # Inspect your user identity and registered SSH keys
  {ssh} info

  # Browse and manage repositories
  {ssh} repo list
  {ssh} repo create my-project --private

  # Manage personal access tokens and public keys
  {ssh} pubkey list
  {ssh} token create "ci-pipeline" --expires-in 30d
EX;
        $root = (new CommandSpec('', '', '', $rootLong, [], [], false, false, $rootExample))->withWiki('home');
        $root->addUi(new CommandUiSpec('explore', 'read', 'TUI Interactive', 'Open the repository in the interactive terminal TUI', '-t {repo}', [], 'repo', 1));
        $root->addUi(new CommandUiSpec('explore', 'read', 'Terminal TUI', 'Explore repositories interactively with the terminal TUI', '', [], 'global', 1));

        $root->addChild($this->factory->hiddenLeaf('git-upload-pack REPO', 'Git upload pack'));
        $root->addChild($this->factory->hiddenLeaf('git-upload-archive REPO', 'Git upload archive'));
        $root->addChild($this->factory->hiddenLeaf('git-receive-pack REPO', 'Git receive pack'));
        $root->addChild($this->factory->hiddenLeaf('git-lfs-authenticate REPO OPERATION', 'Git LFS authenticate'));
        $root->addChild($this->factory->hiddenLeaf('git-lfs-transfer REPO OPERATION', 'Git LFS transfer'));

        $root->addChild($this->core->aboutSpec());

        $helpLong = <<<'DESC'
Help provides contextual guidance and usage manuals for any gickers.sh command, command group, or nested subcommand.

Scope:
  Public (accessible to all users, including unregistered SSH keys).

Arguments:
  command    Command or hierarchical subcommand path to inspect (e.g. "repo", "repo branch protect", "token").
DESC;
        $helpExample = <<<'EX'
  # Display help for the root application
  {ssh} help

  # Display help for repository management
  {ssh} help repo

  # Display help for a specific nested subcommand
  {ssh} help repo branch protect
  {ssh} repo branch protect --help
EX;
        $root->addChild($this->factory->leaf('help [command]', 'Help about any command', $helpLong, [], [], $helpExample)->withUi(
            category: 'explore',
            title: 'Help',
            tier: 'read',
            description: 'Help about any command',
            baseTemplate: 'help',
            fields: [FieldSpec::arg('command', 'Command path', 'repo branch')],
            scope: 'global',
            order: 3,
        ));

        $infoLong = <<<'DESC'
Displays identity information for the currently connected SSH session: username, global server administrator status, and all registered OpenSSH public keys.

Scope:
  Any authenticated user (requires a registered SSH key).

Output:
  Outputs key-value pairs and authorized keys list to stdout.
DESC;
        $infoExample = <<<'EX'
  # Check your account profile and keys
  {ssh} info
EX;
        $root->addChild($this->factory->leaf('info', 'Show your info', $infoLong, [], [], $infoExample)->withUi(
            category: 'explore',
            title: 'User Info',
            tier: 'read',
            description: 'Display username, administrator status, and public keys',
            baseTemplate: 'info',
            fields: [],
            scope: 'global',
            order: 4,
        ));

        $root->addChild($this->identity->pubkey());
        $root->addChild($this->repoCatalog->build());
        $root->addChild($this->core->web());

        $setUsernameLong = <<<'DESC'
Updates the username of your authenticated account.

Scope:
  Any authenticated user.

Arguments:
  USERNAME    New unique username (alphanumeric, hyphens, and underscores).

Notes:
  Renaming your account updates ownership on personal repositories and alters SSH clone URLs. Operation is silent on success (exit code 0).
DESC;
        $setUsernameExample = <<<'EX'
  # Change your account username
  {ssh} set-username alice
EX;
        $root->addChild($this->factory->leaf('set-username USERNAME', 'Set your username', $setUsernameLong, [], [], $setUsernameExample)->withWiki('signup')->withUi(
            category: 'identity',
            title: 'Set Username',
            tier: 'read',
            description: 'Updates the username of your authenticated account',
            baseTemplate: 'set-username',
            fields: [FieldSpec::arg('username', 'New username', 'alice', true)],
            scope: 'global',
            order: 6,
        ));

        $root->addChild($this->core->signupSpec());
        $root->addChild($this->core->recoverSpec());
        $root->addChild($this->core->installSpec());
        if ($includeAdmin) {
            $root->addChild($this->serverAdmin->serverSpec());
            $root->addChild($this->serverAdmin->settings());
        }
        $root->addChild($this->identity->token());
        if ($includeAdmin) {
            $root->addChild($this->identity->user());
        }
        $root->addChild($this->wikiCatalog->build($includeAdmin));

        return $root;
    }
}
