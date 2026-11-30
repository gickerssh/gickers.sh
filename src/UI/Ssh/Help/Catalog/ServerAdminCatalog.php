<?php

declare(strict_types=1);

namespace App\UI\Ssh\Help\Catalog;

use App\UI\Ssh\Help\CommandSpec;
use App\UI\Ssh\Help\CommandSpecFactory;
use App\UI\Ssh\Help\FieldSpec;

/**
 * Host server management (`server`) and global settings (`settings`) SSH commands.
 */
final readonly class ServerAdminCatalog
{
    public function __construct(
        private CommandSpecFactory $factory,
    ) {
    }

    public function serverSpec(): CommandSpec
    {
        $serverLong = <<<'DESC'
Manage host server configuration, status metrics, and one-shot updates.

Scope:
  Server Admin only.
DESC;
        $server = $this->factory->group('server', 'Manage host server, status, settings, and updates', ['host'], $serverLong)->withWiki('server-admin');

        $statusLong = <<<'DESC'
Displays server health, system resources (disk usage, OS/kernel, PHP runtime), and platform metrics (users, repositories, active deployments).

Scope:
  Server Admin only.
DESC;
        $statusExample = <<<'EX'
  # Inspect host server health and metrics
  {ssh} server status
  {ssh} host status
EX;
        $server->addChild($this->factory->leaf('status', 'Display server health, system resources, and platform metrics', $statusLong, ['info'], [], $statusExample)->withUi(
            category: 'server',
            title: 'Server Status',
            tier: 'admin',
            description: 'Display server health, system resources, and platform metrics',
            baseTemplate: 'server status',
            fields: [],
            scope: 'global',
            order: 50,
        ));

        $updateLong = <<<'DESC'
Generates a self-contained update and upgrade script for the host server, pulling latest git commits and rebuilding containers.

Scope:
  Server Admin only.
DESC;
        $updateExample = <<<'EX'
  # Update host server over SSH
  {ssh} server update | bash
  {ssh} host update | bash
EX;
        $server->addChild($this->factory->leaf('update', 'Generate self-contained update script for the host server', $updateLong, ['upgrade'], [], $updateExample)->withUi(
            category: 'server',
            title: 'Server Update',
            tier: 'admin',
            description: 'Generate self-contained update script for the host server',
            baseTemplate: 'server update',
            fields: [],
            scope: 'global',
            order: 51,
        ));

        $server->addChild($this->settings());

        return $server;
    }

    public function settings(): CommandSpec
    {
        $settingsLong = <<<'DESC'
Manage global gickers.sh server configuration, anonymous access permissions, keyless cloning, and self-registration policies.

Scope:
  Server Admin only (hidden from non-admin users in command listings).
DESC;
        $settings = $this->factory->group('settings', 'Manage server settings', [], $settingsLong)->withWiki('server-admin');

        $allowKeylessLong = <<<'DESC'
Gets or sets whether users without an SSH key can clone or read public repositories.

Scope:
  Server Admin.

Arguments:
  value    Optional boolean ('true' or 'false'). If omitted, prints current setting.
DESC;
        $allowKeylessExample = <<<'EX'
  # Inspect current keyless access setting
  {ssh} settings allow-keyless

  # Enable keyless access
  {ssh} settings allow-keyless true

  # Disable keyless access
  {ssh} settings allow-keyless false
EX;
        $settings->addChild($this->factory->leaf('allow-keyless [true|false]', 'Set or get allow keyless access to repositories', $allowKeylessLong, [], [], $allowKeylessExample)->withUi(
            category: 'settings',
            title: 'Allow Keyless Toggle',
            tier: 'admin',
            description: 'Set or get allow keyless access to repositories',
            baseTemplate: 'settings allow-keyless',
            fields: [FieldSpec::choiceArg('value', 'Enabled', ['true', 'false'], 'true')],
            scope: 'global',
            order: 40,
        ));

        $allowSignupLong = <<<'DESC'
Gets or sets whether unknown SSH keys connecting to the server are permitted to self-register via '{ssh} signup | bash'.

Scope:
  Server Admin.

Arguments:
  value    Optional boolean ('true' or 'false'). If omitted, prints current setting.
DESC;
        $allowSignupExample = <<<'EX'
  # Check if self-service signup is open
  {ssh} settings allow-signup

  # Open self-service signup
  {ssh} settings allow-signup true

  # Close self-service signup
  {ssh} settings allow-signup false
EX;
        $settings->addChild($this->factory->leaf('allow-signup [true|false]', 'Set or get whether unregistered keys may self-register', $allowSignupLong, [], [], $allowSignupExample)->withUi(
            category: 'settings',
            title: 'Allow Signup Toggle',
            tier: 'admin',
            description: 'Set or get whether unregistered keys may self-register',
            baseTemplate: 'settings allow-signup',
            fields: [FieldSpec::choiceArg('value', 'Enabled', ['true', 'false'], 'true')],
            scope: 'global',
            order: 41,
        ));

        $anonAccessLong = <<<'DESC'
Gets or sets the default access level granted to anonymous (unauthenticated) users on public repositories.

Scope:
  Server Admin.

Arguments:
  ACCESS_LEVEL    Access level: 'no-access', 'read-only', 'read-write', or 'admin-access'. If omitted, prints current level.
DESC;
        $anonAccessExample = <<<'EX'
  # Inspect current anonymous access level
  {ssh} settings anon-access

  # Restrict anonymous users to read-only access
  {ssh} settings anon-access read-only

  # Completely forbid anonymous access
  {ssh} settings anon-access no-access
EX;
        $settings->addChild($this->factory->leaf('anon-access [ACCESS_LEVEL]', 'Set or get the default access level for anonymous users', $anonAccessLong, [], [], $anonAccessExample)->withUi(
            category: 'settings',
            title: 'Anonymous Access Level',
            tier: 'admin',
            description: 'Set or get the default access level for anonymous users',
            baseTemplate: 'settings anon-access',
            fields: [FieldSpec::choiceArg('level', 'Access level', ['no-access', 'read-only', 'read-write', 'admin-access'], 'read-only')],
            scope: 'global',
            order: 42,
        ));

        $deployPolicyLong = <<<'DESC'
Gets or sets the server-wide Docker deployment authorization policy: 'admins-only', 'authorized', or 'repo-admins'.

Scope:
  Server Admin.

Arguments:
  POLICY    Deploy policy: 'admins-only', 'authorized', or 'repo-admins'. If omitted, prints current policy.
DESC;
        $deployPolicyExample = <<<'EX'
  # Inspect current deploy policy
  {ssh} settings deploy-policy

  # Allow explicitly authorized users/repositories to deploy
  {ssh} settings deploy-policy authorized
EX;
        $settings->addChild($this->factory->leaf('deploy-policy [POLICY]', 'Set or get the server-wide deployment policy', $deployPolicyLong, [], [], $deployPolicyExample)->withUi(
            category: 'settings',
            title: 'Deploy Policy',
            tier: 'admin',
            description: 'Set or get the server-wide Docker deployment policy',
            baseTemplate: 'settings deploy-policy',
            fields: [FieldSpec::choiceArg('policy', 'Policy', ['admins-only', 'authorized', 'repo-admins'], 'admins-only')],
            scope: 'global',
            order: 43,
        ));

        return $settings;
    }
}
