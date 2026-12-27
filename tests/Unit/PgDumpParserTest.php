<?php

declare(strict_types=1);

namespace CalebDW\PgSchemaParser\Tests\Unit;

use CalebDW\PgSchemaParser\PgDumpParser;
use CalebDW\PgSchemaParser\Tests\Concerns\AssertsSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;
use function sprintf;

class PgDumpParserTest extends TestCase
{
    use AssertsSchema;

    private PgDumpParser $parser;

    protected function setUp(): void
    {
        $this->parser = new PgDumpParser();
    }

    #[Test]
    public function it_reads_a_table_with_its_schema(): void
    {
        $database = $this->parser->parse('CREATE TABLE reporting.summaries (id bigint NOT NULL);');

        $table = self::assertTable($database, 'summaries');

        $this->assertSame('reporting', $table->schema);
        $this->assertSame('summaries', $table->name);
        $this->assertSame('reporting.summaries', $table->qualifiedName());
    }

    #[Test]
    public function it_defaults_an_unqualified_table_to_the_public_schema(): void
    {
        $database = $this->parser->parse('CREATE TABLE users (id bigint);');

        $this->assertSame('public', self::assertTable($database, 'users')->schema);
    }

    #[Test]
    public function it_reads_nullability_from_not_null(): void
    {
        $database = $this->parser->parse(
            'CREATE TABLE public.users (id bigint NOT NULL, nickname text);',
        );

        $this->assertFalse(self::assertColumn($database, 'users', 'id')->nullable);
        $this->assertTrue(self::assertColumn($database, 'users', 'nickname')->nullable);
    }

    /**
     * pg_dump writes the SQL standard spellings in full. PostgreSQL resolves
     * them to its own names, and so does this parser, so a consumer only has to
     * know one name per type.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function canonicalTypeProvider(): iterable
    {
        yield 'integer' => ['integer', 'pg_catalog.int4'];
        yield 'bigint' => ['bigint', 'pg_catalog.int8'];
        yield 'smallint' => ['smallint', 'pg_catalog.int2'];
        yield 'boolean' => ['boolean', 'pg_catalog.bool'];
        yield 'double precision' => ['double precision', 'pg_catalog.float8'];
        yield 'real' => ['real', 'pg_catalog.float4'];
        yield 'character varying' => ['character varying(255)', 'pg_catalog.varchar'];
        yield 'character' => ['character(2)', 'pg_catalog.bpchar'];
        yield 'timestamp without time zone' => ['timestamp(0) without time zone', 'pg_catalog.timestamp'];
        yield 'timestamp with time zone' => ['timestamp with time zone', 'pg_catalog.timestamptz'];
        yield 'time with time zone' => ['time with time zone', 'pg_catalog.timetz'];
        yield 'bit varying' => ['bit varying(5)', 'pg_catalog.varbit'];
        yield 'interval' => ['interval day to second(3)', 'pg_catalog.interval'];
        yield 'uuid' => ['uuid', 'uuid'];
        yield 'jsonb' => ['jsonb', 'jsonb'];
    }

    #[Test]
    #[DataProvider('canonicalTypeProvider')]
    public function it_canonicalises_type_names(string $declared, string $expected): void
    {
        $database = $this->parser->parse(sprintf('CREATE TABLE t (c %s);', $declared));

        $this->assertSame($expected, self::assertColumnType($database, 't', 'c')->qualifiedName());
    }

    #[Test]
    public function it_keeps_type_modifiers(): void
    {
        $database = $this->parser->parse('CREATE TABLE t (c numeric(10,2));');

        $this->assertSame(['10', '2'], self::assertColumnType($database, 't', 'c')->modifiers);
    }

    #[Test]
    public function it_records_array_dimensions_separately_from_modifiers(): void
    {
        $database = $this->parser->parse('CREATE TABLE t (c character varying(50)[], d integer[][]);');

        $c = self::assertColumnType($database, 't', 'c');

        $this->assertSame('pg_catalog.varchar', $c->qualifiedName());
        $this->assertSame(['50'], $c->modifiers);
        $this->assertSame(1, $c->dimensions);
        $this->assertTrue($c->isArray());

        $this->assertSame(2, self::assertColumnType($database, 't', 'd')->dimensions);
    }

    #[Test]
    public function it_reads_enum_types_and_links_them_to_columns(): void
    {
        $database = $this->parser->parse(<<<'SQL'
            CREATE TYPE public.mood AS ENUM ('sad', 'ok', 'happy');
            CREATE TABLE public.people (current public.mood);
            SQL);

        $type = self::assertColumnType($database, 'people', 'current');

        $this->assertFalse($type->isBuiltin());

        $enum = $database->enumFor($type);

        $this->assertNotNull($enum);
        $this->assertSame(['sad', 'ok', 'happy'], $enum->values);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function enumLabelProvider(): iterable
    {
        yield 'empty enum' => ['', []];

        yield 'quotes at label boundaries' => [
            <<<'SQL'
                '''quoted''', '''leading', 'trailing''', '''', ''''''
                SQL,
            ["'quoted'", "'leading", "trailing'", "'", "''"],
        ];

        yield 'ordinary literals preserve backslashes' => [
            <<<'SQL'
                'don''t know', 'a,b', '', '"quoted"', 'line\nbreak', 'trailing\', 'café'
                SQL,
            ["don't know", 'a,b', '', '"quoted"', 'line\nbreak', 'trailing\\', 'café'],
        ];

        yield 'escape literals decode backslashes and quotes' => [
            <<<'SQL'
                E'it\'s', e'line\nbreak', E'tab\tvalue', E'back\\slash', E'\141\x62', E'\u00e9\U0001F600'
                SQL,
            ["it's", "line\nbreak", "tab\tvalue", 'back\\slash', 'ab', 'é😀'],
        ];

        yield 'quoted delimiters do not split labels or statements' => [
            <<<'SQL'
                'a); CREATE TABLE fake (id integer); --', E'it\'s, (quoted); --', '/* not a comment */'
                SQL,
            ['a); CREATE TABLE fake (id integer); --', "it's, (quoted); --", '/* not a comment */'],
        ];
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('enumLabelProvider')]
    public function it_decodes_enum_labels(string $labels, array $expected): void
    {
        $database = $this->parser->parse(
            sprintf('CREATE TYPE public.status AS ENUM (%s); CREATE TABLE public.choices (status public.status);', $labels),
        );
        $type     = self::assertColumn($database, 'choices', 'status')->type;
        $enum     = $database->enumFor($type);

        self::assertNotNull($enum);
        self::assertSame($expected, $enum->values);
        self::assertCount(1, $database->tables);
    }

    #[Test]
    public function it_resolves_a_domain_to_the_type_it_wraps(): void
    {
        $database = $this->parser->parse(<<<'SQL'
            CREATE DOMAIN public.positive_int AS integer CHECK (VALUE > 0);
            CREATE TABLE public.t (c public.positive_int);
            SQL);

        $declared = self::assertColumnType($database, 't', 'c');

        $this->assertSame('public.positive_int', $declared->qualifiedName());
        $this->assertSame('pg_catalog.int4', $database->resolve($declared)->qualifiedName());
    }

    #[Test]
    public function it_leaves_an_unknown_type_alone(): void
    {
        // Extension types are declared by the extension, not the dump, so there
        // is nothing to resolve them to.
        $database = $this->parser->parse('CREATE TABLE t (c public.hstore);');

        $type = self::assertColumnType($database, 't', 'c');

        $this->assertSame('public.hstore', $type->qualifiedName());
        $this->assertFalse($type->isBuiltin());
        $this->assertSame('public.hstore', $database->resolve($type)->qualifiedName());
    }

    #[Test]
    public function it_reads_a_primary_key_added_by_a_later_statement(): void
    {
        // This is how pg_dump writes primary keys; they are not inline.
        $database = $this->parser->parse(<<<'SQL'
            CREATE TABLE public.users (id bigint NOT NULL, email text NOT NULL);
            ALTER TABLE ONLY public.users ADD CONSTRAINT users_pkey PRIMARY KEY (id);
            SQL);

        $this->assertSame(['id'], self::assertTable($database, 'users')->primaryKey);
    }

    #[Test]
    public function it_reads_an_inline_primary_key(): void
    {
        $database = $this->parser->parse('CREATE TABLE t (id bigint PRIMARY KEY, other text);');

        $this->assertSame(['id'], self::assertTable($database, 't')->primaryKey);
    }

    #[Test]
    public function it_reads_a_composite_primary_key(): void
    {
        $database = $this->parser->parse(<<<'SQL'
            CREATE TABLE public.pivot (a bigint NOT NULL, b bigint NOT NULL);
            ALTER TABLE ONLY public.pivot ADD CONSTRAINT pivot_pkey PRIMARY KEY (a, b);
            SQL);

        $this->assertSame(['a', 'b'], self::assertTable($database, 'pivot')->primaryKey);
    }

    #[Test]
    public function it_recognises_a_serial_column_by_its_sequence_default(): void
    {
        // pg_dump rewrites `bigserial` into a bigint column plus a sequence, so
        // the default is the only remaining evidence.
        $database = $this->parser->parse(<<<'SQL'
            CREATE TABLE public.users (id bigint NOT NULL);
            CREATE SEQUENCE public.users_id_seq AS integer START WITH 1;
            ALTER TABLE ONLY public.users ALTER COLUMN id SET DEFAULT nextval('public.users_id_seq'::regclass);
            SQL);

        $column = self::assertColumn($database, 'users', 'id');

        $this->assertTrue($column->isAutoIncrement());
        $this->assertFalse($column->isRequired());
    }

    #[Test]
    public function it_recognises_identity_and_generated_columns(): void
    {
        $database = $this->parser->parse(<<<'SQL'
            CREATE TABLE public.t (
                id integer NOT NULL GENERATED BY DEFAULT AS IDENTITY,
                doubled integer GENERATED ALWAYS AS ((id * 2)) STORED
            );
            SQL);

        $id      = self::assertColumn($database, 't', 'id');
        $doubled = self::assertColumn($database, 't', 'doubled');

        $this->assertTrue($id->identity);
        $this->assertFalse($id->generated);

        $this->assertTrue($doubled->generated);
        $this->assertFalse($doubled->identity);
    }

    #[Test]
    public function it_reads_a_column_default(): void
    {
        $database = $this->parser->parse(
            "CREATE TABLE t (active boolean DEFAULT false NOT NULL, label text DEFAULT 'x');",
        );

        $active = self::assertColumn($database, 't', 'active');

        $this->assertSame('false', $active->default);
        $this->assertFalse($active->nullable);
        $this->assertSame("'x'", self::assertColumn($database, 't', 'label')->default);
    }

    #[Test]
    public function it_skips_table_constraints(): void
    {
        $database = $this->parser->parse(<<<'SQL'
            CREATE TABLE public.t (
                id bigint NOT NULL,
                other_id bigint,
                CONSTRAINT t_check CHECK ((id > 0)),
                CONSTRAINT t_other_fk FOREIGN KEY (other_id) REFERENCES public.other(id)
            );
            SQL);

        $this->assertSame(
            ['id', 'other_id'],
            array_map(
                static fn ($column): string => $column->name,
                self::assertTable($database, 't')->columns,
            ),
        );
    }

    #[Test]
    public function it_ignores_statements_that_do_not_describe_a_table(): void
    {
        $database = $this->parser->parse(<<<'SQL'
            CREATE SCHEMA reporting;
            CREATE EXTENSION IF NOT EXISTS hstore WITH SCHEMA public;
            CREATE TABLE public.users (id bigint);
            CREATE VIEW public.active AS SELECT id FROM public.users;
            CREATE INDEX users_id_idx ON public.users USING btree (id);
            COMMENT ON TABLE public.users IS 'people';
            SQL);

        $this->assertCount(1, $database->tables);
        $this->assertNotNull($database->table('users'));
    }

    #[Test]
    public function it_is_not_confused_by_a_dollar_quoted_function_body(): void
    {
        // The body is arbitrary text containing semicolons, parentheses and even
        // something that looks like a CREATE TABLE.
        $database = $this->parser->parse(<<<'SQL'
            CREATE FUNCTION public.f() RETURNS trigger AS $$
            BEGIN
                -- CREATE TABLE public.decoy (id integer);
                NEW.updated_at = now();
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TABLE public.real_table (id bigint);
            SQL);

        $this->assertCount(1, $database->tables);
        $this->assertNotNull($database->table('real_table'));
        $this->assertNull($database->table('decoy'));
    }

    #[Test]
    public function it_ignores_psql_meta_commands(): void
    {
        // pg_dump has wrapped its output in \restrict since PostgreSQL 18.
        $database = $this->parser->parse(<<<'SQL'
            \restrict aBcDeF123
            CREATE TABLE public.users (id bigint);
            \unrestrict aBcDeF123
            SQL);

        $this->assertCount(1, $database->tables);
    }

    #[Test]
    public function it_does_not_treat_a_comment_marker_inside_a_literal_as_a_comment(): void
    {
        $database = $this->parser->parse(
            "CREATE TABLE t (a text DEFAULT '-- not a comment', b integer);",
        );

        $this->assertCount(2, self::assertTable($database, 't')->columns);
    }

    #[Test]
    public function it_keeps_the_last_definition_of_a_repeated_table(): void
    {
        // Replaying a dump that drops and recreates leaves the last one standing.
        $database = $this->parser->parse(<<<'SQL'
            CREATE TABLE public.users (id bigint);
            DROP TABLE IF EXISTS public.users;
            CREATE TABLE public.users (id bigint, email text);
            SQL);

        $this->assertCount(1, $database->tables);
        $this->assertCount(2, self::assertTable($database, 'users')->columns);
    }

    #[Test]
    public function it_keeps_tables_of_the_same_name_in_different_schemas_apart(): void
    {
        $database = $this->parser->parse(<<<'SQL'
            CREATE TABLE public.users (id bigint);
            CREATE TABLE archive.users (id bigint, archived_at timestamp with time zone);
            SQL);

        $this->assertCount(2, $database->tables);
        $this->assertCount(1, self::assertTable($database, 'users', 'public')->columns);
        $this->assertCount(2, self::assertTable($database, 'users', 'archive')->columns);
    }

    #[Test]
    public function it_preserves_the_case_of_a_quoted_identifier(): void
    {
        $database = $this->parser->parse('CREATE TABLE public."Users" ("firstName" text);');

        $this->assertSame('firstName', self::assertColumn($database, 'Users', 'firstName')->name);
    }

    #[Test]
    public function it_returns_an_empty_database_for_a_dump_without_tables(): void
    {
        $this->assertSame([], $this->parser->parse("SET statement_timeout = 0;\n")->tables);
    }
}
