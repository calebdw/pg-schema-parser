<?php

declare(strict_types=1);

namespace CalebDW\PgSchemaParser;

use function implode;
use function in_array;
use function str_repeat;

/**
 * A reference to a PostgreSQL type as written on a column.
 *
 * Names are canonical rather than as spelled in the dump: PostgreSQL resolves
 * the SQL standard spellings to its own internal names, so `integer`, `int` and
 * `int4` all arrive here as `int4`, and `timestamp with time zone` as
 * `timestamptz`. Consumers therefore only have to know one name per type.
 */
final readonly class TypeRef
{
    /**
     * Schemas whose types are built into PostgreSQL. An unqualified name that
     * survived canonicalisation - `uuid`, `bytea`, `jsonb` - is built in too;
     * pg_builder only qualifies the types that have a standard alias.
     */
    private const array BUILTIN_SCHEMAS = ['', 'pg_catalog'];

    /**
     * @param string       $schema     Owning schema, or '' when unqualified.
     * @param string       $name       Canonical, lower-cased type name.
     * @param list<string> $modifiers  Type modifiers, e.g. ['10', '2'] for numeric(10,2).
     * @param int          $dimensions Array dimensions; 0 for a scalar column.
     */
    public function __construct(
        public string $schema,
        public string $name,
        public array $modifiers = [],
        public int $dimensions = 0,
    ) {
    }

    public function isArray(): bool
    {
        return $this->dimensions > 0;
    }

    /**
     * Whether the type is one PostgreSQL ships. A false here means the type was
     * declared by the dump - an enum, a domain, a composite - or installed by an
     * extension, and has to be resolved through the Database to be understood.
     */
    public function isBuiltin(): bool
    {
        return in_array($this->schema, self::BUILTIN_SCHEMAS, true);
    }

    public function qualifiedName(): string
    {
        return $this->schema === '' ? $this->name : $this->schema . '.' . $this->name;
    }

    /** The type as it would be written in SQL, e.g. `numeric(10,2)[]`. */
    public function __toString(): string
    {
        $result = $this->qualifiedName();

        if ($this->modifiers !== []) {
            $result .= '(' . implode(',', $this->modifiers) . ')';
        }

        return $result . str_repeat('[]', $this->dimensions);
    }

    /** A copy of this reference with the array dimensions of another. */
    public function withDimensions(int $dimensions): self
    {
        return new self($this->schema, $this->name, $this->modifiers, $dimensions);
    }
}
