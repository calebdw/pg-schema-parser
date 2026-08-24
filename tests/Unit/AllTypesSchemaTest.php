<?php

declare(strict_types=1);

namespace CalebDW\PgSchemaParser\Tests\Unit;

use CalebDW\PgSchemaParser\Database;
use CalebDW\PgSchemaParser\PgDumpParser;
use CalebDW\PgSchemaParser\Tests\Concerns\AssertsSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function file_get_contents;
use function sprintf;

/**
 * Exercises the parser against real `pg_dump --schema-only` output.
 *
 * tests/data/all-types-schema.sql was produced by loading
 * tests/data/all-types-source.sql - a table declaring every PostgreSQL data
 * type - into PostgreSQL 18 and dumping it exactly as Laravel's `schema:dump`
 * does. Keeping the generated file rather than a handwritten one means the
 * fixture cannot drift from what pg_dump actually emits.
 */
class AllTypesSchemaTest extends TestCase
{
    use AssertsSchema;

    /** Every column of the all_types table, and none of the views or functions. */
    private const int ALL_TYPES_COLUMNS = 102;

    private static function database(): Database
    {
        $sql = file_get_contents(__DIR__ . '/../data/all-types-schema.sql');
        self::assertNotFalse($sql);

        return (new PgDumpParser())->parse($sql);
    }

    #[Test]
    public function it_finds_every_table_and_no_views(): void
    {
        $database = self::database();

        // all_types, partitioned, related, reporting.summaries - the view
        // active_types and the trigger function are not tables.
        $this->assertCount(4, $database->tables);
        $this->assertNull($database->table('active_types'));
    }

    #[Test]
    public function it_reads_every_column_of_the_all_types_table(): void
    {
        $this->assertCount(self::ALL_TYPES_COLUMNS, self::assertTable(self::database(), 'all_types')->columns);
    }

    #[Test]
    public function it_resolves_every_column_type(): void
    {
        $database = self::database();

        foreach ($database->tables as $table) {
            foreach ($table->columns as $column) {
                $this->assertNotSame(
                    '',
                    $column->type->name,
                    sprintf('Column %s.%s has no resolved type.', $table->qualifiedName(), $column->name),
                );
            }
        }
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function columnProvider(): iterable
    {
        // name => [column, canonical type, nullable]
        yield 'bigserial primary key' => ['id', 'pg_catalog.int8', false];
        yield 'smallserial' => ['small_id', 'pg_catalog.int2', false];
        yield 'identity' => ['identity_col', 'pg_catalog.int4', false];
        yield 'decimal collapses to numeric' => ['c_decimal', 'pg_catalog.numeric', true];
        yield 'int2 alias' => ['c_int2', 'pg_catalog.int2', true];
        yield 'float4 alias' => ['c_float4', 'pg_catalog.float4', true];
        yield 'double precision' => ['c_double', 'pg_catalog.float8', true];
        yield 'money' => ['c_money', 'money', true];
        yield 'character varying' => ['c_varchar', 'pg_catalog.varchar', true];
        yield 'text not null' => ['c_text', 'text', false];
        yield 'bytea' => ['c_bytea', 'bytea', true];
        yield 'timestamp without time zone' => ['c_timestamp', 'pg_catalog.timestamp', true];
        yield 'timestamptz' => ['c_timestamptz', 'pg_catalog.timestamptz', true];
        yield 'interval' => ['c_interval', 'pg_catalog.interval', true];
        yield 'boolean not null' => ['c_boolean', 'pg_catalog.bool', false];
        yield 'enum type' => ['c_mood', 'public.mood', true];
        yield 'domain type' => ['c_positive', 'public.positive_int', true];
        yield 'inet' => ['c_inet', 'inet', true];
        yield 'bit' => ['c_bit', 'pg_catalog.bit', true];
        yield 'bit varying' => ['c_varbit', 'pg_catalog.varbit', true];
        yield 'uuid' => ['c_uuid', 'uuid', true];
        yield 'jsonb' => ['c_jsonb', 'jsonb', true];
        yield 'daterange' => ['c_daterange', 'daterange', true];
        yield 'extension type' => ['c_hstore', 'public.hstore', true];
        yield 'generated column' => ['c_generated', 'pg_catalog.int4', true];
    }

    #[Test]
    #[DataProvider('columnProvider')]
    public function it_reads_representative_columns(string $name, string $type, bool $nullable): void
    {
        $column = self::assertColumn(self::database(), 'all_types', $name);
        $this->assertSame($type, $column->type->qualifiedName());
        $this->assertSame($nullable, $column->nullable);
    }

    #[Test]
    public function it_reads_array_columns(): void
    {
        $database = self::database();

        $intArray = self::assertColumnType($database, 'all_types', 'c_int_array');

        $this->assertSame(1, $intArray->dimensions);
        $this->assertSame('pg_catalog.int4', $intArray->qualifiedName());
        $this->assertSame(['255'], self::assertColumnType($database, 'all_types', 'c_varchar_array')->modifiers);
        $this->assertSame(1, self::assertColumnType($database, 'all_types', 'c_mood_array')->dimensions);
    }

    #[Test]
    public function it_reads_the_enum_declared_by_the_dump(): void
    {
        $database = self::database();

        $type = self::assertColumnType($database, 'all_types', 'c_mood');

        $this->assertSame(['sad', 'ok', 'happy'], $database->enumFor($type)?->values);
    }

    #[Test]
    public function it_resolves_the_domain_declared_by_the_dump(): void
    {
        $database = self::database();

        $type = self::assertColumnType($database, 'all_types', 'c_positive');

        $this->assertSame('pg_catalog.int4', $database->resolve($type)->qualifiedName());
    }

    #[Test]
    public function it_reads_primary_keys_and_serial_defaults(): void
    {
        $database = self::database();

        $this->assertSame(['id'], self::assertTable($database, 'all_types')->primaryKey);
        $this->assertTrue(self::assertColumn($database, 'all_types', 'id')->isAutoIncrement());
        $this->assertSame(['id'], self::assertTable($database, 'related')->primaryKey);
        $this->assertSame(['id'], self::assertTable($database, 'summaries', 'reporting')->primaryKey);
    }

    #[Test]
    public function it_reads_generated_columns(): void
    {
        $this->assertTrue(self::assertColumn(self::database(), 'all_types', 'c_generated')->generated);
    }
}
