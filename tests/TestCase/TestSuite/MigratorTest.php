<?php
declare(strict_types=1);

/**
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 *
 * Licensed under The MIT License
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright     Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 * @link          https://cakephp.org CakePHP(tm) Project
 * @license       https://www.opensource.org/licenses/mit-license.php MIT License
 */
namespace Migrations\Test\TestCase\TestSuite;

use Cake\Chronos\ChronosDate;
use Cake\Core\Configure;
use Cake\Database\Driver\Postgres;
use Cake\Database\Schema\TableSchema;
use Cake\Datasource\ConnectionManager;
use Cake\TestSuite\ConnectionHelper;
use Cake\TestSuite\TestCase;
use Migrations\Db\Adapter\UnifiedMigrationsTableStorage;
use Migrations\TestSuite\Migrator;
use PHPUnit\Framework\Attributes\Depends;
use RuntimeException;

use function Cake\Database\Expression\equals;

class MigratorTest extends TestCase
{
    /**
     * @var string
     */
    protected $restore;

    /**
     * Get the migration table name for a plugin, or for the application when null.
     *
     * @param string|null $plugin The plugin name.
     * @return string
     */
    protected function getMigratorTableName(?string $plugin = 'Migrator'): string
    {
        if (Configure::read('Migrations.legacyTables') === false) {
            return UnifiedMigrationsTableStorage::TABLE_NAME;
        }

        return $plugin === null ? 'phinxlog' : 'migrator_phinxlog';
    }

    /**
     * Build a WHERE clause for filtering by plugin in unified mode.
     *
     * @param string|null $plugin The plugin name.
     * @return array
     */
    protected function getMigratorWhereClause(?string $plugin = 'Migrator'): array
    {
        if (Configure::read('Migrations.legacyTables') !== false) {
            return [];
        }

        return $plugin === null ? ['plugin' => equals(null)] : ['plugin' => $plugin];
    }

    protected function makeInspectableMigrator(): Migrator
    {
        return new class () extends Migrator {
            /**
             * @return array<string>
             */
            public function exposedGetMigrationTables(string $connection): array
            {
                return array_values($this->getMigrationTables($connection));
            }

            /**
             * @return array<string>
             */
            public function exposedGetNonPhinxTables(string $connection, array $skip = []): array
            {
                return array_values($this->getNonPhinxTables($connection, $skip));
            }
        };
    }

    protected function createPortableTable(string $name, bool $withPlugin = false): void
    {
        $connection = ConnectionManager::get('test');
        $schema = new TableSchema($name);
        $schema
            ->addColumn('version', ['type' => 'biginteger', 'null' => false])
            ->addColumn('migration_name', ['type' => 'string', 'limit' => 100, 'null' => false])
            ->addColumn('start_time', ['type' => 'timestamp', 'default' => null, 'null' => true])
            ->addColumn('end_time', ['type' => 'timestamp', 'default' => null, 'null' => true])
            ->addColumn('breakpoint', ['type' => 'boolean', 'default' => false, 'null' => false]);

        if ($withPlugin) {
            $schema->addColumn('plugin', ['type' => 'string', 'limit' => 100, 'default' => null, 'null' => true]);
        }

        foreach ($schema->createSql($connection) as $statement) {
            $connection->execute($statement);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (isset($GLOBALS['__PHPUNIT_BOOTSTRAP'])) {
            $this->restore = $GLOBALS['__PHPUNIT_BOOTSTRAP'];
            unset($GLOBALS['__PHPUNIT_BOOTSTRAP']);
        }

        (new ConnectionHelper())->dropTables('test');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->restore) {
            $GLOBALS['__PHPUNIT_BOOTSTRAP'] = $this->restore;
            unset($this->restore);
        }

        (new ConnectionHelper())->dropTables('test');
    }

    public function testMigrateDropTruncate(): void
    {
        $migrator = new Migrator();
        $migrator->run(['plugin' => 'Migrator']);

        $connection = ConnectionManager::get('test');
        $tables = $connection->getSchemaCollection()->listTables();
        $this->assertContains('migrator', $tables);

        $migrator->run(['plugin' => 'Migrator',]);

        $tables = $connection->getSchemaCollection()->listTables();
        $this->assertContains('migrator', $tables);

        $this->assertCount(0, $connection->selectQuery()->select(['*'])->from('migrator')->execute()->fetchAll());
    }

    public function testGetMigrationTablesIncludesUnifiedLedger(): void
    {
        $this->skipIf(Configure::read('Migrations.legacyTables') !== false);

        $connection = ConnectionManager::get('test');
        $connection->execute('CREATE TABLE sample_table (id INT)');
        $this->createPortableTable('cake_migrations', true);

        $migrator = $this->makeInspectableMigrator();

        $this->assertSame(['cake_migrations'], $migrator->exposedGetMigrationTables('test'));
        $this->assertSame(['sample_table'], $migrator->exposedGetNonPhinxTables('test'));
    }

    public function testGetMigrationTablesIncludesLegacyLedger(): void
    {
        $connection = ConnectionManager::get('test');
        $connection->execute('CREATE TABLE sample_table (id INT)');
        $this->createPortableTable('app_phinxlog');

        $migrator = $this->makeInspectableMigrator();

        $this->assertSame(['app_phinxlog'], $migrator->exposedGetMigrationTables('test'));
        $this->assertSame(['sample_table'], $migrator->exposedGetNonPhinxTables('test'));
    }

    public function testMigrateDropNoTruncate(): void
    {
        $migrator = new Migrator();
        $migrator->run(['plugin' => 'Migrator'], false);

        $connection = ConnectionManager::get('test');
        $tables = $connection->getSchemaCollection()->listTables();

        $this->assertContains('migrator', $tables);
        $this->assertCount(1, $connection->selectQuery()->select(['*'])->from('migrator')->execute()->fetchAll());
    }

    public function testMigrateSkipTables(): void
    {
        $connection = ConnectionManager::get('test');

        // Create a table
        $connection->execute('CREATE TABLE skipme (name TEXT)');

        // Insert a record so that we can ensure the table was skipped.
        $connection->execute('INSERT INTO skipme (name) VALUES (:name)', ['name' => 'Ron']);

        $migrator = new Migrator();
        $migrator->run(['plugin' => 'Migrator', 'skip' => ['skip*']]);

        $tables = $connection->getSchemaCollection()->listTables();
        $this->assertContains('migrator', $tables);
        $this->assertContains('skipme', $tables);
        $this->assertCount(1, $connection->selectQuery()->select(['*'])->from('skipme')->execute()->fetchAll());
    }

    public function testRunManyDropTruncate(): void
    {
        $migrator = new Migrator();
        $migrator->runMany([
            ['plugin' => 'Migrator',],
            ['plugin' => 'Migrator', 'source' => 'Migrations2',],
        ]);

        $connection = ConnectionManager::get('test');
        $tables = $connection->getSchemaCollection()->listTables();
        $this->assertContains('migrator', $tables);
        $this->assertCount(0, $connection->selectQuery()->select(['*'])->from('migrator')->execute()->fetchAll());
        $query = $connection->selectQuery()->select(['*'])->from($this->getMigratorTableName());
        $where = $this->getMigratorWhereClause();
        if ($where) {
            $query->where($where);
        }
        $this->assertCount(2, $query->execute()->fetchAll());
    }

    public function testRunManyMultipleSkip(): void
    {
        $connection = ConnectionManager::get('test');
        $this->skipIf($connection->getDriver() instanceof Postgres);

        $migrator = new Migrator();
        // Run migrations for the first time.
        $migrator->runMany([
            ['plugin' => 'Migrator'],
            ['plugin' => 'Migrator', 'source' => 'Migrations2'],
        ]);

        // Forget one applied migration so that the next run has a reason to drop.
        $this->forgetMigration('20211001000000');

        // Run migrations the second time. Skip clauses will cause problems.
        try {
            $migrator->runMany([
                ['plugin' => 'Migrator', 'skip' => ['migrator']],
                ['plugin' => 'Migrator', 'source' => 'Migrations2', 'skip' => ['m*']],
            ]);
            $this->fail('Should fail because of table drops');
        } catch (RuntimeException $e) {
            $connection->getDriver()->disconnect();
            $this->assertStringContainsString('Could not apply migrations', $e->getMessage());
        }
    }

    #[Depends('testMigrateDropNoTruncate')]
    public function testTruncateAfterMigrations(): void
    {
        $this->testMigrateDropNoTruncate();

        $migrator = new Migrator();
        $migrator->truncate('test');

        $connection = ConnectionManager::get('test');
        $this->assertCount(0, $connection->selectQuery()->select(['*'])->from('migrator')->execute()->fetchAll());
    }

    private function setMigrationEndDateToYesterday(?string $plugin = 'Migrator'): void
    {
        $query = ConnectionManager::get('test')->updateQuery()
            ->update($this->getMigratorTableName($plugin))
            ->set('end_time', ChronosDate::yesterday(), 'timestamp');
        $where = $this->getMigratorWhereClause($plugin);
        if ($where) {
            $query->where($where);
        }
        $query->execute();
    }

    private function forgetMigration(string $version): void
    {
        $query = ConnectionManager::get('test')->deleteQuery()
            ->delete($this->getMigratorTableName())
            ->where(['version' => $version]);
        foreach ($this->getMigratorWhereClause() as $field => $value) {
            $query->where([$field => $value]);
        }
        $query->execute();
    }

    private function fetchMigrationEndDate(?string $plugin = 'Migrator'): ChronosDate
    {
        $query = ConnectionManager::get('test')->selectQuery()
            ->select('end_time')
            ->from($this->getMigratorTableName($plugin));
        $where = $this->getMigratorWhereClause($plugin);
        if ($where) {
            $query->where($where);
        }
        $endTime = $query->execute()->fetchColumn(0);

        if (!$endTime || is_bool($endTime)) {
            $this->markTestSkipped('Cannot read end_time, bailing.');
        }

        return ChronosDate::parse($endTime);
    }

    public function testSkipMigrationDroppingIfOnlyUpMigrations(): void
    {
        // Run the migrator
        $migrator = new Migrator();
        $migrator->run(['plugin' => 'Migrator']);

        // Update the end time in the migrator_phinxlog table
        $this->setMigrationEndDateToYesterday();

        // Re-run the migrator
        $migrator->run(['plugin' => 'Migrator']);

        // Ensure that the end time is unchanged, meaning that the phinx table was not dropped
        // and the migrations were not re-run
        $this->assertTrue($this->fetchMigrationEndDate()->isYesterday());
    }

    public function testSkipMigrationDroppingIfOnlyUpMigrationsWithTwoSetsOfMigrations(): void
    {
        // Run the migrator
        $migrator = new Migrator();
        $migrator->runMany([
            ['plugin' => 'Migrator',],
            ['source' => '../../Plugin/Migrator/config/Migrations2',],
        ], false);

        // Update the end time in the migrator_phinxlog table
        $this->setMigrationEndDateToYesterday();

        // Re-run the migrator
        $migrator->runMany([
            ['plugin' => 'Migrator',],
            ['source' => '../../Plugin/Migrator/config/Migrations2',],
        ], false);

        // Ensure that the end time is unchanged, meaning that the phinx table was not dropped
        // and the migrations were not re-run
        $this->assertTrue($this->fetchMigrationEndDate()->isYesterday());
    }

    public function testSkipMigrationDroppingWithTwoSourcesSharingHistory(): void
    {
        // Both sets resolve to the same migration history: same connection and
        // same plugin. Each source only sees its own files on disk, so the
        // other source's applied migrations must not be treated as missing.
        $sets = [
            ['plugin' => 'Migrator'],
            ['plugin' => 'Migrator', 'source' => 'Migrations2'],
        ];

        $migrator = new Migrator();
        $migrator->runMany($sets, false);

        $this->setMigrationEndDateToYesterday();

        $migrator->runMany($sets, false);

        // Ensure that the end time is unchanged, meaning that the tables were not
        // dropped and the migrations were not re-run.
        $this->assertTrue($this->fetchMigrationEndDate()->isYesterday());
    }

    public function testSkipMigrationDroppingWithTwoAppSourcesSharingHistory(): void
    {
        // Two application sources on the same connection: no plugin, so both
        // record into the same migration history.
        $sets = [
            ['source' => '../Plugin/Migrator/config/Migrations'],
            ['source' => '../Plugin/Migrator/config/Migrations2'],
        ];

        $migrator = new Migrator();
        $migrator->runMany($sets, false);

        $this->setMigrationEndDateToYesterday(null);

        $migrator->runMany($sets, false);

        // Ensure that the end time is unchanged, meaning that the tables were not
        // dropped and the migrations were not re-run.
        $this->assertTrue($this->fetchMigrationEndDate(null)->isYesterday());
    }

    public function testDropMigrationsIfDownMigrations(): void
    {
        // Skip for unified mode - migration history detection works differently
        $this->skipIf(Configure::read('Migrations.legacyTables') === false);

        // Run the migrator
        $migrator = new Migrator();
        $migrator->run(['plugin' => 'Migrator']);

        // Update the end time in the migrator_phinxlog table
        $this->setMigrationEndDateToYesterday();

        // Re-run the migrator with additional down migrations
        $migrator->runMany([
            ['plugin' => 'Migrator',],
            ['plugin' => 'Migrator', 'source' => 'Migrations2',],
        ], false);

        // Ensure that the end time is today, meaning that the phinx table was truncated
        // and the migration were re-run
        $this->assertTrue($this->fetchMigrationEndDate()->isToday());
    }

    public function testDropMigrationsIfMissingMigrations(): void
    {
        // Skip for unified mode - migration history detection works differently
        $this->skipIf(Configure::read('Migrations.legacyTables') === false);

        // Run the migrator
        $migrator = new Migrator();
        $migrator->runMany([
            ['plugin' => 'Migrator',],
            ['plugin' => 'Migrator', 'source' => 'Migrations2',],
        ]);

        // Update the end time in the migrator_phinxlog table
        $this->setMigrationEndDateToYesterday();

        // Re-run the migrator with missing migrations
        $migrator->runMany([
            ['plugin' => 'Migrator',],
        ], false);

        // Ensure that the end time is today, meaning that the phinx table was truncated
        // and the migration were re-run
        $this->assertTrue($this->fetchMigrationEndDate()->isToday());
    }
}
