<?php

declare(strict_types=1);

namespace App\UI\Ssh\Help\Catalog;

use App\UI\Ssh\Help\CommandSpec;
use App\UI\Ssh\Help\CommandSpecFactory;
use App\UI\Ssh\Help\FieldSpec;
use App\UI\Ssh\Help\FlagSpec;

/**
 * Server wiki SSH commands (`wiki`).
 */
final readonly class WikiCatalog
{
    public function __construct(
        private CommandSpecFactory $factory,
    ) {
    }

    public function build(bool $includeAdmin = true): CommandSpec
    {
        $wikiLong = <<<'DESC'
Browse, search, and manage the server-wide Wiki knowledge base. All users can list, search, and read Markdown wiki pages rendered in the terminal; server administrators can also create, update, and delete pages.

Scope:
  Public (read commands); Server Admin (set and delete commands).
DESC;
        $wikiExample = <<<'EX'
  # List all wiki pages
  {ssh} wiki list

  # Read a wiki page in the terminal
  {ssh} wiki show getting-started

  # Search across all wiki pages
  {ssh} wiki search "ssh key"
EX;
        $wiki = $this->factory->group('wiki', 'Browse and manage the server wiki', [], $wikiLong, $wikiExample)->withWiki('server-admin');

        $listLong = <<<'DESC'
Lists all wiki pages ordered by position, category, and title.

Scope:
  Public (accessible to all callers).

Flags:
  -c, --category string    Filter pages by category name.
DESC;
        $listExample = <<<'EX'
  # List all wiki pages
  {ssh} wiki list

  # Filter wiki pages by category
  {ssh} wiki list --category Guides
EX;
        $wiki->addChild($this->factory->leaf('list', 'List all wiki pages', $listLong, ['ls'], [
            new FlagSpec('c', 'category', 'string', 'filter pages by category'),
        ], $listExample)->withUi(
            category: 'wiki',
            title: 'List Wiki Pages',
            tier: 'read',
            description: 'List all pages in the server wiki',
            baseTemplate: 'wiki list',
            fields: [FieldSpec::opt('category', 'Category filter', '-c', '')],
            scope: 'global',
            order: 60,
        ));

        $showLong = <<<'DESC'
Displays a wiki page rendered as ANSI Markdown in the terminal using Termstrap (or raw Markdown with --raw).

Scope:
  Public (accessible to all callers).

Arguments:
  SLUG    Unique slug of the wiki page to read.

Flags:
  -r, --raw          Print raw Markdown without terminal rendering.
  -w, --width int    Terminal width in columns (0 = auto-detect).
DESC;
        $showExample = <<<'EX'
  # Read a wiki page rendered in the terminal
  {ssh} wiki show getting-started

  # Print the raw Markdown of a wiki page
  {ssh} wiki show getting-started --raw
EX;
        $wiki->addChild($this->factory->leaf('show SLUG', 'Display a wiki page', $showLong, ['view', 'get', 'cat', 'read'], [
            new FlagSpec('r', 'raw', '', 'print raw Markdown instead of terminal-rendered output'),
            new FlagSpec('w', 'width', 'int', 'terminal width in columns (0 = auto-detect)'),
        ], $showExample)->withUi(
            category: 'wiki',
            title: 'Show Wiki Page',
            tier: 'read',
            description: 'Read a wiki page rendered in your terminal',
            baseTemplate: 'wiki show',
            fields: [FieldSpec::arg('slug', 'Page slug', 'getting-started', true), FieldSpec::boolOpt('raw', 'Raw Markdown', '--raw', false)],
            scope: 'global',
            order: 61,
        ));

        $searchLong = <<<'DESC'
Searches wiki pages by keyword across title, slug, category, and Markdown content.

Scope:
  Public (accessible to all callers).

Arguments:
  QUERY    Keyword or phrase to search for.
DESC;
        $searchExample = <<<'EX'
  # Search wiki pages for deployment guides
  {ssh} wiki search deploy
EX;
        $wiki->addChild($this->factory->leaf('search QUERY', 'Search wiki pages by keyword', $searchLong, ['grep', 'find'], [], $searchExample)->withUi(
            category: 'wiki',
            title: 'Search Wiki',
            tier: 'read',
            description: 'Search wiki pages by keyword or phrase',
            baseTemplate: 'wiki search',
            fields: [FieldSpec::arg('query', 'Search query', 'deploy', true)],
            scope: 'global',
            order: 62,
        ));

        if ($includeAdmin) {
            $setLong = <<<'DESC'
Creates or updates a wiki page identified by SLUG. Content can be passed as arguments or piped via standard input.

Scope:
  Server Admin.

Arguments:
  SLUG       Unique URL-friendly slug (e.g. "getting-started", "guides/deploy").
  CONTENT    Markdown body (optional when updating an existing page; or pipe via stdin).

Flags:
  -c, --category string    Categories (repeatable -c A -c B, comma-separated, or +Cat/-Cat).
  -p, --position int       Display sort order position (defaults to 0).
  -t, --title string       Page title (defaults to first # Heading or formatted slug).
DESC;
            $setExample = <<<'EX'
  # Create or update a wiki page with multiple categories
  {ssh} wiki set getting-started "# Getting Started\n\nWelcome to gickers.sh!" -t "Getting Started" -c Guides -c Overview

  # Add or remove a category on an existing page without rewriting content
  {ssh} wiki set getting-started -c +Onboarding -c=-Overview

  # Pipe a local Markdown file into the wiki
  cat docs/guide.md | {ssh} wiki set guides/deploy --title "Deployment Guide" --category "Operations"
EX;
            $wiki->addChild($this->factory->leaf('set SLUG [CONTENT]', 'Create or update a wiki page', $setLong, ['edit', 'create', 'save', 'write'], [
                new FlagSpec('c', 'category', 'string', 'page categories (repeatable, comma-separated, or +Cat/-Cat)'),
                new FlagSpec('p', 'position', 'int', 'display sort order position'),
                new FlagSpec('t', 'title', 'string', 'page title'),
            ], $setExample)->withUi(
                category: 'wiki',
                title: 'Set Wiki Page',
                tier: 'admin',
                description: 'Create or update a wiki page (Server Admin)',
                baseTemplate: 'wiki set',
                fields: [
                    FieldSpec::arg('slug', 'Page slug', 'getting-started', true),
                    FieldSpec::opt('title', 'Title', '-t', 'Getting Started'),
                    FieldSpec::opt('category', 'Category', '-c', 'General'),
                    FieldSpec::arg('content', 'Markdown content', '# Getting Started', true),
                ],
                scope: 'global',
                order: 63,
            ));

            $deleteLong = <<<'DESC'
Permanently deletes a wiki page by its slug.

Scope:
  Server Admin.

Arguments:
  SLUG    Slug of the wiki page to delete.
DESC;
            $deleteExample = <<<'EX'
  # Delete a wiki page
  {ssh} wiki delete old-guide
EX;
            $wiki->addChild($this->factory->leaf('delete SLUG', 'Delete a wiki page', $deleteLong, ['rm', 'del', 'remove'], [], $deleteExample)->withUi(
                category: 'wiki',
                title: 'Delete Wiki Page',
                tier: 'admin',
                description: 'Delete a wiki page (Server Admin)',
                baseTemplate: 'wiki delete',
                fields: [FieldSpec::arg('slug', 'Page slug', 'old-guide', true)],
                scope: 'global',
                order: 64,
            ));
        }

        return $wiki;
    }
}
