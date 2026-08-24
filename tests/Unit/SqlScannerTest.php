<?php

declare(strict_types=1);

namespace CalebDW\PgSchemaParser\Tests\Unit;

use CalebDW\PgSchemaParser\Internal\SqlScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SqlScannerTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function splitProvider(): iterable
    {
        yield 'plain' => ['a, b, c', ['a', 'b', 'c']];

        yield 'comma inside parentheses' => [
            'total numeric(12,2), label text',
            ['total numeric(12,2)', 'label text'],
        ];

        yield 'comma inside a string literal' => [
            "label text DEFAULT 'a,b', other text",
            ["label text DEFAULT 'a,b'", 'other text'],
        ];

        yield 'comma inside a quoted identifier' => [
            '"a,b" text, c text',
            ['"a,b" text', 'c text'],
        ];

        yield 'nested parentheses' => [
            'a integer GENERATED ALWAYS AS ((b * (c + 1))) STORED, d text',
            ['a integer GENERATED ALWAYS AS ((b * (c + 1))) STORED', 'd text'],
        ];

        yield 'doubled quote inside a literal' => [
            "a text DEFAULT 'it''s, fine', b text",
            ["a text DEFAULT 'it''s, fine'", 'b text'],
        ];
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('splitProvider')]
    public function it_splits_only_on_top_level_commas(string $sql, array $expected): void
    {
        $this->assertSame($expected, SqlScanner::splitTopLevel($sql));
    }

    /** @return iterable<string, array{string, string}> */
    public static function identifierProvider(): iterable
    {
        // PostgreSQL folds unquoted identifiers to lower case, and preserves the
        // case of quoted ones.
        yield 'bare is folded' => ['Users', 'users'];
        yield 'quoted keeps case' => ['"Users"', 'Users'];
        yield 'quoted keeps punctuation' => ['"a,b"', 'a,b'];
        yield 'doubled quote is unescaped' => ['"a""b"', 'a"b'];
    }

    #[Test]
    #[DataProvider('identifierProvider')]
    public function it_resolves_identifiers_the_way_postgres_stores_them(string $input, string $expected): void
    {
        $this->assertSame($expected, SqlScanner::identifier($input));
    }

    #[Test]
    public function it_returns_the_contents_of_a_balanced_group(): void
    {
        $sql = 'CREATE TABLE t (a integer, b numeric(1,2))';

        $this->assertSame('a integer, b numeric(1,2)', SqlScanner::balanced($sql, 15));
    }

    #[Test]
    public function it_reports_an_unbalanced_group(): void
    {
        $this->assertNull(SqlScanner::balanced('CREATE TABLE t (a integer', 15));
    }
}
