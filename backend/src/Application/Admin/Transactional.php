<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

use Adashe\Infrastructure\Clock\DbTime;
use Throwable;

/** Shared helpers for admin services that own a PDO ($this->pdo) and a clock ($this->clock). */
trait Transactional
{
    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $r = $fn();
            $this->pdo->commit();
            return $r;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function now(): string
    {
        return DbTime::format($this->clock->now());
    }
}
