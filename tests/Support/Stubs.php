<?php

declare(strict_types=1);

namespace HiraleAsyncIndex\Tests\Support;

use RuntimeException;
use Throwable;

class FakeResource
{
    public FakeConnection $connection;

    public function __construct()
    {
        $this->connection = new FakeConnection();
    }

    public function getConnection(string $name): FakeConnection
    {
        return $this->connection;
    }

    public function getTableName(string $alias): string
    {
        $map = [
            'hirale_asyncindex/full_run' => 'hirale_asyncindex_full_run',
            'hirale_asyncindex/process_state' => 'hirale_asyncindex_process_state',
            'index/process_event' => 'index_process_event',
            'index/event' => 'index_event',
            'index/process' => 'index_process',
            'catalog/product' => 'catalog_product_entity',
            'catalog/category' => 'catalog_category_entity',
        ];

        return $map[$alias] ?? $alias;
    }
}

class FakeConnection
{
    /** @var list<array{table:string,values:array<string, mixed>,where:mixed}> */
    public array $updates = [];

    /** @var list<array{table:string,values:array<string, mixed>}> */
    public array $inserts = [];

    /** @var list<array{table:string,values:array<string, mixed>,fields:list<string>}> */
    public array $upserts = [];

    /** @var list<array{table:string,where:mixed,transaction_depth:int}> */
    public array $deletes = [];

    /** @var list<list<array<string, mixed>>> */
    public array $fetchAllResponses = [];

    public string $lastFetchAllSql = '';
    public string $lastFetchColSql = '';
    public string $lastFetchRowSql = '';
    public string $lastFetchOneSql = '';
    public int $updateResult = 0;
    public int $fetchOneResult = 0;
    /** @var list<int> */
    public array $fetchColResult = [];
    /** @var list<list<int>> */
    public array $fetchColResponses = [];
    /** @var list<int> */
    public array $deleteResults = [];
    public int $deleteResult = 1;
    public int $insertId = 0;
    public int $transactionDepth = 0;
    public int $beginCount = 0;

    /** @var list<array{sql:string,transaction_depth:int}> every read and insert, in order */
    public array $statements = [];

    /** @var list<Throwable|null> thrown by the next insert() calls, one each; null lets one through */
    public array $insertExceptions = [];

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed>|string $where
     */
    public function update(string $table, array $values, $where = ''): int
    {
        $this->updates[] = ['table' => $table, 'values' => $values, 'where' => $where];
        return $this->updateResult;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insert(string $table, array $values): int
    {
        $this->_record('INSERT INTO ' . $table);
        $exception = array_shift($this->insertExceptions);
        if ($exception !== null) {
            throw $exception;
        }
        $this->inserts[] = ['table' => $table, 'values' => $values];
        return 1;
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $fields
     */
    public function insertOnDuplicate(string $table, array $values, array $fields = []): int
    {
        $this->upserts[] = ['table' => $table, 'values' => $values, 'fields' => $fields];
        return 1;
    }

    /**
     * @param array<string, mixed>|string $where
     */
    public function delete(string $table, $where = ''): int
    {
        $this->deletes[] = [
            'table' => $table,
            'where' => $where,
            'transaction_depth' => $this->transactionDepth,
        ];

        return array_shift($this->deleteResults) ?? $this->deleteResult;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql): array
    {
        $this->lastFetchAllSql = $sql;
        $this->_record($sql);
        $next = array_shift($this->fetchAllResponses);
        return $next !== null ? $next : [];
    }

    /**
     * @return array<string, mixed>|false
     */
    public function fetchRow(string $sql)
    {
        $this->lastFetchRowSql = $sql;
        $this->_record($sql);
        $next = array_shift($this->fetchAllResponses);
        if ($next !== null && isset($next[0]) && is_array($next[0])) {
            return $next[0];
        }

        // The real adapter returns false, not an empty row, when nothing matches.
        return false;
    }

    public function fetchOne(string $sql): int
    {
        $this->lastFetchOneSql = $sql;
        $this->_record($sql);
        return $this->fetchOneResult;
    }

    /**
     * @return list<int>
     */
    public function fetchCol(string $sql): array
    {
        $this->lastFetchColSql = $sql;
        $this->_record($sql);
        if ($this->fetchColResponses !== []) {
            return array_shift($this->fetchColResponses);
        }

        return $this->fetchColResult;
    }

    /**
     * @param mixed $value
     */
    public function quote($value): string
    {
        if (is_array($value)) {
            return implode(', ', array_map([$this, 'quote'], $value));
        }
        if (is_int($value)) {
            return (string) $value;
        }
        return "'" . str_replace("'", "''", (string) $value) . "'";
    }

    public function forUpdate(string $sql): string
    {
        return $sql . ' FOR UPDATE';
    }

    public function getTransactionLevel(): int
    {
        return $this->transactionDepth;
    }

    public function beginTransaction(): void
    {
        $this->beginCount++;
        $this->transactionDepth++;
    }

    public function commit(): void
    {
        if ($this->transactionDepth > 0) {
            $this->transactionDepth--;
        }
    }

    public function rollBack(): void
    {
        if ($this->transactionDepth > 0) {
            $this->transactionDepth--;
        }
    }

    public function lastInsertId(string $table, string $col): int
    {
        return $this->insertId;
    }

    private function _record(string $sql): void
    {
        $this->statements[] = ['sql' => $sql, 'transaction_depth' => $this->transactionDepth];
    }
}

/**
 * Shape of a Doctrine DBAL driver exception, which Maho throws: the SQLSTATE
 * comes from getSQLState(), not from getCode().
 */
class FakeDriverException extends RuntimeException
{
    public function __construct(private string $sqlState, string $message = '', int $code = 0)
    {
        parent::__construct($message, $code);
    }

    public function getSQLState(): string
    {
        return $this->sqlState;
    }
}
