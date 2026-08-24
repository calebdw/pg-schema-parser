<?php

declare(strict_types=1);

namespace CalebDW\PgSchemaParser;

final readonly class Table
{
    /**
     * @param string       $schema     Owning schema, e.g. 'public'.
     * @param string       $name       Table name.
     * @param list<Column> $columns    Columns in declaration order.
     * @param list<string> $primaryKey Primary key column names, in key order.
     */
    public function __construct(
        public string $schema,
        public string $name,
        public array $columns,
        public array $primaryKey = [],
    ) {
    }

    public function qualifiedName(): string
    {
        return $this->schema . '.' . $this->name;
    }

    public function column(string $name): Column|null
    {
        foreach ($this->columns as $column) {
            if ($column->name === $name) {
                return $column;
            }
        }

        return null;
    }

    /** @param list<string> $primaryKey */
    public function withPrimaryKey(array $primaryKey): self
    {
        return new self($this->schema, $this->name, $this->columns, $primaryKey);
    }
}
