<?php

declare(strict_types=1);

class Hirale_AsyncIndex_Model_FullReindex
{
    /**
     * Serialises full-reindex batches among themselves only. Drains take their
     * own lock and step around the processes a run is rebuilding instead, so a
     * rebuild that takes minutes no longer holds back every other indexer.
     */
    private const LOCK_NAME = 'hirale_asyncindex_full_reindex';

    /** How long a batch waits for a drain to let go of one of its processes. */
    private const BUSY_RETRY_SECONDS = 15;
    private const STATUS_QUEUED = 'queued';
    private const STATUS_RUNNING = 'running';
    private const STATUS_SUCCEEDED = 'succeeded';
    private const STATUS_FAILED = 'failed';
    private const STATUS_CANCELED = 'canceled';

    private const MODE_PRODUCT = 'product';
    private const MODE_GLOBAL = 'global';

    private const PRODUCT_BATCH_INDEXERS = [
        'catalog_product_attribute' => true,
        'catalog_product_price' => true,
        'cataloginventory_stock' => true,
        'catalog_product_flat' => true,
        'catalogsearch_fulltext' => true,
    ];

    /**
     * Resource methods core's reindexEntity() hands a product batch to. Without
     * one it builds a mass-action event and processes it without register(), so
     * the indexer finds no data on the event and reindexes nothing — on Maho
     * that is catalogsearch_fulltext and catalog_product_attribute.
     */
    private const ENTITY_REINDEX_METHODS = ['reindexProductIds', 'reindexEntities', 'reindexProducts'];

    private const SCHEDULE_ATTEMPTS = 3;
    private const DEADLOCK_SQLSTATES = ['40001', '40P01'];
    private const MYSQL_DEADLOCK_ERROR = 1213;

    /**
     * @return list<int>
     */
    public function scheduleRequiredRuns(): array
    {
        $helper = $this->_getHelper();
        if (!$helper->isEnabled() || !$helper->isQueueEnabled() || !$helper->getFlag('auto_reindex_required')) {
            return [];
        }

        $runIds = [];
        foreach ($this->_getOrderedProcesses() as $process) {
            if ($process->getStatus() !== Mage_Index_Model_Process::STATUS_REQUIRE_REINDEX) {
                continue;
            }

            $runId = $this->scheduleProcess($process, 'required_reindex');
            if ($runId > 0) {
                $runIds[] = $runId;
            }
        }

        return $runIds;
    }

    public function scheduleProcessAndDependencies(Mage_Index_Model_Process $process, string $reason): void
    {
        $indexer = Mage::getSingleton('index/indexer');
        if (!$indexer instanceof Mage_Index_Model_Indexer) {
            $this->scheduleProcess($process, $reason);
            return;
        }

        foreach ($process->getDepends() as $dependencyCode) {
            $dependency = $indexer->getProcessByCode($dependencyCode);
            if ($dependency instanceof Mage_Index_Model_Process) {
                $this->scheduleProcessAndDependencies($dependency, $reason . ':dependency');
            }
        }

        $this->scheduleProcess($process, $reason);
    }

    public function scheduleProcess(Mage_Index_Model_Process $process, string $reason): int
    {
        $helper = $this->_getHelper();
        if (!$helper->isEnabled() || !$helper->isQueueEnabled()) {
            return 0;
        }

        $processId = (int) $process->getId();
        if ($processId <= 0) {
            return 0;
        }

        $connection = $this->_connection();
        // A deadlock also rolls back the caller's transaction, so only an outermost transaction may retry.
        $attempts = (int) $connection->getTransactionLevel() === 0 ? self::SCHEDULE_ATTEMPTS : 1;
        for ($attempt = 1; ; $attempt++) {
            try {
                $run = $this->_insertRunUnlessActive($process, $processId, $reason);
                break;
            } catch (Throwable $e) {
                if ($attempt >= $attempts || !$this->_isDeadlock($e)) {
                    throw $e;
                }
            }
        }

        if (!$run['created']) {
            return $run['run_id'];
        }

        $process->changeStatus(Mage_Index_Model_Process::STATUS_REQUIRE_REINDEX);
        $this->enqueueRun($run['run_id']);

        return $run['run_id'];
    }

    public function enqueueNextActiveRun(): bool
    {
        $run = $this->_loadNextActiveRun();
        if ($run === null) {
            return false;
        }

        return $this->enqueueRun((int) $run['run_id']);
    }

    public function hasActiveRuns(): bool
    {
        return $this->_loadNextActiveRun() !== null;
    }

    /**
     * Processes with a queued or running run: the ones a drain must leave alone.
     *
     * @return list<int>
     */
    public function getActiveProcessIds(): array
    {
        return array_values(array_unique(array_map('intval', $this->_connection()->fetchCol(sprintf(
            'SELECT DISTINCT process_id FROM %s WHERE status IN (%s, %s)',
            $this->_runTable(),
            $this->_connection()->quote(self::STATUS_QUEUED),
            $this->_connection()->quote(self::STATUS_RUNNING),
        )))));
    }

    /**
     * @param bool $continuation true when this run's own handler is enqueueing
     *                           the next batch; its row is still processing
     *                           under the run's dedupe key and would otherwise
     *                           swallow the continuation
     */
    public function enqueueRun(int $runId, int $delay = 0, bool $continuation = false): bool
    {
        return $this->_getHelper()->enqueueFullReindexBatch($runId, $delay, $continuation);
    }

    /**
     * @return array{processed:int, pending:bool, locked:bool}
     */
    public function runBatch(int $runId): array
    {
        $helper = $this->_getHelper();
        if (!$helper->isEnabled() || !$helper->isQueueEnabled()) {
            return ['processed' => 0, 'pending' => false, 'locked' => false];
        }

        if (!$helper->acquireIndexLock(self::LOCK_NAME)) {
            $this->enqueueRun($runId, self::BUSY_RETRY_SECONDS, continuation: true);
            return ['processed' => 0, 'pending' => true, 'locked' => true];
        }

        $touched = [];
        $indexerCode = null;
        try {
            $result = $helper->withFullReindexContext(
                function () use ($runId, &$touched, &$indexerCode): array {
                    return $this->_runBatch($runId, $touched, $indexerCode);
                },
            );
        } finally {
            $helper->releaseIndexLock(self::LOCK_NAME);
        }

        // Announced outside the lock and outside the full-reindex context: an
        // observer that saves a model would otherwise re-enter indexing from
        // inside. A batch that reindexed nothing announces nothing.
        if ($result['processed'] > 0) {
            $helper->notifyReindexed(
                'full_reindex',
                $touched,
                full: $touched === [],
                indexerCode: $indexerCode,
            );
        }

        return $result;
    }

    /**
     * Request cooperative cancellation of a queued/running run. The worker
     * observes the flag at the top of the next batch and transitions the run
     * to canceled; nothing terminates mid-batch.
     */
    public function requestCancel(int $runId): bool
    {
        return $this->_connection()->update($this->_runTable(), [
            'cancel_requested' => 1,
            'updated_at' => $this->_now(),
        ], [
            'run_id = ?' => $runId,
            'status IN (?)' => [self::STATUS_QUEUED, self::STATUS_RUNNING],
        ]) > 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listActiveRuns(): array
    {
        return $this->_connection()->fetchAll(sprintf(
            'SELECT run_id, process_id, indexer_code, mode, status, cursor_value, total, processed, cancel_requested, reason, started_at, updated_at'
            . ' FROM %s WHERE status IN (%s, %s) ORDER BY run_id ASC',
            $this->_runTable(),
            $this->_connection()->quote(self::STATUS_QUEUED),
            $this->_connection()->quote(self::STATUS_RUNNING),
        ));
    }

    /**
     * @param array<string, list<int>> $touched     entity name => reindexed ids,
     *                                              empty for a global batch,
     *                                              which reindexes everything
     * @param ?string                  $indexerCode indexer this batch belongs to
     * @return array{processed:int, pending:bool, locked:bool}
     */
    private function _runBatch(int $runId, array &$touched, ?string &$indexerCode): array
    {
        $run = $this->_loadRun($runId);
        if ($run === null || !in_array($run['status'], [self::STATUS_QUEUED, self::STATUS_RUNNING], true)) {
            return ['processed' => 0, 'pending' => $this->hasActiveRuns(), 'locked' => false];
        }

        $process = Mage::getModel('index/process')->load((int) $run['process_id']);
        if (!$process instanceof Mage_Index_Model_Process || !$process->getId()) {
            $this->_failRun($runId, 'Index process is unavailable.');
            return ['processed' => 0, 'pending' => $this->hasActiveRuns(), 'locked' => false];
        }

        if ((int) ($run['cancel_requested'] ?? 0) === 1) {
            $this->_cancelRun($runId, $process);
            $this->_drainWhatTheRunHeldBack();
            $this->enqueueNextActiveRun();
            return ['processed' => 0, 'pending' => $this->hasActiveRuns(), 'locked' => false];
        }

        // A drain that started before this run was queued may still hold one of
        // its processes, and core's reindexAll() throws on a locked process.
        if ($this->_isAnyProcessLocked($process)) {
            $this->enqueueRun($runId, self::BUSY_RETRY_SECONDS, continuation: true);
            return ['processed' => 0, 'pending' => true, 'locked' => true];
        }

        try {
            if ($run['status'] === self::STATUS_QUEUED) {
                $this->_markRunning($runId, $process);
            }

            $indexerCode = (string) $process->getIndexerCode();
            // Checked again here, not only when scheduling: a run queued as
            // product by an earlier version would otherwise finish as a no-op.
            if ($run['mode'] === self::MODE_PRODUCT && $this->_isProductBatchProcess($process)) {
                $processed = $this->_runProductBatch($run, $process, $touched);
            } else {
                $processed = $this->_runGlobalBatch($run, $process);
            }

            $updatedRun = $this->_loadRun($runId);
            if ($updatedRun !== null && $updatedRun['status'] === self::STATUS_RUNNING) {
                $this->enqueueRun($runId, continuation: true);
                return ['processed' => $processed, 'pending' => true, 'locked' => false];
            }

            $this->_drainWhatTheRunHeldBack();
            $this->enqueueNextActiveRun();
            return ['processed' => $processed, 'pending' => $this->hasActiveRuns(), 'locked' => false];
        } catch (Throwable $e) {
            $this->_failRun($runId, $e->getMessage());
            $this->_getHelper()->logException($e);
            $this->_drainWhatTheRunHeldBack();
            throw $e;
        }
    }

    /**
     * Drains step around a process while its run is active, so the events that
     * arrived meanwhile wait for this. No dedupe key: a drain already in flight
     * may have decided to skip this process before the run ended, and would
     * otherwise swallow the one dispatch meant to pick those events up.
     */
    private function _drainWhatTheRunHeldBack(): void
    {
        $runner = Mage::getSingleton('hirale_asyncindex/runner');
        if ($runner instanceof Hirale_AsyncIndex_Model_Runner && $runner->hasPendingEvents()) {
            $this->_getHelper()->enqueueDrain(reason: 'full_reindex_finished', dedupe: false);
        }
    }

    /**
     * The run's process and every dependency reindexEverything() will rebuild
     * ahead of it, each of which reindexAll() refuses while locked.
     */
    private function _isAnyProcessLocked(Mage_Index_Model_Process $process): bool
    {
        $indexer = Mage::getSingleton('index/indexer');
        $seen = [];
        $stack = [$process];
        while ($stack !== []) {
            $current = array_pop($stack);
            $code = (string) $current->getIndexerCode();
            if (isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;

            if ($current->isLocked()) {
                return true;
            }

            if (!$indexer instanceof Mage_Index_Model_Indexer) {
                continue;
            }
            foreach ($current->getDepends() as $dependencyCode) {
                $dependency = $indexer->getProcessByCode($dependencyCode);
                if ($dependency instanceof Mage_Index_Model_Process) {
                    $stack[] = $dependency;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, list<int>> $touched
     */
    private function _runProductBatch(array $run, Mage_Index_Model_Process $process, array &$touched): int
    {
        $ids = $this->_getNextProductIds((int) $run['cursor_value'], $this->_getHelper()->getInt('full_batch_size', 500));
        if ($ids === []) {
            $this->_finishRun((int) $run['run_id'], $process, (int) $run['event_waterline']);
            return 0;
        }

        $indexer = $process->getIndexer();
        if (!is_object($indexer) || !method_exists($indexer, 'reindexEntity')) {
            throw new RuntimeException(sprintf(
                'Indexer %s cannot reindex product entities.',
                (string) $process->getIndexerCode(),
            ));
        }

        $startedAt = microtime(true);
        $indexer->reindexEntity($ids);
        $this->_reportBatchDuration($process, self::MODE_PRODUCT, microtime(true) - $startedAt);

        $touched['catalog_product'] = $ids;
        $processed = count($ids);
        $newProcessed = (int) $run['processed'] + $processed;
        $newCursor = max($ids);

        $this->_connection()->update($this->_runTable(), [
            'cursor_value' => $newCursor,
            'processed' => $newProcessed,
            'updated_at' => $this->_now(),
        ], ['run_id = ?' => (int) $run['run_id']]);

        if ($newProcessed >= (int) $run['total']) {
            $this->_finishRun((int) $run['run_id'], $process, (int) $run['event_waterline']);
        }

        return $processed;
    }

    private function _runGlobalBatch(array $run, Mage_Index_Model_Process $process): int
    {
        $startedAt = microtime(true);
        $process->reindexEverything();
        $this->_reportBatchDuration($process, self::MODE_GLOBAL, microtime(true) - $startedAt);

        $this->_connection()->update($this->_runTable(), [
            'mode' => self::MODE_GLOBAL,
            'total' => 1,
            'processed' => 1,
            'updated_at' => $this->_now(),
        ], ['run_id = ?' => (int) $run['run_id']]);
        $this->_finishRun((int) $run['run_id'], $process, (int) $run['event_waterline']);

        return 1;
    }

    /**
     * A batch that outlives its backend's claim timeout is the one failure mode
     * this module cannot design away: an indexer rebuilds in one piece, and
     * nothing here can checkpoint inside it. So it is reported instead —
     * silently overrunning is what makes it hard to diagnose.
     */
    private function _reportBatchDuration(Mage_Index_Model_Process $process, string $mode, float $seconds): void
    {
        $helper = $this->_getHelper();
        $code = (string) $process->getIndexerCode();
        $helper->log(sprintf('Full reindex %s batch for "%s" took %.1fs.', $mode, $code, $seconds));

        $warnAt = $helper->getBatchWarnSeconds();
        if ($warnAt === null || $seconds < $warnAt) {
            return;
        }

        $advice = $mode === self::MODE_PRODUCT
            ? 'Lower Full Reindex Batch Size to shorten each batch.'
            : 'This indexer rebuilds in one piece, so the module cannot split it further.';

        $helper->log(rtrim(sprintf(
            'Full reindex %s batch for "%s" took %.1fs%s, past the %ds a worker may hold a message'
            . ' before the queue acts on the claim. Re-queueing it is a no-op once the run has finished,'
            . ' so nothing is rebuilt twice. %s %s',
            $mode,
            $code,
            $seconds,
            $this->_catalogScale(),
            $warnAt,
            $helper->getClaimTimeoutNote(),
            $advice,
        )), Hirale_AsyncIndex_Helper_Data::LOG_LEVEL_WARNING, force: true);
    }

    /**
     * Catalog size, so the reader can judge how far past the threshold this
     * store already is. One round trip, and only on the warning path.
     */
    private function _catalogScale(): string
    {
        try {
            $row = $this->_connection()->fetchRow(sprintf(
                'SELECT (SELECT COUNT(*) FROM %s) AS products, (SELECT COUNT(*) FROM %s) AS categories',
                $this->_productTable(),
                $this->_categoryTable(),
            ));
        } catch (Throwable $e) {
            return '';
        }

        if (!is_array($row)) {
            return '';
        }

        return sprintf(' over %d products and %d categories', (int) $row['products'], (int) $row['categories']);
    }

    private function _markRunning(int $runId, Mage_Index_Model_Process $process): void
    {
        $process->getResource()->startProcess($process);
        $this->_connection()->update($this->_runTable(), [
            'status' => self::STATUS_RUNNING,
            'started_at' => $this->_now(),
            'updated_at' => $this->_now(),
        ], ['run_id = ?' => $runId]);
    }

    private function _finishRun(int $runId, Mage_Index_Model_Process $process, int $eventWaterline): void
    {
        $this->_clearProcessEvents((int) $process->getId(), $eventWaterline);
        $process->getResource()->endProcess($process);
        $this->_connection()->update($this->_runTable(), [
            'status' => self::STATUS_SUCCEEDED,
            'updated_at' => $this->_now(),
            'finished_at' => $this->_now(),
        ], ['run_id = ?' => $runId]);
    }

    private function _cancelRun(int $runId, Mage_Index_Model_Process $process): void
    {
        if ($process->getId()) {
            $process->getResource()->failProcess($process);
        }
        $now = $this->_now();
        $this->_connection()->update($this->_runTable(), [
            'status' => self::STATUS_CANCELED,
            'last_error' => 'Canceled by operator',
            'updated_at' => $now,
            'finished_at' => $now,
        ], ['run_id = ?' => $runId]);
    }

    private function _failRun(int $runId, string $lastError): void
    {
        $run = $this->_loadRun($runId);
        if ($run !== null) {
            $process = Mage::getModel('index/process')->load((int) $run['process_id']);
            if ($process instanceof Mage_Index_Model_Process && $process->getId()) {
                $process->getResource()->failProcess($process);
            }
        }

        $this->_connection()->update($this->_runTable(), [
            'status' => self::STATUS_FAILED,
            'last_error' => $lastError,
            'updated_at' => $this->_now(),
            'finished_at' => $this->_now(),
        ], ['run_id = ?' => $runId]);
    }

    /**
     * Core signals "this process is done with this event" by deleting the
     * index_process_event row (Mage_Index_Model_Resource_Event::_afterSave), so
     * this deletes too. Marking the rows done instead left them behind forever:
     * nothing else ever removes a done row, and every finished run added a new
     * batch of them.
     *
     * The second delete sweeps done rows left by earlier versions of this
     * method. They are safe to drop at any waterline — a done row means the
     * process already handled that event.
     */
    private function _clearProcessEvents(int $processId, int $eventWaterline): void
    {
        $connection = $this->_connection();
        $table = $this->_processEventTable();

        if ($eventWaterline > 0) {
            $connection->delete($table, [
                'process_id = ?' => $processId,
                'event_id <= ?' => $eventWaterline,
            ]);
        }

        $connection->delete($table, [
            'process_id = ?' => $processId,
            'status = ?' => Mage_Index_Model_Process::EVENT_STATUS_DONE,
        ]);
    }

    /**
     * @return list<int>
     */
    private function _getNextProductIds(int $cursor, int $limit): array
    {
        $sql = sprintf(
            'SELECT entity_id FROM %s WHERE entity_id > %d ORDER BY entity_id ASC LIMIT %d',
            $this->_productTable(),
            $cursor,
            max(1, $limit),
        );

        return array_map('intval', $this->_connection()->fetchCol($sql));
    }

    private function _getProductCount(): int
    {
        return (int) $this->_connection()->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $this->_productTable()));
    }

    private function _getEventWaterline(int $processId): int
    {
        return (int) $this->_connection()->fetchOne(sprintf(
            'SELECT COALESCE(MAX(event_id), 0) FROM %s WHERE process_id = %d',
            $this->_processEventTable(),
            $processId,
        ));
    }

    /**
     * @return list<Mage_Index_Model_Process>
     */
    private function _getOrderedProcesses(): array
    {
        $runner = Mage::getSingleton('hirale_asyncindex/runner');
        if ($runner instanceof Hirale_AsyncIndex_Model_Runner) {
            return $runner->getOrderedProcesses();
        }

        return [];
    }

    private function _isProductBatchProcess(Mage_Index_Model_Process $process): bool
    {
        if (!isset(self::PRODUCT_BATCH_INDEXERS[(string) $process->getIndexerCode()])) {
            return false;
        }

        $indexer = $process->getIndexer();
        if (!is_object($indexer) || !method_exists($indexer, 'reindexEntity') || !method_exists($indexer, 'getResource')) {
            return false;
        }

        $resource = $indexer->getResource();
        if (!is_object($resource)) {
            return false;
        }

        foreach (self::ENTITY_REINDEX_METHODS as $method) {
            if (method_exists($resource, $method)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function _loadActiveRun(int $processId): ?array
    {
        $row = $this->_connection()->fetchRow(sprintf(
            'SELECT * FROM %s WHERE process_id = %d AND status IN (%s, %s) ORDER BY run_id ASC LIMIT 1',
            $this->_runTable(),
            $processId,
            $this->_connection()->quote(self::STATUS_QUEUED),
            $this->_connection()->quote(self::STATUS_RUNNING),
        ));

        return is_array($row) ? $row : null;
    }

    /**
     * @return array{run_id:int, created:bool}
     */
    private function _insertRunUnlessActive(Mage_Index_Model_Process $process, int $processId, string $reason): array
    {
        $connection = $this->_connection();
        $connection->beginTransaction();
        try {
            // Lock the process row, not the run table: a locking read that finds no run takes a gap lock, and two gap locks deadlock the inserts.
            $this->_lockProcessRow($processId);
            $activeRun = $this->_loadActiveRun($processId);
            if ($activeRun !== null) {
                $connection->commit();
                return ['run_id' => (int) $activeRun['run_id'], 'created' => false];
            }

            $mode = $this->_isProductBatchProcess($process) ? self::MODE_PRODUCT : self::MODE_GLOBAL;
            $now = $this->_now();
            $connection->insert($this->_runTable(), [
                'process_id' => $processId,
                'indexer_code' => (string) $process->getIndexerCode(),
                'mode' => $mode,
                'status' => self::STATUS_QUEUED,
                'cursor_value' => 0,
                'total' => $mode === self::MODE_PRODUCT ? $this->_getProductCount() : 1,
                'processed' => 0,
                'event_waterline' => $this->_getEventWaterline($processId),
                'reason' => $reason,
                'last_error' => null,
                'created_at' => $now,
                'updated_at' => $now,
                'started_at' => null,
                'finished_at' => null,
            ]);
            $runId = (int) $connection->lastInsertId($this->_runTable(), 'run_id');
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return ['run_id' => $runId, 'created' => true];
    }

    private function _lockProcessRow(int $processId): void
    {
        $connection = $this->_connection();
        $connection->fetchOne($connection->forUpdate(sprintf(
            'SELECT process_id FROM %s WHERE process_id = %d',
            $this->_processTable(),
            $processId,
        )));
    }

    // Maho throws Doctrine's DeadlockException, OpenMage a Zend exception around the PDOException; neither is a dependency.
    private function _isDeadlock(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (is_a($current, 'Doctrine\DBAL\Exception\DeadlockException')) {
                return true;
            }

            if ($current instanceof PDOException) {
                $sqlState = (string) ($current->errorInfo[0] ?? $current->getCode());
                $errorNumber = (int) ($current->errorInfo[1] ?? 0);
            } elseif (method_exists($current, 'getSQLState')) {
                $sqlState = (string) $current->getSQLState();
                $errorNumber = (int) $current->getCode();
            } else {
                continue;
            }

            if (in_array($sqlState, self::DEADLOCK_SQLSTATES, true) || $errorNumber === self::MYSQL_DEADLOCK_ERROR) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function _loadNextActiveRun(): ?array
    {
        $row = $this->_connection()->fetchRow(sprintf(
            'SELECT * FROM %s WHERE status IN (%s, %s) ORDER BY run_id ASC LIMIT 1',
            $this->_runTable(),
            $this->_connection()->quote(self::STATUS_QUEUED),
            $this->_connection()->quote(self::STATUS_RUNNING),
        ));

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function _loadRun(int $runId): ?array
    {
        $row = $this->_connection()->fetchRow(sprintf(
            'SELECT * FROM %s WHERE run_id = %d',
            $this->_runTable(),
            $runId,
        ));

        return is_array($row) ? $row : null;
    }

    private function _runTable(): string
    {
        return Mage::getSingleton('core/resource')->getTableName('hirale_asyncindex/full_run');
    }

    private function _processTable(): string
    {
        return Mage::getSingleton('core/resource')->getTableName('index/process');
    }

    private function _processEventTable(): string
    {
        return Mage::getSingleton('core/resource')->getTableName('index/process_event');
    }

    private function _productTable(): string
    {
        return Mage::getSingleton('core/resource')->getTableName('catalog/product');
    }

    private function _categoryTable(): string
    {
        return Mage::getSingleton('core/resource')->getTableName('catalog/category');
    }

    private function _connection()
    {
        return Mage::getSingleton('core/resource')->getConnection('core_write');
    }

    private function _now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private function _getHelper(): Hirale_AsyncIndex_Helper_Data
    {
        $helper = Mage::helper('hirale_asyncindex');
        if (!$helper instanceof Hirale_AsyncIndex_Helper_Data) {
            throw new RuntimeException('Hirale AsyncIndex helper is unavailable.');
        }

        return $helper;
    }
}
