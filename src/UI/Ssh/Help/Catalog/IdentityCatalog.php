<?php

declare(strict_types=1);

namespace App\UI\Ssh\Help\Catalog;

use App\UI\Ssh\Help\CommandSpec;
use App\UI\Ssh\Help\CommandSpecFactory;
use App\UI\Ssh\Help\FieldSpec;
use App\UI\Ssh\Help\FlagSpec;

/**
 * Identity, public key, token, and user administration SSH commands (`pubkey`, `token`, `user`).
 */
final readonly class IdentityCatalog
{
    public function __construct(
        private CommandSpecFactory $factory,
    ) {
    }

    public function pubkey(): CommandSpec
    {
        $pubkeyLong = <<<'DESC'
Manage OpenSSH public keys linked to your user account. Registered keys authenticate SSH CLI commands, interactive TUI browsing, and Git push/pull operations.

Scope:
  Any authenticated user (affects your own account only).
DESC;
        $pubkeyExample = <<<'EX'
  # List all keys registered to your account
  {ssh} pubkey list

  # Add a new SSH public key
  {ssh} pubkey add "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5... laptop"

  # Remove an obsolete SSH public key
  {ssh} pubkey remove "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5... old-key"
EX;
        $pubkey = $this->factory->group('pubkey', 'Manage your public keys', ['pubkeys', 'publickey', 'publickeys'], $pubkeyLong, $pubkeyExample)->withWiki('ssh-keys');

        $addLong = <<<'DESC'
Associates an additional OpenSSH public key with your user account.

Scope:
  Authenticated user.

Arguments:
  AUTHORIZED_KEY    OpenSSH public key string (e.g. "ssh-ed25519 AAAAC... comment" or "ssh-rsa AAAAB...").

Notes:
  Idempotent; if the key is already linked to your account, the command succeeds silently. Rejects keys already claimed by other accounts.
DESC;
        $addExample = <<<'EX'
  # Add an Ed25519 public key
  {ssh} pubkey add "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIG... user@desktop"

  # Add an RSA public key
  {ssh} pubkey add "ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABAQ... laptop"
EX;
        $pubkey->addChild($this->factory->leaf('add AUTHORIZED_KEY', 'Add a public key', $addLong, [], [], $addExample)->withUi(
            category: 'keys',
            title: 'Add Public Key',
            tier: 'read',
            description: 'Add a public key to your account',
            baseTemplate: 'pubkey add',
            fields: [FieldSpec::arg('key', 'Public Key', 'ssh-ed25519 AAA...', true)],
            scope: 'global',
            order: 21,
        ));

        $listLong = <<<'DESC'
Displays all OpenSSH public keys registered under your user account, including key algorithm, base64 payload, and optional comment.

Scope:
  Authenticated user.
DESC;
        $listExample = <<<'EX'
  # List all your authorized keys
  {ssh} pubkey list
EX;
        $pubkey->addChild($this->factory->leaf('list', 'List public keys', $listLong, ['ls'], [], $listExample)->withUi(
            category: 'keys',
            title: 'List Public Keys',
            tier: 'read',
            description: 'List your registered public keys',
            baseTemplate: 'pubkey list',
            fields: [],
            scope: 'global',
            order: 20,
        ));

        $removeLong = <<<'DESC'
Unlinks an existing OpenSSH public key from your account.

Scope:
  Authenticated user.

Arguments:
  AUTHORIZED_KEY    Public key string or key material to remove.

Notes:
  Revokes immediate SSH access for the matching key pair. Ensure you retain at least one valid key on your account to prevent lockout. Silent on success.
DESC;
        $removeExample = <<<'EX'
  # Remove a key by its full public key line
  {ssh} pubkey remove "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIG... user@desktop"
EX;
        $pubkey->addChild($this->factory->leaf('remove AUTHORIZED_KEY', 'Remove a public key', $removeLong, [], [], $removeExample)->withUi(
            category: 'keys',
            title: 'Remove Public Key',
            tier: 'read',
            description: 'Remove a public key from your account',
            baseTemplate: 'pubkey remove',
            fields: [FieldSpec::arg('key', 'Public Key', 'ssh-ed25519 AAA...', true)],
            scope: 'global',
            order: 22,
        ));

        return $pubkey;
    }

    public function token(): CommandSpec
    {
        $tokenLong = <<<'DESC'
Manage personal access tokens (PAT). Tokens can be used for automated scripts, CI/CD runners, and HTTP authentication.

Scope:
  Authenticated user.
DESC;
        $token = $this->factory->group('token', 'Manage access tokens', ['access-token'], $tokenLong)->withWiki('web-login');

        $createLong = <<<'DESC'
Generates a new personal access token with optional lifetime expiration.

Scope:
  Authenticated user.

Arguments:
  NAME    Descriptive label identifying the token purpose (e.g. "ci-runner", "automation").

Flags:
  --expires-in string    Token lifetime duration (e.g. 1y, 3mo, 2w, 5d4h, 1h30m). Defaults to no expiration.

Notes:
  The secret token string is printed to stdout once upon creation. It is not stored in plaintext and cannot be retrieved again; store it securely. Status confirmation is written to stderr.
DESC;
        $createExample = <<<'EX'
  # Create a permanent access token
  {ssh} token create "github-actions"

  # Create a token expiring in 30 days
  {ssh} token create "ci-pipeline" --expires-in 30d

  # Create a short-lived token expiring in 2 hours
  {ssh} token create "deploy-job" --expires-in 2h
EX;
        $token->addChild($this->factory->leaf('create NAME', 'Create a new access token', $createLong, [], [
            new FlagSpec(null, 'expires-in', 'string', 'Token expiration time (e.g. 1y, 3mo, 2w, 5d4h, 1h30m)'),
        ], $createExample)->withUi(
            category: 'tokens',
            title: 'Create Access Token',
            tier: 'read',
            description: 'Create a new access token',
            baseTemplate: 'token create',
            fields: [FieldSpec::arg('name', 'Token name', 'ci-bot', true), FieldSpec::opt('expires-in', 'Expiration', '--expires-in', '30d')],
            scope: 'global',
            order: 31,
        ));

        $deleteLong = <<<'DESC'
Permanently revokes a personal access token by its numeric identifier. Any future request using this token is denied immediately.

Scope:
  Authenticated user (token owner).

Arguments:
  ID    Numeric token identifier (see 'token list').
DESC;
        $deleteExample = <<<'EX'
  # Revoke access token #42
  {ssh} token delete 42
EX;
        $token->addChild($this->factory->leaf('delete ID', 'Delete an access token', $deleteLong, ['rm', 'remove'], [], $deleteExample)->withUi(
            category: 'tokens',
            title: 'Delete Access Token',
            tier: 'read',
            description: 'Delete an access token',
            baseTemplate: 'token delete',
            fields: [FieldSpec::arg('token-id', 'Token ID', '1', true)],
            scope: 'global',
            order: 32,
        ));

        $listLong = <<<'DESC'
Displays all active personal access tokens for your account, listing numeric token ID, label name, creation timestamp, and expiration date.

Scope:
  Authenticated user.
DESC;
        $listExample = <<<'EX'
  # List all your access tokens
  {ssh} token list
EX;
        $token->addChild($this->factory->leaf('list', 'List access tokens', $listLong, ['ls'], [], $listExample)->withUi(
            category: 'tokens',
            title: 'List Access Tokens',
            tier: 'read',
            description: 'List access tokens',
            baseTemplate: 'token list',
            fields: [],
            scope: 'global',
            order: 30,
        ));

        return $token;
    }

    public function user(): CommandSpec
    {
        $userLong = <<<'DESC'
Manage user accounts, assign server administrator privileges, and add or remove public keys for any user.

Scope:
  Server Admin only (hidden from non-admin users in command listings).
DESC;
        $user = $this->factory->group('user', 'Manage users', ['users'], $userLong)->withWiki('server-admin');

        $addPubkeyLong = <<<'DESC'
Adds an OpenSSH public key to a specified user account.

Scope:
  Server Admin.

Arguments:
  USERNAME          Target username.
  AUTHORIZED_KEY    OpenSSH public key string.
DESC;
        $addPubkeyExample = <<<'EX'
  # Add a public key to alice's account
  {ssh} user add-pubkey alice "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5... alice@laptop"
EX;
        $user->addChild($this->factory->leaf('add-pubkey USERNAME AUTHORIZED_KEY', 'Add a public key to a user', $addPubkeyLong, [], [], $addPubkeyExample)->withUi(
            category: 'admin',
            title: 'Add User Public Key',
            tier: 'admin',
            description: 'Add an OpenSSH public key to a specified user account',
            baseTemplate: 'user add-pubkey',
            fields: [FieldSpec::arg('username', 'Target username', 'alice', true), FieldSpec::arg('key', 'Public Key', 'ssh-ed25519 AAA...', true)],
            scope: 'global',
            order: 55,
        ));

        $createLong = <<<'DESC'
Creates a new user account with optional server administrator status and an initial SSH public key.

Scope:
  Server Admin.

Arguments:
  USERNAME    Unique username for the new account.

Flags:
  -a, --admin         Grant global server administrator privileges to the user.
  -k, --key string    Add an initial OpenSSH public key for the user.
DESC;
        $createExample = <<<'EX'
  # Create a standard user
  {ssh} user create alice

  # Create an administrator with an initial public key
  {ssh} user create bob --admin -k "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5... bob@work"
EX;
        $user->addChild($this->factory->leaf('create USERNAME', 'Create a new user', $createLong, [], [
            new FlagSpec('a', 'admin', '', 'make the user an admin'),
            new FlagSpec('k', 'key', 'string', 'add a public key to the user'),
        ], $createExample)->withUi(
            category: 'admin',
            title: 'Create User',
            tier: 'admin',
            description: 'Create a new user account',
            baseTemplate: 'user create',
            fields: [FieldSpec::arg('username', 'Username', 'bob', true), FieldSpec::opt('key', 'Public key', '-k', 'ssh-ed25519 ...'), FieldSpec::boolOpt('admin', 'Administrator', '-a', false)],
            scope: 'global',
            order: 52,
        ));

        $deleteLong = <<<'DESC'
Permanently deletes a user account, along with their registered public keys and access tokens.

Scope:
  Server Admin.

Arguments:
  USERNAME    Username to permanently delete.
DESC;
        $deleteExample = <<<'EX'
  # Delete a user account
  {ssh} user delete alice
EX;
        $user->addChild($this->factory->leaf('delete USERNAME', 'Delete a user', $deleteLong, [], [], $deleteExample)->withUi(
            category: 'admin',
            title: 'Delete User',
            tier: 'admin',
            description: 'Delete a user account',
            baseTemplate: 'user delete',
            fields: [FieldSpec::arg('username', 'Username', 'bob', true)],
            scope: 'global',
            order: 53,
        ));

        $infoLong = <<<'DESC'
Displays detailed information about a user: username, administrator status, and all registered public keys.

Scope:
  Server Admin.

Arguments:
  USERNAME    Target username to inspect.
DESC;
        $infoExample = <<<'EX'
  # Inspect account details for user alice
  {ssh} user info alice
EX;
        $user->addChild($this->factory->leaf('info USERNAME', 'Show information about a user', $infoLong, [], [], $infoExample)->withUi(
            category: 'admin',
            title: 'User Info',
            tier: 'admin',
            description: 'Show user info',
            baseTemplate: 'user info',
            fields: [FieldSpec::arg('username', 'Username', 'alice', true)],
            scope: 'global',
            order: 51,
        ));

        $listLong = <<<'DESC'
Displays all registered user accounts on the server, showing administrator status and count of registered public keys.

Scope:
  Server Admin.
DESC;
        $listExample = <<<'EX'
  # List all server users
  {ssh} user list
EX;
        $user->addChild($this->factory->leaf('list', 'List users', $listLong, ['ls'], [], $listExample)->withUi(
            category: 'admin',
            title: 'List Users',
            tier: 'admin',
            description: 'List user accounts',
            baseTemplate: 'user list',
            fields: [],
            scope: 'global',
            order: 50,
        ));

        $removePubkeyLong = <<<'DESC'
Removes a registered OpenSSH public key from a specified user account.

Scope:
  Server Admin.

Arguments:
  USERNAME          Target username.
  AUTHORIZED_KEY    Public key string or material to unlink.
DESC;
        $removePubkeyExample = <<<'EX'
  # Remove a public key from alice's account
  {ssh} user remove-pubkey alice "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5... alice@laptop"
EX;
        $user->addChild($this->factory->leaf('remove-pubkey USERNAME AUTHORIZED_KEY', 'Remove a public key from a user', $removePubkeyLong, [], [], $removePubkeyExample)->withUi(
            category: 'admin',
            title: 'Remove User Public Key',
            tier: 'admin',
            description: 'Remove a public key from a user account',
            baseTemplate: 'user remove-pubkey',
            fields: [FieldSpec::arg('username', 'Target username', 'alice', true), FieldSpec::arg('key', 'Public Key', 'ssh-ed25519 AAA...', true)],
            scope: 'global',
            order: 56,
        ));

        $setAdminLong = <<<'DESC'
Promotes a user to server administrator, or revokes administrator privileges.

Scope:
  Server Admin.

Arguments:
  USERNAME    Target username.
  value       Optional boolean ('true' or 'false'). If omitted, toggles admin status.
DESC;
        $setAdminExample = <<<'EX'
  # Promote user to administrator
  {ssh} user set-admin alice true

  # Demote user to standard account
  {ssh} user set-admin alice false
EX;
        $user->addChild($this->factory->leaf('set-admin USERNAME [true|false]', 'Make a user an admin', $setAdminLong, [], [], $setAdminExample)->withUi(
            category: 'admin',
            title: 'Set Admin Status',
            tier: 'admin',
            description: 'Make a user an admin or revoke admin privileges',
            baseTemplate: 'user set-admin',
            fields: [FieldSpec::arg('username', 'Username', 'bob', true), FieldSpec::choiceArg('admin', 'Admin', ['true', 'false'], 'true')],
            scope: 'global',
            order: 54,
        ));

        $setUsernameLong = <<<'DESC'
Changes the username of an existing user account. Updates personal repository namespaces and paths.

Scope:
  Server Admin.

Arguments:
  USERNAME        Current username.
  NEW_USERNAME    New unique username.
DESC;
        $setUsernameExample = <<<'EX'
  # Rename a user account
  {ssh} user set-username alice alice-new
EX;
        $user->addChild($this->factory->leaf('set-username USERNAME NEW_USERNAME', "Change a user's username", $setUsernameLong, [], [], $setUsernameExample)->withUi(
            category: 'admin',
            title: 'Change Username',
            tier: 'admin',
            description: "Change a user's username",
            baseTemplate: 'user set-username',
            fields: [FieldSpec::arg('username', 'Target username', 'alice', true), FieldSpec::arg('new-username', 'New username', 'alice-new', true)],
            scope: 'global',
            order: 57,
        ));

        $deployAllowLong = <<<'DESC'
Grants or revokes Docker deployment permissions for a user account under the 'authorized' deploy policy.

Scope:
  Server Admin.

Arguments:
  USERNAME    Target username.
  value       Optional boolean ('true' or 'false'). If omitted, prints current status.
DESC;
        $deployAllowExample = <<<'EX'
  # Allow user alice to deploy repositories
  {ssh} user deploy-allow alice true
EX;
        $user->addChild($this->factory->leaf('deploy-allow USERNAME [true|false]', 'Set or get whether a user is allowed to deploy repositories', $deployAllowLong, [], [], $deployAllowExample)->withUi(
            category: 'admin',
            title: 'Allow User Deployments',
            tier: 'admin',
            description: 'Allow or disallow a user to deploy repositories',
            baseTemplate: 'user deploy-allow',
            fields: [FieldSpec::arg('username', 'Username', 'alice', true), FieldSpec::choiceArg('allowed', 'Allowed', ['true', 'false'], 'true')],
            scope: 'global',
            order: 58,
        ));

        $passwordLong = <<<'DESC'
Sets or updates the backup password for a user account. Used for account recovery and sudo-mode elevation.

Scope:
  Account Owner or Server Admin.

Arguments:
  USERNAME    Target username (defaults to current user).
DESC;
        $passwordExample = <<<'EX'
  # Set your own backup password
  {ssh-t} user password

  # Set backup password for another user (admin only)
  {ssh-t} user password alice
EX;
        $user->addChild($this->factory->leaf('password [USERNAME]', 'Set or update backup password for a user', $passwordLong, [], [
            new FlagSpec('p', 'password', 'string', 'plain password'),
            new FlagSpec(null, 'stdin', 'bool', 'read password from stdin'),
        ], $passwordExample)->withUi(
            category: 'identity',
            title: 'Set Password',
            tier: 'write',
            description: 'Set or update backup password for a user',
            baseTemplate: 'user password',
            fields: [FieldSpec::arg('username', 'Target username', 'alice', false)],
            scope: 'global',
            order: 59,
        ));

        return $user;
    }
}
