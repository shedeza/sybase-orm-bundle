<?php

declare(strict_types=1);

namespace SybaseORM\Bundle\DependencyInjection;

use Psr\EventDispatcher\EventDispatcherInterface;
use SybaseORM\Hook\HookDispatcher;
use SybaseORM\Hook\SymfonyEventDispatcherSubscriber;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Compiler pass that wires event and flush subscribers into every HookDispatcher service.
 *
 * Collects all services tagged with `sybase_orm.event_subscriber` (including
 * autoconfigured implementations of {@see \SybaseORM\Hook\EventSubscriberInterface})
 * and `sybase_orm.flush_subscriber` (including {@see \SybaseORM\Hook\FlushEventSubscriberInterface}),
 * passing the optional `failure_policy` tag attribute ('propagate' or 'isolate').
 *
 * Also bridges ORM lifecycle and flush events to Symfony's EventDispatcher by attaching
 * {@see SymfonyEventDispatcherSubscriber} whenever a PSR-14 EventDispatcherInterface
 * service is available in the container.
 */
final class EventSubscriberCompilerPass implements CompilerPassInterface
{
    public const TAG_EVENT_SUBSCRIBER = 'sybase_orm.event_subscriber';
    public const TAG_FLUSH_SUBSCRIBER = 'sybase_orm.flush_subscriber';
    public const TAG_STATEMENT_SUBSCRIBER = 'sybase_orm.statement_subscriber';

    public function process(ContainerBuilder $container): void
    {
        $hookDispatcherDefs = $this->findHookDispatcherDefinitions($container);

        if (empty($hookDispatcherDefs)) {
            return;
        }

        $taggedEventSubscribers = $container->findTaggedServiceIds(self::TAG_EVENT_SUBSCRIBER);
        $taggedFlushSubscribers = $container->findTaggedServiceIds(self::TAG_FLUSH_SUBSCRIBER);
        $taggedStatementSubscribers = $container->findTaggedServiceIds(self::TAG_STATEMENT_SUBSCRIBER);
        $attachSymfonyBridge = $container->hasDefinition(SymfonyEventDispatcherSubscriber::class)
            && $container->has(EventDispatcherInterface::class)
            && !isset($taggedEventSubscribers[SymfonyEventDispatcherSubscriber::class]);

        foreach ($hookDispatcherDefs as $hookDispatcherDef) {
            foreach ($taggedEventSubscribers as $subscriberId => $tags) {
                $failurePolicy = $tags[0]['failure_policy'] ?? HookDispatcher::FAILURE_POLICY_PROPAGATE;
                $hookDispatcherDef->addMethodCall('addSubscriber', [new Reference($subscriberId), $failurePolicy]);
            }

            foreach ($taggedFlushSubscribers as $subscriberId => $tags) {
                // HookDispatcher::addSubscriber() already registers FlushEventSubscriberInterface
                // instances in $flushSubscribers, so skip dual-interface services here.
                if (isset($taggedEventSubscribers[$subscriberId])) {
                    continue;
                }

                $failurePolicy = $tags[0]['failure_policy'] ?? HookDispatcher::FAILURE_POLICY_PROPAGATE;
                $hookDispatcherDef->addMethodCall('addFlushSubscriber', [new Reference($subscriberId), $failurePolicy]);
            }

            foreach ($taggedStatementSubscribers as $subscriberId => $tags) {
                // HookDispatcher::addSubscriber() already registers StatementSubscriberInterface
                // instances in $statementSubscribers, so skip dual-interface services here.
                if (isset($taggedEventSubscribers[$subscriberId])) {
                    continue;
                }

                $failurePolicy = $tags[0]['failure_policy'] ?? HookDispatcher::FAILURE_POLICY_PROPAGATE;
                $hookDispatcherDef->addMethodCall('addStatementSubscriber', [new Reference($subscriberId), $failurePolicy]);
            }

            // Attach the Symfony EventDispatcher bridge only when a PSR-14 dispatcher
            // service actually exists in the container, avoiding a null TypeError on
            // minimal containers where EventDispatcherInterface is not registered.
            if ($attachSymfonyBridge) {
                $hookDispatcherDef->addMethodCall('addSubscriber', [new Reference(SymfonyEventDispatcherSubscriber::class)]);
            }
        }
    }

    /**
     * Finds all concrete HookDispatcher service definitions (single or per-connection).
     *
     * @return Definition[]
     */
    private function findHookDispatcherDefinitions(ContainerBuilder $container): array
    {
        $definitions = [];

        foreach ($container->getDefinitions() as $definition) {
            if (!$definition->isAbstract() && $definition->getClass() === HookDispatcher::class) {
                $definitions[] = $definition;
            }
        }

        return $definitions;
    }
}
