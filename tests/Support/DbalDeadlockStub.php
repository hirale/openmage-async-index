<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Exception;

if (!class_exists(DeadlockException::class)) {
    // What Maho's adapter throws for MySQL error 1213 and PostgreSQL 40P01 / 40001.
    class DeadlockException extends \RuntimeException {}
}
