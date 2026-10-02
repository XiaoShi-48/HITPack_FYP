<?php

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CheckoutPendingStatusTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $embedder = $this->createStub(\App\Services\EmbeddingService::class);
        $embedder->method('embed')->willReturn([]);
        $this->app->instance(\App\Services\EmbeddingService::class, $embedder);

        (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
        // Checkout does not use embeddings; omit the PostgreSQL vector column in SQLite.
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->string('slug');
            $table->string('category');
            $table->decimal('price', 10, 2);
            $table->integer('pcs_per_ctn');
            $table->integer('stock_quantity');
            $table->timestamps();
        });
        foreach (['2026_04_12_094455_create_sales_table.php', '2026_07_07_122506_create_cart_items_table.php', '2026_07_07_130535_create_orders_table.php', '2026_07_07_130545_create_orders_items_table.php'] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }
        (require database_path('migrations/2026_09_16_000001_link_sales_to_orders.php'))->up();
    }

    public function test_checkout_creates_pending_order_despite_legacy_completed_default(): void
    {
        $user = User::create(['name' => 'Checkout Test', 'email' => 'checkout@example.test', 'password' => 'test-password', 'home_address' => 'Test Street, 50000 Kuala Lumpur', 'phone' => '0123456789']);
        $product = Product::create(['code' => 'TEST-001', 'name' => 'Test Container', 'slug' => 'test-container', 'category' => 'Containers', 'price' => 100, 'pcs_per_ctn' => 300, 'stock_quantity' => 10]);
        $oldOrder = Order::create(['user_id' => $user->id, 'subtotal' => 100, 'tax' => 8, 'total' => 118, 'status' => 'completed']);
        CartItem::create(['user_id' => $user->id, 'product_id' => $product->id, 'quantity' => 2]);

        $this->actingAs($user)->post('/checkout/confirm')->assertRedirect(route('orders.index'))->assertSessionHas('payment_success', true);

        $newOrder = Order::where('id', '!=', $oldOrder->id)->sole();
        $this->assertSame('pending', $newOrder->status);
        $this->assertSame('completed', $oldOrder->fresh()->status);
        $this->assertDatabaseHas('order_items', ['order_id' => $newOrder->id, 'product_id' => $product->id, 'quantity' => 2]);
        $this->assertSame(8, $product->fresh()->stock_quantity);
        $this->assertDatabaseHas('sales', ['order_id' => $newOrder->id, 'user_id' => $user->id, 'product_id' => $product->id, 'quantity' => 2]);
        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_cancellation_restores_stock_once_and_reverses_only_linked_sales(): void
    {
        $user = User::create(['name' => 'Test', 'email' => 'cancel@example.test', 'password' => 'test-password', 'role' => 'admin', 'home_address' => '50000 Kuala Lumpur', 'phone' => '0123456789']);
        $product = Product::create(['code' => 'TEST-002', 'name' => 'Container', 'slug' => 'container', 'category' => 'Containers', 'price' => 100, 'pcs_per_ctn' => 300, 'stock_quantity' => 10]);
        CartItem::create(['user_id' => $user->id, 'product_id' => $product->id, 'quantity' => 2]);
        $this->actingAs($user)->post('/checkout/confirm')->assertRedirect(route('orders.index'));
        $order = Order::sole();
        $unrelated = DB::table('sales')->insertGetId(['user_id' => $user->id, 'product_id' => $product->id, 'quantity' => 1, 'total_price' => 100]);
        $this->actingAs($user, 'admin');
        $url = '/admin/orders/' . $order->id . '/status';
        $this->putJson($url, ['status' => 'processing'])->assertRedirect();
        $this->putJson($url, ['status' => 'cancelled'])->assertRedirect();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(10, $product->fresh()->stock_quantity);
        $this->assertDatabaseMissing('sales', ['order_id' => $order->id]);
        $this->assertDatabaseHas('sales', ['id' => $unrelated]);
        $this->assertDatabaseCount('order_items', 1);
        $this->putJson($url, ['status' => 'cancelled'])->assertRedirect();
        $this->assertSame(10, $product->fresh()->stock_quantity);
        $this->putJson($url, ['status' => 'processing'])->assertStatus(409);
    }

    public function test_legacy_cancellation_is_blocked_without_modifying_records(): void
    {
        $user = User::create(['name' => 'Admin', 'email' => 'legacy@example.test', 'password' => 'test-password', 'role' => 'admin']);
        $product = Product::create(['code' => 'TEST-003', 'name' => 'Container', 'slug' => 'legacy-container', 'category' => 'Containers', 'price' => 100, 'pcs_per_ctn' => 300, 'stock_quantity' => 8]);
        $order = Order::create(['user_id' => $user->id, 'subtotal' => 200, 'tax' => 16, 'total' => 226, 'status' => 'pending']);
        $order->items()->create(['product_id' => $product->id, 'quantity' => 2, 'price' => 100]);
        DB::table('sales')->insert(['user_id' => $user->id, 'product_id' => $product->id, 'quantity' => 2, 'total_price' => 200]);
        $this->actingAs($user, 'admin')->putJson('/admin/orders/' . $order->id . '/status', ['status' => 'cancelled'])->assertStatus(409);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(8, $product->fresh()->stock_quantity);
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_failed_sales_reversal_rolls_back_stock_and_status(): void
    {
        $user = User::create(['name' => 'Admin', 'email' => 'rollback@example.test', 'password' => 'test-password', 'role' => 'admin']);
        $product = Product::create(['code' => 'TEST-004', 'name' => 'Container', 'slug' => 'rollback-container', 'category' => 'Containers', 'price' => 100, 'pcs_per_ctn' => 300, 'stock_quantity' => 8]);
        $order = Order::create(['user_id' => $user->id, 'subtotal' => 200, 'tax' => 16, 'total' => 226, 'status' => 'pending']);
        $order->items()->create(['product_id' => $product->id, 'quantity' => 2, 'price' => 100]);
        DB::table('sales')->insert(['order_id' => $order->id, 'user_id' => $user->id, 'product_id' => $product->id, 'quantity' => 2, 'total_price' => 200]);
        DB::unprepared("CREATE TRIGGER fail_sales_delete BEFORE DELETE ON sales BEGIN SELECT RAISE(ABORT, 'test reversal failure'); END");
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($user, 'admin')->putJson('/admin/orders/' . $order->id . '/status', ['status' => 'cancelled']);
            $this->fail('Expected a database failure.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('test reversal failure', $e->getMessage());
        }
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(8, $product->fresh()->stock_quantity);
        $this->assertDatabaseHas('sales', ['order_id' => $order->id]);
    }
}
