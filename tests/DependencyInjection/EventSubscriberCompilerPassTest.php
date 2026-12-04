<?php

declare(strict_types=1);

namespace SybaseORM\Bundle\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use SybaseORM\Bundle\DependencyInjection\EventSubscriberCompilerPass;
use SybaseORM\Hook\EventSubscriberInterface;
use SybaseORM\Hook\FlushEvent;
use SybaseORM\Hook\FlushEventSubscriberInterface;
use SybaseORM\Hook\HookDispatcher;
use SybaseORM\Hook\StatementExecutedEvent;
use SybaseORM\Hook\StatementSubscriberInterface;
use SybaseORM\Hook\SymfonyEventDispatcherSubscriber;
use SybaseORM\Metadata\MetadataReader;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

final class EventSubscriberCompilerPassTest extends TestCase
{
    public function testProcessWithoutHookDispatcherDoesNothing(): void
    {
        $container = new ContainerBuilder();
        $pass = new EventSubscriberCompilerPass();

        $pass->process($container);

        $this->assertFalse($container->hasDefinition(HookDispatcher::class));
    }

    public function testTaggedSubscribersAreAddedToHookDispatcher(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(HookDispatcher::class, new Definition(HookDispatcher::class, [
            new Definition(MetadataReader::class),
        ]))->setPublic(true);

        $subscriberDef = new Definition(DummyEventSubscriber::class);
        $subscriberDef->addTag('sybase_orm.event_subscriber');
        $container->setDefinition(DummyEventSubscriber::class, $subscriberDef);

        $container->addCompilerPass(new EventSubscriberCompilerPass());
        $container->compile();

        /** @var HookDispatcher $dispatcher */
        $dispatcher = $container->get(HookDispatcher::class);
        $subscribers = $dispatcher->getSubscribers();

        $this->assertCount(1, $subscribers);
        $this->assertInstanceOf(DummyEventSubscriber::class, $subscribers[0]);
    }

    public function testTaggedSubscriberWithIsolatePolicyDoesNotPropagateExceptions(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(HookDispatcher::class, new Definition(HookDispatcher::class, [
            new Definition(MetadataReader::class),
        ]))->setPublic(true);

        $subscriberDef = new Definition(FailingEventSubscriber::class);
        $subscriberDef->addTag('sybase_orm.event_subscriber', ['failure_policy' => HookDispatcher::FAILURE_POLICY_ISOLATE]);
        $container->setDefinition(FailingEventSubscriber::class, $subscriberDef);

        $container->addCompilerPass(new EventSubscriberCompilerPass());
        $container->compile();

        /** @var HookDispatcher $dispatcher */
        $dispatcher = $container->get(HookDispatcher::class);

        // Should not throw when policy is isolate
        $dispatcher->dispatch(new DummyHookEntity(), 'PostPersist');
        $this->assertCount(1, $dispatcher->getSubscribers());
    }

    public function testFlushOnlySubscriberIsRegisteredViaAddFlushSubscriber(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(HookDispatcher::class, new Definition(HookDispatcher::class, [
            new Definition(MetadataReader::class),
        ]))->setPublic(true);

        $flushDef = new Definition(DummyFlushSubscriber::class);
        $flushDef->addTag('sybase_orm.flush_subscriber');
        $container->setDefinition(DummyFlushSubscriber::class, $flushDef);

        $container->addCompilerPass(new EventSubscriberCompilerPass());
        $container->compile();

        /** @var HookDispatcher $dispatcher */
        $dispatcher = $container->get(HookDispatcher::class);
        $dispatcher->dispatchFlush(new FlushEvent(FlushEvent::POST_FLUSH));

        $this->assertSame(1, DummyFlushSubscriber::$postFlushCalls);
    }

    public function testDualSubscriberIsNotDoubleRegisteredAsFlushSubscriber(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(HookDispatcher::class, new Definition(HookDispatcher::class, [
            new Definition(MetadataReader::class),
        ]))->setPublic(true);

        $dualDef = new Definition(DummyDualSubscriber::class);
        $dualDef->addTag('sybase_orm.event_subscriber');
        $dualDef->addTag('sybase_orm.flush_subscriber');
        $container->setDefinition(DummyDualSubscriber::class, $dualDef);

        $container->addCompilerPass(new EventSubscriberCompilerPass());
        $container->compile();

        DummyDualSubscriber::$postFlushCalls = 0;

        /** @var HookDispatcher $dispatcher */
        $dispatcher = $container->get(HookDispatcher::class);
        $dispatcher->dispatchFlush(new FlushEvent(FlushEvent::POST_FLUSH));

        $this->assertSame(1, DummyDualSubscriber::$postFlushCalls);
    }

    public function testStatementOnlySubscriberIsRegisteredViaAddStatementSubscriber(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(HookDispatcher::class, new Definition(HookDispatcher::class, [
            new Definition(MetadataReader::class),
        ]))->setPublic(true);

        $stmtDef = new Definition(DummyStatementSubscriber::class);
        $stmtDef->addTag('sybase_orm.statement_subscriber');
        $container->setDefinition(DummyStatementSubscriber::class, $stmtDef);

        $container->addCompilerPass(new EventSubscriberCompilerPass());
        $container->compile();

        DummyStatementSubscriber::$statementCalls = 0;

        /** @var HookDispatcher $dispatcher */
        $dispatcher = $container->get(HookDispatcher::class);
        $dispatcher->dispatchStatement(new StatementExecutedEvent('UPDATE t SET a = 1', [], 1));

        $this->assertSame(1, DummyStatementSubscriber::$statementCalls);
    }

    public function testDualStatementSubscriberIsNotDoubleRegistered(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(HookDispatcher::class, new Definition(HookDispatcher::class, [
            new Definition(MetadataReader::class),
        ]))->setPublic(true);

        $dualDef = new Definition(DummyDualStatementSubscriber::class);
        $dualDef->addTag('sybase_orm.event_subscriber');
        $dualDef->addTag('sybase_orm.statement_subscriber');
        $container->setDefinition(DummyDualStatementSubscriber::class, $dualDef);

        $container->addCompilerPass(new EventSubscriberCompilerPass());
        $container->compile();

        DummyDualStatementSubscriber::$statementCalls = 0;

        /** @var HookDispatcher $dispatcher */
        $dispatcher = $container->get(HookDispatcher::class);
        $dispatcher->dispatchStatement(new StatementExecutedEvent('DELETE FROM t WHERE id = ?', [1], 1));

        $this->assertSame(1, DummyDualStatementSubscriber::$statementCalls);
    }

    public function testMultipleHookDispatchersReceiveSubscribers(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('sybase_orm.hook_dispatcher.primary', new Definition(HookDispatcher::class, [
            new Definition(MetadataReader::class),
        ]))->setPublic(true);
        $container->setDefinition('sybase_orm.hook_dispatcher.secondary', new Definition(HookDispatcher::class, [
            new Definition(MetadataReader::class),
        ]))->setPublic(true);

        $subscriberDef = new Definition(DummyEventSubscriber::class);
        $subscriberDef->addTag('sybase_orm.event_subscriber');
        $container->setDefinition(DummyEventSubscriber::class, $subscriberDef);

        $container->addCompilerPass(new EventSubscriberCompilerPass());
        $container->compile();

        /** @var HookDispatcher $primary */
        $primary = $container->get('sybase_orm.hook_dispatcher.primary');
        /** @var HookDispatcher $secondary */
        $secondary = $container->get('sybase_orm.hook_dispatcher.secondary');

        $this->assertCount(1, $primary->getSubscribers());
        $this->assertCount(1, $secondary->getSubscribers());
    }

    public function testSymfonyEventDispatcherSubscriberIsAddedWhenPsr14DispatcherExists(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(HookDispatcher::class, new Definition(HookDispatcher::class, [
            new Definition(MetadataReader::class),
        ]))->setPublic(true);

        $container->setDefinition(EventDispatcherInterface::class, new Definition(DummyPsrEventDispatcher::class));
        $container->setDefinition(SymfonyEventDispatcherSubscriber::class, new Definition(
            SymfonyEventDispatcherSubscriber::class,
            [new Reference(EventDispatcherInterface::class, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)],
        ));

        $container->addCompilerPass(new EventSubscriberCompilerPass());
        $container->compile();

        /** @var HookDispatcher $dispatcher */
        $dispatcher = $container->get(HookDispatcher::class);
        $subscribers = $dispatcher->getSubscribers();

        $this->assertCount(1, $subscribers);
        $this->assertInstanceOf(SymfonyEventDispatcherSubscriber::class, $subscribers[0]);
    }

    public function testSymfonyEventDispatcherSubscriberIsSkippedWhenPsr14DispatcherIsMissing(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(HookDispatcher::class, new Definition(HookDispatcher::class, [
            new Definition(MetadataReader::class),
        ]))->setPublic(true);

        $container->setDefinition(SymfonyEventDispatcherSubscriber::class, new Definition(
            SymfonyEventDispatcherSubscriber::class,
            [new Reference(EventDispatcherInterface::class, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)],
        ));

        $container->addCompilerPass(new EventSubscriberCompilerPass());
        $container->compile();

        /** @var HookDispatcher $dispatcher */
        $dispatcher = $container->get(HookDispatcher::class);

        $this->assertCount(0, $dispatcher->getSubscribers());
    }

    public function testSymfonyEventDispatcherSubscriberIsNotAddedTwiceIfAlsoTagged(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(HookDispatcher::class, new Definition(HookDispatcher::class, [
            new Definition(MetadataReader::class),
        ]))->setPublic(true);

        $container->setDefinition(EventDispatcherInterface::class, new Definition(DummyPsrEventDispatcher::class));
        $subDef = new Definition(
            SymfonyEventDispatcherSubscriber::class,
            [new Reference(EventDispatcherInterface::class, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)],
        );
        $subDef->addTag('sybase_orm.event_subscriber');
        $container->setDefinition(SymfonyEventDispatcherSubscriber::class, $subDef);

        $container->addCompilerPass(new EventSubscriberCompilerPass());
        $container->compile();

        /** @var HookDispatcher $dispatcher */
        $dispatcher = $container->get(HookDispatcher::class);

        $this->assertCount(1, $dispatcher->getSubscribers());
    }
}

final class DummyEventSubscriber implements EventSubscriberInterface
{
    public function getSubscribedEvents(): array
    {
        return ['PostPersist'];
    }

    public function onEvent(object $entity, string $hookType): void {}
}

final class FailingEventSubscriber implements EventSubscriberInterface
{
    public function getSubscribedEvents(): array
    {
        return ['PostPersist'];
    }

    public function onEvent(object $entity, string $hookType): void
    {
        throw new RuntimeException('Subscriber failed');
    }
}

final class DummyFlushSubscriber implements FlushEventSubscriberInterface
{
    public static int $postFlushCalls = 0;

    public function onPostFlush(FlushEvent $event): void
    {
        self::$postFlushCalls++;
    }

    public function onRollback(FlushEvent $event): void {}
}

final class DummyDualSubscriber implements EventSubscriberInterface, FlushEventSubscriberInterface
{
    public static int $postFlushCalls = 0;

    public function getSubscribedEvents(): array
    {
        return ['PostPersist'];
    }

    public function onEvent(object $entity, string $hookType): void {}

    public function onPostFlush(FlushEvent $event): void
    {
        self::$postFlushCalls++;
    }

    public function onRollback(FlushEvent $event): void {}
}

final class DummyStatementSubscriber implements StatementSubscriberInterface
{
    public static int $statementCalls = 0;

    public function onStatementExecuted(StatementExecutedEvent $event): void
    {
        self::$statementCalls++;
    }
}

final class DummyDualStatementSubscriber implements EventSubscriberInterface, StatementSubscriberInterface
{
    public static int $statementCalls = 0;

    public function getSubscribedEvents(): array
    {
        return ['PostPersist'];
    }

    public function onEvent(object $entity, string $hookType): void {}

    public function onStatementExecuted(StatementExecutedEvent $event): void
    {
        self::$statementCalls++;
    }
}

final class DummyPsrEventDispatcher implements EventDispatcherInterface
{
    public function dispatch(object $event): object
    {
        return $event;
    }
}

#[\SybaseORM\Attribute\Entity(table: 'dummy_hook_entity')]
final class DummyHookEntity
{
    #[\SybaseORM\Attribute\Id]
    public ?int $id = null;
}
