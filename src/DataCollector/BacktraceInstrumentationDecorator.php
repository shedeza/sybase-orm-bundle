<?php

declare(strict_types=1);

namespace SybaseORM\Bundle\DataCollector;

use SybaseORM\Instrumentation\InstrumentationCollector;
use SybaseORM\Instrumentation\OrmCursorInstrumentationInterface;
use SybaseORM\Instrumentation\OrmQueryErrorInstrumentationInterface;
use Throwable;

/**
 * Decorates InstrumentationCollector to capture the application backtrace frame
 * (file and line outside vendor/) that originated each SQL query.
 *
 * Enabled only when `sybase_orm.profiler.collect_backtrace` is true so there is
 * zero backtrace overhead by default.
 */
final class BacktraceInstrumentationDecorator implements OrmQueryErrorInstrumentationInterface, OrmCursorInstrumentationInterface
{
    /** @var array<int, array{file: string, line: int}|null> */
    private array $querySources = [];

    /** @var string[] */
    private array $normalizedExcludes;

    /**
     * @param string[] $excludedPaths Path substrings or prefixes to skip (e.g. cache_dir, proxy_directory, adapters).
     */
    public function __construct(
        private readonly InstrumentationCollector $inner,
        array $excludedPaths = [],
    ) {
        $this->normalizedExcludes = array_values(array_filter(array_map(
            static fn(string $path): string => str_replace('\\', '/', $path),
            $excludedPaths,
        ), static fn(string $path): bool => $path !== ''));
    }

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

    public function onPendingCursorClosed(string $openSql, string $nextOperation, bool $wasReading): void
    {
        $this->inner->onPendingCursorClosed($openSql, $nextOperation, $wasReading);
    }

    public function onQueryRowsFetched(string $sql, string $connection, int $rowCount, float $totalTimeMs): void
    {
        $this->inner->onQueryRowsFetched($sql, $connection, $rowCount, $totalTimeMs);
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
     * Finds the first stack frame outside vendor/, cache/proxy directories, and configured exclusions.
     *
     * @return array{file: string, line: int}|null
     */
    private function resolveCallerFrame(): ?array
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        $selfFile = str_replace('\\', '/', __FILE__);

        foreach ($trace as $frame) {
            if (!isset($frame['file'], $frame['line'])) {
                continue;
            }

            $file = str_replace('\\', '/', $frame['file']);

            if ($file === $selfFile || str_contains($file, '/vendor/')) {
                continue;
            }

            $excluded = false;
            foreach ($this->normalizedExcludes as $pattern) {
                if (str_contains($file, $pattern)) {
                    $excluded = true;
                    break;
                }
            }

            if ($excluded) {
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
