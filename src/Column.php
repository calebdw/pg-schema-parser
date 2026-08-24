<?php

declare(strict_types=1);

namespace CalebDW\PgSchemaParser;

use function str_contains;

final readonly class Column
{
    /**
     * @param string      $name      Column name, already unquoted and case-folded as PostgreSQL would.
     * @param TypeRef     $type      The declared type.
     * @param bool        $nullable  False only when the column is declared NOT NULL.
     * @param string|null $default   The DEFAULT expression as written, or null when there is none.
     * @param bool        $generated Whether the column is GENERATED ALWAYS AS (...) STORED.
     * @param bool        $identity  Whether the column is a GENERATED ... AS IDENTITY column.
     */
    public function __construct(
        public string $name,
        public TypeRef $type,
        public bool $nullable = true,
        public string|null $default = null,
        public bool $generated = false,
        public bool $identity = false,
    ) {
    }

    /**
     * Whether the database supplies the value.
     *
     * pg_dump rewrites `serial` into a plain integer column whose default calls
     * nextval() on a separate sequence, so the original spelling is not
     * recoverable - the default is the only evidence left that it was a serial.
     */
    public function isAutoIncrement(): bool
    {
        return $this->identity
            || ($this->default !== null && str_contains($this->default, 'nextval('));
    }

    /** Whether a value must be supplied on insert. */
    public function isRequired(): bool
    {
        return ! $this->nullable
            && ! $this->generated
            && ! $this->isAutoIncrement()
            && $this->default === null;
    }
}
