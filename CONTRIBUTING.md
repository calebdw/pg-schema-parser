# Contributing

## Running the checks

```bash
composer test          # all three of the below
composer test:cs       # phpcs, Doctrine coding standard
composer test:types    # phpstan, level 9
composer test:unit     # phpunit
```

`phpcbf` fixes most style violations for you.

## Fixtures

`tests/data/all-types-schema.sql` is genuine `pg_dump --schema-only` output,
not a handwritten approximation, so the fixture cannot drift from what
`pg_dump` really emits. It is generated from `tests/data/all-types-source.sql`,
which declares a table using every PostgreSQL data type — including enums,
domains, composites, arrays, ranges, generated and identity columns, and types
installed by `hstore`, `ltree` and `citext`.

To regenerate it after adding a type to the source file:

```bash
docker run -d --name pgschema -e POSTGRES_PASSWORD=secret -e POSTGRES_DB=app postgres:18

docker cp tests/data/all-types-source.sql pgschema:/tmp/source.sql
docker exec -e PGPASSWORD=secret pgschema \
    psql -U postgres -d app -v ON_ERROR_STOP=1 -f /tmp/source.sql

docker exec -e PGPASSWORD=secret pgschema \
    pg_dump --no-owner --no-acl --schema-only -U postgres -d app \
    > tests/data/all-types-schema.sql

docker rm -f pgschema
```

Those `pg_dump` flags are the ones Laravel's `schema:dump` uses for a PostgreSQL
connection, which is the input this package is built to read.

## Testing against your own dumps

Real schemas are usually too large, or too private, to commit. Point the suite
at a directory of them instead:

```bash
PG_SCHEMA_PARSER_FIXTURES=~/work/app/database/schema vendor/bin/phpunit
```

Every `.sql` file in that directory becomes a test case. Besides checking that
each column resolves to a type, the suite asserts that the number of tables
found matches an independent count of the `CREATE TABLE` statements in the
file — so a parser that silently drops tables cannot pass.

The suite skips when the variable is unset, so CI runs on the committed
fixtures alone.

## Scope

The accepted grammar is the subset `pg_dump` emits, not all of PostgreSQL DDL.
Please keep it that way: `pg_dump` is a code generator, so its output is small,
regular and stable, and holding to it is what keeps this package a few hundred
lines rather than a full DDL parser. Hand-written SQL is out of scope.

Type names themselves are not parsed here — that is delegated to
`sad_spirit/pg_builder`, which reimplements PostgreSQL's own grammar. A new type
should need no changes to this package; if it does, that is worth a look before
adding a special case.

## Pull requests

- Add a test. For anything to do with parsing, prefer a case in
  `tests/Unit/PgDumpParserTest.php` over a fixture change.
- Keep `composer test` green, including PHPStan at level 9.
- Explain *why* in the commit message; the *what* is in the diff.
