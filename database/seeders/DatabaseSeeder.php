<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/** Synthetic demo data for local use. Prints new tokens on every run. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('Demo data is for the local environment only.');
        }

        foreach (['Demo Customer' => Role::Customer, 'Demo Staff' => Role::Staff] as $name => $role) {
            $token = bin2hex(random_bytes(24));
            User::updateOrCreate(['name' => $name], ['role' => $role, 'api_token_hash' => User::hashToken($token)]);
            $this->command?->line("{$name} token: {$token}");
        }

        foreach ([['KB-01', 'Keyboard', 8900, 5], ['MS-01', 'Mouse', 3900, 25], ['MN-01', 'Monitor', 45900, 3]] as [$sku, $name, $price, $stock]) {
            $product = Product::firstOrCreate(['sku' => $sku], ['name' => $name, 'price_cents' => $price, 'stock' => $stock]);
            $this->command?->line("{$product->name}: product_id {$product->id}, stock {$product->stock}");
        }
    }
}
