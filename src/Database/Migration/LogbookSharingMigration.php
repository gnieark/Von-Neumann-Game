<?php

declare(strict_types=1);

namespace VonNeumannGame\Database\Migration;

use PDO;
use VonNeumannGame\Database\SchemaInitializer;

final class LogbookSharingMigration
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return list<string> DDL required at the start of this run. */
    public function run(bool $apply): array
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!in_array($driver, ['sqlite', 'mysql'], true) || $this->pdo->inTransaction()) {
            throw new \LogicException('Logbook migration requires a dedicated SQLite or MariaDB connection.');
        }

        $schema = new SchemaInitializer($driver);
        $mysql = $driver === 'mysql';
        $statements = [];
        foreach ($schema->logbookSharingColumns() as $table => $definitions) {
            $rows = $this->pdo->query($mysql ? "SHOW COLUMNS FROM $table" : "PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) {
                throw new \RuntimeException("Missing table: $table");
            }
            $columns = array_column($rows, null, $mysql ? 'Field' : 'name');
            foreach ($definitions as $name => $definition) {
                if (!isset($columns[$name])) {
                    $statements[] = "ALTER TABLE $table ADD COLUMN $name $definition";
                    continue;
                }
                $column = $columns[$name];
                $notNull = $mysql ? $column['Null'] === 'NO' : (bool) $column['notnull'];
                $default = $column[$mysql ? 'Default' : 'dflt_value'];
                if (!$notNull || $default === null || !str_ends_with($definition, " DEFAULT $default")) {
                    throw new \RuntimeException("Unexpected definition for $table.$name");
                }
            }
        }

        $index = SchemaInitializer::LOGBOOK_PUBLIC_INDEX;
        $rows = $this->pdo->query($mysql
            ? "SHOW INDEX FROM probe_logbook_pages WHERE Key_name = '$index'"
            : "PRAGMA index_info($index)")->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            $statements[] = $schema->logbookPublicIndexStatement();
        } elseif (array_column($rows, $mysql ? 'Column_name' : 'name') !== SchemaInitializer::LOGBOOK_PUBLIC_ORDER) {
            throw new \RuntimeException("Unexpected columns for $index");
        }

        // MariaDB commits each DDL separately. Defaults initialize only missing columns.
        if ($apply) {
            foreach ($statements as $statement) {
                $this->pdo->exec($statement);
            }
        }
        return $statements;
    }
}
