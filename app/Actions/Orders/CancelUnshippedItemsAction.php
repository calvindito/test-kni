<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\WarehouseStock;
use App\Services\CreditLedgerService;
use App\Services\DiscountAllocationService;
use App\Services\OrderStateMachine;
use DomainException;
use Illuminate\Support\Facades\DB;

class CancelUnshippedItemsAction
{
    public function __construct(
        private readonly DiscountAllocationService $discountService,
        private readonly CreditLedgerService $creditLedgerService,
        private readonly OrderStateMachine $stateMachine,
    ) {}

    /**
     * Batalkan seluruh sisa item yang belum dikirim pada order PARTIALLY_SHIPPED:
     * lepas reservasi stok di gudang asal, pulihkan credit customer, lalu
     * transisikan order ke COMPLETED lewat OrderStateMachine. Semua atomik.
     *
     * Urutan lock: order -> items (id) -> stock (warehouse, product) -> customer.
     */
    public function execute(Order $order, ?string $reason = null, ?int $userId = null): Order
    {
        return DB::transaction(function () use ($order, $reason, $userId): Order {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($lockedOrder->status !== OrderStatus::PARTIALLY_SHIPPED) {
                throw new DomainException('Only partially shipped orders can cancel remaining items.');
            }

            // Pastikan transisi valid sebelum ada mutasi apa pun.
            if (! $this->stateMachine->canTransition($lockedOrder->status, OrderStatus::COMPLETED)) {
                throw new DomainException('Invalid order status transition.');
            }

            $items = OrderItem::where('order_id', $lockedOrder->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $lockedOrder->setRelation('items', $items);

            $toCancel = $items->filter(fn (OrderItem $i) => $i->qtyUnshipped() > 0);

            if ($toCancel->isEmpty()) {
                throw new DomainException('No unshipped items to cancel.');
            }

            // 1) Hitung nominal sebelum mutasi qty_cancelled.
            $totalCancel = 0;
            $stockQty = [];
            foreach ($toCancel as $item) {
                $qty = $item->qtyUnshipped();
                $totalCancel += $this->discountService->calculateItemCancelAmount($lockedOrder, $item, $qty);

                $key = $item->warehouse_id.':'.$item->product_id;
                $stockQty[$key] = ($stockQty[$key] ?? 0) + $qty;
            }

            // 2) Lepas reservasi stok di gudang asal (urutan lock deterministik).
            uksort($stockQty, fn ($a, $b) => array_map('intval', explode(':', $a)) <=> array_map('intval', explode(':', $b)));

            foreach ($stockQty as $key => $qty) {
                [$warehouseId, $productId] = array_map('intval', explode(':', $key));

                $stock = WarehouseStock::where('warehouse_id', $warehouseId)
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($stock->stock_reserved < $qty) {
                    throw new DomainException("Reserved stock inconsistent for product #{$productId} in warehouse #{$warehouseId}.");
                }

                $stock->decrement('stock_reserved', $qty);
            }

            // 3) Tandai item dibatalkan.
            foreach ($toCancel as $item) {
                $item->qty_cancelled += $item->qtyUnshipped();
                $item->save();
            }

            // 4) Kurangi batas refund order sebesar nilai yang batal ditagih.
            $lockedOrder->max_refundable = max(0, $lockedOrder->max_refundable - $totalCancel);
            $lockedOrder->save();

            // 5) Pulihkan credit customer (lock customer dalam transaksi yang sama).
            if ($totalCancel > 0) {
                $this->creditLedgerService->credit(
                    customer: $lockedOrder->customer,
                    amount: $totalCancel,
                    reference: $lockedOrder,
                    notes: trim("Cancel unshipped items for {$lockedOrder->invoice_no}. ".($reason ?? '')),
                    userId: $userId,
                );
            }

            // 6) Semua item kini shipped/cancelled -> COMPLETED via state machine.
            $this->stateMachine->transition($lockedOrder, OrderStatus::COMPLETED);

            return $lockedOrder->fresh(['customer', 'items.product', 'items.warehouse']);
        });
    }
}
