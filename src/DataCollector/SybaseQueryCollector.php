<?php

declare(strict_types=1);

namespace SybaseORM\Bundle\DataCollector;

use DateTimeInterface;
use SybaseORM\Instrumentation\InstrumentationCollector;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;
use Symfony\Component\HttpKernel\DataCollector\LateDataCollectorInterface;
use Throwable;

/**
 * Symfony Web Profiler DataCollector for SybaseORM.
 *
 * Reads instrumentation data from the ORM's native InstrumentationCollector
 * and presents it in the Symfony debug toolbar and profiler panel.
 */
final class SybaseQueryCollector extends DataCollector implements LateDataCollectorInterface
{
    private InstrumentationCollector $instrumentation;
    private ?BacktraceInstrumentationDecorator $backtraceDecorator;

    public function __construct(
        InstrumentationCollector $instrumentation,
        ?BacktraceInstrumentationDecorator $backtraceDecorator = null,
    ) {
        $this->instrumentation = $instrumentation;
        $this->backtraceDecorator = $backtraceDecorator;
    }

    public function getName(): string
    {
        return 'sybase_orm';
    }

    public function collect(Request $request, Response $response, ?Throwable $exception = null): void
    {
        // Data is collected by the InstrumentationCollector during the request
    }

    public function lateCollect(): void
    {
        $stats = $this->instrumentation->getStats();
        $queries = $this->instrumentation->getQueries();
        $errors = $this->instrumentation->getErrors();
        $pendingCursorsClosed = $this->instrumentation->getPendingCursorsClosed();

        $incompleteQueries = [];
        $clonedQueries = [];

        foreach ($queries as $index => $query) {
            $rawParams = $query['params'];
            $query['runnable_sql'] = $this->formatRunnableSql($query['sql'], $rawParams);
            $query['source'] = $this->backtraceDecorator?->getQuerySource($index);

            if ($query['time_ms'] === null) {
                $incompleteQueries[] = [
                    'sql' => $query['sql'],
                    'connection' => $query['connection'],
                    'source' => $query['source'],
                ];
            }

            // Clone params for VarDumper (profiler_dump() requires Data objects)
            $query['params'] = $this->cloneVar($rawParams);
            $clonedQueries[] = $query;
        }

        $clonedErrors = array_map(function (array $error): array {
            $rawParams = $error['params'];
            $error['runnable_sql'] = $this->formatRunnableSql($error['sql'], $rawParams);
            $error['params'] = $this->cloneVar($rawParams);

            return $error;
        }, $errors);

        $this->data = [
            'queries' => $clonedQueries,
            'errors' => $clonedErrors,
            'incomplete_queries' => $incompleteQueries,
            'pending_cursors_closed' => $pendingCursorsClosed,
            'query_count' => $stats['query_count'],
            'error_count' => $stats['error_count'],
            'total_time' => $stats['total_query_time_ms'],
            'total_flush_time' => $stats['total_flush_time_ms'],
            'hydrations' => $stats['hydrations'],
            'collections' => $stats['collections'],
            'identity_hits' => $stats['identity_hits'],
            'identity_misses' => $stats['identity_misses'],
            'cache_hits' => $stats['cache_hits'],
            'cache_misses' => $stats['cache_misses'],
            'cache_writes' => $stats['cache_writes'],
            'lazy_loads' => $stats['lazy_loads'],
            'flushes' => $stats['flushes'],
            'transactions' => $stats['transactions'],
            'rollbacks' => $stats['rollbacks'],
            'connection_stats' => $this->buildConnectionStats($queries),
            'duplicate_queries' => $this->detectDuplicateQueries($queries),
            'slow_queries' => $this->instrumentation->getSlowQueries(100.0),
        ];
    }

    public function reset(): void
    {
        $this->data = [];
        $this->instrumentation->reset();
        $this->backtraceDecorator?->reset();
    }

    // ── Accessors for Twig template ─────────────────────────────────

    public function getQueryCount(): int
    {
        return $this->data['query_count'] ?? 0;
    }

    public function getTotalTime(): float
    {
        return $this->data['total_time'] ?? 0.0;
    }

    public function getTotalFlushTime(): float
    {
        return $this->data['total_flush_time'] ?? 0.0;
    }

    public function getQueries(): array
    {
        return $this->data['queries'] ?? [];
    }

    public function getHydrations(): int
    {
        return $this->data['hydrations'] ?? 0;
    }

    public function getCollections(): int
    {
        return $this->data['collections'] ?? 0;
    }

    public function getIdentityHits(): int
    {
        return $this->data['identity_hits'] ?? 0;
    }

    public function getIdentityMisses(): int
    {
        return $this->data['identity_misses'] ?? 0;
    }

    public function getCacheHits(): int
    {
        return $this->data['cache_hits'] ?? 0;
    }

    public function getCacheMisses(): int
    {
        return $this->data['cache_misses'] ?? 0;
    }

    public function getCacheWrites(): int
    {
        return $this->data['cache_writes'] ?? 0;
    }

    public function getLazyLoads(): int
    {
        return $this->data['lazy_loads'] ?? 0;
    }

    public function getFlushes(): int
    {
        return $this->data['flushes'] ?? 0;
    }

    public function getTransactions(): int
    {
        return $this->data['transactions'] ?? 0;
    }

    public function getRollbacks(): int
    {
        return $this->data['rollbacks'] ?? 0;
    }

    public function getConnectionStats(): array
    {
        return $this->data['connection_stats'] ?? [];
    }

    public function getDuplicateQueries(): array
    {
        return $this->data['duplicate_queries'] ?? [];
    }

    public function getSlowQueries(): array
    {
        return $this->data['slow_queries'] ?? [];
    }

    public function getErrors(): array
    {
        return $this->data['errors'] ?? [];
    }

    public function getErrorCount(): int
    {
        return $this->data['error_count'] ?? 0;
    }

    public function hasErrors(): bool
    {
        return $this->getErrorCount() > 0;
    }

    public function getIncompleteQueries(): array
    {
        return $this->data['incomplete_queries'] ?? [];
    }

    public function getPendingCursorsClosed(): array
    {
        return $this->data['pending_cursors_closed'] ?? [];
    }

    public function hasWarnings(): bool
    {
        return !empty($this->data['duplicate_queries'])
            || !empty($this->data['slow_queries'])
            || !empty($this->data['incomplete_queries'])
            || !empty($this->data['pending_cursors_closed'])
            || ($this->data['lazy_loads'] ?? 0) > 5
            || ($this->data['rollbacks'] ?? 0) > 0;
    }

    /**
     * Interpolates positional (?) and named (:param) placeholders for debugging in isql/tsql.
     *
     * @param array<int|string, mixed> $params
     */
    public function formatRunnableSql(string $sql, array $params): string
    {
        if (empty($params)) {
            return $sql;
        }

        // Named parameters (string keys)
        if (!array_is_list($params)) {
            foreach ($params as $key => $value) {
                $placeholder = str_starts_with((string) $key, ':') ? (string) $key : ':' . $key;
                $sql = str_replace($placeholder, $this->quoteParam($value), $sql);
            }

            return $sql;
        }

        // Positional (?) parameters outside single-quoted string literals
        $result = '';
        $inString = false;
        $length = \strlen($sql);
        $paramIndex = 0;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            if ($char === "'") {
                if ($inString && ($i + 1 < $length) && $sql[$i + 1] === "'") {
                    $result .= "''";
                    $i++;
                    continue;
                }
                $inString = !$inString;
                $result .= $char;
                continue;
            }

            if (!$inString && $char === '?' && \array_key_exists($paramIndex, $params)) {
                $result .= $this->quoteParam($params[$paramIndex]);
                $paramIndex++;
                continue;
            }

            $result .= $char;
        }

        return $result;
    }

    private function quoteParam(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (\is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (\is_int($value) || \is_float($value)) {
            return (string) $value;
        }

        if ($value instanceof DateTimeInterface) {
            return "'" . $value->format('Y-m-d H:i:s.v') . "'";
        }

        return "'" . str_replace("'", "''", (string) $value) . "'";
    }

    // ── Internal analysis ───────────────────────────────────────────

    private function buildConnectionStats(array $queries): array
    {
        $stats = [];
        foreach ($queries as $query) {
            $conn = $query['connection'];
            if (!isset($stats[$conn])) {
                $stats[$conn] = ['queries' => 0, 'time' => 0.0];
            }
            $stats[$conn]['queries']++;
            $stats[$conn]['time'] += $query['time_ms'] ?? 0.0;
        }

        return $stats;
    }

    private function detectDuplicateQueries(array $queries): array
    {
        $counts = [];
        foreach ($queries as $query) {
            $key = $query['sql'];
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return array_filter($counts, static fn(int $count): bool => $count > 1);
    }
}
