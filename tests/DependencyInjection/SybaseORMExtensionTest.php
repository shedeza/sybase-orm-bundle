<?php

declare(strict_types=1);

namespace SybaseORM\Bundle\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use SybaseORM\Bundle\CacheWarmer\ProxyCacheWarmer;
use SybaseORM\Bundle\Command\InstallCommand;
use SybaseORM\Bundle\Command\ProxyGenerateCommand;
use SybaseORM\Bundle\DependencyInjection\SybaseORMExtension;
use SybaseORM\Connection\ConnectionManager;
use SybaseORM\Connection\ConnectionManagerInterface;
use SybaseORM\Dialect\DialectInterface;
use SybaseORM\Hook\HookDispatcher;
use SybaseORM\Hydrator\HydratorInterface;
use SybaseORM\Instrumentation\OrmInstrumentationInterface;
use SybaseORM\Metadata\MetadataReaderInterface;
use SybaseORM\ORM\EntityManager;
use SybaseORM\ORM\EntityManagerInterface;
use SybaseORM\ORM\EntityManagerRegistry;
use SybaseORM\ORM\IdentityMapInterface;
use SybaseORM\ORM\UnitOfWorkInterface;
use SybaseORM\Proxy\ProxyGenerator;
use SybaseORM\Type\TypeCasterInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class SybaseORMExtensionTest extends TestCase
{
    private ContainerBuilder $container;
    private SybaseORMExtension $extension;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
        $this->container->setParameter('kernel.project_dir', '/tmp/test-project');
        $this->container->setParameter('kernel.cache_dir', '/tmp/test-project/var/cache');
        $this->container->setParameter('kernel.debug', true);
        $this->extension = new SybaseORMExtension();
    }

    public function testGetAlias(): void
    {
        $this->assertSame('sybase_orm', $this->extension->getAlias());
    }

    public function testNoConnectionRegistersOnlyInstallCommand(): void
    {
        $this->extension->load([], $this->container);

        // InstallCommand should be available even without configuration
        $this->assertTrue($this->container->hasDefinition(InstallCommand::class));

        // Core services should NOT be registered
        $this->assertFalse($this->container->has(EntityManagerInterface::class));
        $this->assertFalse($this->container->has(ConnectionManagerInterface::class));
    }

    public function testSingleConnectionRegistersAllServices(): void
    {
        $this->loadWithDefaultConnection();

        // Core interfaces registered
        $this->assertTrue($this->container->has(MetadataReaderInterface::class));
        $this->assertTrue($this->container->has(DialectInterface::class));
        $this->assertTrue($this->container->has(TypeCasterInterface::class));
        $this->assertTrue($this->container->has(ConnectionManagerInterface::class));
        $this->assertTrue($this->container->has(IdentityMapInterface::class));
        $this->assertTrue($this->container->has(HydratorInterface::class));
        $this->assertTrue($this->container->has(UnitOfWorkInterface::class));
        $this->assertTrue($this->container->has(EntityManagerInterface::class));
        $this->assertTrue($this->container->hasDefinition(EntityManagerRegistry::class));
    }

    public function testCommandsAreRegistered(): void
    {
        $this->loadWithDefaultConnection();

        // Bundle-specific commands
        $this->assertTrue($this->container->hasDefinition(InstallCommand::class));
        $this->assertTrue($this->container->hasDefinition(ProxyGenerateCommand::class));

        // ORM native commands (via adapter)
        $this->assertTrue($this->container->hasDefinition('sybase_orm.cmd.migrate'));
        $this->assertTrue($this->container->hasDefinition('sybase_orm.cmd.migrate_status'));
        $this->assertTrue($this->container->hasDefinition('sybase_orm.cmd.migrate_generate'));
        $this->assertTrue($this->container->hasDefinition('sybase_orm.cmd.migrate_rollback'));
        $this->assertTrue($this->container->hasDefinition('sybase_orm.cmd.migrate_reset'));
        $this->assertTrue($this->container->hasDefinition('sybase_orm.cmd.migrate_fresh'));
        $this->assertTrue($this->container->hasDefinition('sybase_orm.cmd.migrate_preview'));
        $this->assertTrue($this->container->hasDefinition('sybase_orm.cmd.schema_validate'));
        $this->assertTrue($this->container->hasDefinition('sybase_orm.cmd.cache_clear'));
        $this->assertTrue($this->container->hasDefinition('sybase_orm.cmd.make_entity'));
        $this->assertTrue($this->container->hasDefinition('sybase_orm.cmd.orm_info'));
    }

    public function testCommandsHaveConsoleCommandTag(): void
    {
        $this->loadWithDefaultConnection();

        $commands = [
            InstallCommand::class,
            ProxyGenerateCommand::class,
            'sybase_orm.cmd.migrate',
            'sybase_orm.cmd.migrate_status',
            'sybase_orm.cmd.cache_clear',
            'sybase_orm.cmd.schema_validate',
            'sybase_orm.cmd.make_entity',
            'sybase_orm.cmd.orm_info',
        ];

        foreach ($commands as $serviceId) {
            $definition = $this->container->getDefinition($serviceId);
            $this->assertTrue(
                $definition->hasTag('console.command'),
                \sprintf('%s should have console.command tag', $serviceId),
            );
        }
    }

    public function testCacheWarmerIsRegistered(): void
    {
        $this->loadWithDefaultConnection();

        $this->assertTrue($this->container->hasDefinition(ProxyCacheWarmer::class));
        $definition = $this->container->getDefinition(ProxyCacheWarmer::class);
        $this->assertTrue($definition->hasTag('kernel.cache_warmer'));
    }

    public function testProxyGeneratorIsRegistered(): void
    {
        $this->loadWithDefaultConnection();

        $this->assertTrue($this->container->hasDefinition(ProxyGenerator::class));
    }

    public function testHookDispatcherIsRegistered(): void
    {
        $this->loadWithDefaultConnection();

        $this->assertTrue($this->container->has(HookDispatcher::class));
        $this->assertTrue($this->container->hasDefinition('sybase_orm.hook_dispatcher.default'));
    }

    public function testEventSubscriberAutoconfigurationIsRegistered(): void
    {
        $this->loadWithDefaultConnection();

        $autoconfigured = $this->container->getAutoconfiguredInstanceof();
        $this->assertArrayHasKey(\SybaseORM\Hook\EventSubscriberInterface::class, $autoconfigured);
        $this->assertTrue(
            $autoconfigured[\SybaseORM\Hook\EventSubscriberInterface::class]->hasTag('sybase_orm.event_subscriber'),
        );
        $this->assertArrayHasKey(\SybaseORM\Hook\FlushEventSubscriberInterface::class, $autoconfigured);
        $this->assertTrue(
            $autoconfigured[\SybaseORM\Hook\FlushEventSubscriberInterface::class]->hasTag('sybase_orm.flush_subscriber'),
        );
        $this->assertArrayHasKey(\SybaseORM\Hook\StatementSubscriberInterface::class, $autoconfigured);
        $this->assertTrue(
            $autoconfigured[\SybaseORM\Hook\StatementSubscriberInterface::class]->hasTag('sybase_orm.statement_subscriber'),
        );
    }

    public function testParametersAreStored(): void
    {
        $this->loadWithDefaultConnection();

        $this->assertTrue($this->container->hasParameter('sybase_orm.entity_directories'));
        $this->assertTrue($this->container->hasParameter('sybase_orm.proxy_directory'));
        $this->assertTrue($this->container->hasParameter('sybase_orm.migrations_directory'));

        $this->assertSame(
            ['%kernel.project_dir%/src/Entity'],
            $this->container->getParameter('sybase_orm.entity_directories'),
        );
    }

    public function testMultipleConnectionsRegisterSeparateServices(): void
    {
        $this->extension->load([
            [
                'connections' => [
                    'primary' => ['url' => 'sybase://u:p@h:5000/db1'],
                    'reporting' => ['url' => 'sybase://u:p@h:5000/db2'],
                ],
            ],
        ], $this->container);

        // Both entity managers registered
        $this->assertTrue($this->container->hasDefinition('sybase_orm.entity_manager.primary'));
        $this->assertTrue($this->container->hasDefinition('sybase_orm.entity_manager.reporting'));

        // Primary is aliased to the interface
        $this->assertTrue($this->container->has(EntityManagerInterface::class));
    }

    public function testEntityManagerIsPublic(): void
    {
        $this->loadWithDefaultConnection();

        $definition = $this->container->getDefinition('sybase_orm.entity_manager.default');
        $this->assertTrue($definition->isPublic());
    }

    public function testEntityManagerRegistryIsPublic(): void
    {
        $this->loadWithDefaultConnection();

        $definition = $this->container->getDefinition(EntityManagerRegistry::class);
        $this->assertTrue($definition->isPublic());
    }

    public function testConnectionWithUrlUsesFactory(): void
    {
        $this->loadWithDefaultConnection();

        $definition = $this->container->getDefinition('sybase_orm.connection_manager.default');
        $this->assertNotNull($definition->getFactory());
    }

    public function testConnectionWithParamsUsesDirectInstantiation(): void
    {
        $this->extension->load([
            [
                'connection' => [
                    'host' => '10.0.0.1',
                    'port' => 5000,
                    'database' => 'testdb',
                    'username' => 'sa',
                    'password' => 'pass',
                ],
            ],
        ], $this->container);

        $definition = $this->container->getDefinition('sybase_orm.connection_manager.default');
        $this->assertNull($definition->getFactory());
    }

    public function testInstrumentationIsRegistered(): void
    {
        $this->loadWithDefaultConnection();

        $this->assertTrue($this->container->has(OrmInstrumentationInterface::class));
    }

    public function testInheritanceHandlerAndEntityValidatorAreRegistered(): void
    {
        $this->loadWithDefaultConnection();

        $this->assertTrue($this->container->hasDefinition(\SybaseORM\ORM\InheritanceHandler::class));
        $this->assertTrue($this->container->hasDefinition(\SybaseORM\ORM\EntityValidator::class));
    }

    public function testUrlConnectionWithYamlReadOnlyEnforcesReadOnly(): void
    {
        $this->extension->load([
            [
                'connections' => [
                    'nomina' => [
                        'url' => 'sybase://sa:pass@localhost:5000/nomina',
                        'read_only' => true,
                    ],
                ],
            ],
        ], $this->container);

        $this->container->getDefinition('sybase_orm.connection_manager.nomina')->setPublic(true);
        $this->container->compile();

        /** @var ConnectionManager $connectionManager */
        $connectionManager = $this->container->get('sybase_orm.connection_manager.nomina');
        $this->assertTrue($connectionManager->isReadOnly());
    }

    public function testUrlConnectionWithQueryStringReadOnlyRemainsReadOnlyWhenYamlFalseOrOmitted(): void
    {
        $this->extension->load([
            [
                'connections' => [
                    'nomina_false' => [
                        'url' => 'sybase://sa:pass@localhost:5000/nomina?read_only=true',
                        'read_only' => false,
                    ],
                    'nomina_omitted' => [
                        'url' => 'sybase://sa:pass@localhost:5000/nomina?read_only=true',
                    ],
                ],
            ],
        ], $this->container);

        $this->container->getDefinition('sybase_orm.connection_manager.nomina_false')->setPublic(true);
        $this->container->getDefinition('sybase_orm.connection_manager.nomina_omitted')->setPublic(true);
        $this->container->compile();

        /** @var ConnectionManager $cmFalse */
        $cmFalse = $this->container->get('sybase_orm.connection_manager.nomina_false');
        /** @var ConnectionManager $cmOmitted */
        $cmOmitted = $this->container->get('sybase_orm.connection_manager.nomina_omitted');

        $this->assertTrue($cmFalse->isReadOnly());
        $this->assertTrue($cmOmitted->isReadOnly());
    }

    public function testUrlConnectionWithoutReadOnlyIsWritable(): void
    {
        $this->extension->load([
            [
                'connections' => [
                    'nomina' => [
                        'url' => 'sybase://sa:pass@localhost:5000/nomina',
                    ],
                ],
            ],
        ], $this->container);

        $this->container->getDefinition('sybase_orm.connection_manager.nomina')->setPublic(true);
        $this->container->compile();

        /** @var ConnectionManager $connectionManager */
        $connectionManager = $this->container->get('sybase_orm.connection_manager.nomina');
        $this->assertFalse($connectionManager->isReadOnly());
    }

    public function testMultiConnectionEntityManagersReceiveConnectionName(): void
    {
        $this->extension->load([
            [
                'connections' => [
                    'default' => ['url' => 'sybase://u:p@h:5000/db1'],
                    'rhbdd01' => ['url' => 'sybase://u:p@h:5000/db2'],
                ],
            ],
        ], $this->container);

        foreach (['default', 'rhbdd01'] as $name) {
            $definition = $this->container->getDefinition('sybase_orm.entity_manager.' . $name);
            $this->assertContains(
                ['setConnectionName', [$name]],
                $definition->getMethodCalls(),
                \sprintf('EntityManager for "%s" should call setConnectionName("%s").', $name, $name),
            );
        }

        $this->container->compile();

        foreach (['default', 'rhbdd01'] as $name) {
            /** @var EntityManager $em */
            $em = $this->container->get('sybase_orm.entity_manager.' . $name);
            $this->assertSame($name, $em->getConnectionName());
        }
    }

    public function testMultiConnectionHookDispatchersAreIsolated(): void
    {
        $this->extension->load([
            [
                'connections' => [
                    'default' => ['url' => 'sybase://u:p@h:5000/db1'],
                    'rhbdd01' => ['url' => 'sybase://u:p@h:5000/db2'],
                ],
            ],
        ], $this->container);

        $this->container->getDefinition('sybase_orm.hook_dispatcher.default')->setPublic(true);
        $this->container->getDefinition('sybase_orm.hook_dispatcher.rhbdd01')->setPublic(true);
        $this->container->compile();

        /** @var HookDispatcher $hdDefault */
        $hdDefault = $this->container->get('sybase_orm.hook_dispatcher.default');
        /** @var HookDispatcher $hdRhbdd */
        $hdRhbdd = $this->container->get('sybase_orm.hook_dispatcher.rhbdd01');

        $this->assertNotSame($hdDefault, $hdRhbdd);
        $this->assertSame('default', $hdDefault->getConnectionName());
        $this->assertSame('rhbdd01', $hdRhbdd->getConnectionName());
    }

    public function testAuditSubscriberIsRegisteredWhenEnabled(): void
    {
        $this->extension->load([
            [
                'connection' => ['url' => 'sybase://sa:pass@localhost:5000/testdb'],
                'audit' => [
                    'enabled' => true,
                    'failure_policy' => 'isolate',
                ],
            ],
        ], $this->container);

        $this->assertTrue($this->container->hasDefinition(\SybaseORM\Hook\AuditSubscriber::class));
        $def = $this->container->getDefinition(\SybaseORM\Hook\AuditSubscriber::class);
        $this->assertTrue($def->hasTag('sybase_orm.event_subscriber'));
        $tags = $def->getTag('sybase_orm.event_subscriber');
        $this->assertSame('isolate', $tags[0]['failure_policy'] ?? null);
    }

    public function testRetryConnectionManagerWrapsConnectionWhenEnabled(): void
    {
        $this->extension->load([
            [
                'connection' => [
                    'url' => 'sybase://sa:pass@localhost:5000/testdb',
                    'retry' => [
                        'enabled' => true,
                        'max_retries' => 5,
                        'delay_ms' => 250,
                    ],
                ],
            ],
        ], $this->container);

        $this->assertTrue($this->container->hasDefinition('sybase_orm.connection_manager.default.inner'));
        $def = $this->container->getDefinition('sybase_orm.connection_manager.default');
        $this->assertSame(\SybaseORM\Connection\RetryConnectionManager::class, $def->getClass());
        $this->assertSame(5, $def->getArgument(1));
        $this->assertSame(250, $def->getArgument(2));
    }

    public function testCustomTypesAndOqlFunctionsAreRegistered(): void
    {
        $this->extension->load([
            [
                'connection' => ['url' => 'sybase://sa:pass@localhost:5000/testdb'],
                'custom_types' => ['money_mx' => 'App\\Type\\MoneyType'],
                'oql_functions' => ['YEAR' => 'DATEPART(yy, %s)'],
            ],
        ], $this->container);

        $typeCasterDef = $this->container->getDefinition(\SybaseORM\Type\TypeCaster::class);
        $this->assertContains(
            ['registerType', ['money_mx', 'App\\Type\\MoneyType']],
            $typeCasterDef->getMethodCalls(),
        );

        $emDef = $this->container->getDefinition('sybase_orm.entity_manager.default');
        $this->assertContains(
            ['registerOqlFunction', ['YEAR', 'DATEPART(yy, %s)']],
            $emDef->getMethodCalls(),
        );
    }

    public function testCacheClearCommandDoesNotDuplicateProxyDirectory(): void
    {
        $this->loadWithDefaultConnection();

        $def = $this->container->getDefinition('sybase_orm.cmd.cache_clear.inner');
        $this->assertNull($def->getArgument(1));
    }

    public function testConnectionManagerReceivesHookDispatcher(): void
    {
        $this->loadWithDefaultConnection();

        $connDef = $this->container->getDefinition('sybase_orm.connection_manager.default');
        $calls = $connDef->getMethodCalls();
        $hookCalls = array_filter($calls, static fn(array $call): bool => $call[0] === 'setHookDispatcher');

        $this->assertCount(1, $hookCalls);
        $firstCall = array_values($hookCalls)[0];
        $this->assertSame('sybase_orm.hook_dispatcher.default', (string) $firstCall[1][0]);
    }

    public function testProfilerCollectBacktraceRegistersDecorator(): void
    {
        $this->extension->load([
            [
                'connection' => ['url' => 'sybase://sa:pass@localhost:5000/testdb'],
                'profiler' => [
                    'collect_backtrace' => true,
                    'backtrace_exclude' => ['src/Infrastructure/Adapter/'],
                ],
            ],
        ], $this->container);

        $this->assertTrue($this->container->hasDefinition(\SybaseORM\Bundle\DataCollector\BacktraceInstrumentationDecorator::class));
        $backtraceDef = $this->container->getDefinition(\SybaseORM\Bundle\DataCollector\BacktraceInstrumentationDecorator::class);
        $this->assertSame(
            ['%kernel.cache_dir%', '%kernel.cache_dir%/sybase_orm/proxies', 'src/Infrastructure/Adapter/'],
            $backtraceDef->getArgument(1),
        );
        $this->assertSame(
            \SybaseORM\Bundle\DataCollector\BacktraceInstrumentationDecorator::class,
            (string) $this->container->getAlias(OrmInstrumentationInterface::class),
        );

        $collectorDef = $this->container->getDefinition(\SybaseORM\Bundle\DataCollector\SybaseQueryCollector::class);
        $this->assertCount(2, $collectorDef->getArguments());
    }

    public function testValkeySecondLevelCacheIsRegistered(): void
    {
        $this->extension->load([
            [
                'connection' => ['url' => 'sybase://sa:pass@localhost:5000/testdb'],
                'cache' => [
                    'enabled' => true,
                    'adapter' => 'valkey',
                    'prefix' => 'test:',
                ],
                'valkey' => [
                    'host' => '127.0.0.1',
                    'port' => 6379,
                ],
            ],
        ], $this->container);

        $this->assertTrue($this->container->hasDefinition('sybase_orm.valkey.default'));
        $this->assertTrue($this->container->hasDefinition('sybase_orm.cache_adapter.default'));
        $adapterDef = $this->container->getDefinition('sybase_orm.cache_adapter.default');
        $this->assertSame(\SybaseORM\Cache\ValkeyCacheAdapter::class, $adapterDef->getClass());
    }

    public function testMonologLoggerChannelTagIsApplied(): void
    {
        $this->loadWithDefaultConnection();

        foreach ([
            'sybase_orm.connection_manager.default',
            'sybase_orm.hook_dispatcher.default',
            'sybase_orm.cache_manager.default',
            'sybase_orm.entity_manager.default',
        ] as $serviceId) {
            $def = $this->container->getDefinition($serviceId);
            $this->assertTrue($def->hasTag('monolog.logger'), \sprintf('%s should have monolog.logger tag', $serviceId));
            $tags = $def->getTag('monolog.logger');
            $this->assertSame('sybase_orm', $tags[0]['channel'] ?? null);
        }
    }

    public function testUrlConnectionMergesYamlAndQueryStringStrictCursors(): void
    {
        $this->extension->load([
            [
                'connections' => [
                    'yaml_only' => [
                        'url' => 'sybase://sa:pass@localhost:5000/db1',
                        'strict_cursors' => true,
                    ],
                    'url_only' => [
                        'url' => 'sybase://sa:pass@localhost:5000/db2?strict_cursors=true',
                        'strict_cursors' => false,
                    ],
                    'neither' => [
                        'url' => 'sybase://sa:pass@localhost:5000/db3',
                    ],
                ],
            ],
        ], $this->container);

        $this->container->getDefinition('sybase_orm.connection_manager.yaml_only')->setPublic(true);
        $this->container->getDefinition('sybase_orm.connection_manager.url_only')->setPublic(true);
        $this->container->getDefinition('sybase_orm.connection_manager.neither')->setPublic(true);
        $this->container->compile();

        /** @var ConnectionManager $cmYaml */
        $cmYaml = $this->container->get('sybase_orm.connection_manager.yaml_only');
        /** @var ConnectionManager $cmUrl */
        $cmUrl = $this->container->get('sybase_orm.connection_manager.url_only');
        /** @var ConnectionManager $cmNeither */
        $cmNeither = $this->container->get('sybase_orm.connection_manager.neither');

        $this->assertTrue($cmYaml->getConfigSafe()['strict_cursors']);
        $this->assertTrue($cmUrl->getConfigSafe()['strict_cursors']);
        $this->assertFalse($cmNeither->getConfigSafe()['strict_cursors']);
    }

    private function loadWithDefaultConnection(): void
    {
        $this->extension->load([
            [
                'connection' => ['url' => 'sybase://sa:pass@localhost:5000/testdb'],
            ],
        ], $this->container);
    }
}
