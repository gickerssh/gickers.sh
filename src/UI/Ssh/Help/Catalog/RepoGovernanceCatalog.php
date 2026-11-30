<?php

declare(strict_types=1);

namespace App\UI\Ssh\Help\Catalog;

use App\UI\Ssh\Help\CommandSpec;
use App\UI\Ssh\Help\CommandSpecFactory;
use App\UI\Ssh\Help\FieldSpec;
use App\UI\Ssh\Help\FlagSpec;

/**
 * Repository governance subtrees: `repo branch`, `repo collab`, `repo tag`, `repo webhook`.
 */
final readonly class RepoGovernanceCatalog
{
    public function __construct(
        private CommandSpecFactory $factory,
    ) {
    }

    public function branch(): CommandSpec
    {
        $branchLong = <<<'DESC'
List, delete, configure the default branch, and enforce branch protection rules in a repository.

Scope:
  Read access for list; Collaborator (RW) for default/delete; Repository Admin for protection rules.
DESC;
        $branchExample = <<<'EX'
  # List branches
  {ssh} repo branch list my-app

  # Change default branch to main
  {ssh} repo branch default my-app main

  # Protect the main branch against force pushes
  {ssh} repo branch protect my-app main --no-force --no-delete
EX;
        $branch = $this->factory->group('branch', 'Manage repository branches', [], $branchLong, $branchExample)->withWiki('branch-governance');

        $branchDefaultLong = <<<'DESC'
Gets the current default branch (symbolic HEAD), or updates it to BRANCH if provided. The default branch is checked out by default when users clone without specifying a branch.

Scope:
  Read access to inspect; Collaborator (RW) or Repository Admin to update.

Arguments:
  REPOSITORY    Repository name.
  BRANCH        Optional new default branch name (e.g. "main", "master").
DESC;
        $branchDefaultExample = <<<'EX'
  # View current default branch
  {ssh} repo branch default my-app

  # Set default branch to main
  {ssh} repo branch default my-app main
EX;
        $branch->addChild($this->factory->leaf('default REPOSITORY [BRANCH]', 'Set or get the default branch', $branchDefaultLong, [], [], $branchDefaultExample)->withUi(
            category: 'admin',
            title: 'Default Branch',
            tier: 'admin',
            description: 'Set the default branch',
            baseTemplate: 'repo branch default {repo}',
            fields: [FieldSpec::arg('branch', 'Branch', 'main', true)],
            scope: 'repo',
            order: 25,
        ));

        $branchDeleteLong = <<<'DESC'
Deletes a remote branch ref. Rejects deletion if the branch is currently the default branch or if a branch protection rule prohibits deletion.

Scope:
  Collaborator (RW) or Repository Admin.

Arguments:
  REPOSITORY    Repository name.
  BRANCH        Branch name to delete (e.g. "feature-old").
DESC;
        $branchDeleteExample = <<<'EX'
  # Delete a merged feature branch
  {ssh} repo branch delete my-app feature-old
EX;
        $branch->addChild($this->factory->leaf('delete REPOSITORY BRANCH', 'Delete a branch', $branchDeleteLong, ['remove', 'rm', 'del'], [], $branchDeleteExample)->withUi(
            category: 'admin',
            title: 'Delete Branch',
            tier: 'admin',
            description: 'Delete a branch',
            baseTemplate: 'repo branch delete {repo}',
            fields: [FieldSpec::arg('branch', 'Branch', 'feature/x', true)],
            scope: 'repo',
            order: 28,
        ));

        $branchListLong = <<<'DESC'
Displays all branch refs in the repository, marking the current default branch (HEAD).

Scope:
  Read access to REPOSITORY required.

Arguments:
  REPOSITORY    Repository name.
DESC;
        $branchListExample = <<<'EX'
  # List all branches in a repository
  {ssh} repo branch list my-app
EX;
        $branch->addChild($this->factory->leaf('list REPOSITORY', 'List repository branches', $branchListLong, [], [], $branchListExample)->withUi(
            category: 'git',
            title: 'List Branches',
            tier: 'read',
            description: 'List all repository branches',
            baseTemplate: 'repo branch list {repo}',
            fields: [],
            scope: 'repo',
            order: 9,
        ));

        $branchProtectLong = <<<'DESC'
Enforces push safeguards on branches matching a glob pattern via the server pre-receive hook. Protects production branches against accidental force-pushes or deletion.

Scope:
  Repository Admin or Server Admin.

Arguments:
  REPOSITORY    Repository name.
  PATTERN       Branch glob pattern (e.g. "main", "release/*", "v*").

Flags:
  --admins-only    Only repository administrators and server admins may push to matching branches.
  --no-delete      Reject deletion of matching branches (git push origin :branch).
  --no-force       Reject force pushes and non-fast-forward updates (git push --force).
DESC;
        $branchProtectExample = <<<'EX'
  # Protect main branch against force-pushes and deletion
  {ssh} repo branch protect my-app main --no-force --no-delete

  # Protect all release branches against force-pushes
  {ssh} repo branch protect my-app "release/*" --no-force

  # Restrict pushes on all branches to administrators only
  {ssh} repo branch protect my-app "*" --admins-only
EX;
        $branch->addChild($this->factory->leaf('protect REPOSITORY PATTERN', 'Add or update a branch protection rule', $branchProtectLong, [], [
            new FlagSpec(null, 'no-force', '', 'reject non-fast-forward (force) updates'),
            new FlagSpec(null, 'no-delete', '', 'reject deletion of matching refs'),
            new FlagSpec(null, 'admins-only', '', 'only administrators may update matching refs'),
        ], $branchProtectExample)->withUi(
            category: 'admin',
            title: 'Protect Branch',
            tier: 'admin',
            description: 'Add or update a branch protection rule',
            baseTemplate: 'repo branch protect {repo}',
            fields: [
                FieldSpec::arg('pattern', 'Pattern', 'main', true),
                FieldSpec::boolOpt('no-force', 'Block force-push', '--no-force', false),
                FieldSpec::boolOpt('no-delete', 'Block deletion', '--no-delete', false),
                FieldSpec::boolOpt('admins-only', 'Admins only', '--admins-only', false),
            ],
            scope: 'repo',
            order: 26,
        ));

        $branchUnprotectLong = <<<'DESC'
Removes a previously configured branch protection rule matching PATTERN.

Scope:
  Repository Admin or Server Admin.

Arguments:
  REPOSITORY    Repository name.
  PATTERN       Existing glob pattern to remove (e.g. "main", "release/*").
DESC;
        $branchUnprotectExample = <<<'EX'
  # Remove protection from release branches
  {ssh} repo branch unprotect my-app "release/*"
EX;
        $branch->addChild($this->factory->leaf('unprotect REPOSITORY PATTERN', 'Remove a branch protection rule', $branchUnprotectLong, [], [], $branchUnprotectExample)->withUi(
            category: 'admin',
            title: 'Unprotect Branch',
            tier: 'admin',
            description: 'Remove a branch protection rule',
            baseTemplate: 'repo branch unprotect {repo}',
            fields: [FieldSpec::arg('pattern', 'Pattern', 'main', true)],
            scope: 'repo',
            order: 27,
        ));

        return $branch;
    }

    public function collab(): CommandSpec
    {
        $collabLong = <<<'DESC'
Grant, inspect, or revoke access permissions for users on a specific repository.

Scope:
  Repository Admin or Server Admin.
DESC;
        $collabExample = <<<'EX'
  # List collaborators
  {ssh} repo collab list my-app

  # Add a collaborator with read-write access
  {ssh} repo collab add my-app bob read-write

  # Remove a collaborator
  {ssh} repo collab remove my-app bob
EX;
        $collab = $this->factory->group('collab', 'Manage collaborators', ['collabs', 'collaborator', 'collaborators'], $collabLong, $collabExample)->withWiki('collaboration');

        $collabAddLong = <<<'DESC'
Add a collaborator to a repo. LEVEL can be one of: no-access, read-only, read-write, or admin-access. Defaults to read-write.

Scope:
  Repository Admin or Server Admin.

Arguments:
  REPOSITORY    Repository name.
  USERNAME      Username of the collaborator.
  LEVEL         Access level: 'read-only', 'read-write', 'admin-access', or 'no-access' (default: read-write).

Notes:
  - read-only: clone, pull, and inspect repository.
  - read-write: push commits and non-protected branches.
  - admin-access: manage collaborators, branch protection, webhooks, and settings.
  - no-access: revokes all access on private repositories.
DESC;
        $collabAddExample = <<<'EX'
  # Add a collaborator with default read-write access
  {ssh} repo collab add my-app bob

  # Add a reviewer with read-only access
  {ssh} repo collab add my-app charlie read-only

  # Add a co-maintainer with admin access
  {ssh} repo collab add my-app lead-dev admin-access
EX;
        $collab->addChild($this->factory->leaf(
            'add REPOSITORY USERNAME [LEVEL]',
            'Add a collaborator to a repo',
            $collabAddLong,
            [],
            [],
            $collabAddExample,
        )->withUi(
            category: 'admin',
            title: 'Add Collaborator',
            tier: 'admin',
            description: 'Grant read, write, or admin access to a user',
            baseTemplate: 'repo collab add {repo}',
            fields: [
                FieldSpec::arg('username', 'Username', 'alice', true),
                FieldSpec::choiceArg('level', 'Access level', ['read-only', 'read-write', 'admin-access'], 'read-write'),
            ],
            scope: 'repo',
            order: 23,
        ));

        $collabListLong = <<<'DESC'
Displays all collaborators explicitly assigned to the repository alongside their active access level.

Scope:
  Read access to REPOSITORY required.

Arguments:
  REPOSITORY    Repository name.
DESC;
        $collabListExample = <<<'EX'
  # List all collaborators on a repository
  {ssh} repo collab list my-app
EX;
        $collab->addChild($this->factory->leaf('list REPOSITORY', 'List collaborators for a repo', $collabListLong, [], [], $collabListExample)->withUi(
            category: 'admin',
            title: 'List Collaborators',
            tier: 'admin',
            description: 'List users with access to this repository',
            baseTemplate: 'repo collab list {repo}',
            fields: [],
            scope: 'repo',
            order: 22,
        ));

        $collabRemoveLong = <<<'DESC'
Removes explicit collaboration permissions for a user from the repository.

Scope:
  Repository Admin or Server Admin.

Arguments:
  REPOSITORY    Repository name.
  USERNAME      Collaborator username to remove.
DESC;
        $collabRemoveExample = <<<'EX'
  # Remove a collaborator
  {ssh} repo collab remove my-app bob
EX;
        $collab->addChild($this->factory->leaf('remove REPOSITORY USERNAME', 'Remove a collaborator from a repo', $collabRemoveLong, [], [], $collabRemoveExample)->withUi(
            category: 'admin',
            title: 'Remove Collaborator',
            tier: 'admin',
            description: "Revoke a user's access",
            baseTemplate: 'repo collab remove {repo}',
            fields: [FieldSpec::arg('username', 'Username', 'alice', true)],
            scope: 'repo',
            order: 24,
        ));

        return $collab;
    }

    public function tag(): CommandSpec
    {
        $tagLong = <<<'DESC'
List and delete Git release and annotated tags in a repository.

Scope:
  Read access to list; Collaborator (RW) or Admin to delete.
DESC;
        $tagExample = <<<'EX'
  # List all tags in a repository
  {ssh} repo tag list my-app

  # Delete an obsolete tag
  {ssh} repo tag delete my-app v1.0.0-rc1
EX;
        $tag = $this->factory->group('tag', 'Manage repository tags', [], $tagLong, $tagExample)->withWiki('branch-governance');

        $tagDeleteLong = <<<'DESC'
Deletes a Git tag ref from the repository.

Scope:
  Collaborator (RW) or Repository Admin.

Arguments:
  REPOSITORY    Repository name.
  TAG           Tag name to delete (e.g. "v1.0.0-rc1").
DESC;
        $tagDeleteExample = <<<'EX'
  # Delete a tag
  {ssh} repo tag delete my-app v1.0.0-rc1
EX;
        $tag->addChild($this->factory->leaf('delete REPOSITORY TAG', 'Delete a tag', $tagDeleteLong, ['remove', 'rm', 'del'], [], $tagDeleteExample)->withUi(
            category: 'admin',
            title: 'Delete Tag',
            tier: 'admin',
            description: 'Delete a tag',
            baseTemplate: 'repo tag delete {repo}',
            fields: [FieldSpec::arg('tag', 'Tag', 'v1.0.0', true)],
            scope: 'repo',
            order: 29,
        ));

        $tagListLong = <<<'DESC'
Displays all Git tags (lightweight and annotated) existing in the repository.

Scope:
  Read access to REPOSITORY required.

Arguments:
  REPOSITORY    Repository name.
DESC;
        $tagListExample = <<<'EX'
  # List all tags
  {ssh} repo tag list my-app
EX;
        $tag->addChild($this->factory->leaf('list REPOSITORY', 'List repository tags', $tagListLong, ['ls'], [], $tagListExample)->withUi(
            category: 'git',
            title: 'List Tags',
            tier: 'read',
            description: 'List all repository tags',
            baseTemplate: 'repo tag list {repo}',
            fields: [],
            scope: 'repo',
            order: 10,
        ));

        return $tag;
    }

    public function webhook(): CommandSpec
    {
        $events = 'events to trigger the webhook, available events are (branch_tag_create, branch_tag_delete, collaborator, push, repository, repository_visibility_change)';
        $webhookLong = <<<'DESC'
Configure HTTP POST webhooks dispatched automatically upon repository events (push, branch creation, tag updates, collaborator changes).

Scope:
  Repository Admin or Server Admin.
DESC;
        $webhookExample = <<<'EX'
  # List webhooks
  {ssh} repo webhook list my-app

  # Create a webhook for push events
  {ssh} repo webhook create my-app https://ci.example.com/webhook -s "secret" -e push

  # Delete a webhook by ID
  {ssh} repo webhook delete my-app 2
EX;
        $webhook = $this->factory->group('webhook', 'Manage repository webhooks', ['webhooks'], $webhookLong, $webhookExample)->withWiki('branch-governance');

        $createLong = <<<'DESC'
Registers a new webhook endpoint. When subscribed Git events occur, gickers.sh sends an HTTP POST request with a signed payload to the target URL.

Scope:
  Repository Admin or Server Admin.

Arguments:
  REPOSITORY    Repository name.
  URL           HTTP/HTTPS endpoint URL to receive webhook payloads.

Flags:
  -a, --active              Whether the webhook is active (default: true).
  -c, --content-type json   Content type of the webhook payload, can be either json or `form` (default: "json").
  -e, --events strings      Events to trigger the webhook. If omitted, all events are subscribed.
  -s, --secret string       Secret token used to sign the webhook payload via HMAC-SHA256.
DESC;
        $createExample = <<<'EX'
  # Create a webhook for all events
  {ssh} repo webhook create my-app https://ci.example.com/webhook

  # Create a secured webhook for push events
  {ssh} repo webhook create my-app https://ci.example.com/webhook -s "my-secret-key" -e push

  # Create a webhook for branch and tag creation
  {ssh} repo webhook create my-app https://deploy.example.com/hook -e branch_tag_create,push -c json
EX;
        $webhook->addChild($this->factory->leaf('create REPOSITORY URL', 'Create a repository webhook', $createLong, [], [
            new FlagSpec('a', 'active', '', 'whether the webhook is active', 'true'),
            new FlagSpec('c', 'content-type', 'json', 'content type of the webhook payload, can be either json or `form`', '"json"'),
            new FlagSpec('e', 'events', 'strings', $events),
            new FlagSpec('s', 'secret', 'string', 'secret to sign the webhook payload'),
        ], $createExample)->withUi(
            category: 'admin',
            title: 'Create Webhook',
            tier: 'admin',
            description: 'Register an HTTP webhook endpoint',
            baseTemplate: 'repo webhook create {repo}',
            fields: [
                FieldSpec::arg('url', 'Payload URL', 'https://example.com/hook', true),
                FieldSpec::opt('events', 'Events', '-e', 'push,pull_request', 'push'),
                FieldSpec::opt('secret', 'Secret', '-s', 'shared-secret'),
                FieldSpec::choiceOpt('content-type', 'Content type', '-c', ['json', 'form'], 'json'),
                FieldSpec::choiceOpt('active', 'Active', '-a', ['true', 'false'], 'true'),
            ],
            scope: 'repo',
            order: 31,
        ));

        $deleteLong = <<<'DESC'
Permanently deletes a repository webhook by its numeric identifier.

Scope:
  Repository Admin or Server Admin.

Arguments:
  REPOSITORY    Repository name.
  WEBHOOK_ID    Numeric identifier of the webhook (see 'repo webhook list').
DESC;
        $deleteExample = <<<'EX'
  # Delete webhook #2
  {ssh} repo webhook delete my-app 2
EX;
        $webhook->addChild($this->factory->leaf('delete REPOSITORY WEBHOOK_ID', 'Delete a repository webhook', $deleteLong, [], [], $deleteExample)->withUi(
            category: 'admin',
            title: 'Delete Webhook',
            tier: 'admin',
            description: 'Remove a webhook by id',
            baseTemplate: 'repo webhook delete {repo}',
            fields: [FieldSpec::arg('webhook-id', 'Webhook id', '42', true)],
            scope: 'repo',
            order: 32,
        ));

        $listLong = <<<'DESC'
Displays all configured webhooks for a repository, including webhook ID, target URL, subscribed events, payload format, and active status.

Scope:
  Repository Admin or Server Admin.

Arguments:
  REPOSITORY    Repository name.
DESC;
        $listExample = <<<'EX'
  # List all webhooks for a repository
  {ssh} repo webhook list my-app
EX;
        $webhook->addChild($this->factory->leaf('list REPOSITORY', 'List repository webhooks', $listLong, [], [], $listExample)->withUi(
            category: 'admin',
            title: 'List Webhooks',
            tier: 'admin',
            description: 'List configured HTTP webhook endpoints',
            baseTemplate: 'repo webhook list {repo}',
            fields: [],
            scope: 'repo',
            order: 30,
        ));

        return $webhook;
    }
}
