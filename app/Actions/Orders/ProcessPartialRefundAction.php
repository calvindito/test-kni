<?php

namespace App\Actions\Orders;

use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\WarehouseStock;
use App\Services\CreditLedgerService;
use App\Services\DiscountAllocationService;
use DomainException;
use Illuminate\Support\Facades\DB;

class ProcessPartialRefundAction
{
    private const ENDPOINT = 'orders.refund';

    public function __construct(
        private readonly DiscountAllocationService $discountService,
        private readonly CreditLedgerService $creditLedgerService,
    ) {}

    /**
     * Proses partial refund untuk item yang sudah dikirim.
     *
     * Urutan lock tetap (order -> items by id -> stock by warehouse/product ->
     * customer) untuk mencegah deadlock antar request paralel.
     *
     * @param  array<int, array{order_item_id: int, qty: int}>  $items
     */
    public function execute(Order $order, array $items, ?string $idempotencyKey = null, ?int $userId = null): Order
    {
        return DB::transaction(function () use ($order, $items, $idempotencyKey, $userId): Order {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            // Idempotensi: retry dengan key yang sama tidak memproses refund dua kali.
            // Dicek setelah lock order agar request paralel dengan key sama terserialisasi.
            $scopedKey = $idempotencyKey !== null ? "{$lockedOrder->id}:{$idempotencyKey}" : null;

            if ($scopedKey !== null && IdempotencyKey::where('key', $scopedKey)->exists()) {
                return $lockedOrder->fresh(['customer', 'items.product', 'items.warehouse']);
            }

            // Gabungkan baris duplikat (order_item_id sama) agar validasi qty tidak bisa diakali.
            $requested = [];
            foreach ($items as $entry) {
                $id = (int) $entry['order_item_id'];
                $requested[$id] = ($requested[$id] ?? 0) + (int) $entry['qty'];
            }
            ksort($requested);

            $lockedItems = OrderItem::where('order_id', $lockedOrder->id)
                ->whereIn('id', array_keys($requested))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($lockedItems->count() !== count($requested)) {
                throw new DomainException('Some refund items do not belong to this order.');
            }

            $lockedOrder->setRelation('items', $lockedOrder->items()->orderBy('id')->get());

            // 1) Validasi & hitung nominal SEBELUM ada mutasi (qty_refunded masih nilai lama).
            $totalRefund = 0;
            foreach ($requested as $id => $qty) {
                $item = $lockedItems[$id];

                if ($qty <= 0 || $qty > $item->qtyRefundable()) {
                    throw new DomainException("Invalid refund qty for item #{$item->id}.");
                }

                $totalRefund += $this->discountService->calculateItemRefundAmount($lockedOrder, $item, $qty);
            }

            if ($totalRefund > $lockedOrder->remainingRefundable()) {
                throw new DomainException('Refund amount exceeds remaining refundable amount.');
            }

            // 2) Kembalikan stok: lock baris stok dalam urutan deterministik, update atomik.
            $stockQty = [];
            foreach ($requested as $id => $qty) {
                $item = $lockedItems[$id];
                $key = $item->warehouse_id.':'.$item->product_id;
                $stockQty[$key] = ($stockQty[$key] ?? 0) + $qty;
            }
            uksort($stockQty, fn ($a, $b) => array_map('intval', explode(':', $a)) <=> array_map('intval', explode(':', $b)));

            foreach ($stockQty as $key => $qty) {
                [$warehouseId, $productId] = array_map('intval', explode(':', $key));

                $stock = WarehouseStock::where('warehouse_id', $warehouseId)
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $stock->increment('stock_on_hand', $qty);
            }

            // 3) Update item & order.
            foreach ($requested as $id => $qty) {
                $item = $lockedItems[$id];
                $item->qty_refunded += $qty;
                $item->save();
            }

            $lockedOrder->refunded_amount += $totalRefund;
            $lockedOrder->save();

            // 4) Kembalikan credit pelanggan (lock customer di dalam transaksi yang sama).
            $this->creditLedgerService->credit(
                customer: $lockedOrder->customer,
                amount: $totalRefund,
                reference: $lockedOrder,
                notes: "Partial refund for {$lockedOrder->invoice_no}",
                userId: $userId,
            );

            $result = $lockedOrder->fresh(['customer', 'items.product', 'items.warehouse']);

            if ($scopedKey !== null) {
                IdempotencyKey::create([
                    'key' => $scopedKey,
                    'endpoint' => self::ENDPOINT,
                    'response_status' => 200,
                    'response_body' => ['order_id' => $result->id, 'refund_amount' => $totalRefund],
                    'created_at' => now(),
                ]);
            }

            return $result;
        });
    }
}
