<?php

declare(strict_types=1);

/** @var Mage_Core_Model_Resource_Setup $this */
$installer = $this;
$installer->startSetup();

// Maho creates the Varien_* aliases only when MAHO_ENABLE_VARIEN_ALIASES=1, and OpenMage has no Maho\Db classes.
$ddlTable = class_exists(\Maho\Db\Ddl\Table::class) ? \Maho\Db\Ddl\Table::class : 'Varien_Db_Ddl_Table';
$dbAdapter = interface_exists(\Maho\Db\Adapter\AdapterInterface::class)
    ? \Maho\Db\Adapter\AdapterInterface::class
    : 'Varien_Db_Adapter_Interface';

$connection = $installer->getConnection();

$stateTableName = $installer->getTable('hirale_asyncindex/process_state');
if (!$connection->isTableExists($stateTableName)) {
    $stateTable = $connection
        ->newTable($stateTableName)
        ->addColumn('state_id', $ddlTable::TYPE_INTEGER, null, [
            'identity' => true,
            'unsigned' => true,
            'nullable' => false,
            'primary' => true,
        ], 'State ID')
        ->addColumn('process_id', $ddlTable::TYPE_INTEGER, null, [
            'unsigned' => true,
            'nullable' => false,
        ], 'Index Process ID')
        ->addColumn('indexer_code', $ddlTable::TYPE_TEXT, 128, ['nullable' => false], 'Indexer Code')
        ->addColumn('original_mode', $ddlTable::TYPE_TEXT, 32, ['nullable' => false], 'Original Mode')
        ->addColumn('managed_mode', $ddlTable::TYPE_TEXT, 32, ['nullable' => true], 'Managed Mode')
        ->addColumn('is_managed', $ddlTable::TYPE_SMALLINT, null, [
            'nullable' => false,
            'default' => 0,
        ], 'Is Managed')
        // Nullable, no default: the DDL adapter rewrites a NOT NULL datetime with
        // no default to `DEFAULT 0` — the zero date — which the strict SQL_MODE
        // Maho pins on the connection (NO_ZERO_DATE) rejects at CREATE TABLE with
        // error 1067, breaking a fresh install. Nullable yields `DEFAULT NULL` on
        // both Maho and OpenMage. The setup writes both columns explicitly.
        ->addColumn('created_at', $ddlTable::TYPE_TIMESTAMP, null, ['nullable' => true], 'Created At')
        ->addColumn('updated_at', $ddlTable::TYPE_TIMESTAMP, null, ['nullable' => true], 'Updated At')
        ->addIndex(
            $installer->getIdxName('hirale_asyncindex/process_state', ['process_id'], $dbAdapter::INDEX_TYPE_UNIQUE),
            ['process_id'],
            ['type' => $dbAdapter::INDEX_TYPE_UNIQUE],
        )
        ->setComment('Hirale Async Index Managed Process Modes');

    $connection->createTable($stateTable);
}

$runTableName = $installer->getTable('hirale_asyncindex/full_run');
if (!$connection->isTableExists($runTableName)) {
    $runTable = $connection
        ->newTable($runTableName)
        ->addColumn('run_id', $ddlTable::TYPE_INTEGER, null, [
            'identity' => true,
            'unsigned' => true,
            'nullable' => false,
            'primary' => true,
        ], 'Run ID')
        ->addColumn('process_id', $ddlTable::TYPE_INTEGER, null, [
            'unsigned' => true,
            'nullable' => false,
        ], 'Index Process ID')
        ->addColumn('indexer_code', $ddlTable::TYPE_TEXT, 128, ['nullable' => false], 'Indexer Code')
        ->addColumn('mode', $ddlTable::TYPE_TEXT, 32, ['nullable' => false], 'Run Mode')
        ->addColumn('status', $ddlTable::TYPE_TEXT, 32, ['nullable' => false], 'Run Status')
        ->addColumn('cursor_value', $ddlTable::TYPE_INTEGER, null, [
            'unsigned' => true,
            'nullable' => false,
            'default' => 0,
        ], 'Cursor Value')
        ->addColumn('total', $ddlTable::TYPE_INTEGER, null, [
            'unsigned' => true,
            'nullable' => false,
            'default' => 0,
        ], 'Total Units')
        ->addColumn('processed', $ddlTable::TYPE_INTEGER, null, [
            'unsigned' => true,
            'nullable' => false,
            'default' => 0,
        ], 'Processed Units')
        ->addColumn('event_waterline', $ddlTable::TYPE_INTEGER, null, [
            'unsigned' => true,
            'nullable' => false,
            'default' => 0,
        ], 'Event Waterline')
        ->addColumn('reason', $ddlTable::TYPE_TEXT, 255, ['nullable' => false], 'Run Reason')
        ->addColumn('last_error', $ddlTable::TYPE_TEXT, '64k', ['nullable' => true], 'Last Error')
        // Nullable, no default: the DDL adapter rewrites a NOT NULL datetime with
        // no default to `DEFAULT 0` — the zero date — which the strict SQL_MODE
        // Maho pins on the connection (NO_ZERO_DATE) rejects at CREATE TABLE with
        // error 1067, breaking a fresh install. Nullable yields `DEFAULT NULL` on
        // both Maho and OpenMage. The setup writes both columns explicitly.
        ->addColumn('created_at', $ddlTable::TYPE_TIMESTAMP, null, ['nullable' => true], 'Created At')
        ->addColumn('updated_at', $ddlTable::TYPE_TIMESTAMP, null, ['nullable' => true], 'Updated At')
        ->addColumn('started_at', $ddlTable::TYPE_TIMESTAMP, null, ['nullable' => true], 'Started At')
        ->addColumn('finished_at', $ddlTable::TYPE_TIMESTAMP, null, ['nullable' => true], 'Finished At')
        ->addIndex($installer->getIdxName('hirale_asyncindex/full_run', ['status', 'run_id']), ['status', 'run_id'])
        ->addIndex($installer->getIdxName('hirale_asyncindex/full_run', ['process_id', 'status']), ['process_id', 'status'])
        ->setComment('Hirale Async Index Full Reindex Runs');

    $connection->createTable($runTable);
}

$installer->endSetup();
