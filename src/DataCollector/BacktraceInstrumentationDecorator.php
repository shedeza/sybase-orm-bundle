<?php

declare(strict_types=1);

namespace SybaseORM\Bundle\DataCollector;

use SybaseORM\Instrumentation\InstrumentationCollector;
use SybaseORM\Instrumentation\OrmQueryErrorInstrumentationInterface;
use Throwable;

/**
 * Decorates InstrumentationCollector to capture the application backtrace frame
 * (file and line outside vendor/) that originated each SQL query.
 *
 * Enabled only when `sybase_orm.profiler.collect_backtrace` is true so there is
 * zero backtrace overhead by default.
 */
final class BacktraceInstrumentationDecorator implements OrmQueryErrorInstrumentationInterface
{
    /** @var array<int, array{file: string, line: int}|null> */
    private array $querySources = [];

    public function __construct(
        private readonly InstrumentationCollector $inner,
    ) {}

    public function onQueryStart(string $sql, array $params, string $connection): void
    {
        $index = $this->inner->getQueryCount();
        $this->inner->onQueryStart($sql, $params, $connection);
        $this->querySources[$index] = $this->resolveCallerFrame();
    }

    public function onQueryEnd(string $sql, array $params, string $connection, float $timeMs): void
    {
        $this->inner->onQueryEnd($sql, $params, $connection, $timeMs);
    }

    public function onQueryError(string $sql, array $params, string $connection, float $timeMs, Throwable $error): void
    {
        $this->inner->onQueryError($sql, $params, $connection, $timeMs, $error);
    }

    public function onEntityHydrated(string $entityClass, mixed $id): void
    {
        $this->inner->onEntityHydrated($entityClass, $id);
    }

    public function onCollectionHydrated(string $entityClass, int $count): void
    {
        $this->inner->onCollectionHydrated($entityClass, $count);
    }

    public function onIdentityMapHit(string $entityClass, mixed $id): void
    {
        $this->inner->onIdentityMapHit($entityClass, $id);
    }

    public function onIdentityMapMiss(string $entityClass, mixed $id): void
    {
        $this->inner->onIdentityMapMiss($entityClass, $id);
    }

    public function onIdentityMapPut(string $entityClass, mixed $id): void
    {
        $this->inner->onIdentityMapPut($entityClass, $id);
    }

    public function onEntityScheduled(string $operation, string $entityClass, mixed $id): void
    {
        $this->inner->onEntityScheduled($operation, $entityClass, $id);
    }

    public function onFlushStart(int $inserts, int $updates, int $deletes): void
    {
        $this->inner->onFlushStart($inserts, $updates, $deletes);
    }

    public function onFlushEnd(float $timeMs): void
    {
        $this->inner->onFlushEnd($timeMs);
    }

    public function onLazyLoad(string $entityClass, mixed $id): void
    {
        $this->inner->onLazyLoad($entityClass, $id);
    }

    public function onCacheHit(string $key): void
    {
        $this->inner->onCacheHit($key);
    }

    public function onCacheMiss(string $key): void
    {
        $this->inner->onCacheMiss($key);
    }

    public function onCacheWrite(string $key): void
    {
        $this->inner->onCacheWrite($key);
    }

    public function onTransactionBegin(): void
    {
        $this->inner->onTransactionBegin();
    }

    public function onTransactionCommit(float $durationMs): void
    {
        $this->inner->onTransactionCommit($durationMs);
    }

    public function onTransactionRollback(string $reason): void
    {
        $this->inner->onTransactionRollback($reason);
    }

    /**
     * Returns the captured source file and line for a query index, if available.
     *
     * @return array{file: string, line: int}|null
     */
    public function getQuerySource(int $index): ?array
    {
        return $this->querySources[$index] ?? null;
    }

    public function reset(): void
    {
        $this->querySources = [];
    }

    /**
     * Finds the first stack frame outside vendor/ and this bundle's DataCollector.
     *
     * @return array{file: string, line: int}|null
     */
    private function resolveCallerFrame(): ?array
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 25);

        foreach ($trace as $frame) {
            if (!isset($frame['file'], $frame['line'])) {
                continue;
            }

            $file = str_replace('\\', '/', $frame['file']);

            if ($file === str_replace('\\', '/', __FILE__)) {
                continue;
            }

            if (str_contains($file, '/vendor/')) {
                continue;
            }

            return [
                'file' => $frame['file'],
                'line' => $frame['line'],
            ];
        }

        return null;
    }
}
