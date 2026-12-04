<?php

declare(strict_types=1);

namespace SybaseORM\Bundle;

use SybaseORM\Bundle\DependencyInjection\EntityDiscoveryCompilerPass;
use SybaseORM\Bundle\DependencyInjection\EventSubscriberCompilerPass;
use SybaseORM\Bundle\DependencyInjection\RepositoryAutowiringCompilerPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class SybaseORMBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new RepositoryAutowiringCompilerPass());
        $container->addCompilerPass(new EventSubscriberCompilerPass());
        $container->addCompilerPass(new EntityDiscoveryCompilerPass());
    }

    public function getPath(): string
    {
        return __DIR__;
    }
}
