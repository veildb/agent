<?php

declare(strict_types=1);

namespace DbManager\CoreBundle\Service;

use App\Service\AppConfig;
use Symfony\Component\HttpKernel\Log\Logger;
use DbManager\CoreBundle\DataProcessor\DataProcessorFactoryInterface;
use DbManager\CoreBundle\Interfaces\DbDataManagerInterface;
use DbManager\CoreBundle\DataProcessor\DataProcessorInterface;
use DbManager\CoreBundle\Interfaces\EngineInterface;
use DbManager\CoreBundle\Interfaces\ErrorInterface;
use DbManager\CoreBundle\Enums\ErrorSeverityEnum;
use DbManager\CoreBundle\Service\Processor\Faker;
use Exception;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;

/**
 * AbstractEngineProcessor Class
 */
abstract class AbstractEngineProcessor implements EngineInterface
{
    /**
     * @var array
     */
    protected array $generated = [];

    /**
     * @var string
     */
    protected string $currentTable = '';

    /**
     * @var Connection
     */
    protected Connection $connection;

    /**
     * @var DataProcessorInterface
     */
    protected DataProcessorInterface $dataProcessor;

    /**
     * @var ErrorInterface[]
     */
    protected array $errors = [];

    private Logger $logger;

    /**
     * @param AppConfig $appConfig
     * @param DataProcessorFactoryInterface $dataProcessorFactory
     * @param Faker $faker
     */
    public function __construct(
        protected readonly AppConfig $appConfig,
        protected readonly DataProcessorFactoryInterface $dataProcessorFactory,
        protected readonly Faker $faker
    ) {
        $this->logger = new Logger($this->appConfig->getLogLevel()->value);
    }

    /**
     * @return ErrorInterface[]
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * @param string $message
     * @param int $severity
     * @return void
     */
    public function addError(string $message, int $severity = ErrorSeverityEnum::WARNING->value): void
    {
        $error = new DbDataManager\Error($message, $severity);
        $this->errors[] = $error;
    }

    /**
     * @inheritdoc
     */
    public function getDbStructure(DbDataManagerInterface $dbDataManager): array
    {
        $dbSchema = [];
        $connection = $this->getDbConnection($dbDataManager);

        // Warning: don't use getDoctrineSchemaManager cause it creates issues with symfony / doctrine databases
        $schemaBuilder = $connection->getSchemaBuilder();

        $tables = $schemaBuilder->getTables();
        foreach ($tables as $table) {
            $fkByColumn = [];
            foreach ($schemaBuilder->getForeignKeys($table['name']) as $fk) {
                foreach ($fk['columns'] as $i => $col) {
                    $fkByColumn[$col] = [
                        'foreign_table'  => $fk['foreign_table'],
                        'foreign_column' => $fk['foreign_columns'][$i] ?? $fk['foreign_columns'][0],
                    ];
                }
            }

            $primaryColumns = [];
            foreach ($schemaBuilder->getIndexes($table['name']) as $index) {
                if ($index['primary']) {
                    $primaryColumns = array_flip($index['columns']);
                    break;
                }
            }

            $columns = $schemaBuilder->getColumns($table['name']);
            foreach ($columns as $column) {
                $columnData = [
                    'type' => $column['type_name'],
                    'name' => $column['name']
                ];
                if (isset($primaryColumns[$column['name']])) {
                    $columnData['primary_key'] = true;
                }
                if (isset($fkByColumn[$column['name']])) {
                    $columnData['foreign_key'] = $fkByColumn[$column['name']];
                }
                if ($column['nullable'] ?? false) {
                    $columnData['nullable'] = true;
                }
                $dbSchema[$table['name']][$column['name']] = $columnData;
            }
        }

        return [
            'db_schema' => $dbSchema
        ];
    }

    /**
     * Get DB Connection
     *
     * @param DbDataManagerInterface $dbDataManager
     * @return Connection
     * @throws Exception
     */
    protected function getDbConnection(DbDataManagerInterface $dbDataManager): Connection
    {
        $capsule = new Manager();
        $driverEngine = $this->getDriverEngine($dbDataManager);
        $capsule->addConnection([
            'driver'    => ($driverEngine == 'mariadb') ? 'mysql' : $driverEngine,
            'host'      => $this->appConfig->getDbEngineConfig('database_host', $driverEngine),
            'port'      => $this->appConfig->getDbEngineConfig('database_port', $driverEngine),
            'database'  => $dbDataManager->getName(),
            'username'  => $this->appConfig->getDbEngineConfig('database_user', $driverEngine),
            'password'  => $this->appConfig->getPassword($driverEngine),
        ]);

        return $capsule->getConnection();
    }

    protected function getDriverEngine(DbDataManagerInterface $dbDataManager): string
    {
        return static::DRIVER_ENGINE;
    }

    /**
     * Processing method
     *
     * @param string      $table
     * @param array       $rule
     * @param string|null $column
     *
     * @return void
     */
    protected function processMethod(string $table, array $rule, string $column = null): void
    {
        $this->currentTable = $table;
        try {
            $this->validateRule($rule, $column);

            switch ($rule['method']) {
                case 'truncate':
                    $this->truncate($rule, $column);
                    break;
                case 'update':
                    $this->update($rule, $column);
                    break;
                case 'fake':
                    $this->fake($table, $rule, $column);
                    break;
            }
        } catch (Exception $exception) {
            $this->logger->error($exception->getMessage());
            $this->addError($exception->getMessage(), ErrorSeverityEnum::ERROR->value);
        }
    }

    /**
     * @param array $rule
     * @return array
     */
    protected function getRuleOptions(array $rule): array
    {
        return $rule['options'] ?? [];
    }

    /**
     * Validate passed rule
     *
     * @param array       $rule
     * @param string|null $column
     *
     * @return void
     *
     * @throws Exception
     */
    protected function validateRule(array $rule, ?string $column = null): void
    {
        if (!isset($rule['method'])) {
            throw new Exception('The method is required');
        }

        if ($rule['method'] === 'update' || $rule['method'] === 'fake') {
            if (!$column) {
                throw new Exception('For method Update column is required');
            }

            /*if (!isset($rule['where'])) {
                throw new Exception('For method Update condition is required');
            }*/

            if (!key_exists('value', $rule)) {
                throw new Exception('For method Update value is required');
            }
        }
    }

    /**
     * TODO: remove this method when "unique" option will be added on service side
     *
     * @param string $fakeMethod
     * @return bool
     */
    protected function isUniqueMethod(string $fakeMethod): bool
    {
        return in_array($fakeMethod, ['email', 'safeEmail']);
    }

    /**
     * Generate and insert synthetic rows into a table.
     *
     * Rule columns are filled with fake/update values. FK columns are filled with random existing
     * parent keys. Auto-generated PK columns are skipped. Failures are reported via addError so the
     * remaining tables still run.
     *
     * @param string $table
     * @param array  $rule  Must contain: columns (array), rowCount (int). Optional: order (int).
     *
     * @return void
     */
    protected function syntheticData(string $table, array $rule): void
    {
        $this->logDebug("Start synthetic_data: {$table}");
        $this->currentTable = $table;

        try {
            $rows = $this->buildSyntheticRows($table, $rule);
            if ($rows === null) {
                return;
            }

            $this->connection->transaction(function () use ($table, $rows) {
                foreach (array_chunk($rows, 1000) as $chunk) {
                    $this->connection->table($table)->insert($chunk);
                }
            });

            $this->logDebug(sprintf("Finish synthetic_data: %s (%d rows)", $table, count($rows)));
        } catch (\Throwable $exception) {
            $this->logger->error($exception->getMessage());
            $this->addError(
                sprintf('Synthetic data for table "%s" failed: %s', $table, $exception->getMessage()),
                ErrorSeverityEnum::ERROR->value
            );
        }
    }

    /**
     * @return array|null Rows to insert, or null when the table must be skipped (error already added).
     */
    private function buildSyntheticRows(string $table, array $rule): ?array
    {
        $rowCount = (int)($rule['rowCount'] ?? 0);
        if ($rowCount < 1) {
            return $this->skipSyntheticTable($table, 'row count is not set');
        }

        $columnRules = [];
        foreach ($rule['columns'] ?? [] as $colRule) {
            if (!empty($colRule['method'])) {
                $columnRules[$colRule['name']] = $colRule;
            }
        }

        $schemaBuilder = $this->connection->getSchemaBuilder();

        $columnsMeta = [];
        foreach ($schemaBuilder->getColumns($table) as $column) {
            $columnsMeta[$column['name']] = $column;
        }

        $fkColumns = [];
        foreach ($schemaBuilder->getForeignKeys($table) as $fk) {
            foreach ($fk['columns'] as $i => $col) {
                $fkColumns[$col] = [
                    'foreign_table'  => $fk['foreign_table'],
                    'foreign_column' => $fk['foreign_columns'][$i] ?? $fk['foreign_columns'][0],
                ];
            }
        }

        $pkColumns = [];
        foreach ($schemaBuilder->getIndexes($table) as $index) {
            if ($index['primary']) {
                $pkColumns = $index['columns'];
                break;
            }
        }

        // FK columns (including FK parts of a composite PK) get random existing parent keys.
        $fkValues = [];
        foreach ($fkColumns as $col => $fk) {
            if (isset($columnRules[$col])) {
                continue;
            }
            $ids = $this->connection->table($fk['foreign_table'])->pluck($fk['foreign_column'])->toArray();
            if (empty($ids) && !($columnsMeta[$col]['nullable'] ?? false)) {
                return $this->skipSyntheticTable(
                    $table,
                    sprintf('referenced table "%s" has no rows to use for "%s"', $fk['foreign_table'], $col)
                );
            }
            $fkValues[$col] = $ids;
        }

        $uuidPkColumns = [];
        foreach ($pkColumns as $col) {
            if (isset($columnRules[$col]) || isset($fkValues[$col])) {
                continue;
            }
            if ($this->isAutoGeneratedColumn($table, $columnsMeta[$col] ?? [])) {
                continue;
            }
            if (($columnsMeta[$col]['type_name'] ?? '') === 'uuid') {
                $uuidPkColumns[] = $col;
                continue;
            }
            return $this->skipSyntheticTable(
                $table,
                sprintf('primary key "%s" is not auto-generated and has no value source', $col)
            );
        }

        $missingRequired = [];
        foreach ($columnsMeta as $name => $meta) {
            $covered = isset($columnRules[$name])
                || isset($fkValues[$name])
                || in_array($name, $pkColumns, true)
                || ($meta['nullable'] ?? false)
                || $this->isAutoGeneratedColumn($table, $meta);
            if (!$covered) {
                $missingRequired[] = $name;
            }
        }
        if ($missingRequired) {
            return $this->skipSyntheticTable(
                $table,
                sprintf('required columns have no rule: %s', implode(', ', $missingRequired))
            );
        }

        $generated = [];
        foreach ($columnRules as $name => $colRule) {
            $generated[$name] = $this->generateSyntheticColumnValues($table, $name, $colRule, $rowCount);
        }

        // Random FK picks can repeat a composite PK; drop duplicates instead of failing the insert.
        $pkFromFks = $pkColumns && !array_diff($pkColumns, array_keys($fkValues));
        $seenKeys  = [];

        $rows = [];
        for ($i = 0; $i < $rowCount; $i++) {
            $rowData = [];
            foreach ($generated as $name => $values) {
                $rowData[$name] = $values[$i];
            }
            foreach ($fkValues as $col => $ids) {
                $rowData[$col] = $ids ? $ids[array_rand($ids)] : null;
            }
            foreach ($uuidPkColumns as $col) {
                $rowData[$col] = $this->faker->generateFake('uuid', []);
            }

            if ($pkFromFks) {
                $key = implode("\0", array_map(fn($col) => (string)$rowData[$col], $pkColumns));
                if (isset($seenKeys[$key])) {
                    continue;
                }
                $seenKeys[$key] = true;
            }

            $rows[] = $rowData;
        }

        if (count($rows) < $rowCount) {
            $this->addError(sprintf(
                'Synthetic data for table "%s": generated %d of %d rows, not enough unique key combinations',
                $table,
                count($rows),
                $rowCount
            ));
        }

        return $rows;
    }

    /**
     * @return array<int, mixed> One value per row.
     */
    private function generateSyntheticColumnValues(string $table, string $column, array $colRule, int $count): array
    {
        $value = $colRule['value'] ?? null;

        if ($colRule['method'] === 'fake') {
            return $this->generateSyntheticFakeValues($table, $column, (string)$value, $colRule['options'] ?? [], $count);
        }

        if ($value === null) {
            return array_fill(0, $count, null);
        }

        $columnType = $this->getColumnType($table, $column);
        $values = [];
        for ($i = 0; $i < $count; $i++) {
            $values[] = $this->interpolateValue((string)$value, $columnType);
        }

        return $values;
    }

    /**
     * Engines override this for column types that need a special literal (e.g. PostgreSQL arrays).
     *
     * @return string[]
     */
    protected function generateSyntheticFakeValues(
        string $table,
        string $column,
        string $method,
        array $options,
        int $count
    ): array {
        return $this->faker->generateFakeCollection(
            $method,
            $options,
            $count,
            $this->isUniqueMethod($method),
            $this->getColumnMaxLength($table, $column),
            $this->getColumnType($table, $column)
        );
    }

    /**
     * @param array $columnMeta Column definition from the schema builder.
     */
    protected function isAutoGeneratedColumn(string $table, array $columnMeta): bool
    {
        return ($columnMeta['auto_increment'] ?? false) || ($columnMeta['default'] ?? null) !== null;
    }

    private function skipSyntheticTable(string $table, string $reason): null
    {
        $this->addError(
            sprintf('Synthetic data for table "%s" skipped: %s', $table, $reason),
            ErrorSeverityEnum::ERROR->value
        );

        return null;
    }

    abstract protected function getColumnMaxLength(string $table, string $column): ?int;

    abstract protected function getColumnType(string $table, string $column): ?string;

    /**
     * Replace {faker.method} and {faker.method(arg1,arg2)} placeholders in a value string.
     *
     * @param string      $value
     * @param string|null $columnType  Used to format date-returning fakers correctly.
     * @return string
     */
    protected function interpolateValue(string $value, ?string $columnType = null): string
    {
        if (!str_contains($value, '{faker.')) {
            return $value;
        }

        return preg_replace_callback(
            '/\{faker\.(\w+)(?:\(([^)]*)\))?\}/',
            function (array $matches) use ($columnType): string {
                $method  = $matches[1];
                $argsStr = $matches[2] ?? '';
                $args    = $argsStr !== '' ? explode(',', $argsStr) : [];
                $result  = $this->faker->generateFake($method, $args, null, $columnType);
                return str_replace(["\r\n", "\r", "\n"], ' ', $result);
            },
            $value
        );
    }

    /**
     * @param string $message
     * @return void
     * @throws Exception
     */
    protected function logDebug(string $message): void
    {
        $this->logger->log('debug', $message);
    }
}
