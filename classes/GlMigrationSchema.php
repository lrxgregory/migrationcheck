<?php
/**
 * Structure of the core tables: reference of a fresh PrestaShop, structure of this shop, comparison.
 * Only table names, column names and types are read, never the content of the tables.
 *
 * A structure is array(table without prefix => array(column => normalized type)).
 * The references come from install-dev/data/db_structure.sql: the tables PrestaShop creates
 * through Doctrine are not in them, so they are not checked.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GlMigrationSchema
{
    // Type => array(family, capacity): a smaller capacity in the same family can lose data.
    private static $capacities = array(
        'tinyint' => array('integer', 1), 'smallint' => array('integer', 2), 'mediumint' => array('integer', 3),
        'int' => array('integer', 4), 'bigint' => array('integer', 8),
        'tinytext' => array('text', 255), 'text' => array('text', 65535),
        'mediumtext' => array('text', 16777215), 'longtext' => array('text', 4294967295),
        'float' => array('float', 4), 'double' => array('float', 8),
        'date' => array('date', 1), 'datetime' => array('date', 2), 'timestamp' => array('date', 2),
    );

    /**
     * @return array|null null when this exact version is not in data/schema: comparing with
     *                    another version would report differences that do not exist
     */
    public static function reference($version)
    {
        $directory = dirname(__FILE__) . '/../data/schema/';
        if (!is_file($directory . 'versions.php')) {
            return null;
        }
        $files = require $directory . 'versions.php';

        return isset($files[$version]) ? require $directory . $files[$version] . '.php' : null;
    }

    /**
     * Structure of the shop database, empty when it cannot be read.
     */
    public static function current()
    {
        $prefix = str_replace('_', '\\_', pSQL(_DB_PREFIX_));
        $rows = Db::getInstance()->executeS(
            "SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '" . $prefix . "%'
            ORDER BY TABLE_NAME, ORDINAL_POSITION"
        );

        return is_array($rows) ? self::fromRows($rows, _DB_PREFIX_) : array();
    }

    /**
     * @param array $rows array(table_name, column_name, column_type) as in information_schema
     */
    public static function fromRows(array $rows, $prefix)
    {
        $tables = array();
        foreach ($rows as $row) {
            $table = strtolower(substr($row['table_name'], strlen($prefix)));
            $tables[$table][strtolower($row['column_name'])] = self::normalizeType($row['column_type']);
        }

        return $tables;
    }

    /**
     * @return array missingTables, missingColumns, addedColumns, reducedColumns, enlargedColumns: lists of texts
     */
    public static function compare(array $reference, array $actual)
    {
        $differences = array(
            'missingTables' => array(),
            'missingColumns' => array(),
            'addedColumns' => array(),
            'reducedColumns' => array(),
            'enlargedColumns' => array(),
        );
        foreach ($reference as $table => $columns) {
            if (!isset($actual[$table])) {
                $differences['missingTables'][] = $table;
                continue;
            }
            foreach ($columns as $column => $type) {
                $name = $table . '.' . $column;
                if (!isset($actual[$table][$column])) {
                    $differences['missingColumns'][] = $name;
                    continue;
                }
                $actualType = $actual[$table][$column];
                $change = $name . ' (' . $type . ' → ' . $actualType . ')';
                // Can this shop's column hold every value of the original type, and the other way round?
                $isLargeEnough = self::canHold($actualType, $type);
                $isSmallEnough = self::canHold($type, $actualType);
                if (!$isLargeEnough) {
                    $differences['reducedColumns'][] = $change;
                } elseif (!$isSmallEnough) {
                    $differences['enlargedColumns'][] = $change;
                }
            }
            foreach (array_diff_key($actual[$table], $columns) as $column => $type) {
                $differences['addedColumns'][] = $table . '.' . $column;
            }
        }

        return $differences;
    }

    /**
     * int(10) and int are the same type: recent MySQL versions no longer show the display width.
     * The sign is dropped too, it differs on many updated shops without consequence.
     */
    private static function normalizeType($type)
    {
        $type = strtolower(trim($type));
        $type = preg_replace('/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', $type);

        return str_replace(array(' unsigned', ' zerofill'), '', $type);
    }

    /**
     * Can a column of type $actual hold everything the $expected type accepts?
     */
    private static function canHold($actual, $expected)
    {
        if ($actual === $expected) {
            return true;
        }
        if (strpos($expected, 'enum(') === 0) {
            return self::enumAccepts($actual, $expected);
        }
        if (strpos($expected, 'decimal(') === 0 && strpos($actual, 'decimal(') === 0) {
            list($actualDigits, $actualScale) = self::decimalSize($actual);
            list($expectedDigits, $expectedScale) = self::decimalSize($expected);

            return $actualScale >= $expectedScale && $actualDigits - $actualScale >= $expectedDigits - $expectedScale;
        }
        $actualCapacity = self::capacity($actual);
        $expectedCapacity = self::capacity($expected);

        return $actualCapacity !== null && $expectedCapacity !== null
            && $actualCapacity[0] === $expectedCapacity[0]
            && $actualCapacity[1] >= $expectedCapacity[1];
    }

    private static function capacity($type)
    {
        if (preg_match('/^(?:var)?char\((\d+)\)/', $type, $match)) {
            return array('text', (int) $match[1]);
        }
        if (preg_match('/^(float|double)/', $type, $match)) {
            return self::$capacities[$match[1]];
        }

        return isset(self::$capacities[$type]) ? self::$capacities[$type] : null;
    }

    private static function enumAccepts($actual, $expected)
    {
        if (strpos($actual, 'enum(') !== 0) {
            $capacity = self::capacity($actual);

            return $capacity !== null && $capacity[0] === 'text';
        }
        preg_match_all("/'([^']*)'/", $actual, $actualValues);
        preg_match_all("/'([^']*)'/", $expected, $expectedValues);

        return !array_diff($expectedValues[1], $actualValues[1]);
    }

    private static function decimalSize($type)
    {
        preg_match('/\((\d+),\s*(\d+)\)/', $type, $match);

        return array((int) $match[1], (int) $match[2]);
    }
}
