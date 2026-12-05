<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add JSON categories column to wiki_pages for multi-category support';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof SQLitePlatform) {
            $this->addSql("ALTER TABLE wiki_pages ADD COLUMN categories CLOB DEFAULT '[]' NOT NULL");
        } elseif ($platform instanceof PostgreSQLPlatform) {
            $this->addSql("ALTER TABLE wiki_pages ADD categories JSON DEFAULT '[]' NOT NULL");
        } else {
            $wikiPages = $schema->getTable('wiki_pages');
            if (!$wikiPages->hasColumn('categories')) {
                $wikiPages->addColumn('categories', 'json', ['default' => '[]', 'notnull' => true]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof SQLitePlatform || $platform instanceof PostgreSQLPlatform) {
            $this->addSql('ALTER TABLE wiki_pages DROP COLUMN categories');
        } else {
            $wikiPages = $schema->getTable('wiki_pages');
            if ($wikiPages->hasColumn('categories')) {
                $wikiPages->dropColumn('categories');
            }
        }
    }
}
