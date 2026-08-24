<?php

declare(strict_types=1);

namespace CalebDW\PgSchemaParser\Internal;

use CalebDW\PgSchemaParser\TypeRef;
use sad_spirit\pg_builder\Lexer;
use sad_spirit\pg_builder\Parser;
use Throwable;

use function count;
use function strtolower;
use function trim;

/**
 * Turns the type text of a column into a TypeRef.
 *
 * The type grammar is delegated to pg_builder, which reimplements PostgreSQL's
 * own productions, so the multi-word standard spellings - `timestamp(0) without
 * time zone`, `double precision`, `character varying`, `interval day to
 * second(3)` - are understood and canonicalised rather than pattern-matched.
 *
 * @internal
 */
final class TypeNameResolver
{
    /**
     * A dump repeats the same handful of type spellings across every table -
     * `integer` alone runs into the thousands - so resolving each one once turns
     * the type grammar from the dominant cost into a negligible one.
     *
     * @var array<string, TypeRef>
     */
    private array $cache = [];

    public function __construct(
        private readonly Parser $parser = new Parser(new Lexer()),
    ) {
    }

    /**
     * Resolve type text, falling back to an opaque reference.
     *
     * A type this cannot read is still a column the consumer should know about,
     * so an unreadable type yields a TypeRef naming it verbatim rather than an
     * exception that would discard the rest of the table.
     */
    public function resolve(string $type): TypeRef
    {
        $type = trim($type);

        return $this->cache[$type] ??= $this->parse($type);
    }

    private function parse(string $type): TypeRef
    {
        try {
            $node = $this->parser->parseTypeName($type);
        } catch (Throwable) {
            return new TypeRef('', strtolower($type));
        }

        $modifiers = [];

        foreach ($node->modifiers as $modifier) {
            $value = $modifier->value ?? null;

            if ($value === null) {
                continue;
            }

            $modifiers[] = (string) $value;
        }

        $schema = $node->name->schema;

        return new TypeRef(
            $schema === null ? '' : $schema->value,
            $node->name->relation->value,
            $modifiers,
            count($node->bounds),
        );
    }
}
