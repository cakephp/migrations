<?php
declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Migrations\Migration;

use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use DateTime;
use Exception;
use InvalidArgumentException;
use Migrations\Config\ConfigInterface;
use Migrations\MigrationInterface;
use Migrations\SeedInterface;
use Migrations\Util\Util;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

class Manager
{
    public const BREAKPOINT_TOGGLE = 1;

    public const BREAKPOINT_SET = 2;

    public const BREAKPOINT_UNSET = 3;

    protected ConfigInterface $config;

    protected ConsoleIo $io;

    protected ?Environment $environment = null;

    /**
     * @var \Migrations\MigrationInterface[]|null
     */
    protected ?array $migrations = null;

    /**
     * Migration file paths indexed by version and sorted in ascending order.
     *
     * @var array<int, string>|null
     */
    protected ?array $migrationPaths = null;

    /**
     * Migrations that have been loaded from their files, indexed by version.
     *
     * @var array<int, \Migrations\MigrationInterface>
     */
    protected array $loadedMigrations = [];

    /**
     * @var \Migrations\SeedInterface[]|null
     */
    protected ?array $seeds = null;

    protected ContainerInterface $container;

    /**
     * @param \Migrations\Config\ConfigInterface $config Configuration Object
     * @param \Cake\Console\ConsoleIo $io Console input/output
     */
    public function __construct(ConfigInterface $config, ConsoleIo $io)
    {
        $this->setConfig($config);
        $this->setIo($io);
    }

    /**
     * Prints the specified environment's migration status.
     *
     * @param string|null $format format to print status in (either text, json, or null)
     * @throws \RuntimeException
     * @return array array indicating if there are any missing or down migrations
     */
    public function printStatus(?string $format = null): array
    {
        $migrations = [];
        $isJson = $format === 'json';
        $defaultVersions = $this->getMigrationVersions();
        if ($defaultVersions) {
            $env = $this->getEnvironment();
            $versions = $env->getVersionLog();

            foreach ($defaultVersions as $version) {
                if (array_key_exists($version, $versions)) {
                    $status = 'up';
                    unset($versions[$version]);
                } else {
                    $status = 'down';
                }

                $migrations[$version] = [
                    'status' => $status,
                    'id' => $version,
                    'name' => $this->getMigrationName($version),
                ];
            }

            foreach ($versions as $missing) {
                $version = $missing['version'];
                $migrationParams = [
                    'status' => 'up',
                    'id' => $version,
                    'name' => $missing['migration_name'],
                ];

                if (!$isJson) {
                    $migrationParams = [
                        'missing' => true,
                    ] + $migrationParams;
                }

                $migrations[$version] = $migrationParams;
            }
        }

        ksort($migrations);

        return array_values($migrations);
    }

    /**
     * Migrate to the version of the database on a given date.
     *
     * @param \DateTime $dateTime Date to migrate to
     * @param bool $fake flag that if true, we just record running the migration, but not actually do the
     *                               migration
     * @return void
     */
    public function migrateToDateTime(DateTime $dateTime, bool $fake = false): void
    {
        $versions = $this->getMigrationVersions();
        $dateString = $dateTime->format('Ymdhis');
        $versionToMigrate = null;
        foreach ($versions as $version) {
            if ($dateString > $version) {
                $versionToMigrate = $version;
            }
        }

        $io = $this->getIo();
        if ($versionToMigrate === null) {
            $io->out('No migrations to run');

            return;
        }

        $io->out('Migrating to version ' . $versionToMigrate);
        $this->migrate($versionToMigrate, $fake);
    }

    /**
     * @inheritDoc
     */
    public function rollbackToDateTime(DateTime $dateTime, bool $force = false): void
    {
        $env = $this->getEnvironment();
        $versions = $env->getVersions();
        $dateString = $dateTime->format('Ymdhis');
        sort($versions);
        $versions = array_reverse($versions);

        if (!$versions || $dateString > $versions[0]) {
            $this->getIo()->out('No migrations to rollback');

            return;
        }

        if ($dateString < end($versions)) {
            $this->getIo()->out('Rolling back all migrations');
            $this->rollback(0);

            return;
        }

        $index = 0;
        foreach ($versions as $index => $version) {
            if ($dateString > $version) {
                break;
            }
        }

        $versionToRollback = $versions[$index];

        $this->getIo()->out('Rolling back to version ' . $versionToRollback);
        $this->rollback($versionToRollback, $force);
    }

    /**
     * Checks if the migration with version number $version as already been mark migrated
     *
     * @param int $version Version number of the migration to check
     * @return bool
     */
    public function isMigrated(int $version): bool
    {
        $adapter = $this->getEnvironment()->getAdapter();
        /** @var array<int, mixed> $versions */
        $versions = array_flip($adapter->getVersions());

        return isset($versions[$version]);
    }

    /**
     * Check if a seed has been executed.
     *
     * @param \Migrations\SeedInterface $seed Seed to check
     * @return bool
     */
    public function isSeedExecuted(SeedInterface $seed): bool
    {
        $adapter = $this->getEnvironment()->getAdapter();

        // Ensure seed schema table exists
        if (!$adapter->hasTable($adapter->getSeedSchemaTableName())) {
            return false;
        }

        $seedLog = $adapter->getSeedLog();

        $plugin = Util::getSeedPlugin($seed);
        $seedName = $seed->getName();

        foreach ($seedLog as $entry) {
            if ($entry['seed_name'] === $seedName && Util::matchesSeedPlugin($entry['plugin'], $plugin)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get dependencies of a seed that have not been executed yet.
     *
     * @param \Migrations\SeedInterface $seed Seed to check dependencies for
     * @return array<\Migrations\SeedInterface>
     */
    public function getSeedDependenciesNotExecuted(SeedInterface $seed): array
    {
        $dependencies = $seed->getDependencies();
        if (!$dependencies) {
            return [];
        }

        $seeds = $this->getSeeds();
        $notExecuted = [];

        foreach ($dependencies as $depName) {
            $normalizedName = $this->normalizeSeedName($depName, $seeds);
            if ($normalizedName !== null && isset($seeds[$normalizedName])) {
                $depSeed = $seeds[$normalizedName];
                if (!$this->isSeedExecuted($depSeed)) {
                    $notExecuted[] = $depSeed;
                }
            }
        }

        return $notExecuted;
    }

    /**
     * Marks migration with version number $version migrated
     *
     * @param int $version Version number of the migration to check
     * @param string $path Path where the migration file is located
     * @return bool True if success
     */
    public function markMigrated(int $version, string $path): bool
    {
        $adapter = $this->getEnvironment()->getAdapter();

        $migrationFile = glob($path . DS . $version . '*');

        if (!$migrationFile) {
            throw new RuntimeException(
                sprintf('A migration file matching version number `%s` could not be found', $version),
            );
        }

        $migrationFile = $migrationFile[0];
        $className = $this->getMigrationClassName($migrationFile);

        // For anonymous classes, we need to use require instead of require_once
        $migrationInstance = null;
        if (!class_exists($className)) {
            $migrationInstance = require $migrationFile;
        } else {
            require_once $migrationFile;
        }

        // Check if the file returns an anonymous class instance
        if ($migrationInstance instanceof MigrationInterface) {
            $migration = $migrationInstance;
            $migration->setVersion($version);
        } elseif (class_exists($className)) {
            $migration = new $className($version);
        } else {
            throw new RuntimeException(
                sprintf('Could not find class `%s` in file `%s` and file did not return a migration instance', $className, $migrationFile),
            );
        }

        /** @var \Migrations\MigrationInterface $migration */
        $config = $this->getConfig();
        $migration->setConfig($config);

        $time = date('Y-m-d H:i:s', time());

        $adapter->migrated($migration, 'up', $time, $time);

        return true;
    }

    /**
     * Resolves a migration class name based on $path
     *
     * @param string $path Path to the migration file of which we want the class name
     * @return string Migration class name
     * @phpstan-return class-string<\Migrations\MigrationInterface>
     */
    protected function getMigrationClassName(string $path): string
    {
        $class = (string)preg_replace('/^\d+_/', '', basename($path));
        $class = str_replace('_', ' ', $class);
        $class = ucwords($class);
        $class = str_replace(' ', '', $class);

        $dotPos = strpos($class, '.');
        if ($dotPos !== false) {
            /** @var class-string<\Migrations\MigrationInterface> $name */
            $name = substr($class, 0, $dotPos);

            return $name;
        }

        /** @var class-string<\Migrations\MigrationInterface> $class */
        return $class;
    }

    /**
     * Decides which versions it should mark as migrated
     *
     * @param \Cake\Console\Arguments $args Console arguments will be extracted
     *   to determine which versions to be marked as migrated
     * @return array<int> Array of versions that should be marked as migrated
     * @throws \InvalidArgumentException If the `--exclude` or `--only` options are used without `--target`
     * or version not found
     */
    public function getVersionsToMark(Arguments $args): array
    {
        $versions = $this->getMigrationVersions();

        $versionArg = null;
        if ($args->hasArgument('version')) {
            $versionArg = $args->getArgument('version');
        }
        $targetArg = $args->getOption('target');
        $hasAllVersion = in_array($versionArg, ['all', '*'], true);
        if ((!$versionArg && !$targetArg) || $hasAllVersion) {
            return $versions;
        }

        $version = (int)$targetArg ?: (int)$versionArg;

        if ($args->getOption('only') || $versionArg) {
            if (!in_array($version, $versions)) {
                throw new InvalidArgumentException(sprintf('Migration `%d` was not found !', $version));
            }

            return [$version];
        }

        $lengthIncrease = $args->getOption('exclude') ? 0 : 1;
        $index = array_search($version, $versions, true);

        if ($index === false) {
            throw new InvalidArgumentException(sprintf('Migration `%d` was not found !', $version));
        }

        return array_slice($versions, 0, $index + $lengthIncrease);
    }

    /**
     * Mark all migrations in $versions array found in $path as migrated
     *
     * It will start a transaction and rollback in case one of the operation raises an exception
     *
     * @param string $path Path where to look for migrations
     * @param array<int> $versions Versions which should be marked
     * @return list<string> Output from the operation
     */
    public function markVersionsAsMigrated(string $path, array $versions): array
    {
        $adapter = $this->getEnvironment()->getAdapter();
        $out = [];

        if (!$versions) {
            $out[] = '<info>No migrations were found. Nothing to mark as migrated.</info>';

            return $out;
        }

        $adapter->beginTransaction();
        foreach ($versions as $version) {
            if ($this->isMigrated($version)) {
                $out[] = sprintf('<info>Skipping migration `%s` (already migrated).</info>', $version);
                continue;
            }

            try {
                $this->markMigrated($version, $path);
                $out[] = sprintf('<info>Migration `%s` successfully marked migrated !</info>', $version);
            } catch (Exception $e) {
                $adapter->rollbackTransaction();
                $out[] = sprintf(
                    '<error>An error occurred while marking migration `%s` as migrated : %s</error>',
                    $version,
                    $e->getMessage(),
                );
                $out[] = '<error>All marked migrations during this process were unmarked.</error>';

                return $out;
            }
        }
        $adapter->commitTransaction();

        return $out;
    }

    /**
     * Migrate an environment to the specified version or by count of migrations.
     *
     * @param int|null $version version to migrate to
     * @param bool $fake flag that if true, we just record running the migration, but not actually do the migration
     * @param int|null $count Number of migrations to run, all migrations will be run if not set and no version is given.
     * @return void
     */
    public function migrate(?int $version = null, bool $fake = false, ?int $count = null): void
    {
        $migrationVersions = $this->getMigrationVersions();
        $env = $this->getEnvironment();
        $versions = $env->getVersions();
        $current = $env->getCurrentVersion();

        if (!$versions && !$migrationVersions) {
            return;
        }

        if ($version === null) {
            $candidates = [...$versions, ...$migrationVersions];
            $version = $candidates ? max($candidates) : 0;
        } elseif ($version !== 0 && !in_array($version, $migrationVersions, true)) {
            $this->getIo()->out(sprintf(
                '<comment>warning</comment> %s is not a valid version',
                $version,
            ));

            return;
        }

        // are we migrating up or down?
        $direction = $version > $current ? MigrationInterface::UP : MigrationInterface::DOWN;

        if ($direction === MigrationInterface::DOWN) {
            // run downs first
            foreach (array_reverse($migrationVersions) as $migrationVersion) {
                if ($migrationVersion <= $version) {
                    break;
                }

                if (in_array($migrationVersion, $versions)) {
                    $this->executeMigration($this->getMigration($migrationVersion), MigrationInterface::DOWN, $fake);
                }
            }
        }

        $done = 0;
        foreach ($migrationVersions as $migrationVersion) {
            if ($migrationVersion > $version || ($count && $done >= $count)) {
                break;
            }

            if (!in_array($migrationVersion, $versions)) {
                $this->executeMigration($this->getMigration($migrationVersion), MigrationInterface::UP, $fake);
                $done++;
            }
        }
    }

    /**
     * Execute a migration against the specified environment.
     *
     * @param \Migrations\MigrationInterface $migration Migration
     * @param string $direction Direction
     * @param bool $fake flag that if true, we just record running the migration, but not actually do the migration
     * @return void
     */
    public function executeMigration(MigrationInterface $migration, string $direction = MigrationInterface::UP, bool $fake = false): void
    {
        $this->getIo()->out('');

        // Make the adapter available so shouldExecute() can inspect the database.
        // The environment sets it again (and wraps it for down/change) before running the migration body.
        $migration->setAdapter($this->getEnvironment()->getAdapter());

        // Skip the migration if it should not be executed
        if (!$migration->shouldExecute()) {
            $this->printMigrationStatus($migration, 'skipped');

            return;
        }

        $this->printMigrationStatus($migration, ($direction === MigrationInterface::UP ? 'migrating' : 'reverting'));

        // Execute the migration and log the time elapsed.
        $start = microtime(true);
        $this->getEnvironment()->executeMigration($migration, $direction, $fake);
        $end = microtime(true);

        $this->printMigrationStatus(
            $migration,
            ($direction === MigrationInterface::UP ? 'migrated' : 'reverted'),
            sprintf('%.4fs', $end - $start),
        );
    }

    /**
     * Execute a seeder against the specified environment.
     *
     * @param \Migrations\SeedInterface $seed Seed
     * @param bool $force Force re-execution even if seed has already been executed
     * @param bool $fake Record seed as executed without actually running it
     * @return void
     */
    public function executeSeed(SeedInterface $seed, bool $force = false, bool $fake = false): void
    {
        // Make the adapter available so shouldExecute() can inspect the database.
        $seed->setAdapter($this->getEnvironment()->getAdapter());

        // Skip the seed if it should not be executed
        if (!$seed->shouldExecute()) {
            $this->getIo()->out('');
            $this->printSeedStatus($seed, 'skipped');

            return;
        }

        // Silently skip non-idempotent seeds that have already been executed
        if (!$force && !$seed->isIdempotent() && $this->isSeedExecuted($seed)) {
            return;
        }

        $this->getIo()->out('');

        // Ensure seed schema table exists
        $adapter = $this->getEnvironment()->getAdapter();
        if (!$adapter->hasTable($adapter->getSeedSchemaTableName())) {
            $adapter->createSeedSchemaTable();
        }

        if ($fake) {
            // Record seed as executed without running it
            $this->printSeedStatus($seed, 'faking');

            if ($seed->isIdempotent()) {
                $adapter->removeSeedFromLog($seed);
            }
            $executedTime = date('Y-m-d H:i:s');
            $adapter->seedExecuted($seed, $executedTime);

            $this->printSeedStatus($seed, 'faked');

            return;
        }

        // Auto-execute missing dependencies
        $missingDeps = $this->getSeedDependenciesNotExecuted($seed);
        foreach ($missingDeps as $depSeed) {
            $this->getIo()->verbose(sprintf(
                '  Auto-executing dependency: %s',
                $depSeed->getName(),
            ));
            $this->executeSeed($depSeed, $force, $fake);
        }

        $this->printSeedStatus($seed, 'seeding');

        // Execute the seeder and log the time elapsed.
        $start = microtime(true);
        $this->getEnvironment()->executeSeed($seed);
        $end = microtime(true);

        $this->printSeedStatus(
            $seed,
            'seeded',
            sprintf('%.4fs', $end - $start),
        );
    }

    /**
     * Print Migration Status
     *
     * @param \Migrations\MigrationInterface $migration Migration
     * @param string $status Status of the migration
     * @param string|null $duration Duration the migration took to be executed
     * @return void
     */
    protected function printMigrationStatus(MigrationInterface $migration, string $status, ?string $duration = null): void
    {
        $this->printStatusOutput(
            $migration->getVersion() . ' ' . $migration->getName(),
            $status,
            $duration,
        );
    }

    /**
     * Print Seed Status
     *
     * @param \Migrations\SeedInterface $seed Seed
     * @param string $status Status of the seed
     * @param string|null $duration Duration the seed took to be executed
     * @return void
     */
    protected function printSeedStatus(SeedInterface $seed, string $status, ?string $duration = null): void
    {
        $this->printStatusOutput(
            Util::getSeedDisplayName($seed->getName()) . ' seed',
            $status,
            $duration,
        );
    }

    /**
     * Print Status in Output
     *
     * @param string $name Name of the migration or seed
     * @param string $status Status of the migration or seed
     * @param string|null $duration Duration the migration or seed took to be executed
     * @return void
     */
    protected function printStatusOutput(string $name, string $status, ?string $duration = null): void
    {
        $this->getIo()->out(
            ' ==' .
            ' <info>' . $name . ':</info>' .
            ' <comment>' . $status . ' ' . $duration . '</comment>',
        );
    }

    /**
     * Rollback an environment by a specific count of migrations.
     *
     * Note: If the count is greater than the number of migrations, it will rollback all migrations.
     *
     * @param int $count Count
     * @param bool $force Force
     * @param bool $fake Flag that if true, we just record running the migration, but not actually do the migration
     * @return void
     */
    public function rollbackByCount(int $count, bool $force = false, bool $fake = false): void
    {
        // note that the version log are also indexed by name with the proper ascending order according to the version order
        $executedVersions = $this->getEnvironment()->getVersionLog();

        $total = count($executedVersions);
        $pos = 0;
        while ($pos < $count && $pos < $total) {
            array_pop($executedVersions);
            $pos++;
        }

        if ($executedVersions) {
            $last = end($executedVersions);
            $target = $last['version'];
        } else {
            $target = 0;
        }

        $this->rollback($target, $force, false, $fake);
    }

    /**
     * Rollback an environment to the specified version.
     *
     * @param int|string|null $target Target
     * @param bool $force Force
     * @param bool $targetMustMatchVersion Target must match version
     * @param bool $fake Flag that if true, we just record running the migration, but not actually do the migration
     * @return void
     */
    public function rollback(int|string|null $target = null, bool $force = false, bool $targetMustMatchVersion = true, bool $fake = false): void
    {
        // note that the migration versions (aka creation time) are sorted in ascending order
        $migrationVersions = array_flip($this->getMigrationVersions());

        // note that the version log are also indexed by name with the proper ascending order according to the version order
        $executedVersions = $this->getEnvironment()->getVersionLog();

        // get a list of migration versions sorted in the opposite way of the executed versions
        $sortedVersions = [];
        $io = $this->getIo();

        foreach ($executedVersions as $versionCreationTime => &$executedVersion) {
            // if we have a date (i.e. the target must not match a version) and we are sorting by execution time, we
            // convert the version start time so we can compare directly with the target date
            if (!$this->getConfig()->isVersionOrderCreationTime() && !$targetMustMatchVersion) {
                /** @var \DateTime $dateTime */
                $dateTime = DateTime::createFromFormat('Y-m-d H:i:s', $executedVersion['start_time']);
                $executedVersion['start_time'] = $dateTime->format('YmdHis');
            }

            if (isset($migrationVersions[$versionCreationTime])) {
                array_unshift($sortedVersions, $versionCreationTime);
            } else {
                // this means the version is missing so we unset it so that we don't consider it when rolling back
                // migrations (or choosing the last up version as target)
                unset($executedVersions[$versionCreationTime]);
            }
        }

        if ($target === 'all' || $target === '0') {
            $target = 0;
        } elseif (!is_numeric($target) && $target !== null) { // try to find a target version based on name
            // search through the migrations using the name
            $migrationNames = array_map(function (array $item) {
                return $item['migration_name'];
            }, $executedVersions);
            $found = array_search($target, $migrationNames, true);

            // check on was found
            if ($found !== false) {
                $target = (string)$found;
            } else {
                $io->out(sprintf('<error>No migration found with name (%s)</error>', $target));

                return;
            }
        }

        // Check we have at least 1 migration to revert
        $executedVersionCreationTimes = array_keys($executedVersions);
        if (!$executedVersionCreationTimes || $target === end($executedVersionCreationTimes)) {
            $io->out('<error>No migrations to rollback</error>');

            return;
        }

        // If no target was supplied, revert the last migration
        if ($target === null) {
            // Get the migration before the last run migration
            $prev = count($executedVersionCreationTimes) - 2;
            $target = $prev >= 0 ? $executedVersionCreationTimes[$prev] : 0;
        }

        // If the target must match a version, check the target version exists
        if ($targetMustMatchVersion && $target !== 0 && !isset($migrationVersions[$target])) {
            $io->out(sprintf('<error>Target version (%s) not found</error>', $target));

            return;
        }

        // Rollback all versions until we find the wanted rollback target
        $rollbacked = false;

        foreach ($sortedVersions as $migrationVersion) {
            if ($targetMustMatchVersion && $migrationVersion == $target) {
                break;
            }

            if (in_array($migrationVersion, $executedVersionCreationTimes)) {
                $executedArray = $executedVersions[$migrationVersion];

                if (!$targetMustMatchVersion && ($this->getConfig()->isVersionOrderCreationTime() && $executedArray['version'] <= $target || !$this->getConfig()->isVersionOrderCreationTime() && $executedArray['start_time'] <= $target)) {
                    break;
                }

                if ((int)$executedArray['breakpoint'] !== 0 && !$force) {
                    $io->out('<error>Breakpoint reached. Further rollbacks inhibited.</error>');
                    break;
                }
                $this->executeMigration($this->getMigration((int)$migrationVersion), MigrationInterface::DOWN, $fake);
                $rollbacked = true;
            }
        }

        if (!$rollbacked) {
            $this->getIo()->out('<error>No migrations to rollback</error>');
        }
    }

    /**
     * Run database seeders against an environment.
     *
     * @param string|null $seed Seeder
     * @param bool $force Force re-execution even if seed has already been executed
     * @param bool $fake Record seed as executed without actually running it
     * @throws \InvalidArgumentException
     * @return void
     */
    public function seed(?string $seed = null, bool $force = false, bool $fake = false): void
    {
        $seeds = $this->getSeeds();

        if ($seed === null) {
            // run all seeders
            foreach ($seeds as $seeder) {
                if (array_key_exists($seeder->getName(), $seeds)) {
                    $this->executeSeed($seeder, $force, $fake);
                }
            }
        } else {
            // run only one seeder
            $normalizedName = $this->normalizeSeedName($seed, $seeds);
            if ($normalizedName !== null) {
                $this->executeSeed($seeds[$normalizedName], $force, $fake);
            } else {
                throw new InvalidArgumentException(sprintf('The seed `%s` does not exist', $seed));
            }
        }
    }

    /**
     * Gets the manager class for the given environment.
     *
     * @throws \InvalidArgumentException
     * @return \Migrations\Migration\Environment
     */
    public function getEnvironment(): Environment
    {
        if ($this->environment instanceof Environment) {
            return $this->environment;
        }

        $config = $this->getConfig();
        // create an environment instance and cache it
        $envOptions = $config->getEnvironment();
        assert(is_array($envOptions));

        $environment = new Environment('default', $envOptions);
        $environment->setIo($this->getIo());

        $this->environment = $environment;

        return $environment;
    }

    /**
     * Set the io instance
     *
     * @param \Cake\Console\ConsoleIo $io The io instance to use
     * @return $this
     */
    public function setIo(ConsoleIo $io)
    {
        $this->io = $io;

        return $this;
    }

    /**
     * Get the io instance
     *
     * @return \Cake\Console\ConsoleIo $io The io instance to use
     */
    public function getIo(): ConsoleIo
    {
        return $this->io;
    }

    /**
     * Replace the environment
     *
     * @return $this
     */
    public function setEnvironment(Environment $environment)
    {
        $this->environment = $environment;

        return $this;
    }

    /**
     * Sets the user defined PSR-11 container
     *
     * @param \Psr\Container\ContainerInterface $container Container
     * @return $this
     */
    public function setContainer(ContainerInterface $container)
    {
        $this->container = $container;

        return $this;
    }

    /**
     * Sets the database migrations.
     *
     * @param \Migrations\MigrationInterface[] $migrations Migrations
     * @return $this
     */
    public function setMigrations(array $migrations)
    {
        $this->migrations = $migrations;

        return $this;
    }

    /**
     * Gets an array of the database migrations, indexed by migration name (aka creation time) and sorted in ascending
     * order
     *
     * This loads every migration class. Prefer getMigrationVersions() when the migration instances are not needed.
     *
     * @throws \InvalidArgumentException
     * @return \Migrations\MigrationInterface[]
     */
    public function getMigrations(): array
    {
        if ($this->migrations !== null) {
            return $this->migrations;
        }

        $migrations = [];
        foreach ($this->getMigrationVersions() as $version) {
            $migrations[$version] = $this->getMigration($version);
        }

        return $migrations;
    }

    /**
     * Gets the versions of the database migrations sorted in ascending order, without loading the migration classes.
     *
     * @throws \InvalidArgumentException
     * @return list<int>
     */
    public function getMigrationVersions(): array
    {
        if ($this->migrations !== null) {
            $versions = array_keys($this->migrations);
            sort($versions);

            return $versions;
        }

        return array_keys($this->getMigrationPaths());
    }

    /**
     * Gets a single database migration, loading its class if it has not been loaded yet.
     *
     * @param int $version Version of the migration
     * @throws \InvalidArgumentException
     * @return \Migrations\MigrationInterface
     */
    public function getMigration(int $version): MigrationInterface
    {
        if ($this->migrations !== null) {
            if (!isset($this->migrations[$version])) {
                throw new InvalidArgumentException(sprintf('Migration `%d` was not found', $version));
            }

            return $this->migrations[$version];
        }

        if (!isset($this->loadedMigrations[$version])) {
            $paths = $this->getMigrationPaths();
            if (!isset($paths[$version])) {
                throw new InvalidArgumentException(sprintf('Migration `%d` was not found', $version));
            }

            $this->loadedMigrations[$version] = $this->loadMigration($version, $paths[$version]);
        }

        return $this->loadedMigrations[$version];
    }

    /**
     * Loads every migration class and collects the errors that prevent them from being loaded.
     *
     * Migration classes are loaded when the migration they contain is executed, so a broken
     * migration file is only reported when that migration runs. This loads all of them upfront
     * so that the migration files can be validated explicitly, for example in CI.
     *
     * @throws \InvalidArgumentException When two migrations share a version or a name
     * @return array<int, string> Error messages indexed by migration version.
     */
    public function validateMigrations(): array
    {
        $errors = [];
        foreach ($this->getMigrationVersions() as $version) {
            try {
                $this->getMigration($version);
            } catch (Throwable $e) {
                $errors[$version] = $e->getMessage();
            }
        }

        return $errors;
    }

    /**
     * Gets the name of a database migration without loading its class.
     *
     * @param int $version Version of the migration
     * @return string
     */
    protected function getMigrationName(int $version): string
    {
        if ($this->migrations !== null) {
            return $this->getMigration($version)->getName();
        }

        return Util::mapFileNameToClassName(basename($this->getMigrationPaths()[$version]));
    }

    /**
     * Gets the paths of the migration files indexed by version and sorted in ascending order
     *
     * @throws \InvalidArgumentException
     * @return array<int, string>
     */
    protected function getMigrationPaths(): array
    {
        if ($this->migrationPaths !== null) {
            return $this->migrationPaths;
        }

        $phpFiles = $this->getMigrationFiles();

        $io = $this->getIo();
        $io->verbose('Migration file');
        $io->verbose(
            array_map(
                function (string $phpFile): string {
                    return sprintf('    <info>%s</info>', $phpFile);
                },
                $phpFiles,
            ),
        );

        // filter the files to only get the ones that match our naming scheme
        $fileNames = [];
        $paths = [];

        foreach ($phpFiles as $filePath) {
            if (!Util::isValidMigrationFileName(basename($filePath))) {
                $io->verbose(sprintf('Invalid migration file <error>%s</error>.', $filePath));
                continue;
            }

            $io->verbose(sprintf('Valid migration file <info>%s</info>.', $filePath));

            $version = Util::getVersionFromFileName(basename($filePath));

            if (isset($paths[$version])) {
                throw new InvalidArgumentException(sprintf('Duplicate migration - "%s" has the same version as "%s"', $filePath, $version));
            }

            // convert the filename to a class name
            $class = Util::mapFileNameToClassName(basename($filePath));

            if (isset($fileNames[$class])) {
                throw new InvalidArgumentException(sprintf(
                    'Migration "%s" has the same name as "%s"',
                    basename($filePath),
                    $fileNames[$class],
                ));
            }

            $fileNames[$class] = basename($filePath);
            $paths[$version] = $filePath;
        }

        ksort($paths);
        $this->migrationPaths = $paths;

        return $paths;
    }

    /**
     * Loads a migration class from its file and creates the migration instance.
     *
     * @param int $version Version of the migration
     * @param string $filePath Path to the migration file
     * @throws \InvalidArgumentException
     * @return \Migrations\MigrationInterface
     */
    protected function loadMigration(int $version, string $filePath): MigrationInterface
    {
        $io = $this->getIo();
        $class = Util::mapFileNameToClassName(basename($filePath));

        $io->verbose(sprintf('Loading class <info>%s</info> from <info>%s</info>.', $class, $filePath));

        $this->checkMigrationClass($filePath);

        $orig_display_errors_setting = ini_get('display_errors');
        ini_set('display_errors', 'On');

        // For anonymous classes, we need to use require instead of require_once
        // to get the returned instance
        $migrationInstance = null;
        if (!class_exists($class)) {
            $migrationInstance = require $filePath;
        } else {
            require_once $filePath;
        }

        ini_set('display_errors', $orig_display_errors_setting);

        // Check if the file returns an anonymous class instance
        if ($migrationInstance instanceof MigrationInterface) {
            $io->verbose(sprintf('Using anonymous class from <info>%s</info>.', $filePath));
            $migration = $migrationInstance;
            $migration->setVersion($version);
        } elseif (class_exists($class)) {
            // Fall back to traditional class-based migration
            $io->verbose(sprintf('Constructing <info>%s</info>.', $class));
            $migration = new $class($version);
        } else {
            throw new InvalidArgumentException(sprintf(
                'Could not find class `%s` in file `%s` and file did not return a migration instance',
                $class,
                $filePath,
            ));
        }

        /** @var \Migrations\MigrationInterface $migration */
        $migration->setConfig($this->getConfig());
        $migration->setIo($io);

        return $migration;
    }

    /**
     * Prevent fatal errors when loading legacy migration files that still reference old classes
     *
     * @param string $filePath Migration file path
     * @return void
     */
    protected function checkMigrationClass(string $filePath): void
    {
        $contents = file_get_contents($filePath);
        if ($contents === false) {
            return;
        }

        $usesLegacyAbstractMigration =
            str_contains($contents, 'use Migrations\AbstractMigration;') ||
            str_contains($contents, 'extends AbstractMigration') ||
            str_contains($contents, 'extends \Migrations\AbstractMigration');

        if ($usesLegacyAbstractMigration) {
            throw new RuntimeException(sprintf(
                'Migration file `%s` uses the legacy `Migrations\\AbstractMigration` class, which is not available in this version. Update the migration to extend `Migrations\\BaseMigration`.',
                $filePath,
            ));
        }
    }

    /**
     * Returns a list of migration files found in the provided migration paths.
     *
     * @return string[]
     */
    protected function getMigrationFiles(): array
    {
        return Util::getFiles($this->getConfig()->getMigrationPath());
    }

    /**
     * Sets the database seeders.
     *
     * @param \Migrations\SeedInterface[] $seeds Seeders
     * @return $this
     */
    public function setSeeds(array $seeds)
    {
        $this->seeds = $seeds;

        return $this;
    }

    /**
     * Normalize a seed name by trying with and without the 'Seed' suffix.
     *
     * @param string $name Seed name to normalize
     * @param array<string, \Migrations\SeedInterface> $seeds Seeds array to search in
     * @return string|null The normalized seed name, or null if not found
     */
    public function normalizeSeedName(string $name, array $seeds): ?string
    {
        // Try with 'Seed' suffix first
        if (array_key_exists($name . 'Seed', $seeds)) {
            return $name . 'Seed';
        }

        // Try exact name
        if (array_key_exists($name, $seeds)) {
            return $name;
        }

        return null;
    }

    /**
     * Get seed dependencies instances from seed dependency array
     *
     * @param \Migrations\SeedInterface $seed Seed
     * @return \Migrations\SeedInterface[]
     */
    protected function getSeedDependenciesInstances(SeedInterface $seed): array
    {
        $dependenciesInstances = [];
        $dependencies = $seed->getDependencies();
        if ($dependencies && $this->seeds) {
            foreach ($dependencies as $dependency) {
                $normalizedName = $this->normalizeSeedName($dependency, $this->seeds);
                if ($normalizedName !== null) {
                    $dependenciesInstances[$normalizedName] = $this->seeds[$normalizedName];
                }
            }
        }

        return $dependenciesInstances;
    }

    /**
     * Order seeds by dependencies
     *
     * @param \Migrations\SeedInterface[] $seeds Seeds
     * @param array<string, true> $visiting Seeds currently being visited (for cycle detection)
     * @param array<string, true> $visited Seeds that have been fully processed
     * @return \Migrations\SeedInterface[]
     * @throws \RuntimeException When a circular dependency is detected
     */
    protected function orderSeedsByDependencies(array $seeds, array $visiting = [], array &$visited = []): array
    {
        $orderedSeeds = [];
        foreach ($seeds as $seed) {
            $name = $seed->getName();

            // Skip if already fully processed
            if (isset($visited[$name])) {
                continue;
            }

            // Check for circular dependency
            if (isset($visiting[$name])) {
                $cycle = array_keys($visiting);
                $cycle[] = $name;
                throw new RuntimeException(
                    'Circular dependency detected in seeds: ' . implode(' -> ', $cycle),
                );
            }

            // Mark as currently visiting
            $visiting[$name] = true;

            $dependencies = $this->getSeedDependenciesInstances($seed);
            if ($dependencies) {
                $orderedSeeds = array_merge(
                    $this->orderSeedsByDependencies($dependencies, $visiting, $visited),
                    $orderedSeeds,
                );
            }

            // Mark as fully visited and add to result
            $visited[$name] = true;
            unset($visiting[$name]);
            $orderedSeeds[$name] = $seed;
        }

        return $orderedSeeds;
    }

    /**
     * Gets an array of database seeders.
     *
     * @throws \InvalidArgumentException
     * @return \Migrations\SeedInterface[]
     */
    public function getSeeds(): array
    {
        if ($this->seeds === null) {
            $phpFiles = $this->getSeedFiles();

            // filter the files to only get the ones that match our naming scheme
            $fileNames = [];
            /** @var \Migrations\SeedInterface[] $seeds */
            $seeds = [];

            $config = $this->getConfig();
            $io = $this->getIo();

            foreach ($phpFiles as $filePath) {
                if (Util::isValidSeedFileName(basename($filePath))) {
                    // convert the filename to a class name
                    /** @var class-string<\Migrations\SeedInterface> $class */
                    $class = pathinfo($filePath, PATHINFO_FILENAME);
                    $fileNames[$class] = basename($filePath);

                    // load the seed file
                    // For anonymous classes, we need to use require instead of require_once
                    // to get the returned instance
                    $seedInstance = null;
                    if (!class_exists($class)) {
                        $seedInstance = require $filePath;
                    } else {
                        require_once $filePath;
                    }

                    // Check if the file returns an anonymous class instance
                    if ($seedInstance instanceof SeedInterface) {
                        $io->verbose(sprintf('Using anonymous class from <info>%s</info>.', $filePath));
                        $seed = $seedInstance;
                    } elseif (class_exists($class)) {
                        // Fall back to traditional class-based seed
                        $io->verbose(sprintf('Instantiating <info>%s</info>.', $class));
                        // instantiate it
                        /** @var \Migrations\SeedInterface $seed */
                        $seed = isset($this->container) ? $this->container->get($class) : new $class();
                    } else {
                        throw new InvalidArgumentException(sprintf(
                            'Could not find class `%s` in file `%s` and file did not return a seed instance',
                            $class,
                            $filePath,
                        ));
                    }

                    /** @var \Migrations\SeedInterface $seed */
                    $seed->setIo($io);
                    $seed->setConfig($config);

                    $seeds[$class] = $seed;
                }
            }

            ksort($seeds);
            $this->setSeeds($seeds);
        }
        $this->seeds = $this->orderSeedsByDependencies((array)$this->seeds);
        if (!$this->seeds) {
            return [];
        }

        return $this->seeds;
    }

    /**
     * Returns a list of seed files found in the provided seed paths.
     *
     * @return string[]
     */
    protected function getSeedFiles(): array
    {
        return Util::getFiles($this->getConfig()->getSeedPath());
    }

    /**
     * Sets the config.
     *
     * @param \Migrations\Config\ConfigInterface $config Configuration Object
     * @return $this
     */
    public function setConfig(ConfigInterface $config)
    {
        $this->config = $config;

        return $this;
    }

    /**
     * Gets the config.
     *
     * @return \Migrations\Config\ConfigInterface
     */
    public function getConfig(): ConfigInterface
    {
        return $this->config;
    }

    /**
     * Toggles the breakpoint for a specific version.
     *
     * @param int|null $version Version
     * @return void
     */
    public function toggleBreakpoint(?int $version): void
    {
        $this->markBreakpoint($version, self::BREAKPOINT_TOGGLE);
    }

    /**
     * Updates the breakpoint for a specific version.
     *
     * @param int|null $version The version of the target migration
     * @param int $mark The state of the breakpoint as defined by self::BREAKPOINT_xxxx constants.
     * @return void
     */
    protected function markBreakpoint(?int $version, int $mark): void
    {
        $migrationVersions = array_flip($this->getMigrationVersions());
        $env = $this->getEnvironment();
        $versions = $env->getVersionLog();

        if (!$versions || !$migrationVersions) {
            return;
        }

        if ($version === null) {
            $lastVersion = end($versions);
            $version = $lastVersion['version'];
        }

        $io = $this->getIo();
        if ($version !== 0 && (!isset($versions[$version]) || !isset($migrationVersions[$version]))) {
            $io->out(sprintf(
                '<comment>warning</comment> %s is not a valid version',
                $version,
            ));

            return;
        }

        $migration = $this->getMigration((int)$version);

        switch ($mark) {
            case self::BREAKPOINT_TOGGLE:
                $env->getAdapter()->toggleBreakpoint($migration);
                break;
            case self::BREAKPOINT_SET:
                if ((int)$versions[$version]['breakpoint'] === 0) {
                    $env->getAdapter()->setBreakpoint($migration);
                }
                break;
            case self::BREAKPOINT_UNSET:
                if ((int)$versions[$version]['breakpoint'] === 1) {
                    $env->getAdapter()->unsetBreakpoint($migration);
                }
                break;
        }

        $versions = $env->getVersionLog();

        $io->out(
            ' Breakpoint ' . ($versions[$version]['breakpoint'] ? 'set' : 'cleared') .
            ' for <info>' . $version . '</info>' .
            ' <comment>' . $migration->getName() . '</comment>',
        );
    }

    /**
     * Remove all breakpoints
     *
     * @return void
     */
    public function removeBreakpoints(): void
    {
        $this->getIo()->out(sprintf(
            ' %d breakpoints cleared.',
            $this->getEnvironment()->getAdapter()->resetAllBreakpoints(),
        ));
    }

    /**
     * Set the breakpoint for a specific version.
     *
     * @param int|null $version The version of the target migration
     * @return void
     */
    public function setBreakpoint(?int $version): void
    {
        $this->markBreakpoint($version, self::BREAKPOINT_SET);
    }

    /**
     * Unset the breakpoint for a specific version.
     *
     * @param int|null $version The version of the target migration
     * @return void
     */
    public function unsetBreakpoint(?int $version): void
    {
        $this->markBreakpoint($version, self::BREAKPOINT_UNSET);
    }

    /**
     * Reset the migrations stored in the object
     *
     * @return void
     */
    public function resetMigrations(): void
    {
        $this->migrations = null;
        $this->migrationPaths = null;
        $this->loadedMigrations = [];
    }

    /**
     * Reset the seeds stored in the object
     *
     * @return void
     */
    public function resetSeeds(): void
    {
        $this->seeds = null;
    }

    /**
     * Gets the schema table name being used for migration tracking.
     *
     * Returns the actual table name based on current configuration:
     * - 'cake_migrations' for unified mode
     * - 'phinxlog' or '{plugin}_phinxlog' for legacy mode
     *
     * @return string The migration tracking table name
     */
    public function getSchemaTableName(): string
    {
        return $this->getEnvironment()->getAdapter()->getSchemaTableName();
    }

    /**
     * Cleanup missing migrations from the migration tracking table.
     *
     * Removes entries from the migrations table for migrations that no longer exist
     * in the migrations directory (marked as MISSING in status output).
     *
     * @return int The number of missing migrations removed
     */
    public function cleanupMissingMigrations(): int
    {
        $migrationVersions = array_flip($this->getMigrationVersions());
        $env = $this->getEnvironment();
        $versions = $env->getVersionLog();
        $adapter = $env->getAdapter();

        // Find missing migrations (those in migration table but not in filesystem)
        $missingVersions = [];
        foreach (array_keys($versions) as $versionId) {
            if (!isset($migrationVersions[$versionId])) {
                $missingVersions[] = $versionId;
            }
        }

        if (!$missingVersions) {
            return 0;
        }

        // Remove missing migrations from migrations table
        $adapter->cleanupMissing($missingVersions);

        return count($missingVersions);
    }
}
