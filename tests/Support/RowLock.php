<?php

namespace Tests\Support;

use PDO;

/** Holds a real row lock on the primary until released. */
final class RowLock
{
    /** How many requests the primary reported as blocked just before release. */
    public int $blockedAtRelease = 0;

    private function __construct(private readonly PDO $connection) {}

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
        $this->connection->rollBack();
    }

    private static function acquire(string $sql, int|string $id): self
    {
        $connection = Cluster::connectAsApp();
        $connection->beginTransaction();
        $connection->prepare($sql)->execute([$id]);

        return new self($connection);
    }
}
