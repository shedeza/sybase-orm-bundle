<?php

declare(strict_types=1);

namespace SybaseORM\Bundle\DependencyInjection;

use Predis\Client as ValkeyClient;
use Psr\Log\LoggerInterface;
use SybaseORM\Bundle\CacheWarmer\ProxyCacheWarmer;
use SybaseORM\Bundle\Command\InstallCommand;
use SybaseORM\Bundle\Command\ProxyGenerateCommand;
use SybaseORM\Bundle\DataCollector\BacktraceInstrumentationDecorator;
use SybaseORM\Bundle\DataCollector\SybaseQueryCollector;
use SybaseORM\Cache\CacheManager;
use SybaseORM\Cache\CacheManagerInterface;
use SybaseORM\Cache\ValkeyCacheAdapter;
use SybaseORM\Connection\ConnectionManager;
use SybaseORM\Connection\ConnectionManagerInterface;
use SybaseORM\Connection\ConnectionUrlParser;
use SybaseORM\Connection\RetryConnectionManager;
use SybaseORM\Dialect\DialectInterface;
use SybaseORM\Dialect\SybaseDialect;
use SybaseORM\Hook\AuditSubscriber;
use SybaseORM\Hook\EventSubscriberInterface;
use SybaseORM\Hook\FlushEventSubscriberInterface;
use SybaseORM\Hook\HookDispatcher;
use SybaseORM\Hook\StatementSubscriberInterface;
use SybaseORM\Hydrator\Hydrator;
use SybaseORM\Hydrator\HydratorInterface;
use SybaseORM\Instrumentation\InstrumentationCollector;
use SybaseORM\Instrumentation\NullInstrumentation;
use SybaseORM\Instrumentation\OrmInstrumentationInterface;
use SybaseORM\Metadata\MetadataReader;
use SybaseORM\Metadata\MetadataReaderInterface;
use SybaseORM\Migration\MigrationManager;
use SybaseORM\ORM\EntityManager;
use SybaseORM\ORM\EntityManagerInterface;
use SybaseORM\ORM\EntityManagerRegistry;
use SybaseORM\ORM\EntityValidator;
use SybaseORM\ORM\IdentityMap;
use SybaseORM\ORM\IdentityMapInterface;
use SybaseORM\ORM\InheritanceHandler;
use SybaseORM\ORM\UnitOfWork;
use SybaseORM\ORM\UnitOfWorkInterface;
use SybaseORM\Proxy\ProxyGenerator;
use SybaseORM\Type\TypeCaster;
use SybaseORM\Type\TypeCasterInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers all SybaseORM services in the Symfony DI container.
 */
final class SybaseORMExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        // Normalize connections: if 'connection' (singular) is set, treat as 'default'
        $connections = $config['connections'] ?? [];
        if (!empty($config['connection'])) {
            $connections = array_merge(['default' => $config['connection']], $connections);
        }

        if (empty($connections)) {
            $installDef = new Definition(InstallCommand::class, ['%kernel.project_dir%']);
            $installDef->addTag('console.command');
            $container->setDefinition(InstallCommand::class, $installDef);

            return;
        }

        // Register shared services
        $this->registerDialect($container);
        $this->registerTypeCaster($container, $config);
        $this->registerMetadataReader($container, $config);
        $this->registerProxyGenerator($container, $config);
        $this->registerInstrumentation($container, $config);
        $this->registerHookDispatcherAutoconfiguration($container, $config);
        $this->registerInheritanceHandler($container);
        $this->registerEntityValidator($container);

        // Register per-connection services
        $managerServiceIds = [];
        $isFirst = true;

        foreach ($connections as $name => $connectionConfig) {
            $this->registerConnectionServices($container, $config, (string) $name, $connectionConfig, $isFirst);
            $managerServiceIds[(string) $name] = 'sybase_orm.entity_manager.' . $name;
            $isFirst = false;
        }

        // Register EntityManagerRegistry
        $registryDef = new Definition(EntityManagerRegistry::class);
        $registryDef->setPublic(true);
        $managerRefs = [];
        foreach ($managerServiceIds as $name => $serviceId) {
            $managerRefs[$name] = new Reference($serviceId);
        }
        $registryDef->setArguments([$managerRefs, array_key_first($connections)]);
        $container->setDefinition(EntityManagerRegistry::class, $registryDef);

        // Register migration manager (uses default connection)
        $this->registerMigrationManager($container, $config);

        // Store config parameters for commands
        $container->setParameter('sybase_orm.entity_directories', $config['entity_directories']);
        $container->setParameter('sybase_orm.proxy_directory', $config['proxy_directory']);
        $container->setParameter('sybase_orm.migrations_directory', $config['migrations_directory']);

        // Register commands
        $this->registerCommands($container, $config);

        // Register ProxyCacheWarmer
        $cacheWarmerDef = new Definition(ProxyCacheWarmer::class, [
            new Reference(ProxyGenerator::class),
            new Reference(MetadataReaderInterface::class),
            $config['entity_directories'],
            $config['proxy_directory'],
            '%kernel.project_dir%',
        ]);
        $cacheWarmerDef->addTag('kernel.cache_warmer', ['priority' => 0]);
        $cacheWarmerDef->setPublic(false);
        $container->setDefinition(ProxyCacheWarmer::class, $cacheWarmerDef);

        // Register SymfonyEventDispatcherSubscriber if available
        if (interface_exists(\Psr\EventDispatcher\EventDispatcherInterface::class)) {
            $eventSubDef = new Definition(\SybaseORM\Hook\SymfonyEventDispatcherSubscriber::class, [
                new Reference(\Psr\EventDispatcher\EventDispatcherInterface::class, ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            ]);
            $eventSubDef->setPublic(false);
            $container->setDefinition(\SybaseORM\Hook\SymfonyEventDispatcherSubscriber::class, $eventSubDef);
        }
    }

    public function getAlias(): string
    {
        return 'sybase_orm';
    }

    // ── Factory methods ─────────────────────────────────────────────

    /**
     * Factory to create ConnectionManager from a URL string.
     *
     * Combines the YAML `read_only` and `strict_cursors` flags with any query parameters
     * using restrictive OR logic so neither source can silently disable them.
     */
    public static function createConnectionManagerFromUrl(
        string $url,
        bool $charsetConversion = false,
        ?LoggerInterface $logger = null,
        ?OrmInstrumentationInterface $instrumentation = null,
        bool $readOnly = false,
        bool $strictCursors = false,
    ): ConnectionManager {
        $config = ConnectionUrlParser::parse($url);

        if ($charsetConversion) {
            $config['charset_conversion'] = true;
        }

        // Restrictive merge: YAML read_only: true or URL ?read_only=true enforces read-only mode
        if ($readOnly) {
            $config['read_only'] = true;
        }

        // Restrictive merge: YAML strict_cursors: true or URL ?strict_cursors=true enforces strict cursors
        if ($strictCursors) {
            $config['strict_cursors'] = true;
        }

        return new ConnectionManager($config, $logger, $instrumentation);
    }

    /**
     * Factory to create a Predis Valkey client for the second-level cache.
     */
    public static function createValkeyClient(
        string $host = '127.0.0.1',
        int $port = 6379,
        ?string $password = null,
        int $database = 0,
        float $timeout = 2.0,
        ?string $dsn = null,
    ): ValkeyClient {
        if ($dsn !== null) {
            return new ValkeyClient($dsn, ['parameters' => ['timeout' => $timeout]]);
        }

        $parameters = [
            'scheme' => 'tcp',
            'host' => $host,
            'port' => $port,
            'database' => $database,
            'timeout' => $timeout,
        ];

        if ($password !== null && $password !== '') {
            $parameters['password'] = $password;
        }

        return new ValkeyClient($parameters);
    }

    // ── Service registration ────────────────────────────────────────

    private function registerDialect(ContainerBuilder $container): void
    {
        $definition = new Definition(SybaseDialect::class);
        $definition->setPublic(false);
        $container->setDefinition(SybaseDialect::class, $definition);
        $container->setAlias(DialectInterface::class, SybaseDialect::class);
    }

    private function registerTypeCaster(ContainerBuilder $container, array $config): void
    {
        $definition = new Definition(TypeCaster::class);
        $definition->setPublic(false);

        foreach ($config['custom_types'] ?? [] as $typeName => $typeClass) {
            $definition->addMethodCall('registerType', [(string) $typeName, $typeClass]);
        }

        $container->setDefinition(TypeCaster::class, $definition);
        $container->setAlias(TypeCasterInterface::class, TypeCaster::class);
    }

    private function registerMetadataReader(ContainerBuilder $container, array $config): void
    {
        $definition = new Definition(MetadataReader::class, [
            $config['proxy_directory'],
            true,
            $config['directory_permissions'] ?? 0o777,
            $config['file_permissions'] ?? 0o666,
        ]);
        $definition->setPublic(false);
        $container->setDefinition(MetadataReader::class, $definition);
        $container->setAlias(MetadataReaderInterface::class, MetadataReader::class);
    }

    private function registerProxyGenerator(ContainerBuilder $container, array $config): void
    {
        $definition = new Definition(ProxyGenerator::class, [
            $config['proxy_directory'],
            $config['directory_permissions'] ?? 0o777,
            $config['file_permissions'] ?? 0o666,
        ]);
        $definition->setPublic(false);
        $container->setDefinition(ProxyGenerator::class, $definition);
    }

    /**
     * Registers the ORM instrumentation layer.
     *
     * In debug mode (WebProfilerBundle available): uses InstrumentationCollector
     * that feeds the SybaseQueryCollector for the profiler panel.
     *
     * In production: uses NullInstrumentation (zero overhead).
     */
    private function registerInstrumentation(ContainerBuilder $container, array $config): void
    {
        $profilerAvailable = class_exists('Symfony\\Bundle\\WebProfilerBundle\\WebProfilerBundle');

        if ($profilerAvailable) {
            // Register InstrumentationCollector — the ORM feeds data into this
            $instrDef = new Definition(InstrumentationCollector::class);
            $instrDef->setPublic(false);
            $container->setDefinition(InstrumentationCollector::class, $instrDef);

            $collectBacktrace = (bool) ($config['profiler']['collect_backtrace'] ?? false);
            $collectorArgs = [new Reference(InstrumentationCollector::class)];

            if ($collectBacktrace) {
                $excludedPaths = array_merge(
                    ['%kernel.cache_dir%', $config['proxy_directory']],
                    $config['profiler']['backtrace_exclude'] ?? [],
                );
                $backtraceDef = new Definition(BacktraceInstrumentationDecorator::class, [
                    new Reference(InstrumentationCollector::class),
                    $excludedPaths,
                ]);
                $backtraceDef->setPublic(false);
                $container->setDefinition(BacktraceInstrumentationDecorator::class, $backtraceDef);

                $collectorArgs[] = new Reference(BacktraceInstrumentationDecorator::class);
                $container->setAlias(OrmInstrumentationInterface::class, BacktraceInstrumentationDecorator::class);
            } else {
                $container->setAlias(OrmInstrumentationInterface::class, InstrumentationCollector::class);
            }

            // Register DataCollector — reads from InstrumentationCollector for the profiler
            $collectorDef = new Definition(SybaseQueryCollector::class, $collectorArgs);
            $collectorDef->addTag('data_collector', [
                'template' => '@SybaseORM/Collector/sybase_orm.html.twig',
                'id' => 'sybase_orm',
            ]);
            $collectorDef->setPublic(false);
            $container->setDefinition(SybaseQueryCollector::class, $collectorDef);
        } else {
            // Production: null instrumentation (zero overhead)
            $nullDef = new Definition(NullInstrumentation::class);
            $nullDef->setPublic(false);
            $container->setDefinition(NullInstrumentation::class, $nullDef);
            $container->setAlias(OrmInstrumentationInterface::class, NullInstrumentation::class);
        }
    }

    private function registerHookDispatcherAutoconfiguration(ContainerBuilder $container, array $config): void
    {
        // Autoconfigure custom EventSubscriberInterface, FlushEventSubscriberInterface, and
        // StatementSubscriberInterface implementations so they are automatically wired.
        $container->registerForAutoconfiguration(EventSubscriberInterface::class)
            ->addTag(EventSubscriberCompilerPass::TAG_EVENT_SUBSCRIBER);
        $container->registerForAutoconfiguration(FlushEventSubscriberInterface::class)
            ->addTag(EventSubscriberCompilerPass::TAG_FLUSH_SUBSCRIBER);
        $container->registerForAutoconfiguration(StatementSubscriberInterface::class)
            ->addTag(EventSubscriberCompilerPass::TAG_STATEMENT_SUBSCRIBER);

        if ($config['audit']['enabled'] ?? false) {
            $auditDef = new Definition(AuditSubscriber::class, [
                new Reference(UnitOfWorkInterface::class, ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            ]);
            $auditDef->setPublic(false);
            $auditDef->addTag(EventSubscriberCompilerPass::TAG_EVENT_SUBSCRIBER, [
                'failure_policy' => $config['audit']['failure_policy'] ?? HookDispatcher::FAILURE_POLICY_PROPAGATE,
            ]);
            $container->setDefinition(AuditSubscriber::class, $auditDef);
        }
    }

    private function registerInheritanceHandler(ContainerBuilder $container): void
    {
        if (class_exists(InheritanceHandler::class)) {
            $definition = new Definition(InheritanceHandler::class, [
                new Reference(MetadataReaderInterface::class),
            ]);
            $definition->setPublic(false);
            $container->setDefinition(InheritanceHandler::class, $definition);
        }
    }

    private function registerEntityValidator(ContainerBuilder $container): void
    {
        if (class_exists(EntityValidator::class)) {
            $definition = new Definition(EntityValidator::class, [
                new Reference(MetadataReaderInterface::class),
            ]);
            $definition->setPublic(false);
            $container->setDefinition(EntityValidator::class, $definition);
        }
    }

    private function registerMigrationManager(ContainerBuilder $container, array $config): void
    {
        $definition = new Definition(MigrationManager::class, [
            new Reference(ConnectionManagerInterface::class),
            new Reference(MetadataReaderInterface::class),
            new Reference(DialectInterface::class),
            $config['migrations_directory'],
        ]);
        $definition->setPublic(false);
        $container->setDefinition(MigrationManager::class, $definition);
    }

    private function registerCommands(ContainerBuilder $container, array $config): void
    {
        // Install command (always available, bundle-specific)
        $installDef = new Definition(InstallCommand::class, ['%kernel.project_dir%']);
        $installDef->addTag('console.command');
        $container->setDefinition(InstallCommand::class, $installDef);

        // Proxy generate command (bundle-specific, uses EntityDiscovery)
        $proxyGenDef = new Definition(ProxyGenerateCommand::class, [
            new Reference(ProxyGenerator::class),
            new Reference(MetadataReaderInterface::class),
            $config['entity_directories'],
        ]);
        $proxyGenDef->addTag('console.command');
        $container->setDefinition(ProxyGenerateCommand::class, $proxyGenDef);

        // --- ORM native commands (adapted to Symfony Console) ---

        // make:entity
        $makeEntityDef = new Definition(\SybaseORM\Console\Command\MakeEntityCommand::class, [
            $config['entity_directories'][0] ?? '%kernel.project_dir%/src/Entity',
            'App\\Entity',
        ]);
        $makeEntityDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.make_entity.inner', $makeEntityDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.make_entity', 'sybase:make:entity', 'sybase_orm.cmd.make_entity.inner');

        // make:migration
        $makeMigrationDef = new Definition(\SybaseORM\Console\Command\MakeMigrationCommand::class, [
            new Reference(MigrationManager::class),
            $config['migrations_directory'],
            [], // entity classes will be resolved at runtime or via other ways
        ]);
        $makeMigrationDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.make_migration.inner', $makeMigrationDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.make_migration', 'sybase:make:migration', 'sybase_orm.cmd.make_migration.inner');

        // orm:info
        $ormInfoDef = new Definition(\SybaseORM\Console\Command\OrmInfoCommand::class, [
            new Reference(MetadataReaderInterface::class),
            [], // entity classes will be resolved at runtime via entity directories
        ]);
        $ormInfoDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.orm_info.inner', $ormInfoDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.orm_info', 'sybase:orm:info', 'sybase_orm.cmd.orm_info.inner');

        // cache:clear (ORM native)
        $cacheClearOrmDef = new Definition(\SybaseORM\Console\Command\CacheClearCommand::class, [
            $config['proxy_directory'],
            null,
        ]);
        $cacheClearOrmDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.cache_clear.inner', $cacheClearOrmDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.cache_clear', 'sybase:cache:clear', 'sybase_orm.cmd.cache_clear.inner');

        // migrate
        $migrateDef = new Definition(\SybaseORM\Console\Command\MigrateCommand::class, [
            new Reference(MigrationManager::class),
        ]);
        $migrateDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.migrate.inner', $migrateDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.migrate', 'sybase:migrate', 'sybase_orm.cmd.migrate.inner');

        // migrate:status
        $migrateStatusDef = new Definition(\SybaseORM\Console\Command\MigrateStatusCommand::class, [
            new Reference(MigrationManager::class),
        ]);
        $migrateStatusDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.migrate_status.inner', $migrateStatusDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.migrate_status', 'sybase:migrate:status', 'sybase_orm.cmd.migrate_status.inner');

        // migrate:generate
        $migrateGenDef = new Definition(\SybaseORM\Console\Command\MigrateGenerateCommand::class, [
            new Reference(MigrationManager::class),
        ]);
        $migrateGenDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.migrate_generate.inner', $migrateGenDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.migrate_generate', 'sybase:migrate:generate', 'sybase_orm.cmd.migrate_generate.inner');

        // migrate:rollback
        $migrateRollbackDef = new Definition(\SybaseORM\Console\Command\MigrateRollbackCommand::class, [
            new Reference(MigrationManager::class),
        ]);
        $migrateRollbackDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.migrate_rollback.inner', $migrateRollbackDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.migrate_rollback', 'sybase:migrate:rollback', 'sybase_orm.cmd.migrate_rollback.inner');

        // migrate:reset
        $migrateResetDef = new Definition(\SybaseORM\Console\Command\MigrateResetCommand::class, [
            new Reference(MigrationManager::class),
        ]);
        $migrateResetDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.migrate_reset.inner', $migrateResetDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.migrate_reset', 'sybase:migrate:reset', 'sybase_orm.cmd.migrate_reset.inner');

        // migrate:fresh
        $migrateFreshDef = new Definition(\SybaseORM\Console\Command\MigrateFreshCommand::class, [
            new Reference(MigrationManager::class),
        ]);
        $migrateFreshDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.migrate_fresh.inner', $migrateFreshDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.migrate_fresh', 'sybase:migrate:fresh', 'sybase_orm.cmd.migrate_fresh.inner');

        // migrate:preview
        $migratePreviewDef = new Definition(\SybaseORM\Console\Command\MigratePreviewCommand::class, [
            new Reference(MigrationManager::class),
        ]);
        $migratePreviewDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.migrate_preview.inner', $migratePreviewDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.migrate_preview', 'sybase:migrate:preview', 'sybase_orm.cmd.migrate_preview.inner');

        // schema:validate (ORM native)
        $schemaValidateDef = new Definition(\SybaseORM\Console\Command\SchemaValidateCommand::class, [
            new Reference(MigrationManager::class),
        ]);
        $schemaValidateDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.schema_validate.inner', $schemaValidateDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.schema_validate', 'sybase:schema:validate', 'sybase_orm.cmd.schema_validate.inner');

        // scaffold
        $scaffoldDef = new Definition(\SybaseORM\Console\Command\ScaffoldCommand::class, [
            new Reference(ConnectionManagerInterface::class),
        ]);
        $scaffoldDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.scaffold.inner', $scaffoldDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.scaffold', 'sybase:scaffold', 'sybase_orm.cmd.scaffold.inner');

        // db:seed
        $seedDef = new Definition(\SybaseORM\Console\Command\SeedCommand::class, [
            new Reference(EntityManagerInterface::class),
        ]);
        $seedDef->setPublic(false);
        $container->setDefinition('sybase_orm.cmd.seed.inner', $seedDef);
        $this->registerOrmCommandAdapter($container, 'sybase_orm.cmd.seed', 'sybase:db:seed', 'sybase_orm.cmd.seed.inner');
    }

    /**
     * Registers an ORM command adapter as a Symfony console command.
     */
    private function registerOrmCommandAdapter(ContainerBuilder $container, string $serviceId, string $symfonyName, string $innerServiceId): void
    {
        $adapterDef = new Definition(\SybaseORM\Bundle\Command\OrmCommandAdapter::class, [
            new Reference($innerServiceId),
            $symfonyName,
        ]);
        $adapterDef->addTag('console.command', ['command' => $symfonyName]);
        $container->setDefinition($serviceId, $adapterDef);
    }

    private function registerConnectionServices(ContainerBuilder $container, array $globalConfig, string $name, array $connectionConfig, bool $isFirst): void
    {
        $suffix = '.' . $name;
        $loggerRef = new Reference(LoggerInterface::class, ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
        $instrumentationRef = new Reference(OrmInstrumentationInterface::class);

        // 1. ConnectionManager (optionally wrapped in RetryConnectionManager)
        if (isset($connectionConfig['url']) && $connectionConfig['url'] !== null) {
            $connDef = new Definition(ConnectionManager::class);
            $connDef->setFactory([self::class, 'createConnectionManagerFromUrl']);
            $connDef->setArguments([
                $connectionConfig['url'],
                $connectionConfig['charset_conversion'] ?? false,
                $loggerRef,
                $instrumentationRef,
                $connectionConfig['read_only'] ?? false,
                $connectionConfig['strict_cursors'] ?? false,
            ]);
        } else {
            $connConfig = [
                'host' => $connectionConfig['host'],
                'port' => $connectionConfig['port'],
                'dbname' => $connectionConfig['database'],
                'username' => $connectionConfig['username'],
                'password' => $connectionConfig['password'],
                'charset' => $connectionConfig['charset'],
                'persistent' => $connectionConfig['persistent'],
                'charset_conversion' => $connectionConfig['charset_conversion'] ?? false,
                'read_only' => $connectionConfig['read_only'] ?? false,
                'strict_cursors' => $connectionConfig['strict_cursors'] ?? false,
            ];
            $connDef = new Definition(ConnectionManager::class, [$connConfig, $loggerRef, $instrumentationRef]);
        }
        $connDef->setPublic(false);
        $connDef->addTag('monolog.logger', ['channel' => 'sybase_orm']);
        $connDef->addMethodCall('setHookDispatcher', [new Reference('sybase_orm.hook_dispatcher' . $suffix)]);

        $retryConfig = $connectionConfig['retry'] ?? [];
        if ($retryConfig['enabled'] ?? false) {
            $innerConnId = 'sybase_orm.connection_manager' . $suffix . '.inner';
            $container->setDefinition($innerConnId, $connDef);

            $retryDef = new Definition(RetryConnectionManager::class, [
                new Reference($innerConnId),
                $retryConfig['max_retries'] ?? 3,
                $retryConfig['delay_ms'] ?? 100,
                $loggerRef,
            ]);
            $retryDef->setPublic(false);
            $retryDef->addTag('monolog.logger', ['channel' => 'sybase_orm']);
            $container->setDefinition('sybase_orm.connection_manager' . $suffix, $retryDef);
        } else {
            $container->setDefinition('sybase_orm.connection_manager' . $suffix, $connDef);
        }

        // 1b. HookDispatcher (per-connection so connectionName and isolated failure logging stay scoped)
        $hookDef = new Definition(HookDispatcher::class, [
            new Reference(MetadataReaderInterface::class),
            $loggerRef,
            $name,
        ]);
        $hookDef->setPublic(false);
        $hookDef->addTag('monolog.logger', ['channel' => 'sybase_orm']);
        $container->setDefinition('sybase_orm.hook_dispatcher' . $suffix, $hookDef);

        // 2. IdentityMap (per-connection)
        $imDef = new Definition(IdentityMap::class);
        $imDef->setPublic(false);
        $container->setDefinition('sybase_orm.identity_map' . $suffix, $imDef);

        // 3. CacheManager with optional Valkey second-level cache
        $cacheConfig = $globalConfig['cache'] ?? [];
        $adapter = $cacheConfig['adapter'] ?? null;
        $secondLevelRef = null;

        if (($cacheConfig['enabled'] ?? false) && \in_array($adapter, ['valkey', 'redis'], true)) {
            $valkeyConfig = ($adapter === 'valkey')
                ? ($globalConfig['valkey'] ?? $globalConfig['redis'] ?? [])
                : ($globalConfig['redis'] ?? $globalConfig['valkey'] ?? []);

            $valkeyDef = new Definition(ValkeyClient::class);
            $valkeyDef->setPublic(false);
            $valkeyDef->setFactory([self::class, 'createValkeyClient']);
            $valkeyDef->setArguments([
                $valkeyConfig['host'] ?? '127.0.0.1',
                $valkeyConfig['port'] ?? 6379,
                $valkeyConfig['password'] ?? null,
                $valkeyConfig['database'] ?? 0,
                $valkeyConfig['timeout'] ?? 2.0,
                $valkeyConfig['dsn'] ?? null,
            ]);
            $container->setDefinition('sybase_orm.valkey' . $suffix, $valkeyDef);

            $adapterDef = new Definition(ValkeyCacheAdapter::class, [
                new Reference('sybase_orm.valkey' . $suffix),
                $cacheConfig['prefix'] ?? 'sybase_orm:',
            ]);
            $adapterDef->setPublic(false);
            $container->setDefinition('sybase_orm.cache_adapter' . $suffix, $adapterDef);
            $secondLevelRef = new Reference('sybase_orm.cache_adapter' . $suffix);
        }

        $cacheDef = new Definition(CacheManager::class, [
            new Reference('sybase_orm.identity_map' . $suffix),
            $secondLevelRef,
            $loggerRef,
            $cacheConfig['failure_threshold'] ?? 3,
            $cacheConfig['cooldown_seconds'] ?? 60,
        ]);
        $cacheDef->setPublic(false);
        $cacheDef->addTag('monolog.logger', ['channel' => 'sybase_orm']);
        $container->setDefinition('sybase_orm.cache_manager' . $suffix, $cacheDef);

        // 4. Hydrator (per-connection)
        $hydArgs = [
            new Reference(MetadataReaderInterface::class),
            new Reference(TypeCasterInterface::class),
            new Reference('sybase_orm.identity_map' . $suffix),
            new Reference('sybase_orm.unit_of_work' . $suffix),
            new Reference(ProxyGenerator::class),
            null,
            new Reference('sybase_orm.connection_manager' . $suffix),
        ];
        if (class_exists(InheritanceHandler::class)) {
            $hydArgs[] = new Reference(InheritanceHandler::class);
        }
        $hydDef = new Definition(Hydrator::class, $hydArgs);
        $hydDef->addMethodCall('setEntityManager', [new Reference('sybase_orm.entity_manager' . $suffix)]);
        $hydDef->setPublic(false);
        $container->setDefinition('sybase_orm.hydrator' . $suffix, $hydDef);

        // 5. UnitOfWork
        $uowArgs = [
            new Reference('sybase_orm.connection_manager' . $suffix),
            new Reference(MetadataReaderInterface::class),
            new Reference(DialectInterface::class),
            new Reference(TypeCasterInterface::class),
            new Reference('sybase_orm.identity_map' . $suffix),
            new Reference('sybase_orm.hook_dispatcher' . $suffix),
        ];
        if (class_exists(EntityValidator::class)) {
            $uowArgs[] = new Reference(EntityValidator::class);
        }
        if (class_exists(InheritanceHandler::class)) {
            $uowArgs[] = new Reference(InheritanceHandler::class);
        }
        $uowDef = new Definition(UnitOfWork::class, $uowArgs);
        $uowDef->setPublic(false);
        $container->setDefinition('sybase_orm.unit_of_work' . $suffix, $uowDef);

        // 6. EntityManager
        $emDef = new Definition(EntityManager::class, [
            new Reference('sybase_orm.connection_manager' . $suffix),
            new Reference(MetadataReaderInterface::class),
            new Reference(DialectInterface::class),
            new Reference(TypeCasterInterface::class),
            new Reference('sybase_orm.hydrator' . $suffix),
            new Reference('sybase_orm.unit_of_work' . $suffix),
            new Reference('sybase_orm.identity_map' . $suffix),
            new Reference('sybase_orm.hook_dispatcher' . $suffix),
            new Reference('sybase_orm.cache_manager' . $suffix),
            $loggerRef,
        ]);
        $emDef->setPublic(true);
        $emDef->addTag('monolog.logger', ['channel' => 'sybase_orm']);
        $emDef->addMethodCall('setEntityDirectories', [$globalConfig['entity_directories']]);
        // Bind each EntityManager to its connection name so entity discovery and operations are isolated per connection
        $emDef->addMethodCall('setConnectionName', [$name]);

        foreach ($globalConfig['oql_functions'] ?? [] as $fnName => $sqlTemplate) {
            $emDef->addMethodCall('registerOqlFunction', [(string) $fnName, $sqlTemplate]);
        }

        $container->setDefinition('sybase_orm.entity_manager' . $suffix, $emDef);

        // 6b. Per-connection MigrationManager
        $migDef = new Definition(MigrationManager::class, [
            new Reference('sybase_orm.connection_manager' . $suffix),
            new Reference(MetadataReaderInterface::class),
            new Reference(DialectInterface::class),
            $globalConfig['migrations_directory'],
        ]);
        $migDef->setPublic(false);
        $container->setDefinition('sybase_orm.migration_manager' . $suffix, $migDef);

        // 7. Aliases for the default connection
        if ($isFirst) {
            $container->setAlias(ConnectionManagerInterface::class, 'sybase_orm.connection_manager' . $suffix);
            $container->setAlias(ConnectionManager::class, 'sybase_orm.connection_manager' . $suffix);
            $container->setAlias(HookDispatcher::class, 'sybase_orm.hook_dispatcher' . $suffix);
            $container->setAlias(IdentityMapInterface::class, 'sybase_orm.identity_map' . $suffix);
            $container->setAlias(IdentityMap::class, 'sybase_orm.identity_map' . $suffix);
            $container->setAlias(CacheManagerInterface::class, 'sybase_orm.cache_manager' . $suffix);
            $container->setAlias(CacheManager::class, 'sybase_orm.cache_manager' . $suffix);
            $container->setAlias(HydratorInterface::class, 'sybase_orm.hydrator' . $suffix);
            $container->setAlias(Hydrator::class, 'sybase_orm.hydrator' . $suffix);
            $container->setAlias(UnitOfWorkInterface::class, 'sybase_orm.unit_of_work' . $suffix);
            $container->setAlias(UnitOfWork::class, 'sybase_orm.unit_of_work' . $suffix);
            $container->setAlias(EntityManagerInterface::class, 'sybase_orm.entity_manager' . $suffix)->setPublic(true);
            $container->setAlias(EntityManager::class, 'sybase_orm.entity_manager' . $suffix)->setPublic(true);
        }
    }
}
