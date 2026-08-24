<?php

declare(strict_types=1);

namespace CalebDW\PgSchemaParser\Internal;

use function strlen;
use function strpos;
use function substr;
use function trim;

/**
 * Splits a dump into individual SQL statements.
 *
 * @internal
 */
final class StatementSplitter
{
    /** @return list<string> Statements with comments and psql meta-commands removed. */
    public function split(string $sql): array
    {
        $statements = [];
        $buffer     = '';
        $length     = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            // psql meta-commands (\restrict, \connect, \.) occupy a whole line
            // and are not SQL. pg_dump has emitted \restrict since PostgreSQL 18.
            if ($char === '\\' && $this->atLineStart($sql, $i)) {
                $end = strpos($sql, "\n", $i);

                if ($end === false) {
                    break;
                }

                $i = $end;
                continue;
            }

            $skipped = SqlScanner::skip($sql, $i);

            if ($skipped !== $i) {
                // Comments are dropped; quoted runs are part of the statement.
                if ($this->isComment($sql, $i)) {
                    $buffer .= ' ';
                } else {
                    $buffer .= substr($sql, $i, $skipped - $i + 1);
                }

                $i = $skipped;
                continue;
            }

            if ($char === ';') {
                $statement = trim($buffer);

                if ($statement !== '') {
                    $statements[] = $statement;
                }

                $buffer = '';
                continue;
            }

            $buffer .= $char;
        }

        $statement = trim($buffer);

        if ($statement !== '') {
            $statements[] = $statement;
        }

        return $statements;
    }

    private function isComment(string $sql, int $i): bool
    {
        $next = $sql[$i + 1] ?? '';

        return ($sql[$i] === '-' && $next === '-')
            || ($sql[$i] === '/' && $next === '*');
    }

    /** Only whitespace may precede a meta-command on its line. */
    private function atLineStart(string $sql, int $i): bool
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            if ($sql[$j] === "\n") {
                return true;
            }

            if ($sql[$j] !== ' ' && $sql[$j] !== "\t" && $sql[$j] !== "\r") {
                return false;
            }
        }

        return true;
    }
}
