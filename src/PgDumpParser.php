<?php

declare(strict_types=1);

namespace CalebDW\PgSchemaParser;

use CalebDW\PgSchemaParser\Internal\SqlScanner;
use CalebDW\PgSchemaParser\Internal\StatementSplitter;
use CalebDW\PgSchemaParser\Internal\TypeNameResolver;

use function array_map;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function preg_match;
use function preg_split;
use function rtrim;
use function str_replace;
use function strlen;
use function strtoupper;
use function substr;
use function trim;

/**
 * Reads the schema of a PostgreSQL database out of plain-text pg_dump output.
 *
 * The grammar accepted here is deliberately the subset pg_dump emits, not all of
 * PostgreSQL DDL. pg_dump is a code generator, so that subset is small, regular
 * and stable across versions - and it is the only thing `php artisan
 * schema:dump` produces for a PostgreSQL connection.
 *
 * Unrecognised statements are skipped rather than rejected: a dump also carries
 * functions, triggers, extensions, grants and comments, none of which describe
 * the shape of a table.
 */
final readonly class PgDumpParser
{
    /** A quoted or bare identifier. */
    private const string IDENT = '(?:"(?:[^"]|"")++"|[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*)';

    /** Keywords that end the type of a column and begin its constraints. */
    private const array COLUMN_CONSTRAINTS = [
        'COLLATE',
        'DEFAULT',
        'GENERATED',
        'NOT',
        'NULL',
        'CONSTRAINT',
        'CHECK',
        'PRIMARY',
        'UNIQUE',
        'REFERENCES',
        'DEFERRABLE',
        'STORAGE',
        'COMPRESSION',
    ];

    /** Entries in a CREATE TABLE body that describe the table rather than a column. */
    private const array TABLE_CONSTRAINTS = [
        'CONSTRAINT',
        'PRIMARY',
        'UNIQUE',
        'FOREIGN',
        'CHECK',
        'EXCLUDE',
        'LIKE',
    ];

    public function __construct(
        private StatementSplitter $splitter = new StatementSplitter(),
        private TypeNameResolver $types = new TypeNameResolver(),
    ) {
    }

    public function parse(string $sql): Database
    {
        /** @var array<string, Table> $tables */
        $tables = [];
        /** @var array<string, EnumType> $enums */
        $enums = [];
        /** @var array<string, TypeRef> $domains */
        $domains = [];
        /** @var array<string, array<string, string>> $defaults */
        $defaults = [];

        foreach ($this->splitter->split($sql) as $statement) {
            $table = $this->readCreateTable($statement);

            if ($table !== null) {
                // A dump that drops and recreates a table leaves the last
                // definition standing, which is what replaying it would give.
                $tables[$table->qualifiedName()] = $table;
                continue;
            }

            $enum = $this->readCreateEnum($statement);

            if ($enum !== null) {
                $enums[$enum->qualifiedName()] = $enum;
                continue;
            }

            $domain = $this->readCreateDomain($statement);

            if ($domain !== null) {
                [$name, $target] = $domain;
                $domains[$name]  = $target;
                continue;
            }

            $key = $this->readPrimaryKey($statement);

            if ($key !== null) {
                [$name, $columns] = $key;

                if (isset($tables[$name])) {
                    $tables[$name] = $tables[$name]->withPrimaryKey($columns);
                }

                continue;
            }

            $default = $this->readSetDefault($statement);

            if ($default === null) {
                continue;
            }

            [$name, $column, $expression] = $default;
            $defaults[$name][$column]     = $expression;
        }

        return new Database(
            array_values($this->applyDefaults($tables, $defaults)),
            $enums,
            $domains,
        );
    }

    /**
     * pg_dump writes the default of a serial column as a separate ALTER TABLE,
     * after every CREATE TABLE, so the columns have to be revisited.
     *
     * @param array<string, Table>                 $tables
     * @param array<string, array<string, string>> $defaults
     *
     * @return array<string, Table>
     */
    private function applyDefaults(array $tables, array $defaults): array
    {
        foreach ($defaults as $name => $columnDefaults) {
            $table = $tables[$name] ?? null;

            if ($table === null) {
                continue;
            }

            $tables[$name] = new Table(
                $table->schema,
                $table->name,
                array_map(
                    static fn (Column $column): Column => isset($columnDefaults[$column->name])
                        ? new Column(
                            $column->name,
                            $column->type,
                            $column->nullable,
                            $columnDefaults[$column->name],
                            $column->generated,
                            $column->identity,
                        )
                        : $column,
                    $table->columns,
                ),
                $table->primaryKey,
            );
        }

        return $tables;
    }

    private function readCreateTable(string $statement): Table|null
    {
        $pattern = '/^CREATE\s+(?:GLOBAL\s+|LOCAL\s+)?(?:TEMPORARY\s+|TEMP\s+|UNLOGGED\s+)?TABLE\s+'
            . '(?:IF\s+NOT\s+EXISTS\s+)?'
            . '(?:(?<schema>' . self::IDENT . ')\s*\.\s*)?(?<table>' . self::IDENT . ')\s*\(/isA';

        if (preg_match($pattern, $statement, $matches) !== 1) {
            return null;
        }

        $body = SqlScanner::balanced($statement, strlen($matches[0]) - 1);

        if ($body === null) {
            return null;
        }

        $columns    = [];
        $primaryKey = [];

        foreach (SqlScanner::splitTopLevel($body) as $entry) {
            $keyColumns = $this->readTablePrimaryKey($entry);

            if ($keyColumns !== null) {
                $primaryKey = $keyColumns;
                continue;
            }

            if ($this->isTableConstraint($entry)) {
                continue;
            }

            $column = $this->readColumn($entry);

            if ($column === null) {
                continue;
            }

            $columns[] = $column;

            if (! $this->hasInlinePrimaryKey($entry)) {
                continue;
            }

            $primaryKey = [$column->name];
        }

        return new Table(
            SqlScanner::identifier($matches['schema'] === '' ? 'public' : $matches['schema']),
            SqlScanner::identifier($matches['table']),
            $columns,
            $primaryKey,
        );
    }

    private function readColumn(string $entry): Column|null
    {
        $pattern = '/^(?<name>' . self::IDENT . ')\s+(?<rest>.+)$/isA';

        if (preg_match($pattern, $entry, $matches) !== 1) {
            return null;
        }

        $rest  = trim($matches['rest']);
        $words = $this->topLevelWords($rest);

        $typeEnd = strlen($rest);

        foreach ($words as [$word, $offset]) {
            if (! in_array($word, self::COLUMN_CONSTRAINTS, true)) {
                continue;
            }

            $typeEnd = $offset;
            break;
        }

        $type = trim(rtrim(trim(substr($rest, 0, $typeEnd)), ','));

        if ($type === '') {
            return null;
        }

        return new Column(
            SqlScanner::identifier($matches['name']),
            $this->types->resolve($type),
            ! $this->hasWordSequence($words, ['NOT', 'NULL']),
            $this->readDefault($rest, $words),
            $this->isGenerated($words),
            $this->hasWordSequence($words, ['GENERATED', 'ALWAYS', 'AS', 'IDENTITY'])
                || $this->hasWordSequence($words, ['GENERATED', 'BY', 'DEFAULT', 'AS', 'IDENTITY']),
        );
    }

    /**
     * `GENERATED ALWAYS AS (<expression>) STORED` declares a computed column,
     * whereas `GENERATED ALWAYS AS IDENTITY` declares a key. They differ only
     * after the AS.
     *
     * @param list<array{0: string, 1: int}> $words
     */
    private function isGenerated(array $words): bool
    {
        return $this->hasWordSequence($words, ['GENERATED', 'ALWAYS', 'AS'])
            && ! $this->hasWordSequence($words, ['GENERATED', 'ALWAYS', 'AS', 'IDENTITY']);
    }

    /**
     * The DEFAULT expression, verbatim.
     *
     * @param list<array{0: string, 1: int}> $words
     */
    private function readDefault(string $rest, array $words): string|null
    {
        foreach ($words as $index => [$word, $offset]) {
            if ($word !== 'DEFAULT') {
                continue;
            }

            // An identity column's DEFAULT is part of `GENERATED BY DEFAULT AS
            // IDENTITY` rather than a value.
            if ($index > 0 && $words[$index - 1][0] === 'GENERATED') {
                continue;
            }

            $start = $offset + strlen('DEFAULT');
            $end   = strlen($rest);

            foreach (array_slice($words, $index + 1) as [$next, $nextOffset]) {
                if (! in_array($next, self::COLUMN_CONSTRAINTS, true)) {
                    continue;
                }

                $end = $nextOffset;
                break;
            }

            $expression = trim(substr($rest, $start, $end - $start));

            return $expression === '' ? null : $expression;
        }

        return null;
    }

    /** @return list<string>|null */
    private function readTablePrimaryKey(string $entry): array|null
    {
        $pattern = '/^(?:CONSTRAINT\s+' . self::IDENT . '\s+)?PRIMARY\s+KEY\s*\(/isA';

        if (preg_match($pattern, $entry, $matches) !== 1) {
            return null;
        }

        $body = SqlScanner::balanced($entry, strlen($matches[0]) - 1);

        if ($body === null) {
            return null;
        }

        return $this->identifierList($body);
    }

    private function hasInlinePrimaryKey(string $entry): bool
    {
        return $this->hasWordSequence($this->topLevelWords($entry), ['PRIMARY', 'KEY']);
    }

    private function isTableConstraint(string $entry): bool
    {
        $first = $this->topLevelWords($entry)[0][0] ?? '';

        return in_array($first, self::TABLE_CONSTRAINTS, true);
    }

    private function readCreateEnum(string $statement): EnumType|null
    {
        $pattern = '/^CREATE\s+TYPE\s+'
            . '(?:(?<schema>' . self::IDENT . ')\s*\.\s*)?(?<name>' . self::IDENT . ')\s+'
            . 'AS\s+ENUM\s*\(/isA';

        if (preg_match($pattern, $statement, $matches) !== 1) {
            return null;
        }

        $body = SqlScanner::balanced($statement, strlen($matches[0]) - 1);

        if ($body === null) {
            return null;
        }

        $values = [];

        foreach (SqlScanner::splitTopLevel($body) as $value) {
            $value = trim($value);

            if ($value === '') {
                continue;
            }

            // Enum labels are string literals, which escape a quote by doubling.
            $values[] = str_replace("''", "'", trim($value, "'"));
        }

        return new EnumType(
            SqlScanner::identifier($matches['schema'] === '' ? 'public' : $matches['schema']),
            SqlScanner::identifier($matches['name']),
            $values,
        );
    }

    /** @return array{0: string, 1: TypeRef}|null */
    private function readCreateDomain(string $statement): array|null
    {
        $pattern = '/^CREATE\s+DOMAIN\s+'
            . '(?:(?<schema>' . self::IDENT . ')\s*\.\s*)?(?<name>' . self::IDENT . ')\s+'
            . '(?:AS\s+)?(?<rest>.+)$/isA';

        if (preg_match($pattern, $statement, $matches) !== 1) {
            return null;
        }

        $rest    = trim($matches['rest']);
        $typeEnd = strlen($rest);

        foreach ($this->topLevelWords($rest) as [$word, $offset]) {
            if (! in_array($word, self::COLUMN_CONSTRAINTS, true)) {
                continue;
            }

            $typeEnd = $offset;
            break;
        }

        $type = trim(substr($rest, 0, $typeEnd));

        if ($type === '') {
            return null;
        }

        $schema = SqlScanner::identifier($matches['schema'] === '' ? 'public' : $matches['schema']);
        $name   = SqlScanner::identifier($matches['name']);

        return [$schema . '.' . $name, $this->types->resolve($type)];
    }

    /** @return array{0: string, 1: list<string>}|null */
    private function readPrimaryKey(string $statement): array|null
    {
        $pattern = '/^ALTER\s+TABLE\s+(?:ONLY\s+)?'
            . '(?:(?<schema>' . self::IDENT . ')\s*\.\s*)?(?<table>' . self::IDENT . ')\s+'
            . 'ADD\s+CONSTRAINT\s+' . self::IDENT . '\s+PRIMARY\s+KEY\s*\(/isA';

        if (preg_match($pattern, $statement, $matches) !== 1) {
            return null;
        }

        $body = SqlScanner::balanced($statement, strlen($matches[0]) - 1);

        if ($body === null) {
            return null;
        }

        $schema = SqlScanner::identifier($matches['schema'] === '' ? 'public' : $matches['schema']);

        return [$schema . '.' . SqlScanner::identifier($matches['table']), $this->identifierList($body)];
    }

    /** @return array{0: string, 1: string, 2: string}|null */
    private function readSetDefault(string $statement): array|null
    {
        $pattern = '/^ALTER\s+TABLE\s+(?:ONLY\s+)?'
            . '(?:(?<schema>' . self::IDENT . ')\s*\.\s*)?(?<table>' . self::IDENT . ')\s+'
            . 'ALTER\s+(?:COLUMN\s+)?(?<column>' . self::IDENT . ')\s+SET\s+DEFAULT\s+(?<expression>.+)$/isA';

        if (preg_match($pattern, $statement, $matches) !== 1) {
            return null;
        }

        $schema = SqlScanner::identifier($matches['schema'] === '' ? 'public' : $matches['schema']);

        return [
            $schema . '.' . SqlScanner::identifier($matches['table']),
            SqlScanner::identifier($matches['column']),
            trim($matches['expression']),
        ];
    }

    /** @return list<string> */
    private function identifierList(string $body): array
    {
        $result = [];

        foreach (SqlScanner::splitTopLevel($body) as $part) {
            // Index parameters such as `id ASC NULLS LAST` may follow the name.
            $name = preg_split('/\s+/', trim($part))[0] ?? '';

            if ($name === '') {
                continue;
            }

            $result[] = SqlScanner::identifier($name);
        }

        return $result;
    }

    /**
     * The upper-cased words of $sql that are not inside quotes or parentheses,
     * paired with their offsets.
     *
     * @return list<array{0: string, 1: int}>
     */
    private function topLevelWords(string $sql): array
    {
        $words  = [];
        $depth  = 0;
        $length = strlen($sql);
        $start  = null;

        for ($i = 0; $i < $length; $i++) {
            $skipped = SqlScanner::skip($sql, $i);

            if ($skipped !== $i) {
                if ($start !== null) {
                    $words[] = [strtoupper(substr($sql, $start, $i - $start)), $start];
                    $start   = null;
                }

                $i = $skipped;
                continue;
            }

            $char   = $sql[$i];
            $isWord = ($char >= 'a' && $char <= 'z')
                || ($char >= 'A' && $char <= 'Z')
                || ($char >= '0' && $char <= '9')
                || $char === '_';

            if ($isWord && $depth === 0) {
                $start ??= $i;
                continue;
            }

            if ($start !== null) {
                $words[] = [strtoupper(substr($sql, $start, $i - $start)), $start];
                $start   = null;
            }

            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            }
        }

        if ($start !== null) {
            $words[] = [strtoupper(substr($sql, $start)), $start];
        }

        return $words;
    }

    /**
     * @param list<array{0: string, 1: int}> $words
     * @param list<string>                   $sequence
     */
    private function hasWordSequence(array $words, array $sequence): bool
    {
        $count  = count($words);
        $needle = count($sequence);

        for ($i = 0; $i + $needle <= $count; $i++) {
            for ($j = 0; $j < $needle; $j++) {
                if ($words[$i + $j][0] !== $sequence[$j]) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }
}
