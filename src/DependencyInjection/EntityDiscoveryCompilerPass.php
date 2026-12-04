<?php

declare(strict_types=1);

namespace SybaseORM\Bundle\DependencyInjection;

use SybaseORM\Metadata\EntityDiscovery;
use SybaseORM\Metadata\MetadataReader;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Compiler pass that populates discovered entity FQCNs into ORM console commands.
 *
 * Scans the configured `sybase_orm.entity_directories` at container compile time
 * so commands like `sybase:orm:info` and `sybase:make:migration` know all mapped
 * entity classes without manual listing.
 */
final class EntityDiscoveryCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('sybase_orm.entity_directories')) {
            return;
        }

        $hasOrmInfo = $container->hasDefinition('sybase_orm.cmd.orm_info.inner');
        $hasMakeMigration = $container->hasDefinition('sybase_orm.cmd.make_migration.inner');

        if (!$hasOrmInfo && !$hasMakeMigration) {
            return;
        }

        /** @var string[] $entityDirs */
        $entityDirs = $container->getParameter('sybase_orm.entity_directories');

        if (empty($entityDirs)) {
            return;
        }

        // Resolve %kernel.project_dir% or other container parameters inside directory paths
        $resolvedDirs = array_map(
            static fn(string $dir): string => (string) $container->getParameterBag()->resolveValue($dir),
            $entityDirs,
        );

        $metadataReader = new MetadataReader();
        $discovery = new EntityDiscovery($metadataReader);
        $entityClasses = $discovery->discoverEntityClasses($resolvedDirs);
        MetadataReader::clearMemoryCache();

        if ($hasOrmInfo) {
            $container->getDefinition('sybase_orm.cmd.orm_info.inner')->setArgument(1, $entityClasses);
        }

        if ($hasMakeMigration) {
            $container->getDefinition('sybase_orm.cmd.make_migration.inner')->setArgument(2, $entityClasses);
        }
    }
}
