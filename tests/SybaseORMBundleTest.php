<?php

declare(strict_types=1);

namespace SybaseORM\Bundle\Tests;

use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use SybaseORM\Bundle\SybaseORMBundle;
use SybaseORM\Bundle\Tests\DependencyInjection\DummyEventSubscriber;
use SybaseORM\Bundle\Tests\DependencyInjection\DummyPsrEventDispatcher;
use SybaseORM\Hook\HookDispatcher;
use SybaseORM\Hook\SymfonyEventDispatcherSubscriber;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

class SybaseORMBundleTest extends TestCase
{
    public function testBundleCanBeInstantiated(): void
    {
        $bundle = new SybaseORMBundle();

        $this->assertInstanceOf(SybaseORMBundle::class, $bundle);
    }

    public function testBundleNameIsCorrect(): void
    {
        $bundle = new SybaseORMBundle();

        $this->assertSame('SybaseORMBundle', $bundle->getName());
    }

    public function testBundleWiresEventSubscribersAndSymfonyEventDispatcher(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', '/tmp/test-project');
        $container->setParameter('kernel.cache_dir', '/tmp/test-project/var/cache');
        $container->setParameter('kernel.debug', false);

        $bundle = new SybaseORMBundle();
        $bundle->build($container);

        $extension = $bundle->getContainerExtension();
        $this->assertNotNull($extension);

        $extension->load([
            [
                'connection' => ['url' => 'sybase://sa:pass@localhost:5000/testdb'],
            ],
        ], $container);

        // Register a PSR-14 EventDispatcher and an autoconfigured custom subscriber
        $container->setDefinition(EventDispatcherInterface::class, new Definition(DummyPsrEventDispatcher::class));
        $subDef = new Definition(DummyEventSubscriber::class);
        $subDef->setAutoconfigured(true);
        $container->setDefinition(DummyEventSubscriber::class, $subDef);

        // Make HookDispatcher alias public for inspection after compilation
        $container->getAlias(HookDispatcher::class)->setPublic(true);
        $container->compile();

        /** @var HookDispatcher $hookDispatcher */
        $hookDispatcher = $container->get(HookDispatcher::class);
        $subscribers = $hookDispatcher->getSubscribers();

        $this->assertCount(2, $subscribers);
        $classes = array_map('get_class', $subscribers);
        $this->assertContains(DummyEventSubscriber::class, $classes);
        $this->assertContains(SymfonyEventDispatcherSubscriber::class, $classes);
    }
}
