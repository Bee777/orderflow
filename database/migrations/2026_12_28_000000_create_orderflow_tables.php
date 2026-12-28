<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * There is no down(): rollbacks are prohibited and the migrator account has no
 * DROP privilege. Changes are made by adding migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('role', 16);
            $this->ascii($table->char('api_token_hash', 64))->unique();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $this->ascii($table->string('sku', 64))->unique();
            $table->string('name');
            $table->integer('price_cents');
            // Signed, so that the CHECK is what rejects a negative value.
            $table->integer('stock');
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $this->ascii($table->char('public_id', 26))->unique();
            $table->foreignId('user_id')->constrained();
            $table->string('status', 16);
            $table->bigInteger('total_cents');
            $this->ascii($table->string('trace_id', 100))->index();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'id']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('product_id')->constrained();
            $table->integer('quantity');
            $table->integer('unit_price_cents');
            $table->unique(['order_id', 'product_id']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('product_id')->constrained();
            $table->string('type', 16);
            $table->integer('quantity');
            $this->ascii($table->string('trace_id', 100));
            $table->timestamp('created_at')->useCurrent();
            // The database itself refuses a second release for an order line.
            $table->unique(['order_id', 'product_id', 'type']);
        });

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            // Binary collation: "abc" and "ABC" are different keys.
            $this->ascii($table->string('key', 128));
            $this->ascii($table->char('request_hash', 64));
            // Null only inside the creating transaction, never once committed.
            $table->foreignId('order_id')->nullable()->constrained();
            $table->json('response_body')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['user_id', 'key']);
        });

        $this->check('users', 'users_role_valid', "role IN ('customer', 'staff')");
        $this->check('products', 'products_stock_not_negative', 'stock >= 0');
        $this->check('products', 'products_price_not_negative', 'price_cents >= 0');
        $this->check('orders', 'orders_status_valid', "status IN ('pending', 'confirmed', 'cancelled')");
        $this->check('orders', 'orders_confirmed_at_matches', "(status = 'confirmed') = (confirmed_at IS NOT NULL)");
        $this->check('orders', 'orders_cancelled_at_matches', "(status = 'cancelled') = (cancelled_at IS NOT NULL)");
        $this->check('order_items', 'order_items_quantity_positive', 'quantity > 0');
        $this->check('stock_movements', 'stock_movements_sign_matches_type',
            "(type = 'reserve' AND quantity < 0) OR (type = 'release' AND quantity > 0)");
    }

    private function ascii(ColumnDefinition $column): ColumnDefinition
    {
        return $column->charset('ascii')->collation('ascii_bin');
    }

    private function check(string $table, string $name, string $condition): void
    {
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$condition})");
    }
};
