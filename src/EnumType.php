<?php

declare(strict_types=1);

namespace CalebDW\PgSchemaParser;

/**
 * A type declared with `CREATE TYPE ... AS ENUM`.
 *
 * PostgreSQL enums are their own type rather than a column constraint, so the
 * labels live here and a column referring to the type has to be resolved
 * through Database::enumFor().
 */
final readonly class EnumType
{
    /**
     * @param string       $schema Owning schema, e.g. 'public'.
     * @param string       $name   Type name.
     * @param list<string> $values Labels, in declaration order.
     */
    public function __construct(
        public string $schema,
        public string $name,
        public array $values,
    ) {
    }

    public function qualifiedName(): string
    {
        return $this->schema . '.' . $this->name;
    }
}
