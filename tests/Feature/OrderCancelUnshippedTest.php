<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\CreditLedger;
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

class OrderCancelUnshippedTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Order: item A 4 unit @1.000 (2 shipped), item B 2 unit @500 (2 shipped),
     * voucher global 300 (dialokasikan proporsional: A=240, B=60).
     *
     * @return array{0: Order, 1: OrderItem, 2: OrderItem, 3: WarehouseStock, 4: Customer}
     */
    private function seedOrder(OrderStatus $status): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($user);

        $customer = Customer::create([
            'name' => 'PT Cancel', 'email' => 'cancel@example.com',
            'credit_limit' => 10_000, 'credit_used' => 4_700,
        ]);
        $warehouse = Warehouse::create(['code' => 'WH-C', 'name' => 'Gudang C']);
        $productA = Product::create(['sku' => 'SKU-A', 'name' => 'Produk A', 'price' => 1_000]);
        $productB = Product::create(['sku' => 'SKU-B', 'name' => 'Produk B', 'price' => 500]);

        $stockA = WarehouseStock::create([
            'warehouse_id' => $warehouse->id, 'product_id' => $productA->id,
            'stock_on_hand' => 10, 'stock_reserved' => 2, 'stock_quarantine' => 0,
        ]);
        WarehouseStock::create([
            'warehouse_id' => $warehouse->id, 'product_id' => $productB->id,
            'stock_on_hand' => 10, 'stock_reserved' => 0, 'stock_quarantine' => 0,
        ]);

        $order = Order::create([
            'invoice_no' => 'INV-C-001', 'customer_id' => $customer->id, 'status' => $status,
            'subtotal' => 5_000, 'discount_amount' => 300, 'tax_amount' => 0, 'grand_total' => 4_700,
            'refunded_amount' => 0, 'max_refundable' => 4_700, 'created_by' => $user->id,
        ]);

        $itemA = OrderItem::create([
            'order_id' => $order->id, 'warehouse_id' => $warehouse->id, 'product_id' => $productA->id,
            'unit_price' => 1_000, 'qty_ordered' => 4, 'qty_shipped' => 2,
            'qty_cancelled' => 0, 'qty_refunded' => 0, 'allocated_discount' => 0,
        ]);
        $itemB = OrderItem::create([
            'order_id' => $order->id, 'warehouse_id' => $warehouse->id, 'product_id' => $productB->id,
            'unit_price' => 500, 'qty_ordered' => 2, 'qty_shipped' => 2,
            'qty_cancelled' => 0, 'qty_refunded' => 0, 'allocated_discount' => 0,
        ]);

        return [$order, $itemA, $itemB, $stockA, $customer];
    }

    public function test_admin_can_cancel_remaining_unshipped_items(): void
    {
        [$order, $itemA, $itemB, $stockA, $customer] = $this->seedOrder(OrderStatus::PARTIALLY_SHIPPED);

        $this->postJson("/api/orders/{$order->id}/cancel-unshipped", ['reason' => 'Stok supplier habis'])
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::COMPLETED->value);

        // Item A: 2 unit batal = 2.000 - (240 * 2/4) = 1.880.
        $this->assertSame(2, (int) $itemA->fresh()->qty_cancelled);
        $this->assertSame(0, (int) $itemB->fresh()->qty_cancelled);
        $this->assertSame(0, (int) $stockA->fresh()->stock_reserved);
        $this->assertSame(10, (int) $stockA->fresh()->stock_on_hand);
        $this->assertSame(4_700 - 1_880, (int) $customer->fresh()->credit_used);
        $this->assertSame(4_700 - 1_880, (int) $order->fresh()->max_refundable);
        $this->assertDatabaseHas('credit_ledgers', [
            'customer_id' => $customer->id, 'type' => 'credit', 'amount' => 1_880,
        ]);
    }

    public function test_cancel_is_rejected_when_order_status_is_not_partially_shipped(): void
    {
        [$order, $itemA, , $stockA, $customer] = $this->seedOrder(OrderStatus::CONFIRMED);

        $this->postJson("/api/orders/{$order->id}/cancel-unshipped")->assertStatus(409);

        $this->assertSame(OrderStatus::CONFIRMED, $order->fresh()->status);
        $this->assertSame(0, (int) $itemA->fresh()->qty_cancelled);
        $this->assertSame(2, (int) $stockA->fresh()->stock_reserved);
        $this->assertSame(4_700, (int) $customer->fresh()->credit_used);
        $this->assertSame(0, CreditLedger::count());
    }

    public function test_guest_cannot_cancel_unshipped_items(): void
    {
        $this->postJson('/api/orders/1/cancel-unshipped')->assertUnauthorized();
    }
}
