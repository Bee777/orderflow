<?php

namespace Tests\Support;

use PDO;
use RuntimeException;

/** Holds a real row lock on the primary until released. */
final class RowLock
{
    /** How many requests waited for this lock, as reported by the primary. */
    public ?int $blockedAtRelease = null;

    private function __construct(private readonly PDO $connection, public readonly int $connectionId) {}

    public static function onProduct(int $id): self
    {
        return self::acquire('SELECT id FROM products WHERE id = ? FOR UPDATE', $id);
    }

    public static function onOrder(string $publicId): self
    {
        return self::acquire('SELECT id FROM orders WHERE public_id = ? FOR UPDATE', $publicId);
    }

    public static function onUser(int $id): self
    {
        return self::acquire('SELECT id FROM users WHERE id = ? FOR UPDATE', $id);
    }

    public function release(): void
    {
        if ($this->connection->inTransaction()) {
            $this->connection->rollBack();
        }
    }

    private static function acquire(string $sql, int|string $id): self
    {
        $connection = Cluster::connectAsApp();
        $connection->beginTransaction();
        $statement = $connection->prepare($sql);
        $statement->execute([$id]);

        if ($statement->fetchColumn() === false) {
            throw new RuntimeException("There is no row {$id} to lock.");
        }

        return new self($connection, Cluster::connectionId($connection));
    }
}
