<?php

declare(strict_types=1);

namespace App\UI\Ssh\Help\Catalog;

use App\UI\Ssh\Help\CommandSpec;
use App\UI\Ssh\Help\CommandSpecFactory;
use App\UI\Ssh\Help\CommandUiSpec;
use App\UI\Ssh\Help\FieldSpec;
use App\UI\Ssh\Help\FlagSpec;

/**
 * Core repository SSH commands (`repo`) assembling governance and deployment subtrees.
 */
final readonly class RepoCoreCatalog
{
    public function __construct(
        private CommandSpecFactory $factory,
        private RepoGovernanceCatalog $governance,
        private RepoDeployCatalog $deploy,
    ) {
    }

    public function build(): CommandSpec
    {
        $repoLong = <<<'DESC'
Create, configure, inspect, and administer Git repositories hosted on gickers.sh.

Scope:
  Permissions vary by command (from public read-only to repository admin / server admin).
DESC;
        $repoExample = <<<'EX'
  # List accessible repositories
  {ssh} repo list

  # Create a new private repository
  {ssh} repo create my-app --private -d "Core backend service"

  # View repository metadata and clone URLs
  {ssh} repo info my-app

  # Read a file directly from the repository
  {ssh} repo blob my-app main composer.json
EX;
        $repo = $this->factory->group('repo', 'Manage repositories', ['repos', 'repository', 'repositories'], $repoLong, $repoExample)->withWiki('repo-management');

        $blobLong = <<<'DESC'
Displays the content of a file at a specific Git reference. Supports syntax highlighting, line numbers, or raw verbatim bytes.

Scope:
  Read access to REPOSITORY required.

Arguments:
  REPOSITORY    Repository name.
  REFERENCE     Git reference (branch, tag, or commit SHA).
  PATH          Relative file path within the repository tree.

Flags:
  -c, --color         Colorize file content with syntax highlighting.
  -l, --linenumber    Display 1-based line numbers along the left margin.
  -r, --raw           Print verbatim raw file bytes without decoration or paging.
DESC;
        $blobExample = <<<'EX'
  # View a file with syntax highlighting and line numbers
  {ssh} repo blob my-app main src/Kernel.php -c -l

  # Extract raw file content for piping into a local file
  {ssh} repo blob my-app main composer.json -r > composer.json
EX;
        $repo->addChild($this->factory->leaf('blob REPOSITORY [REFERENCE] [PATH]', 'Print out the contents of file at path', $blobLong, ['cat', 'show'], [
            new FlagSpec('c', 'color', '', 'Colorize output'),
            new FlagSpec('l', 'linenumber', '', 'Print line numbers'),
            new FlagSpec('r', 'raw', '', 'Print raw contents'),
        ], $blobExample)->withUi(
            category: 'files',
            title: 'Inspect File (Blob)',
            tier: 'read',
            description: 'Print file contents with optional highlighting and line numbers',
            baseTemplate: 'repo blob {repo}',
            fields: [
                FieldSpec::arg('reference', 'Reference', 'HEAD'),
                FieldSpec::arg('path', 'Path', 'README.md', true),
                FieldSpec::boolOpt('color', 'Syntax highlight', '-c', true),
                FieldSpec::boolOpt('lines', 'Line numbers', '-l', true),
            ],
            scope: 'repo',
            order: 5,
        ));

        $repo->addChild($this->governance->branch());
        $repo->addChild($this->governance->collab());

        $commitLong = <<<'DESC'
Displays commit details: author, committer, dates, commit message, and changed files. Can output full unified diff or colorized changes.

Scope:
  Read access to repo required.

Arguments:
  repo    Repository name.
  SHA     Full or abbreviated Git commit SHA hash.

Flags:
  -c, --color    Colorize commit diff output.
  -p, --patch    Output unified patch only (suitable for 'git apply').
DESC;
        $commitExample = <<<'EX'
  # View commit details and diff
  {ssh} repo commit my-app 8a3f12c

  # View colorized commit diff
  {ssh} repo commit my-app HEAD -c

  # Export commit as patch file
  {ssh} repo commit my-app 8a3f12c -p > fix.patch
EX;
        $repo->addChild($this->factory->leaf('commit repo SHA', 'Print out the contents of a diff', $commitLong, [], [
            new FlagSpec('c', 'color', '', 'Colorize output'),
            new FlagSpec('p', 'patch', '', 'Output patch only'),
        ], $commitExample)->withUi(
            category: 'git',
            title: 'Commit Log',
            tier: 'read',
            description: 'View commit history and authors',
            baseTemplate: 'repo commit {repo}',
            fields: [FieldSpec::arg('ref', 'Commit / ref', 'HEAD')],
            scope: 'repo',
            order: 7,
        ));

        $createLong = <<<'DESC'
Initializes a new bare Git repository on gickers.sh. The authenticated creator automatically becomes the repository owner with full admin permissions.

Scope:
  Authenticated user.

Arguments:
  REPOSITORY    Repository name (e.g. "my-project").

Flags:
  -d, --description string    Set the repository description shown in listings and TUI.
  -H, --hidden                Hide the repository from public listings in TUI and web browser.
  -n, --name string           Set a human-readable display title for the project.
  -p, --private               Make the repository private (accessible only to collaborators and admins).

Notes:
  Outputs creation confirmation notice to stderr and the SSH clone URL to stdout.
DESC;
        $createExample = <<<'EX'
  # Create a public repository
  {ssh} repo create my-app

  # Create a private repository with description and custom title
  {ssh} repo create backend-api --private -d "Internal microservice" -n "Backend API"

  # Create a hidden repository
  {ssh} repo create secret-tool --private --hidden
EX;
        $repo->addChild($this->factory->leaf('create REPOSITORY', 'Create a new repository', $createLong, [], $this->factory->repoWriteFlags(), $createExample)->withUi(
            category: 'repos',
            title: 'Create Repository',
            tier: 'write',
            description: 'Create a new repository',
            baseTemplate: 'repo create',
            fields: [
                FieldSpec::arg('name', 'Repository name', 'my-repo', true),
                FieldSpec::boolOpt('private', 'Private repository', '-p', false),
                FieldSpec::opt('description', 'Description', '-d', 'A short summary'),
            ],
            scope: 'global',
            order: 1,
        ));

        $deleteLong = <<<'DESC'
Permanently deletes a bare Git repository from disk, including all branches, tags, collaborator permissions, branch protection rules, and webhooks. Irreversible.

Scope:
  Repository Owner or Server Admin.

Arguments:
  REPOSITORY    Repository name to permanently delete.
DESC;
        $deleteExample = <<<'EX'
  # Delete a repository
  {ssh} repo delete obsolete-project
EX;
        $repo->addChild($this->factory->leaf('delete REPOSITORY', 'Delete a repository', $deleteLong, ['del', 'remove', 'rm'], [], $deleteExample)->withUi(
            category: 'admin',
            title: 'Delete Repository',
            tier: 'admin',
            description: 'Permanently delete this repository',
            baseTemplate: 'repo delete {repo}',
            fields: [],
            scope: 'repo',
            order: 21,
        ));

        $descriptionLong = <<<'DESC'
Gets the repository description, or updates it if DESCRIPTION is provided.

Scope:
  Read access to inspect; Repository Admin to update.

Arguments:
  REPOSITORY     Repository name.
  DESCRIPTION    Optional new description text. If omitted, prints the current description.
DESC;
        $descriptionExample = <<<'EX'
  # View current description
  {ssh} repo description my-app

  # Set new description
  {ssh} repo description my-app "High-performance distributed storage engine"
EX;
        $repo->addChild($this->factory->leaf('description REPOSITORY [DESCRIPTION]', 'Set or get the description for a repository', $descriptionLong, ['desc'], [], $descriptionExample)->withUi(
            category: 'admin',
            title: 'Set Description',
            tier: 'admin',
            description: 'Set the repository description',
            baseTemplate: 'repo description {repo}',
            fields: [FieldSpec::arg('text', 'Description', 'A short summary', true)],
            scope: 'repo',
            order: 14,
        ));

        $diffLong = <<<'DESC'
Generates a unified diff comparing two Git commits, branches, or tags. If TO is omitted, displays the changeset introduced by commit FROM relative to its parent.

Scope:
  Read access to REPOSITORY required.

Arguments:
  REPOSITORY    Repository name.
  FROM          Base reference or commit SHA.
  TO            Optional target reference or commit SHA to compare against.
DESC;
        $diffExample = <<<'EX'
  # View diff between two branches
  {ssh} repo diff my-app main feature-branch

  # View changes between two release tags
  {ssh} repo diff my-app v1.0.0 v1.1.0

  # View changes introduced by a specific commit
  {ssh} repo diff my-app HEAD~1
EX;
        $repo->addChild($this->factory->leaf('diff REPOSITORY FROM [TO]', 'Print the diff between two references', $diffLong, [], [], $diffExample)->withUi(
            category: 'git',
            title: 'Inspect Diff',
            tier: 'read',
            description: 'Inspect changes between two references',
            baseTemplate: 'repo diff {repo}',
            fields: [
                FieldSpec::arg('from', 'From', 'HEAD~1', true, 'HEAD~1'),
                FieldSpec::arg('to', 'To', 'HEAD', false, 'HEAD'),
            ],
            scope: 'repo',
            order: 8,
        ));

        $forkLong = <<<'DESC'
Creates a server-side fork of an existing Git repository or external Git URL. You become the owner and administrator of the newly created fork.

Scope:
  Read access to SOURCE required (or public remote URL); authenticated user.

Arguments:
  SOURCE      Source repository name or external Git URL to fork from.
  NEW_NAME    Optional destination repository name (defaults to '<username>/<repo_name_source>').
DESC;
        $forkExample = <<<'EX'
  # Fork a repository with default destination name
  {ssh} repo fork upstream-project

  # Fork from an external URL
  {ssh} repo fork https://github.com/charmbracelet/soft-serve.git

  # Fork into a custom repository name and make it private
  {ssh} repo fork upstream-project my-custom-fork --private
EX;
        $repo->addChild($this->factory->leaf('fork SOURCE [NEW_NAME]', 'Fork an existing repository', $forkLong, [], $this->factory->repoWriteFlags(), $forkExample)->withUi(
            category: 'write',
            title: 'Fork Repository',
            tier: 'write',
            description: 'Create a personal fork of this repository',
            baseTemplate: 'repo fork {repo}',
            fields: [FieldSpec::arg('new-name', 'New name', 'my-fork')],
            scope: 'repo',
            order: 12,
        ));

        $grepLong = <<<'DESC'
Searches tracked repository files using Git regular expressions at the specified Git reference.

Scope:
  Read access to REPOSITORY required.

Arguments:
  REPOSITORY    Repository name.
  PATTERN       Search pattern or regular expression.
  REFERENCE     Optional Git reference (branch, tag, or commit SHA; default: HEAD).
DESC;
        $grepExample = <<<'EX'
  # Search for a function name across the default branch
  {ssh} repo grep my-app "function execute"

  # Search on a specific branch
  {ssh} repo grep my-app "TODO:" develop

  # Search using a regex pattern on a release tag
  {ssh} repo grep my-app "class [A-Z][a-zA-Z]+" v2.0.0
EX;
        $repo->addChild($this->factory->leaf('grep REPOSITORY PATTERN [REFERENCE]', 'Search repository contents', $grepLong, ['search'], [], $grepExample)->withUi(
            category: 'files',
            title: 'Code Search (Grep)',
            tier: 'read',
            description: 'Search a regex pattern across repository files',
            baseTemplate: 'repo grep {repo}',
            fields: [
                FieldSpec::arg('pattern', 'Pattern', 'TODO|FIXME', true),
                FieldSpec::arg('reference', 'Reference', 'HEAD'),
            ],
            scope: 'repo',
            order: 6,
        ));

        $hiddenLong = <<<'DESC'
Gets or sets whether the repository is hidden from the interactive TUI repository list and public web catalog. Does not alter Git clone or push permissions.

Scope:
  Read access to inspect; Repository Admin to update.

Arguments:
  REPOSITORY    Repository name.
  value         Optional boolean ('true' or 'false'). If omitted, prints current state.
DESC;
        $hiddenExample = <<<'EX'
  # Check if repository is hidden
  {ssh} repo hidden my-app

  # Hide repository from listings
  {ssh} repo hidden my-app true

  # Unhide repository
  {ssh} repo hidden my-app false
EX;
        $repo->addChild($this->factory->leaf('hidden REPOSITORY [TRUE|FALSE]', 'Hide or unhide a repository', $hiddenLong, ['hide'], [], $hiddenExample)->withUi(
            category: 'admin',
            title: 'Hidden Toggle',
            tier: 'admin',
            description: 'Hide or unhide the repository from listings',
            baseTemplate: 'repo hidden {repo}',
            fields: [FieldSpec::choiceArg('value', 'Hidden', ['true', 'false'], 'true')],
            scope: 'repo',
            order: 18,
        ));

        $importLong = <<<'DESC'
Imports an external Git repository from a remote URL over HTTP, HTTPS, or Git protocols. Can configure full mirror synchronization and download Git LFS objects.

Scope:
  Authenticated user.

Arguments:
  REPOSITORY    Target repository name on gickers.sh.
  REMOTE        Remote Git repository URL (https://... or git://...).

Flags:
  -d, --description string     Set the repository description.
  -H, --hidden                 Hide repository from UI listings.
      --lfs                    Download and store Git LFS objects from remote.
      --lfs-endpoint string    Custom Git LFS server endpoint URL.
  -m, --mirror                 Set up as a mirror (fetches all branches, tags, and refs).
  -n, --name string            Set display name for the repository.
  -p, --private                Make the imported repository private.
DESC;
        $importExample = <<<'EX'
  # Import a repository from GitHub
  {ssh} repo import my-lib https://github.com/org/my-lib.git

  # Mirror an upstream repository with all branches and tags
  {ssh} repo import upstream-mirror https://gitlab.com/group/repo.git --mirror

  # Import with Git LFS assets and make private
  {ssh} repo import game-assets https://github.com/org/game.git --lfs --private
EX;
        $repo->addChild($this->factory->leaf('import REPOSITORY REMOTE', 'Import a new repository from remote', $importLong, [], [
            new FlagSpec(null, 'lfs', '', 'pull Git LFS objects'),
            new FlagSpec(null, 'lfs-endpoint', 'string', 'set the Git LFS endpoint'),
            new FlagSpec('m', 'mirror', '', 'mirror the repository'),
            new FlagSpec('p', 'private', '', 'make the repository private'),
            new FlagSpec('d', 'description', 'string', 'set the repository description'),
            new FlagSpec('n', 'name', 'string', 'set the project name'),
            new FlagSpec('H', 'hidden', '', 'hide the repository from the UI'),
        ], $importExample)->withUi(
            category: 'write',
            title: 'Import Mirror',
            tier: 'write',
            description: 'Import or refresh this repository from a remote',
            baseTemplate: 'repo import {repo}',
            fields: [FieldSpec::arg('remote', 'Remote URL', 'https://github.com/owner/repo.git', true)],
            scope: 'repo',
            order: 13,
        ));

        $infoRepoLong = <<<'DESC'
Displays detailed metadata and statistics for a repository: visibility (public/private), hidden state, default branch, commit count, branch count, tag count, and clone URLs.

Scope:
  Read access to REPOSITORY required.

Arguments:
  REPOSITORY    Repository name to inspect.
DESC;
        $infoRepoExample = <<<'EX'
  # Show metadata for a repository
  {ssh} repo info my-app
EX;
        $repo->addChild($this->factory->leaf('info REPOSITORY', 'Get information about a repository', $infoRepoLong, [], [], $infoRepoExample)->withUi(
            category: 'explore',
            title: 'Repository Info',
            tier: 'read',
            description: 'Display metadata, default branch, disk usage and statistics',
            baseTemplate: 'repo info {repo}',
            fields: [],
            scope: 'repo',
            order: 2,
        ));

        $listRepoLong = <<<'DESC'
Lists repositories available on the server. Non-admin users see public repositories and private repositories where they are collaborators. Server administrators with --all see all repositories.

Scope:
  Public / Authenticated.

Flags:
  -a, --all    List all repositories including private and hidden ones (admins only).
DESC;
        $listRepoExample = <<<'EX'
  # List all accessible repositories
  {ssh} repo list

  # List all server repositories including hidden/private (admins only)
  {ssh} repo list -a
EX;
        $repo->addChild($this->factory->leaf('list', 'List repositories', $listRepoLong, ['ls'], [
            new FlagSpec('a', 'all', '', 'List all repositories'),
        ], $listRepoExample)->withUi(
            category: 'repos',
            title: 'List Repositories',
            tier: 'read',
            description: 'List accessible repositories',
            baseTemplate: 'repo list',
            fields: [FieldSpec::boolOpt('all', 'All repositories (admin)', '-a', false)],
            scope: 'global',
            order: 1,
        ));

        $mirrorLong = <<<'DESC'
Creates an exact Git mirror of a repository (external Git URL or another gickers.sh repository), or gets/sets whether an existing repository acts as a mirror.

Scope:
  Read access to inspect; Repository Admin to update; authenticated user to create a mirror.

Arguments:
  SOURCE        Remote Git repository URL or gickers.sh repository name to mirror or inspect.
  DESTINATION   Optional destination repository name (defaults to '<username>/<repo_name_source>'), or boolean value ('true' or 'false') to set mirror property.
DESC;
        $mirrorExample = <<<'EX'
  # Mirror an external repository
  {ssh} repo mirror https://github.com/charmbracelet/soft-serve.git

  # Mirror another gickers.sh repository into your namespace
  {ssh} repo mirror alice/project

  # Mirror into a custom repository name
  {ssh} repo mirror https://github.com/charmbracelet/soft-serve.git my-mirror

  # Check mirror status of an existing repository
  {ssh} repo mirror my-app

  # Enable mirror property on an existing repository
  {ssh} repo mirror my-app true
EX;
        $repo->addChild($this->factory->leaf('mirror SOURCE [DESTINATION]', 'Set or get a repository mirror property, or create a mirror', $mirrorLong, [], $this->factory->repoWriteFlags(), $mirrorExample)->withUi(
            category: 'admin',
            title: 'Mirror Toggle',
            tier: 'admin',
            description: 'Set or get the mirror property',
            baseTemplate: 'repo mirror {repo}',
            fields: [FieldSpec::choiceArg('value', 'Mirror', ['true', 'false'], 'true')],
            scope: 'repo',
            order: 19,
        ));

        $privateLong = <<<'DESC'
Gets or sets whether the repository is private. Private repositories are hidden from public listings and can only be cloned or pushed by collaborators and server admins.

Scope:
  Read access to inspect; Repository Admin to update.

Arguments:
  REPOSITORY    Repository name.
  value         Optional boolean ('true' or 'false'). If omitted, prints current state.
DESC;
        $privateExample = <<<'EX'
  # Check if repository is private
  {ssh} repo private my-app

  # Make repository private
  {ssh} repo private my-app true

  # Make repository public
  {ssh} repo private my-app false
EX;
        $repo->addChild($this->factory->leaf('private REPOSITORY [true|false]', 'Set or get a repository private property', $privateLong, [], [], $privateExample)->withUi(
            category: 'admin',
            title: 'Private Toggle',
            tier: 'admin',
            description: 'Make the repository private or public',
            baseTemplate: 'repo private {repo}',
            fields: [FieldSpec::choiceArg('value', 'Private', ['true', 'false'], 'true')],
            scope: 'repo',
            order: 17,
        ));

        $projectNameLong = <<<'DESC'
Gets the human-readable project title, or updates it if NAME is provided. Displayed in TUI and web interface headers.

Scope:
  Read access to inspect; Repository Admin to update.

Arguments:
  REPOSITORY    Repository name.
  NAME          Optional project title. If omitted, prints current title.
DESC;
        $projectNameExample = <<<'EX'
  # View current project name
  {ssh} repo project-name my-app

  # Set display title
  {ssh} repo project-name my-app "Storage Engine"
EX;
        $repo->addChild($this->factory->leaf('project-name REPOSITORY [NAME]', 'Set or get the project name for a repository', $projectNameLong, ['project'], [], $projectNameExample)->withUi(
            category: 'admin',
            title: 'Set Project Name',
            tier: 'admin',
            description: 'Set the human-friendly project name',
            baseTemplate: 'repo project-name {repo}',
            fields: [FieldSpec::arg('name', 'Project name', 'My Project', true)],
            scope: 'repo',
            order: 15,
        ));

        $readmeLong = <<<'DESC'
Locates and prints the repository README file (e.g. README.md, README.org, README.txt) at the specified Git reference.

Scope:
  Read access to REPOSITORY required.

Arguments:
  REPOSITORY    Repository name.
  REFERENCE     Optional Git branch, tag, or commit SHA (default: HEAD).
DESC;
        $readmeExample = <<<'EX'
  # Print README from default branch (HEAD)
  {ssh} repo readme my-app

  # Print README from a specific branch
  {ssh} repo readme my-app develop

  # Print README from a release tag
  {ssh} repo readme my-app v1.0.0
EX;
        $repo->addChild($this->factory->leaf('readme REPOSITORY [REFERENCE]', 'Print the repository README', $readmeLong, [], [], $readmeExample)->withUi(
            category: 'explore',
            title: 'View README',
            tier: 'read',
            description: 'Print the repository README in the terminal',
            baseTemplate: 'repo readme {repo}',
            fields: [FieldSpec::arg('reference', 'Reference', 'HEAD')],
            scope: 'repo',
            order: 3,
        ));

        $renameLong = <<<'DESC'
Renames a repository and moves its bare Git directory on disk. SSH and HTTP clone URLs are immediately updated to the new name.

Scope:
  Repository Owner or Server Admin.

Arguments:
  REPOSITORY    Current repository name.
  NEW_NAME      New repository name.

Notes:
  Silent on success (exit code 0).
DESC;
        $renameExample = <<<'EX'
  # Rename a repository
  {ssh} repo rename old-project new-project
EX;
        $repo->addChild($this->factory->leaf('rename REPOSITORY NEW_NAME', 'Rename an existing repository', $renameLong, ['mv', 'move'], [], $renameExample)->withUi(
            category: 'admin',
            title: 'Rename Repository',
            tier: 'admin',
            description: 'Rename this repository',
            baseTemplate: 'repo rename {repo}',
            fields: [FieldSpec::arg('new-name', 'New name', 'new-name', true)],
            scope: 'repo',
            order: 16,
        ));

        $repo->addChild($this->governance->tag());

        $treeLong = <<<'DESC'
Lists files, directories, and symlinks at a given path and Git reference, displaying file mode, object type, SHA, and filename.

Scope:
  Read access to REPOSITORY required.

Arguments:
  REPOSITORY    Repository name.
  REFERENCE     Optional Git reference (branch, tag, or commit SHA; default: HEAD).
  PATH          Optional subdirectory path within the tree (default: root).
DESC;
        $treeExample = <<<'EX'
  # List root tree at default branch
  {ssh} repo tree my-app

  # List files in src directory on develop branch
  {ssh} repo tree my-app develop src/

  # List tree at specific commit
  {ssh} repo tree my-app 8a3f12c config/
EX;
        $repo->addChild($this->factory->leaf('tree REPOSITORY [REFERENCE] [PATH]', 'Print repository tree at path', $treeLong, [], [], $treeExample)->withUi(
            category: 'files',
            title: 'File Tree',
            tier: 'read',
            description: 'Browse repository files and directory tree',
            baseTemplate: 'repo tree {repo}',
            fields: [
                FieldSpec::arg('reference', 'Reference', 'HEAD'),
                FieldSpec::arg('path', 'Path', 'src/'),
            ],
            scope: 'repo',
            order: 4,
        ));

        $signaturesLong = <<<'DESC'
Enforces that all commits pushed to the repository must carry valid, cryptographically verified GPG or SSH signatures. Non-signed commits are rejected by the pre-receive server hook.

Scope:
  Read access to inspect; Repository Admin to update.

Arguments:
  REPOSITORY    Repository name.
  value         Optional boolean ('true' or 'false'). If omitted, prints current requirement state.
DESC;
        $signaturesExample = <<<'EX'
  # Check signature requirement
  {ssh} repo signatures my-app

  # Require signed commits on push
  {ssh} repo signatures my-app true

  # Allow unsigned commits
  {ssh} repo signatures my-app false
EX;
        $signaturesLeaf = $this->factory->leaf('signatures REPOSITORY [true|false]', 'Require or check verified signed commits on push', $signaturesLong, [], [], $signaturesExample)->withWiki('branch-governance');
        $signaturesLeaf->addUi(new CommandUiSpec(
            category: 'git',
            tier: 'read',
            title: 'Commit Signatures',
            description: 'Show the signed-commit enforcement status',
            baseTemplate: 'repo signatures {repo}',
            fields: [],
            scope: 'repo',
            order: 11,
        ));
        $signaturesLeaf->addUi(new CommandUiSpec(
            category: 'admin',
            tier: 'admin',
            title: 'Require Signatures',
            description: 'Require verified signed commits on push',
            baseTemplate: 'repo signatures {repo}',
            fields: [FieldSpec::choiceArg('value', 'Required', ['true', 'false'], 'true')],
            scope: 'repo',
            order: 20,
        ));
        $repo->addChild($signaturesLeaf);

        $repo->addChild($this->governance->webhook());
        $repo->addChild($this->deploy->build());

        return $repo;
    }
}
