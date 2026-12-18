<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderPartialRefundTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_fetch_orders(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'name' => 'PT Uji Coba',
            'email' => 'uji@example.com',
            'credit_limit' => 50_000_000,
            'credit_used' => 0,
        ]);

        Order::create([
            'invoice_no' => 'INV-TEST-001',
            'customer_id' => $customer->id,
            'status' => OrderStatus::PARTIALLY_SHIPPED,
            'subtotal' => 1_000_000,
            'discount_amount' => 0,
            'tax_amount' => 110_000,
            'grand_total' => 1_110_000,
            'refunded_amount' => 0,
            'max_refundable' => 1_110_000,
            'created_by' => $user->id,
        ]);

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonFragment(['invoice_no' => 'INV-TEST-001']);
    }

    public function test_guest_cannot_access_orders(): void
    {
        $this->getJson('/api/orders')->assertUnauthorized();
    }

    public function test_partial_refund_rejects_excess_qty(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'name' => 'PT Uji Coba',
            'email' => 'uji2@example.com',
            'credit_limit' => 50_000_000,
            'credit_used' => 1_110_000,
        ]);

        $warehouse = Warehouse::create(['code' => 'WH-TST', 'name' => 'Gudang Test']);
        $product = Product::create(['sku' => 'SKU-TST', 'name' => 'Produk Test', 'price' => 1_000_000]);

        WarehouseStock::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'stock_on_hand' => 10,
            'stock_reserved' => 0,
            'stock_quarantine' => 0,
        ]);

        $order = Order::create([
            'invoice_no' => 'INV-TEST-002',
            'customer_id' => $customer->id,
            'status' => OrderStatus::PARTIALLY_SHIPPED,
            'subtotal' => 1_000_000,
            'discount_amount' => 0,
            'tax_amount' => 110_000,
            'grand_total' => 1_110_000,
            'refunded_amount' => 0,
            'max_refundable' => 1_110_000,
            'created_by' => $user->id,
        ]);

        $item = OrderItem::create([
            'order_id' => $order->id,
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'unit_price' => 1_000_000,
            'qty_ordered' => 1,
            'qty_shipped' => 1,
            'qty_cancelled' => 0,
            'qty_refunded' => 0,
            'allocated_discount' => 0,
        ]);

        $this->postJson("/api/orders/{$order->id}/refund", [
            'items' => [
                ['order_item_id' => $item->id, 'qty' => 2],
            ],
        ])->assertStatus(409);
    }

    /**
     * @return array{0: Order, 1: OrderItem, 2: WarehouseStock, 3: Customer}
     */
    private function seedDiscountedOrder(int $allocatedDiscount = 0, int $orderDiscount = 100): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'name' => 'PT Voucher', 'email' => 'voucher@example.com',
            'credit_limit' => 50_000_000, 'credit_used' => 2_900,
        ]);
        $warehouse = Warehouse::create(['code' => 'WH-V', 'name' => 'Gudang V']);
        $product = Product::create(['sku' => 'SKU-V', 'name' => 'Produk V', 'price' => 1_000]);
        $stock = WarehouseStock::create([
            'warehouse_id' => $warehouse->id, 'product_id' => $product->id,
            'stock_on_hand' => 0, 'stock_reserved' => 0, 'stock_quarantine' => 0,
        ]);
        $order = Order::create([
            'invoice_no' => 'INV-V-001', 'customer_id' => $customer->id,
            'status' => OrderStatus::COMPLETED, 'subtotal' => 3_000,
            'discount_amount' => $orderDiscount, 'tax_amount' => 0, 'grand_total' => 3_000 - $orderDiscount,
            'refunded_amount' => 0, 'max_refundable' => 3_000 - $orderDiscount, 'created_by' => $user->id,
        ]);
        $item = OrderItem::create([
            'order_id' => $order->id, 'warehouse_id' => $warehouse->id, 'product_id' => $product->id,
            'unit_price' => 1_000, 'qty_ordered' => 3, 'qty_shipped' => 3, 'qty_cancelled' => 0,
            'qty_refunded' => 0, 'allocated_discount' => $allocatedDiscount,
        ]);

        return [$order, $item, $stock, $customer];
    }

    public function test_sequential_partial_refunds_have_no_rounding_drift(): void
    {
        // Voucher global 100 dibagi ke 3 unit: 33.33/unit. Versi lama: 3 x 967 = 2901 (lebih 1).
        [$order, $item, $stock, $customer] = $this->seedDiscountedOrder();

        foreach (range(1, 3) as $_) {
            $this->postJson("/api/orders/{$order->id}/refund", [
                'items' => [['order_item_id' => $item->id, 'qty' => 1]],
            ])->assertOk();
        }

        $this->assertSame(2_900, (int) $order->fresh()->refunded_amount);
        $this->assertSame(3, (int) $stock->fresh()->stock_on_hand);
        $this->assertSame(0, (int) $customer->fresh()->credit_used);
    }

    public function test_duplicate_item_lines_cannot_bypass_qty_validation(): void
    {
        [$order, $item, $stock] = $this->seedDiscountedOrder(100);

        $this->postJson("/api/orders/{$order->id}/refund", [
            'items' => [
                ['order_item_id' => $item->id, 'qty' => 2],
                ['order_item_id' => $item->id, 'qty' => 2],
            ],
        ])->assertStatus(409);

        $this->assertSame(0, (int) $stock->fresh()->stock_on_hand);
    }

    public function test_idempotency_key_prevents_double_refund(): void
    {
        [$order, $item, $stock] = $this->seedDiscountedOrder(100);

        $payload = ['idempotency_key' => 'abc-123', 'items' => [['order_item_id' => $item->id, 'qty' => 1]]];

        $this->postJson("/api/orders/{$order->id}/refund", $payload)->assertOk();
        $this->postJson("/api/orders/{$order->id}/refund", $payload)->assertOk();

        $this->assertSame(967, (int) $order->fresh()->refunded_amount);
        $this->assertSame(1, (int) $stock->fresh()->stock_on_hand);
    }
}
