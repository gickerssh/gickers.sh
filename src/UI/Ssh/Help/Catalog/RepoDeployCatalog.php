<?php

declare(strict_types=1);

namespace App\UI\Ssh\Help\Catalog;

use App\UI\Ssh\Help\CommandSpec;
use App\UI\Ssh\Help\CommandSpecFactory;
use App\UI\Ssh\Help\FieldSpec;
use App\UI\Ssh\Help\FlagSpec;

/**
 * Container deployment subtree (`repo deploy`, `env`, `domain`).
 */
final readonly class RepoDeployCatalog
{
    public function __construct(
        private CommandSpecFactory $factory,
    ) {
    }

    public function build(): CommandSpec
    {
        $deployLong = <<<'DESC'
Manage multi-environment Docker container deployments, resource quotas, encrypted environment variables, and Caddy custom domains for a repository.

Scope:
  Write/Admin access on REPOSITORY and authorized by the server deployment policy.
DESC;
        $deployExample = <<<'EX'
  # Enable automatic deployment on the main branch
  {ssh} repo deploy enable my-app main

  # Set encrypted environment secrets for main
  {ssh} repo deploy env set my-app main APP_ENV=prod

  # Attach a custom domain to an explicit service and internal container port
  {ssh} repo deploy domain add my-app main app.example.com --service=web --port=80

  # Inspect deployment status and logs
  {ssh} repo deploy status my-app
  {ssh} repo deploy logs my-app main --follow
EX;
        $deploy = $this->factory->group('deploy', 'Manage repository Docker deployments', ['deployments', 'deployment'], $deployLong, $deployExample)->withWiki('deploy-guide');

        $deploy->addChild($this->factory->leaf(
            'enable REPOSITORY [REF]',
            'Enable automatic Docker deployment for a branch or tag',
            'Enables automatic container deployment for a repository branch or tag (defaults to the repository default branch).',
        )->withUi(
            category: 'admin',
            title: 'Enable Deployment',
            tier: 'write',
            description: 'Enable automatic Docker deployment for a branch or tag',
            baseTemplate: 'repo deploy enable {repo}',
            fields: [FieldSpec::arg('ref', 'Branch or tag', 'main')],
            scope: 'repo',
            order: 40,
        ));

        $deploy->addChild($this->factory->leaf(
            'disable REPOSITORY REF',
            'Disable deployment and stop containers for a branch or tag',
            'Disables deployment and stops running containers for the specified branch or tag.',
        )->withUi(
            category: 'admin',
            title: 'Disable Deployment',
            tier: 'write',
            description: 'Disable deployment and stop containers for a branch or tag',
            baseTemplate: 'repo deploy disable {repo}',
            fields: [FieldSpec::arg('ref', 'Branch or tag', 'main', true)],
            scope: 'repo',
            order: 41,
        ));

        $deploy->addChild($this->factory->leaf(
            'status REPOSITORY [REF]',
            'Show deployment environments status for a repository',
            'Displays deployed branches/tags, container status, active commit SHA, attached domains, and resource quotas.',
            ['list', 'ls'],
        )->withUi(
            category: 'git',
            title: 'Deployment Status',
            tier: 'write',
            description: 'Show deployment environments status, domains, and quotas',
            baseTemplate: 'repo deploy status {repo}',
            fields: [FieldSpec::arg('ref', 'Branch or tag', 'main')],
            scope: 'repo',
            order: 42,
        ));

        $deploy->addChild($this->factory->leaf(
            'trigger REPOSITORY REF',
            'Trigger a deployment build for an enabled branch or tag',
            'Queues an immediate build and deployment for the current commit of the specified branch or tag.',
        )->withUi(
            category: 'admin',
            title: 'Trigger Deployment',
            tier: 'write',
            description: 'Trigger a deployment build for an enabled branch or tag',
            baseTemplate: 'repo deploy trigger {repo}',
            fields: [FieldSpec::arg('ref', 'Branch or tag', 'main', true)],
            scope: 'repo',
            order: 43,
        ));

        $redeployLong = <<<'DESC'
Triggers an immediate re-build and redeployment for one repository (all active branches or a specific ref), or all active repositories on the platform with --all.

Arguments:
  REPOSITORY    Repository name (optional if --all is specified).
  REF           Branch or tag name (optional).
DESC;

        $deploy->addChild($this->factory->leaf(
            'redeploy [REPOSITORY] [REF]',
            'Rebuild and restart containers for active deployments',
            $redeployLong,
            [],
            [
                new FlagSpec(null, 'all', '', 'Redeploy all active deployment environments across the server (Admin only)'),
            ],
            <<<'EX'
  # Redeploy all active branches of a repository
  {ssh} repo deploy redeploy my-app

  # Redeploy a specific branch
  {ssh} repo deploy redeploy my-app main

  # Redeploy all active deployments across the server (Admin)
  {ssh} repo deploy redeploy --all
EX
        )->withUi(
            category: 'admin',
            title: 'Redeploy Active Containers',
            tier: 'write',
            description: 'Rebuild and restart containers for active deployments',
            baseTemplate: 'repo deploy redeploy {repo}',
            fields: [FieldSpec::arg('ref', 'Branch or tag (optional)', '', false)],
            scope: 'repo',
            order: 44,
        ));

        $deploy->addChild($this->factory->leaf(
            'stop REPOSITORY REF',
            'Stop running containers for a deployed branch or tag',
            "Stops running service containers for the specified branch or tag without removing configuration.\n\nScope:\n  Collaborator (RW) or Repository Admin.",
            [],
            [],
            "  # Stop containers on main\n  {ssh} repo deploy stop my-app main",
        )->withUi(
            category: 'admin',
            title: 'Stop Deployment Containers',
            tier: 'write',
            description: 'Stop running containers for a deployed branch or tag',
            baseTemplate: 'repo deploy stop {repo}',
            fields: [FieldSpec::arg('ref', 'Branch or tag', 'main', true)],
            scope: 'repo',
            order: 44,
        ));

        $deploy->addChild($this->factory->leaf(
            'restart REPOSITORY REF',
            'Restart containers for a deployed branch or tag',
            "Restarts active service containers for the specified branch or tag without rebuilding.\n\nScope:\n  Collaborator (RW) or Repository Admin.",
            [],
            [],
            "  # Restart containers on main\n  {ssh} repo deploy restart my-app main",
        )->withUi(
            category: 'admin',
            title: 'Restart Deployment Containers',
            tier: 'write',
            description: 'Restart containers for a deployed branch or tag',
            baseTemplate: 'repo deploy restart {repo}',
            fields: [FieldSpec::arg('ref', 'Branch or tag', 'main', true)],
            scope: 'repo',
            order: 45,
        ));

        $deploy->addChild($this->factory->leaf(
            'logs REPOSITORY REF',
            'Print build and container logs for a deployed branch or tag',
            "Prints release build logs or live service container logs.\n\nScope:\n  Collaborator (RW) or Repository Admin.",
            [],
            [
                new FlagSpec('s', 'service', 'string', 'filter container logs by service name'),
                new FlagSpec('b', 'build', '', 'show only build logs of the latest release'),
                new FlagSpec('f', 'follow', '', 'follow build logs until user stops (Ctrl+C)'),
            ],
            "  # Follow logs for web service on main\n  {ssh} repo deploy logs my-app main -s web -f",
        )->withUi(
            category: 'git',
            title: 'Deployment Logs',
            tier: 'write',
            description: 'Print build and container logs for a deployed branch or tag',
            baseTemplate: 'repo deploy logs {repo}',
            fields: [
                FieldSpec::arg('ref', 'Branch or tag', 'main', true),
                FieldSpec::opt('service', 'Service name', '--service', 'web'),
                FieldSpec::boolOpt('build', 'Build logs only', '--build', false),
                FieldSpec::boolOpt('follow', 'Follow live', '--follow', false),
            ],
            scope: 'repo',
            order: 46,
        ));

        $deploy->addChild($this->factory->leaf(
            'allow REPOSITORY [true|false]',
            'Allow or disallow deployments on a repository or ref pattern (Admin)',
            "Grants or revokes deployment authorization on a repository or ref glob pattern.\n\nScope:\n  Server Admin.",
            [],
            [new FlagSpec('r', 'ref', 'string', 'branch, tag, or glob pattern (e.g. main, release/*, v*)')],
            "  # Allow deployments on release/*\n  {ssh} repo deploy allow my-app true -r \"release/*\"",
        ));

        $deploy->addChild($this->factory->leaf(
            'quota REPOSITORY',
            'Configure or view resource quotas for a repository or ref pattern (Admin)',
            "Sets or inspects CPU, RAM, PIDs, and environment/service quotas per repository or ref pattern.\n\nScope:\n  Server Admin.",
            [],
            [
                new FlagSpec('r', 'ref', 'string', 'branch, tag, or glob pattern'),
                new FlagSpec(null, 'cpus', 'float', 'CPU limit per container (e.g. 1.0, 2.0)'),
                new FlagSpec(null, 'memory', 'string', 'Memory limit per container (e.g. 512m, 2g)'),
                new FlagSpec(null, 'pids', 'int', 'Max processes (PIDs) per container (e.g. 128)'),
                new FlagSpec(null, 'max-envs', 'int', 'Max concurrent deployed environments'),
                new FlagSpec(null, 'max-services', 'int', 'Max services allowed in compose.yaml'),
            ],
            "  # Cap main deployment to 1.5 CPUs and 1 GB RAM\n  {ssh} repo deploy quota my-app -r main --cpus 1.5 --memory 1g",
        ));

        $deploy->addChild($this->factory->leaf(
            'exec REPOSITORY REF SERVICE COMMAND...',
            'Execute a one-shot command inside a running service container (Admin)',
            "Runs a non-interactive maintenance command inside a deployed service container.\n\nScope:\n  Server Admin.",
            [],
            [],
            "  # Run database migrations inside web container\n  {ssh} repo deploy exec my-app main web php bin/console doctrine:migrations:migrate -n",
        ));

        $deploy->addChild($this->envGroup());
        $deploy->addChild($this->domainGroup());

        return $deploy;
    }

    private function envGroup(): CommandSpec
    {
        $envGroup = $this->factory->group(
            'env',
            'Manage encrypted environment variables per deployed branch or tag',
            [],
            "Manage libsodium-encrypted environment variables injected into deployed containers.\n\nScope:\n  Collaborator (RW) or Repository Admin.",
            "  # Set and list secrets\n  {ssh} repo deploy env set my-app main APP_ENV=prod\n  {ssh} repo deploy env list my-app main",
        );
        $envGroup->addChild($this->factory->leaf(
            'set REPOSITORY REF KEY=VALUE...',
            'Set encrypted environment variables',
            "Encrypts and stores one or more KEY=VALUE secrets for a deployed branch or tag.\n\nScope:\n  Collaborator (RW) or Repository Admin.",
            [],
            [],
            "  # Set production secrets\n  {ssh} repo deploy env set my-app main APP_ENV=prod API_KEY=secret",
        )->withUi(
            category: 'admin',
            title: 'Set Deploy Env Var',
            tier: 'write',
            description: 'Set encrypted environment variable for a deployed branch or tag',
            baseTemplate: 'repo deploy env set {repo}',
            fields: [
                FieldSpec::arg('ref', 'Branch or tag', 'main', true),
                FieldSpec::arg('pair', 'KEY=VALUE', 'APP_ENV=prod', true),
            ],
            scope: 'repo',
            order: 47,
        ));
        $envGroup->addChild($this->factory->leaf(
            'get REPOSITORY REF KEY',
            'Get an environment variable',
            "Checks whether a key is set, or reveals its decrypted value with --reveal.\n\nScope:\n  Collaborator (RW) or Repository Admin.",
            [],
            [
                new FlagSpec(null, 'reveal', '', 'reveal the decrypted secret value'),
            ],
            "  # Reveal secret value\n  {ssh} repo deploy env get my-app main APP_ENV --reveal",
        ));
        $envGroup->addChild($this->factory->leaf(
            'unset REPOSITORY REF KEY',
            'Remove an environment variable',
            "Deletes an encrypted environment variable from a deployed branch or tag.\n\nScope:\n  Collaborator (RW) or Repository Admin.",
            ['rm', 'delete'],
            [],
            "  # Remove obsolete variable\n  {ssh} repo deploy env unset my-app main LEGACY_KEY",
        ));
        $envGroup->addChild($this->factory->leaf(
            'list REPOSITORY REF',
            'List environment variable keys',
            "Lists all configured environment variable names (values stay masked).\n\nScope:\n  Collaborator (RW) or Repository Admin.",
            ['ls'],
            [],
            "  # List configured env keys\n  {ssh} repo deploy env list my-app main",
        ));

        return $envGroup;
    }

    private function domainGroup(): CommandSpec
    {
        $domainGroup = $this->factory->group(
            'domain',
            'Manage custom domains and Caddy service exposure per deployed branch or tag',
            [],
            "Attach, inspect, and remove custom domains routed via Caddy with automatic HTTPS.\n\nScope:\n  Collaborator (RW) or Repository Admin.",
            "  # Attach and list domains\n  {ssh} repo deploy domain add my-app main app.example.com -s web -p 80\n  {ssh} repo deploy domain list my-app main",
        );
        $domainGroup->addChild($this->factory->leaf(
            'add REPOSITORY REF DOMAIN',
            'Attach a custom domain to an explicit service and internal port',
            "Validates FQDN syntax and DNS, binds Caddy TLS routing to a service port, and smoke-tests HTTP.\n\nScope:\n  Collaborator (RW) or Repository Admin.",
            [],
            [
                new FlagSpec('s', 'service', 'string', 'target service name in compose.yaml (required)'),
                new FlagSpec('p', 'port', 'int', 'target internal container port (required)'),
                new FlagSpec(null, 'skip-dns-check', '', 'skip public DNS resolution check'),
            ],
            "  # Route app.example.com to service web:80\n  {ssh} repo deploy domain add my-app main app.example.com --service web --port 80",
        )->withUi(
            category: 'admin',
            title: 'Add Deploy Domain',
            tier: 'write',
            description: 'Attach a custom domain to a service and internal container port',
            baseTemplate: 'repo deploy domain add {repo}',
            fields: [
                FieldSpec::arg('ref', 'Branch or tag', 'main', true),
                FieldSpec::arg('domain', 'Domain (FQDN)', 'app.example.com', true),
                FieldSpec::opt('service', 'Service name', '--service', 'web', 'web'),
                FieldSpec::opt('port', 'Container port', '--port', '80', '80'),
            ],
            scope: 'repo',
            order: 48,
        ));
        $domainGroup->addChild($this->factory->leaf(
            'get REPOSITORY REF DOMAIN',
            'Get details of an attached domain',
            "Displays routing target (service/port) and TLS status for an attached domain.\n\nScope:\n  Collaborator (RW) or Repository Admin.",
            [],
            [],
            "  # Inspect attached domain\n  {ssh} repo deploy domain get my-app main app.example.com",
        ));
        $domainGroup->addChild($this->factory->leaf(
            'remove REPOSITORY REF DOMAIN',
            'Remove an attached domain',
            "Detaches a custom domain from Caddy routing for the specified environment.\n\nScope:\n  Collaborator (RW) or Repository Admin.",
            ['rm', 'delete'],
            [],
            "  # Detach domain\n  {ssh} repo deploy domain remove my-app main app.example.com",
        ));
        $domainGroup->addChild($this->factory->leaf(
            'list REPOSITORY [REF]',
            'List attached domains',
            "Lists all custom domains attached to the repository or a specific branch/tag.\n\nScope:\n  Collaborator (RW) or Repository Admin.",
            ['ls'],
            [],
            "  # List all domains for repository\n  {ssh} repo deploy domain list my-app",
        ));

        return $domainGroup;
    }
}
