<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Sql;

use Marko\Database\Query\IdentifierValidator;

/**
 * The one identifier-quoting rule for MySQL and MariaDB.
 *
 * MySqlGenerator, MySqlQueryBuilder, MySqlIntrospector and MySqlConnection::quoteIdentifier() all quote through
 * it, so a name is quoted the same way whichever code path emits it.
 */
class MySqlIdentifier
{
    private const string DELIMITER = '`';

    /**
     * Quote a table or column name with backticks.
     *
     * A `table.column` name has each part quoted. An embedded backtick is doubled, so a name cannot break out
     * of its delimiters. Reserved words and mixed case are safe once quoted.
     */
    public static function quote(
        string $identifier,
    ): string {
        return implode('.', array_map(
            static fn (string $part): string => self::quoteWhole($part),
            explode('.', $identifier),
        ));
    }

    /**
     * Quote a name as ONE identifier, keeping any dot in it as part of the name.
     *
     * For names that are not `table.column` paths, such as a database name. An embedded backtick is doubled.
     */
    public static function quoteWhole(
        string $name,
    ): string {
        return self::DELIMITER
            . IdentifierValidator::escapeDelimiter($name, self::DELIMITER)
            . self::DELIMITER;
    }
}
