<?php

namespace Tests\Feature;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Cluster;
use Tests\Support\Scenario;

/** The database refuses invalid states even if the application has a bug. */
final class DatabaseSafeguardsTest extends TestCase
{
    use Scenario;

    public function test_negative_stock_is_refused(): void
    {
        $this->assertRefused(4025, 'UPDATE products SET stock = stock - 2 WHERE id = ?', [$this->product(stock: 1)]);
    }

    public function test_a_second_release_of_the_same_order_line_is_refused(): void
    {
        [$customer, $product] = [$this->customer(), $this->product(stock: 5)];
        $id = $this->placeOrder($customer, [$product => 1])->json('data.id');
        $this->httpPost($customer, "/api/orders/{$id}/cancel");

        $this->assertRefused(1062, "INSERT INTO stock_movements (order_id, product_id, type, quantity, trace_id)
            SELECT id, ?, 'release', 1, trace_id FROM orders WHERE public_id = ?", [$product, $id]);
    }

    public function test_a_status_without_its_timestamp_is_refused(): void
    {
        $id = $this->placeOrder($this->customer(), [$this->product(stock: 5) => 1])->json('data.id');

        $this->assertRefused(4025, "UPDATE orders SET status = 'cancelled' WHERE public_id = ?", [$id]);
    }

    public function test_the_application_account_can_neither_delete_nor_change_the_schema(): void
    {
        $statement = Cluster::connectAsApp()->prepare('SHOW GRANTS');
        $statement->execute();
        $grants = $statement->fetchAll(PDO::FETCH_COLUMN);

        $this->assertCount(2, $grants);
        $this->assertStringStartsWith('GRANT USAGE ON *.*', $grants[0]);
        $this->assertStringStartsWith('GRANT SELECT, INSERT, UPDATE ON `orderflow\_test\_disposable`.*', $grants[1]);
    }

    public function test_replicas_refuse_writes_from_the_application_account(): void
    {
        foreach (Cluster::REPLICAS as $replica) {
            // Matches no row, so nothing could change even if this were allowed.
            $this->assertRefused(1290, 'UPDATE products SET stock = 0 WHERE id = ?', [0], $replica);
        }
    }

    /** @param list<int|string> $params */
    private function assertRefused(int $errorCode, string $sql, array $params, string $host = Cluster::PRIMARY): void
    {
        try {
            Cluster::connectAsApp($host)->prepare($sql)->execute($params);
        } catch (PDOException $e) {
            $this->assertSame($errorCode, $e->errorInfo[1] ?? null, $e->getMessage());

            return;
        }

        $this->fail('The database accepted an invalid change.');
    }
}
