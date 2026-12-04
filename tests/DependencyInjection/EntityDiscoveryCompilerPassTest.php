<?php

declare(strict_types=1);

namespace SybaseORM\Bundle\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use SybaseORM\Bundle\DependencyInjection\EntityDiscoveryCompilerPass;
use SybaseORM\Console\Command\MakeMigrationCommand;
use SybaseORM\Console\Command\OrmInfoCommand;
use SybaseORM\Metadata\MetadataReader;
use SybaseORM\Migration\MigrationManager;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class EntityDiscoveryCompilerPassTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/sybase_orm_entity_disc_test_' . uniqid();
        mkdir($this->tempDir, 0o777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $files = array_diff(scandir($this->tempDir), ['.', '..']);
            foreach ($files as $file) {
                unlink($this->tempDir . '/' . $file);
            }
            rmdir($this->tempDir);
        }
    }

    public function testPopulatesEntityClassesOnCommands(): void
    {
        file_put_contents($this->tempDir . '/DiscoveredTestEntity.php', <<<'PHP'
            <?php
            namespace SybaseORM\Bundle\Tests\Fixtures;
            use SybaseORM\Attribute\Entity;
            use SybaseORM\Attribute\Id;
            #[Entity(table: 'discovered_test')]
            class DiscoveredTestEntity {
                #[Id]
                public ?int $id = null;
            }
            PHP);
        require_once $this->tempDir . '/DiscoveredTestEntity.php';

        $container = new ContainerBuilder();
        $container->setParameter('sybase_orm.entity_directories', [$this->tempDir]);

        $ormInfoDef = new Definition(OrmInfoCommand::class, [new Definition(MetadataReader::class), []]);
        $makeMigDef = new Definition(MakeMigrationCommand::class, [new Definition(MigrationManager::class), '/tmp', []]);

        $container->setDefinition('sybase_orm.cmd.orm_info.inner', $ormInfoDef);
        $container->setDefinition('sybase_orm.cmd.make_migration.inner', $makeMigDef);

        (new EntityDiscoveryCompilerPass())->process($container);

        $this->assertSame(
            ['SybaseORM\\Bundle\\Tests\\Fixtures\\DiscoveredTestEntity'],
            $ormInfoDef->getArgument(1),
        );
        $this->assertSame(
            ['SybaseORM\\Bundle\\Tests\\Fixtures\\DiscoveredTestEntity'],
            $makeMigDef->getArgument(2),
        );
    }
}
