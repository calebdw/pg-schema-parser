<?php

declare(strict_types=1);

namespace CalebDW\PgSchemaParser\Tests\Concerns;

use CalebDW\PgSchemaParser\Column;
use CalebDW\PgSchemaParser\Database;
use CalebDW\PgSchemaParser\Table;
use CalebDW\PgSchemaParser\TypeRef;

use function sprintf;

/**
 * Look-ups that fail the test rather than returning null.
 *
 * Besides removing a nullsafe operator from every assertion, this reports a
 * missing table or column as itself instead of as a confusing null comparison
 * further down.
 */
trait AssertsSchema
{
    private static function assertTable(Database $database, string $name, string|null $schema = null): Table
    {
        $table = $database->table($name, $schema);

        self::assertNotNull($table, sprintf('Table "%s" was not found.', $name));

        return $table;
    }

    private static function assertColumn(Database $database, string $table, string $column): Column
    {
        $found = self::assertTable($database, $table)->column($column);

        self::assertNotNull($found, sprintf('Column "%s.%s" was not found.', $table, $column));

        return $found;
    }

    private static function assertColumnType(Database $database, string $table, string $column): TypeRef
    {
        return self::assertColumn($database, $table, $column)->type;
    }
}
