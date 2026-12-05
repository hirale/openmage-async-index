<?php

declare(strict_types=1);

namespace HiraleAsyncIndex\Tests\Unit;

use Hirale\Queue\Bus;
use HiraleAsyncIndex\Tests\Support\FakeDriverException;
use HiraleAsyncIndex\Tests\Support\FakeResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FullReindexTest extends TestCase
{
    protected function setUp(): void
    {
        Bus::reset();
    }

    protected function tearDown(): void
    {
        \Mage::reset();
        Bus::reset();
    }

    public function testRequestCancelUpdatesQueuedRow(): void
    {
        $resource = new FakeResource();
        $resource->connection->updateResult = 1;
        \Mage::$singletons['core/resource'] = $resource;

        $fullReindex = new \Hirale_AsyncIndex_Model_FullReindex();

        self::assertTrue($fullReindex->requestCancel(42));
        self::assertCount(1, $resource->connection->updates);

        $call = $resource->connection->updates[0];
        self::assertSame('hirale_asyncindex_full_run', $call['table']);
        self::assertSame(1, $call['values']['cancel_requested']);
        self::assertArrayHasKey('updated_at', $call['values']);

        $where = $call['where'];
        self::assertIsArray($where);
        self::assertSame(42, $where['run_id = ?']);
        self::assertSame(['queued', 'running'], $where['status IN (?)']);
    }

    public function testRequestCancelReturnsFalseWhenNoMatchingRow(): void
    {
        $resource = new FakeResource();
        $resource->connection->updateResult = 0;
        \Mage::$singletons['core/resource'] = $resource;

        $fullReindex = new \Hirale_AsyncIndex_Model_FullReindex();

        self::assertFalse($fullReindex->requestCancel(99));
    }

    public function testListActiveRunsFiltersByActiveStatuses(): void
    {
        $resource = new FakeResource();
        $resource->connection->fetchAllResponses[] = [
            ['run_id' => 1, 'process_id' => 5, 'indexer_code' => 'catalog_product_price', 'status' => 'queued'],
            ['run_id' => 2, 'process_id' => 6, 'indexer_code' => 'catalog_product_flat', 'status' => 'running'],
        ];
        \Mage::$singletons['core/resource'] = $resource;

        $fullReindex = new \Hirale_AsyncIndex_Model_FullReindex();
        $rows = $fullReindex->listActiveRuns();

        self::assertCount(2, $rows);
        self::assertSame(1, $rows[0]['run_id']);
        self::assertStringContainsString("status IN ('queued', 'running')", $resource->connection->lastFetchAllSql);
    }

    public function testEnqueueRunRoutesBatchMessageToConfiguredQueue(): void
    {
        \Mage::$config = [
            'hirale_asyncindex/settings/enabled' => '1',
            'hirale_asyncindex/settings/full_reindex_queue' => 'indexer',
        ];

        $fullReindex = new \Hirale_AsyncIndex_Model_FullReindex();
        $result = $fullReindex->enqueueRun(123);

        self::assertTrue($result);
        self::assertCount(1, Bus::$dispatches);
        self::assertSame('dispatchOnQueue', Bus::$dispatches[0]['method']);
        self::assertSame('indexer', Bus::$dispatches[0]['queue']);

        $message = Bus::$dispatches[0]['message'];
        self::assertInstanceOf(\Hirale_AsyncIndex_Message_FullReindexBatchMessage::class, $message);
        self::assertSame(123, $message->runId);
    }

    public function testEnqueueRunUsesDefaultRoutingWhenQueueUnconfigured(): void
    {
        \Mage::$config = ['hirale_asyncindex/settings/enabled' => '1'];

        $fullReindex = new \Hirale_AsyncIndex_Model_FullReindex();
        $result = $fullReindex->enqueueRun(123);

        self::assertTrue($result);
        self::assertSame('dispatch', Bus::$dispatches[0]['method']);
        self::assertNull(Bus::$dispatches[0]['queue']);
    }

    public function testEnqueueRunPropagatesDelay(): void
    {
        \Mage::$config = ['hirale_asyncindex/settings/enabled' => '1'];

        $fullReindex = new \Hirale_AsyncIndex_Model_FullReindex();
        $fullReindex->enqueueRun(7, 15);

        self::assertSame('dispatchDelayed', Bus::$dispatches[0]['method']);
        self::assertSame(15, Bus::$dispatches[0]['delaySeconds']);
    }

    public function testFinishedRunDeletesItsProcessEventsInsteadOfMarkingThemDone(): void
    {
        // Core signals "handled" by deleting the index_process_event row, so a
        // row marked done was never removed by anything: every finished run used
        // to leave a fresh batch of them behind for good.
        \Mage::$config = ['hirale_asyncindex/settings/enabled' => '1'];
        \Mage::$singletons['core/lock'] = new \Mage_Core_Model_Lock();

        $resource = new FakeResource();
        $resource->connection->updateResult = 1;
        $resource->connection->fetchAllResponses = [
            [[
                'run_id' => 9,
                'process_id' => 3,
                'indexer_code' => 'catalog_url',
                'mode' => 'global',
                'status' => 'queued',
                'cursor_value' => 0,
                'total' => 1,
                'processed' => 0,
                'event_waterline' => 120,
                'cancel_requested' => 0,
            ]],
            [['run_id' => 9, 'status' => 'succeeded']],
        ];
        \Mage::$singletons['core/resource'] = $resource;

        $process = new \Mage_Index_Model_Process(id: 3, indexerCode: 'catalog_url');
        \Mage::$processes[3] = $process;

        $result = (new \Hirale_AsyncIndex_Model_FullReindex())->runBatch(9);

        self::assertSame(1, $result['processed']);
        self::assertSame(1, $process->reindexEverythingCalls);
        self::assertSame(['start', 'end'], $process->resource->calls);

        $deletes = $resource->connection->deletes;
        self::assertCount(2, $deletes);
        self::assertSame('index_process_event', $deletes[0]['table']);
        self::assertSame(3, $deletes[0]['where']['process_id = ?']);
        self::assertSame(120, $deletes[0]['where']['event_id <= ?']);

        // Second sweep clears rows left behind by earlier versions, whatever
        // their event id.
        self::assertSame('index_process_event', $deletes[1]['table']);
        self::assertSame(3, $deletes[1]['where']['process_id = ?']);
        self::assertSame(
            \Mage_Index_Model_Process::EVENT_STATUS_DONE,
            $deletes[1]['where']['status = ?'],
        );

        $runUpdates = array_column($resource->connection->updates, 'values');
        self::assertSame('succeeded', end($runUpdates)['status']);

        // A global batch reindexes everything of its indexer and can name no
        // ids, so it announces itself as a wholesale invalidation.
        self::assertCount(1, \Mage::$events);
        self::assertTrue(\Mage::$events[0]['data']['full']);
        self::assertSame([], \Mage::$events[0]['data']['entities']);
        self::assertSame('catalog_url', \Mage::$events[0]['data']['indexer_code']);
    }

    public function testAProductBatchAnnouncesTheIdsItReindexed(): void
    {
        \Mage::$config = ['hirale_asyncindex/settings/enabled' => '1'];
        \Mage::$singletons['core/lock'] = new \Mage_Core_Model_Lock();

        $resource = new FakeResource();
        $resource->connection->updateResult = 1;
        $resource->connection->fetchColResult = [1, 2, 3];
        $resource->connection->fetchAllResponses = [
            [[
                'run_id' => 4,
                'process_id' => 3,
                'indexer_code' => 'catalog_product_price',
                'mode' => 'product',
                'status' => 'queued',
                'cursor_value' => 0,
                'total' => 10,
                'processed' => 0,
                'event_waterline' => 0,
                'cancel_requested' => 0,
            ]],
            [['run_id' => 4, 'status' => 'running']],
        ];
        \Mage::$singletons['core/resource'] = $resource;

        $process = new \Mage_Index_Model_Process(id: 3, indexerCode: 'catalog_product_price');
        $process->indexer = self::indexerWithResource(self::resourceWith('reindexProductIds'));
        \Mage::$processes[3] = $process;

        $result = (new \Hirale_AsyncIndex_Model_FullReindex())->runBatch(4);

        self::assertSame(3, $result['processed']);
        self::assertTrue($result['pending']);
        self::assertSame([[1, 2, 3]], $process->indexer->reindexedEntities);

        self::assertCount(1, \Mage::$events);
        $payload = \Mage::$events[0]['data'];
        self::assertSame('full_reindex', $payload['source']);
        self::assertFalse($payload['full']);
        self::assertSame(['catalog_product' => [1, 2, 3]], $payload['entities']);
        self::assertSame('catalog_product_price', $payload['indexer_code']);

        // Dispatched after the full-reindex context was dropped, so an observer
        // cannot re-enter indexing from inside the batch.
        self::assertSame([], \Mage::$events[0]['registry']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function entityReindexMethods(): iterable
    {
        yield 'price' => ['reindexProductIds'];
        yield 'eav sub-indexer' => ['reindexEntities'];
        yield 'stock' => ['reindexProducts'];
    }

    #[DataProvider('entityReindexMethods')]
    public function testAnIndexerWhoseResourceReindexesByIdIsScheduledInProductBatches(string $method): void
    {
        $resource = self::scheduleFor(self::indexerWithResource(self::resourceWith($method)));

        $run = $resource->connection->inserts[0]['values'];
        self::assertSame('product', $run['mode']);
        self::assertSame(3220, $run['total']);
    }

    public function testAnIndexerWhoseResourceCannotReindexByIdIsScheduledAsOneGlobalBatch(): void
    {
        // catalogsearch_fulltext on Maho: core's reindexEntity() would hand each
        // batch an unregistered mass-action event, which the indexer ignores.
        $resource = self::scheduleFor(self::indexerWithResource(self::resourceWith('rebuildIndex')));

        $run = $resource->connection->inserts[0]['values'];
        self::assertSame('global', $run['mode']);
        self::assertSame(1, $run['total']);
    }

    public function testAnIndexerWithoutAResourceIsScheduledAsOneGlobalBatch(): void
    {
        $resource = self::scheduleFor(new \Mage_Index_Model_Indexer_Abstract());

        self::assertSame('global', $resource->connection->inserts[0]['values']['mode']);
    }

    public function testAProductRunQueuedForAnIndexerThatCannotReindexByIdRebuildsItWhole(): void
    {
        // A run an earlier version queued as product must not finish as a no-op.
        \Mage::$config = ['hirale_asyncindex/settings/enabled' => '1'];
        \Mage::$singletons['core/lock'] = new \Mage_Core_Model_Lock();

        $resource = new FakeResource();
        $resource->connection->updateResult = 1;
        $resource->connection->fetchColResult = [1, 2, 3];
        $resource->connection->fetchAllResponses = [
            [[
                'run_id' => 81,
                'process_id' => 7,
                'indexer_code' => 'catalogsearch_fulltext',
                'mode' => 'product',
                'status' => 'queued',
                'cursor_value' => 0,
                'total' => 3220,
                'processed' => 0,
                'event_waterline' => 0,
                'cancel_requested' => 0,
            ]],
            [['run_id' => 81, 'status' => 'succeeded']],
        ];
        \Mage::$singletons['core/resource'] = $resource;

        $process = new \Mage_Index_Model_Process(id: 7, indexerCode: 'catalogsearch_fulltext');
        $process->indexer = self::indexerWithResource(self::resourceWith('rebuildIndex'));
        \Mage::$processes[7] = $process;

        $result = (new \Hirale_AsyncIndex_Model_FullReindex())->runBatch(81);

        self::assertSame(1, $result['processed']);
        self::assertSame(1, $process->reindexEverythingCalls);
        self::assertSame([], $process->indexer->reindexedEntities);

        $runUpdates = array_column($resource->connection->updates, 'values');
        self::assertContains(
            ['mode' => 'global', 'total' => 1, 'processed' => 1],
            array_map(
                static fn(array $values): array => array_intersect_key($values, ['mode' => 0, 'total' => 0, 'processed' => 0]),
                $runUpdates,
            ),
        );
        self::assertSame('succeeded', end($runUpdates)['status']);

        self::assertTrue(\Mage::$events[0]['data']['full']);
        self::assertSame('catalogsearch_fulltext', \Mage::$events[0]['data']['indexer_code']);
    }

    public function testSchedulingLocksTheProcessRowBeforeItLooksForAnActiveRun(): void
    {
        $resource = self::scheduleFor(new \Mage_Index_Model_Indexer_Abstract());

        $statements = $resource->connection->statements;
        self::assertSame(
            ['sql' => 'SELECT process_id FROM index_process WHERE process_id = 7 FOR UPDATE', 'transaction_depth' => 1],
            $statements[0],
        );
        self::assertStringContainsString('FROM hirale_asyncindex_full_run WHERE process_id = 7', $statements[1]['sql']);
        // A locking read of the run table takes a gap lock when it finds nothing.
        self::assertStringNotContainsString('FOR UPDATE', $statements[1]['sql']);
        self::assertSame(1, $statements[1]['transaction_depth']);
        self::assertSame('INSERT INTO hirale_asyncindex_full_run', end($statements)['sql']);
        self::assertSame(0, $resource->connection->transactionDepth);
    }

    public function testSchedulingAProcessWithAnActiveRunReturnsThatRun(): void
    {
        [$resource, $process] = self::schedulingSetup();
        $resource->connection->fetchAllResponses = [[['run_id' => 77, 'status' => 'queued']]];

        self::assertSame(77, (new \Hirale_AsyncIndex_Model_FullReindex())->scheduleProcess($process, 'test'));
        self::assertSame([], $resource->connection->inserts);
        self::assertSame([], $process->statusChanges);
        self::assertSame([], Bus::$dispatches);
        self::assertSame(0, $resource->connection->transactionDepth);
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function deadlocks(): iterable
    {
        yield 'OpenMage, MySQL' => [self::openMageException('40001', 1213, 'Deadlock found when trying to get lock')];
        yield 'Maho, MySQL' => [new \Doctrine\DBAL\Exception\DeadlockException('Deadlock found when trying to get lock', 1213)];
        yield 'Maho, PostgreSQL deadlock' => [new FakeDriverException('40P01', 'deadlock detected', 7)];
        yield 'serialization failure, SQLSTATE 40001' => [self::openMageException('40001', 7, 'could not serialize access')];
    }

    #[DataProvider('deadlocks')]
    public function testADeadlockIsRetriedAndReturnsTheRunTheOtherSchedulerCreated(\Throwable $deadlock): void
    {
        [$resource, $process] = self::schedulingSetup();
        $resource->connection->insertExceptions = [$deadlock];
        $resource->connection->fetchAllResponses = [
            [],
            [['run_id' => 77, 'status' => 'queued']],
        ];

        self::assertSame(77, (new \Hirale_AsyncIndex_Model_FullReindex())->scheduleProcess($process, 'test'));
        self::assertSame(2, $resource->connection->beginCount);
        self::assertSame(0, $resource->connection->transactionDepth);
        self::assertSame([], $resource->connection->inserts);
        self::assertSame([], $process->statusChanges);
        self::assertSame([], Bus::$dispatches);

        $lockReads = array_filter(
            array_column($resource->connection->statements, 'sql'),
            static fn(string $sql): bool => str_starts_with($sql, 'SELECT process_id FROM index_process'),
        );
        self::assertCount(2, $lockReads);
    }

    public function testARetryThatFindsNoRunInsertsOne(): void
    {
        [$resource, $process] = self::schedulingSetup();
        $resource->connection->insertExceptions = [self::openMageException('40001', 1213, 'Deadlock found')];
        $resource->connection->insertId = 12;

        self::assertSame(12, (new \Hirale_AsyncIndex_Model_FullReindex())->scheduleProcess($process, 'test'));
        self::assertCount(1, $resource->connection->inserts);
        self::assertSame([\Mage_Index_Model_Process::STATUS_REQUIRE_REINDEX], $process->statusChanges);
        self::assertCount(1, Bus::$dispatches);
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function otherFailures(): iterable
    {
        yield 'duplicate key' => [self::openMageException('23000', 1062, 'Duplicate entry')];
        yield 'lock wait timeout' => [self::openMageException('HY000', 1205, 'Lock wait timeout exceeded')];
        yield 'not a database error' => [new \RuntimeException('Queue is down')];
    }

    #[DataProvider('otherFailures')]
    public function testAnotherFailureIsRolledBackAndRethrownWithoutARetry(\Throwable $failure): void
    {
        [$resource, $process] = self::schedulingSetup();
        $resource->connection->insertExceptions = [$failure];

        try {
            (new \Hirale_AsyncIndex_Model_FullReindex())->scheduleProcess($process, 'test');
            self::fail('The failure was swallowed.');
        } catch (\Throwable $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame(1, $resource->connection->beginCount);
        self::assertSame(0, $resource->connection->transactionDepth);
        self::assertSame([], Bus::$dispatches);
    }

    public function testRetriesStopAfterThreeAttempts(): void
    {
        [$resource, $process] = self::schedulingSetup();
        $deadlock = self::openMageException('40001', 1213, 'Deadlock found');
        $resource->connection->insertExceptions = array_fill(0, 5, $deadlock);

        try {
            (new \Hirale_AsyncIndex_Model_FullReindex())->scheduleProcess($process, 'test');
            self::fail('The deadlock was swallowed.');
        } catch (\Throwable $e) {
            self::assertSame($deadlock, $e);
        }

        self::assertSame(3, $resource->connection->beginCount);
        self::assertSame(0, $resource->connection->transactionDepth);
        self::assertSame([], $resource->connection->inserts);
    }

    public function testADeadlockInsideTheCallersTransactionIsNotRetried(): void
    {
        // The server rolled back the caller's work too; a retry would commit half of it.
        [$resource, $process] = self::schedulingSetup();
        $resource->connection->transactionDepth = 1;
        $deadlock = self::openMageException('40001', 1213, 'Deadlock found');
        $resource->connection->insertExceptions = [$deadlock];

        try {
            (new \Hirale_AsyncIndex_Model_FullReindex())->scheduleProcess($process, 'test');
            self::fail('The deadlock was swallowed.');
        } catch (\Throwable $e) {
            self::assertSame($deadlock, $e);
        }

        self::assertSame(1, $resource->connection->beginCount);
    }

    private static function scheduleFor(\Mage_Index_Model_Indexer_Abstract $indexer): FakeResource
    {
        \Mage::$config = ['hirale_asyncindex/settings/enabled' => '1'];

        $resource = new FakeResource();
        $resource->connection->fetchOneResult = 3220;
        $resource->connection->insertId = 12;
        \Mage::$singletons['core/resource'] = $resource;

        $process = new \Mage_Index_Model_Process(id: 7, indexerCode: 'catalogsearch_fulltext');
        $process->indexer = $indexer;

        self::assertSame(12, (new \Hirale_AsyncIndex_Model_FullReindex())->scheduleProcess($process, 'test'));
        self::assertCount(1, $resource->connection->inserts);

        return $resource;
    }

    /**
     * @return array{FakeResource, \Mage_Index_Model_Process}
     */
    private static function schedulingSetup(): array
    {
        \Mage::$config = ['hirale_asyncindex/settings/enabled' => '1'];

        $resource = new FakeResource();
        \Mage::$singletons['core/resource'] = $resource;

        return [$resource, new \Mage_Index_Model_Process(id: 7, indexerCode: 'catalog_url')];
    }

    /**
     * What OpenMage throws: a Zend_Db_Statement_Exception whose code is the
     * SQLSTATE cast to int, around the PDOException that carries errorInfo.
     */
    private static function openMageException(string $sqlState, int $errorNumber, string $message): \Exception
    {
        $pdo = new \PDOException(sprintf('SQLSTATE[%s]: %d %s', $sqlState, $errorNumber, $message));
        $pdo->errorInfo = [$sqlState, $errorNumber, $message];

        return new \Exception($pdo->getMessage(), (int) $sqlState, $pdo);
    }

    private static function indexerWithResource(object $resource): \Mage_Index_Model_Indexer_Abstract
    {
        $indexer = new \Mage_Index_Model_Indexer_Abstract();
        $indexer->resource = $resource;

        return $indexer;
    }

    private static function resourceWith(string $method): object
    {
        return match ($method) {
            'reindexProductIds' => new class {
                public function reindexProductIds(array $ids): void {}
            },
            'reindexEntities' => new class {
                public function reindexEntities(array $ids): void {}
            },
            'reindexProducts' => new class {
                public function reindexProducts(array $ids): void {}
            },
            'rebuildIndex' => new class {
                public function rebuildIndex(?int $storeId = null, ?array $ids = null): void {}
            },
        };
    }
}
