<?php

declare(strict_types=1);

/** @var Mage_Core_Model_Resource_Setup $this */
$installer = $this;
$installer->startSetup();

// Maho creates the Varien_* aliases only when MAHO_ENABLE_VARIEN_ALIASES=1, and OpenMage has no Maho\Db classes.
$ddlTable = class_exists(\Maho\Db\Ddl\Table::class) ? \Maho\Db\Ddl\Table::class : 'Varien_Db_Ddl_Table';

$connection = $installer->getConnection();
$runTable = $installer->getTable('hirale_asyncindex/full_run');

if ($connection->isTableExists($runTable) && !$connection->tableColumnExists($runTable, 'cancel_requested')) {
    $connection->addColumn($runTable, 'cancel_requested', [
        'type' => $ddlTable::TYPE_SMALLINT,
        'nullable' => false,
        'default' => 0,
        'comment' => 'Cancel Requested',
    ]);
}

$installer->endSetup();
