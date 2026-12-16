<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

/**
 * Tables of the Doctrine storage backend (since 1.21.0), all with the configured `storage.doctrine.table_prefix`:
 *
 * - `routing_kit_path`: route path definitions, unique (route_name, locale), optimistic `version`;
 * - `routing_kit_redirect`: operator URL redirects, unique source_path, atomic hit counter, optimistic `version`;
 * - `routing_kit_version`: one row per shared version marker (route_table, url_redirects).
 *
 * Key columns get a binary collation on MySQL / MariaDB ({@see ExactCollation}). Dates are ATOM strings, as in the
 * JSON files. Stateless.
 */
final readonly class RoutingKitSchema
{
    public const PATH_TABLE = 'routing_kit_path';

    public const REDIRECT_TABLE = 'routing_kit_redirect';

    public const VERSION_TABLE = 'routing_kit_version';

    public function __construct(
        private string $tablePrefix = '',
    ) {
    }

    public function pathTable(): string
    {
        return $this->tablePrefix . self::PATH_TABLE;
    }

    public function redirectTable(): string
    {
        return $this->tablePrefix . self::REDIRECT_TABLE;
    }

    public function versionTable(): string
    {
        return $this->tablePrefix . self::VERSION_TABLE;
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return [$this->pathTable(), $this->redirectTable(), $this->versionTable()];
    }

    /**
     * Adds the missing tables to a schema (the ORM schema listener, {@see createMissingTables()}).
     */
    public function defineSchema(Schema $schema, ?AbstractPlatform $platform = null): void
    {
        $exact = ExactCollation::columnOptions($platform);

        if (!$schema->hasTable($this->pathTable())) {
            $table = $schema->createTable($this->pathTable());
            $table->addColumn('id', Types::STRING, ['length' => 64] + $exact);
            $table->addColumn('route_name', Types::STRING, ['length' => 255] + $exact);
            $table->addColumn('locale', Types::STRING, ['length' => 32] + $exact);
            $table->addColumn('path', Types::TEXT);
            $table->addColumn('canonical_style', Types::STRING, ['length' => 32]);
            $table->addColumn('trailing_slash', Types::STRING, ['length' => 32]);
            $table->addColumn('alias_mode', Types::STRING, ['length' => 32]);
            $table->addColumn('enabled', Types::BOOLEAN);
            $table->addColumn('controller', Types::STRING, ['length' => 255, 'notnull' => false]);
            $table->addColumn('version', Types::INTEGER, ['default' => 1]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['route_name', 'locale'], $this->tablePrefix . 'uniq_routing_kit_path_route_locale');
        }

        if (!$schema->hasTable($this->redirectTable())) {
            $table = $schema->createTable($this->redirectTable());
            $table->addColumn('id', Types::STRING, ['length' => 64] + $exact);
            $table->addColumn('source_path', Types::STRING, ['length' => 255] + $exact);
            $table->addColumn('target_url', Types::STRING, ['length' => 500]);
            $table->addColumn('status_code', Types::SMALLINT);
            $table->addColumn('enabled', Types::BOOLEAN);
            $table->addColumn('hits', Types::BIGINT, ['default' => 0]);
            $table->addColumn('last_hit_at', Types::STRING, ['length' => 32, 'notnull' => false]);
            $table->addColumn('note', Types::STRING, ['length' => 255, 'default' => '']);
            $table->addColumn('created_at', Types::STRING, ['length' => 32, 'notnull' => false]);
            $table->addColumn('updated_at', Types::STRING, ['length' => 32, 'notnull' => false]);
            $table->addColumn('created_by', Types::STRING, ['length' => 255, 'notnull' => false]);
            $table->addColumn('updated_by', Types::STRING, ['length' => 255, 'notnull' => false]);
            $table->addColumn('version', Types::INTEGER, ['default' => 1]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['source_path'], $this->tablePrefix . 'uniq_routing_kit_redirect_source');
        }

        if (!$schema->hasTable($this->versionTable())) {
            $table = $schema->createTable($this->versionTable());
            $table->addColumn('name', Types::STRING, ['length' => 64] + $exact);
            $table->addColumn('version', Types::STRING, ['length' => 64]);
            $table->setPrimaryKey(['name']);
        }
    }

    /**
     * Creates the tables that do not exist yet on that connection (the copy command's `--create-tables`, tests). A table
     * another process created in the meantime counts as present, not as an error.
     * Hosts with migrations get them from `doctrine:migrations:diff` instead ({@see RoutingKitSchemaListener}).
     *
     * @return list<string> the tables created
     */
    public function createMissingTables(Connection $connection): array
    {
        $platform = $connection->getDatabasePlatform();
        $schema   = new Schema();
        $this->defineSchema($schema, $platform);
        $manager = $connection->createSchemaManager();

        $created = [];
        foreach ($this->tables() as $name) {
            if ($manager->tablesExist([$name])) {
                continue;
            }
            try {
                foreach ($platform->getCreateTableSQL($schema->getTable($name)) as $statement) {
                    $connection->executeStatement($statement);
                }
            } catch (TableExistsException|UniqueConstraintViolationException $failure) {
                // Another pod ran --create-tables at the same time (PostgreSQL reports a duplicate pg_type row).
                if (!$connection->createSchemaManager()->tablesExist([$name])) {
                    throw $failure; // @codeCoverageIgnore
                }

                continue;
            }
            $created[] = $name;
        }

        return $created;
    }
}
