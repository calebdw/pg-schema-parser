<?php

declare(strict_types=1);

namespace CalebDW\PgSchemaParser\Tests\Integration;

use CalebDW\PgSchemaParser\PgDumpParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function basename;
use function count;
use function file_get_contents;
use function getenv;
use function glob;
use function is_dir;
use function preg_match_all;
use function sprintf;

/**
 * Runs the parser over real schema dumps that are too large, or too private, to
 * commit.
 *
 * Point PG_SCHEMA_PARSER_FIXTURES at a directory of `.sql` dumps to enable it:
 *
 *     PG_SCHEMA_PARSER_FIXTURES=~/work/app/database/schema vendor/bin/phpunit
 *
 * The suite skips when the variable is unset, so CI stays green on the
 * committed fixtures alone.
 */
class RealDumpTest extends TestCase
{
    private const string ENV = 'PG_SCHEMA_PARSER_FIXTURES';

    /** @return iterable<string, array{string}> */
    public static function dumpProvider(): iterable
    {
        $directory = getenv(self::ENV);

        if ($directory === false || $directory === '' || ! is_dir($directory)) {
            // A data provider cannot skip, so yield a marker the test turns into
            // one. Yielding nothing would instead fail the run as an empty set.
            yield 'no fixture directory configured' => [''];

            return;
        }

        foreach (glob($directory . '/*.sql') ?: [] as $path) {
            yield basename($path) => [$path];
        }
    }

    #[Test]
    #[DataProvider('dumpProvider')]
    public function it_reads_every_table_of_a_real_dump(string $path): void
    {
        if ($path === '') {
            self::markTestSkipped(sprintf('Set %s to a directory of pg_dump output to run this.', self::ENV));
        }

        $sql = file_get_contents($path);
        self::assertNotFalse($sql);

        $database = (new PgDumpParser())->parse($sql);

        // An independent count of the CREATE TABLE statements, so a parser that
        // silently drops tables cannot pass.
        $expected = preg_match_all('/^CREATE\s+(?:UNLOGGED\s+)?TABLE\s/im', $sql);

        self::assertSame($expected, count($database->tables), 'Not every CREATE TABLE was read.');

        foreach ($database->tables as $table) {
            self::assertNotSame(
                [],
                $table->columns,
                sprintf('Table %s has no columns.', $table->qualifiedName()),
            );

            foreach ($table->columns as $column) {
                self::assertNotSame(
                    '',
                    $column->type->name,
                    sprintf('Column %s.%s has no resolved type.', $table->qualifiedName(), $column->name),
                );
            }
        }
    }
}
