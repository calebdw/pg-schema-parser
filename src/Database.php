<?php

declare(strict_types=1);

namespace CalebDW\PgSchemaParser;

/**
 * Everything a schema dump says about the shape of a database.
 */
final readonly class Database
{
    /** Guards against a domain declared in terms of itself, which a hand-edited dump could contain. */
    private const int MAX_DOMAIN_DEPTH = 16;

    /**
     * @param list<Table>             $tables
     * @param array<string, EnumType> $enums   Keyed by qualified type name.
     * @param array<string, TypeRef>  $domains Keyed by qualified type name, mapped to the type they wrap.
     */
    public function __construct(
        public array $tables = [],
        public array $enums = [],
        public array $domains = [],
    ) {
    }

    /**
     * Look up a table, optionally restricted to one schema.
     *
     * Without a schema the first table of that name wins, which is what a
     * consumer that does not care about schemas - an ORM pointed at a single
     * search_path - wants.
     */
    public function table(string $name, string|null $schema = null): Table|null
    {
        foreach ($this->tables as $table) {
            if ($table->name !== $name) {
                continue;
            }

            if ($schema !== null && $table->schema !== $schema) {
                continue;
            }

            return $table;
        }

        return null;
    }

    /** The enum a type refers to, or null when it is not an enum. */
    public function enumFor(TypeRef $type): EnumType|null
    {
        return $this->enums[$type->qualifiedName()] ?? null;
    }

    /**
     * Follow domains down to the type they are ultimately built on.
     *
     * Array dimensions declared on the column survive; a domain over an array
     * contributes its own. Enums are returned untouched, since they are a real
     * type rather than an alias for one.
     */
    public function resolve(TypeRef $type): TypeRef
    {
        $seen = 0;

        while (! $type->isBuiltin() && $this->enumFor($type) === null) {
            $target = $this->domains[$type->qualifiedName()] ?? null;

            if ($target === null || ++$seen > self::MAX_DOMAIN_DEPTH) {
                // An extension type, a composite, or a cycle. Either way this is
                // as far as the dump lets us go.
                return $type;
            }

            $type = $target->withDimensions($target->dimensions + $type->dimensions);
        }

        return $type;
    }
}
