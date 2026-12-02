<?php declare(strict_types = 1);

namespace ShipMonk\Doctrine\Migration;

use DateTimeImmutable;
use DirectoryIterator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ColumnEditor;
use Doctrine\DBAL\Schema\ComparatorConfig;
use Doctrine\DBAL\Schema\Exception\TableDoesNotExist;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use LogicException;
use Psr\EventDispatcher\EventDispatcherInterface;
use ShipMonk\Doctrine\Migration\Event\MigrationExecutionFailedEvent;
use ShipMonk\Doctrine\Migration\Event\MigrationExecutionStartedEvent;
use ShipMonk\Doctrine\Migration\Event\MigrationExecutionSucceededEvent;
use Throwable;
use function array_map;
use function count;
use function file_put_contents;
use function implode;
use function is_string;
use function ksort;
use function spl_object_id;
use function sprintf;
use function str_replace;
use function strpos;

class MigrationService
{

    private const DATETIME_FORMAT = 'Y-m-d H:i:s.u'; // string with microseconds, see initializeMigrationTable()

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private MigrationConfig $config;

    private MigrationExecutor $executor;

    private MigrationVersionProvider $versionProvider;

    private MigrationAnalyzer $migrationAnalyzer;

    private ?EventDispatcherInterface $eventDispatcher;

    private MigrationGenerator $generator;

    private ?MigrationLock $lock = null;

    public function __construct(
        EntityManagerInterface $entityManager,
        MigrationConfig $config,
        ?MigrationExecutor $executor = null,
        ?MigrationVersionProvider $versionProvider = null,
        ?MigrationAnalyzer $migrationAnalyzer = null,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?MigrationGenerator $generator = null,
    )
    {
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $this->config = $config;
        $this->executor = $executor ?? new MigrationDefaultExecutor($this->connection);
        $this->versionProvider = $versionProvider ?? new MigrationDefaultVersionProvider();
        $this->migrationAnalyzer = $migrationAnalyzer ?? new MigrationDefaultAnalyzer();
        $this->eventDispatcher = $eventDispatcher;
        $this->generator = $generator ?? new DefaultMigrationGenerator(
            $config->getTemplateFilePath(),
            $config->getTemplateIndent(),
        );
    }

    public function getConfig(): MigrationConfig
    {
        return $this->config;
    }

    private function getMigration(string $version): Migration
    {
        /** @var class-string<Migration> $fqn */
        $fqn = '\\' . $this->config->getMigrationClassNamespace() . '\\' . $this->config->getMigrationClassPrefix() . $version;
        return new $fqn();
    }

    private function getQuotedMigrationTableName(): string
    {
        return $this->connection->getDatabasePlatform()->quoteSingleIdentifier($this->config->getMigrationTableName());
    }

    public function executeMigration(
        string $version,
        MigrationPhase $phase,
    ): MigrationRun
    {
        $migration = $this->getMigration($version);

        $this->eventDispatcher?->dispatch(new MigrationExecutionStartedEvent($migration, $version, $phase));

        try {
            // mark the start outside the (optional) body transaction, so an interrupted migration stays detectable
            $startedAt = new DateTimeImmutable();
            $this->markMigrationStarted($version, $phase, $startedAt);

            $runBody = function () use ($migration, $phase): void {
                match ($phase) {
                    MigrationPhase::BEFORE => $migration->before($this->executor),
                    MigrationPhase::AFTER => $migration->after($this->executor),
                };
            };

            if ($migration instanceof TransactionalMigration) {
                $this->connection->transactional($runBody);
            } else {
                $runBody();
            }

            $finishedAt = new DateTimeImmutable();
            $this->markMigrationFinished($version, $phase, $finishedAt);

            $run = new MigrationRun($version, $phase, $startedAt, $finishedAt);

            $this->eventDispatcher?->dispatch(new MigrationExecutionSucceededEvent($migration, $version, $phase));

        } catch (Throwable $e) {
            $this->eventDispatcher?->dispatch(new MigrationExecutionFailedEvent($migration, $version, $phase, $e));
            throw $e;
        }

        return $run;
    }

    /**
     * @return array<string, string>
     *
     * @phpstan-impure
     */
    public function getPreparedVersions(): array
    {
        $migrations = [];
        $classPrefix = $this->config->getMigrationClassPrefix();

        $migrationDirIterator = new DirectoryIterator($this->config->getMigrationsDirectory());

        /** @var DirectoryIterator $existingFile */
        foreach ($migrationDirIterator as $existingFile) {
            if (
                !$existingFile->isFile()
                || $existingFile->getExtension() !== 'php'
                || strpos($existingFile->getFilename(), $classPrefix) === false
            ) {
                continue;
            }

            $version = str_replace($classPrefix, '', $existingFile->getBasename('.php'));
            $migrations[$version] = $version;
        }

        ksort($migrations);

        return $migrations;
    }

    /**
     * @return array<string, string>
     */
    public function getExecutedVersions(MigrationPhase $phase): array
    {
        /** @var list<array{version: mixed}> $result */
        $result = $this->connection->executeQuery(
            'SELECT version FROM ' . $this->getQuotedMigrationTableName() . ' WHERE phase = :phase',
            [
                'phase' => $phase->value,
            ],
        )->fetchAllAssociative();

        $versions = [];

        foreach ($result as $row) {
            $version = $row['version'];

            if (!is_string($version)) {
                throw new LogicException('Version should be a string.');
            }

            $versions[$version] = $version;
        }

        ksort($versions);

        return $versions;
    }

    /**
     * Returns migrations that were started but never finished (finished_at IS NULL), i.e. interrupted runs.
     * Such migrations may be partially applied, so the system must not silently continue.
     *
     * @return list<array{version: string, phase: string, startedAt: string}>
     */
    public function getIncompleteMigrations(): array
    {
        /** @var list<array{version: mixed, phase: mixed, started_at: mixed}> $result */
        $result = $this->connection->executeQuery(
            'SELECT version, phase, started_at FROM ' . $this->getQuotedMigrationTableName() . ' WHERE finished_at IS NULL ORDER BY started_at',
        )->fetchAllAssociative();

        $incomplete = [];

        foreach ($result as $row) {
            $version = $row['version'];
            $phase = $row['phase'];
            $startedAt = $row['started_at'];

            if (!is_string($version) || !is_string($phase) || !is_string($startedAt)) {
                throw new LogicException('Version, phase and started_at should be strings.');
            }

            $incomplete[] = ['version' => $version, 'phase' => $phase, 'startedAt' => $startedAt];
        }

        return $incomplete;
    }

    /**
     * @throws IncompleteMigrationException when there are migrations that were started but never finished
     */
    public function assertNoIncompleteMigrations(): void
    {
        $incomplete = $this->getIncompleteMigrations();

        if ($incomplete === []) {
            return;
        }

        $list = implode(', ', array_map(
            static fn (array $migration): string => sprintf(
                '%s (phase %s, started at %s)',
                $migration['version'],
                $migration['phase'],
                $migration['startedAt'],
            ),
            $incomplete,
        ));

        throw new IncompleteMigrationException($incomplete, sprintf(
            'Cannot run migrations, found %d unfinished migration(s) from a previously interrupted run: %s. '
                . 'Such migrations may be partially applied. Verify the database state manually and then either delete the '
                . 'row from the %s table to re-run the migration, or set its finished_at to mark it as completed.',
            count($incomplete),
            $list,
            $this->config->getMigrationTableName(),
        ));
    }

    /**
     * Ensures the migration table exists and uses the current schema (finished_at nullable).
     * An existing table from an older library version is upgraded in place, so a library upgrade
     * needs no extra migration:init step. A missing table is never created here: it usually means
     * a wrong database, and running every migration from scratch there would be harmful.
     *
     * @phpstan-impure
     * @throws MigrationTableNotInitializedException
     */
    public function ensureMigrationTableUpToDate(): MigrationTableState
    {
        $migrationTableName = $this->config->getMigrationTableName();
        $table = $this->findMigrationTable();

        if ($table === null) {
            throw new MigrationTableNotInitializedException($migrationTableName, sprintf(
                'Migration table "%s" does not exist. Run the migration:init command before running migrations.',
                $migrationTableName,
            ));
        }

        return $this->upgradeMigrationTable($table);
    }

    /**
     * Introspects the migration table directly instead of asking for the list of tables, since applications
     * commonly hide the migration table from schema listings (Doctrine's schema_filter) to keep it out of diffs.
     */
    private function findMigrationTable(): ?Table
    {
        try {
            return $this->connection->createSchemaManager()->introspectTable($this->config->getMigrationTableName());
        } catch (TableDoesNotExist $e) {
            return null;
        }
    }

    public function markMigrationExecuted(MigrationRun $run): void
    {
        $this->connection->insert($this->config->getMigrationTableName(), [
            'version' => $run->getVersion(),
            'phase' => $run->getPhase()->value,
            'started_at' => $run->getStartedAt()->format(self::DATETIME_FORMAT),
            'finished_at' => $run->getFinishedAt()->format(self::DATETIME_FORMAT),
        ]);
    }

    private function markMigrationStarted(
        string $version,
        MigrationPhase $phase,
        DateTimeImmutable $startedAt,
    ): void
    {
        $this->connection->insert($this->config->getMigrationTableName(), [
            'version' => $version,
            'phase' => $phase->value,
            'started_at' => $startedAt->format(self::DATETIME_FORMAT),
            'finished_at' => null,
        ]);
    }

    private function markMigrationFinished(
        string $version,
        MigrationPhase $phase,
        DateTimeImmutable $finishedAt,
    ): void
    {
        $this->connection->update(
            $this->config->getMigrationTableName(),
            ['finished_at' => $finishedAt->format(self::DATETIME_FORMAT)],
            ['version' => $version, 'phase' => $phase->value],
        );
    }

    public function acquireLock(): void
    {
        $this->getLock()->acquire();
    }

    public function releaseLock(): void
    {
        $this->getLock()->release();
    }

    private function getLock(): MigrationLock
    {
        return $this->lock ??= new MigrationLock(
            $this->connection,
            $this->config->getMigrationTableName(),
            $this->config->getLockTimeoutSeconds(),
        );
    }

    /**
     * Creates the migration table when missing, or idempotently upgrades it when present. Safe to run repeatedly.
     *
     * @phpstan-impure
     */
    public function initializeMigrationTable(): MigrationTableState
    {
        $migrationTableName = $this->config->getMigrationTableName();
        $existingTable = $this->findMigrationTable();

        if ($existingTable !== null) {
            return $this->upgradeMigrationTable($existingTable);
        }

        $table = Table::editor()
            ->setUnquotedName($migrationTableName)
            ->setColumns(
                $this->createStringColumn('version', 20),
                $this->createStringColumn('phase', 10),
                $this->createStringColumn('started_at', 30), // string to support microseconds
                $this->createStringColumn('finished_at', 30, notNull: false), // nullable: NULL marks an unfinished (interrupted) migration
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()
                    ->setUnquotedColumnNames('version', 'phase')
                    ->create(),
            )
            ->create();

        foreach ($this->connection->getDatabasePlatform()->getCreateTableSQL($table) as $sql) {
            $this->connection->executeStatement($sql);
        }

        return MigrationTableState::Created;
    }

    /**
     * @param non-empty-string $name
     */
    private function createStringColumn(
        string $name,
        int $length,
        bool $notNull = true,
    ): Column
    {
        return Column::editor()
            ->setUnquotedName($name)
            ->setTypeName(Types::STRING)
            ->setLength($length)
            ->setNotNull($notNull)
            ->create();
    }

    /**
     * Idempotently makes finished_at nullable on an already existing migration table (upgrade from < 0.8).
     * Only this single column is touched, so no unrelated schema differences can be applied.
     */
    private function upgradeMigrationTable(
        Table $currentTable,
    ): MigrationTableState
    {
        $migrationTableName = $this->config->getMigrationTableName();

        if (!$currentTable->hasColumn('finished_at')) {
            throw new MigrationTableNotInitializedException($migrationTableName, sprintf(
                'Migration table "%s" has no finished_at column. Check that it is a migration table of this library.',
                $migrationTableName,
            ));
        }

        if (!$currentTable->getColumn('finished_at')->getNotnull()) {
            return MigrationTableState::AlreadyUpToDate;
        }

        $schemaManager = $this->connection->createSchemaManager();

        $desiredTable = $currentTable->edit()
            ->modifyColumnByUnquotedName('finished_at', static function (ColumnEditor $editor): void {
                $editor->setNotNull(false);
            })
            ->create();

        $comparatorConfig = (new ComparatorConfig())->withReportModifiedIndexes(false);
        $tableDiff = $schemaManager->createComparator($comparatorConfig)->compareTables($currentTable, $desiredTable);

        if ($tableDiff->isEmpty()) {
            return MigrationTableState::AlreadyUpToDate;
        }

        $schemaManager->alterTable($tableDiff);

        return MigrationTableState::Upgraded;
    }

    /**
     * @return list<string>
     */
    public function generateDiffSqls(): array
    {
        $schemaTool = new SchemaTool($this->entityManager);
        $platform = $this->entityManager->getConnection()->getDatabasePlatform();
        $classMetadata = $this->entityManager->getMetadataFactory()->getAllMetadata();

        $schemaManager = $this->entityManager->getConnection()->createSchemaManager();

        $fromSchema = $schemaManager->introspectSchema();
        $toSchema = $schemaTool->getSchemaFromMetadata($classMetadata);

        $toSchema = $this->replaceExcludedTables($fromSchema, $toSchema);

        $comparatorConfig = (new ComparatorConfig())->withReportModifiedIndexes(false);
        $schemaComparator = $schemaManager->createComparator($comparatorConfig);
        $schemaDiff = $schemaComparator->compareSchemas($fromSchema, $toSchema);

        return $platform->getAlterSchemaSQL($schemaDiff);
    }

    /**
     * Copies the excluded tables from the introspected schema to the target schema, so the diff ignores them.
     * Do not rebuild the introspected schema with SchemaEditor: the rebuild loses its list of namespaces.
     * The comparator then generates CREATE SCHEMA for an existing schema that has no tables.
     */
    private function replaceExcludedTables(
        Schema $fromSchema,
        Schema $toSchema,
    ): Schema
    {
        $editor = $toSchema->edit();

        foreach ($this->findExcludedTables($toSchema) as $table) {
            $editor->dropTable($table->getObjectName());
        }

        foreach ($this->findExcludedTables($fromSchema) as $table) {
            $editor->addTable($table);
        }

        return $editor->create();
    }

    /**
     * @return array<int, Table> each table once, also when the config lists a table twice (e.g. the migration table)
     */
    private function findExcludedTables(Schema $schema): array
    {
        $tables = [];

        foreach ($this->config->getExcludedTables() as $tableName) {
            if ($schema->hasTable($tableName)) {
                $table = $schema->getTable($tableName);
                $tables[spl_object_id($table)] = $table;
            }
        }

        return $tables;
    }

    /**
     * @param list<string> $sqls
     */
    public function generateMigrationFile(array $sqls): MigrationFile
    {
        $statements = $this->migrationAnalyzer->analyze($sqls);
        $version = $this->versionProvider->getNextVersion();

        $className = $this->config->getMigrationClassPrefix() . $version;
        $namespace = $this->config->getMigrationClassNamespace();
        $content = $this->generator->generate($className, $namespace, $statements);

        $filePath = $this->config->getMigrationsDirectory() . '/' . $className . '.php';
        $migrationFile = new MigrationFile($filePath, $version, $content);

        $saved = file_put_contents($migrationFile->filePath, $migrationFile->content);

        if ($saved === false) {
            throw new LogicException("Unable to write new migration to {$migrationFile->filePath}");
        }

        return $migrationFile;
    }

}
