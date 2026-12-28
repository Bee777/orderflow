<?php

namespace App\Orders;

/** What the caller wants to buy, in one canonical form. */
final readonly class OrderLines
{
    /** @param array<int, int> $quantities product id => quantity, ascending by product id */
    private function __construct(public array $quantities) {}

    /** @param list<array{product_id: int|string, quantity: int|string}> $items validated, without repeated products */
    public static function fromItems(array $items): self
    {
        $quantities = [];

        foreach ($items as $item) {
            $quantities[(int) $item['product_id']] = (int) $item['quantity'];
        }

        ksort($quantities);

        return new self($quantities);
    }

    /** @return list<int> ascending */
    public function productIds(): array
    {
        return array_keys($this->quantities);
    }

    /** Equal for equivalent payloads, whatever their item order or formatting. */
    public function fingerprint(): string
    {
        $pairs = array_map(null, array_keys($this->quantities), array_values($this->quantities));

        return hash('sha256', json_encode($pairs, JSON_THROW_ON_ERROR));
    }
}
