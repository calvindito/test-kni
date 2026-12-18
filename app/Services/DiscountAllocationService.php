<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;

class DiscountAllocationService
{
    /**
     * Bagi diskon global order ke setiap item secara proporsional terhadap
     * nilai bruto item (largest remainder), sehingga total alokasi selalu
     * sama persis dengan discount_amount order.
     *
     * Jika item sudah memiliki allocated_discount yang tersimpan, nilai itu
     * dipakai apa adanya.
     *
     * @return array<int, int> order_item_id => allocated discount
     */
    public function allocate(Order $order): array
    {
        $items = $order->relationLoaded('items') ? $order->items : $order->items()->get();
        $items = $items->sortBy('id')->values();

        if ($items->sum('allocated_discount') > 0) {
            return $items->mapWithKeys(fn (OrderItem $i) => [$i->id => (int) $i->allocated_discount])->all();
        }

        $discount = (int) $order->discount_amount;
        $grossTotal = (int) $items->sum(fn (OrderItem $i) => $i->unit_price * $i->qty_ordered);

        if ($discount <= 0 || $grossTotal <= 0) {
            return $items->mapWithKeys(fn (OrderItem $i) => [$i->id => 0])->all();
        }

        $allocations = [];
        $remainders = [];

        foreach ($items as $item) {
            $numerator = $discount * $item->unit_price * $item->qty_ordered;
            $allocations[$item->id] = intdiv($numerator, $grossTotal);
            $remainders[$item->id] = $numerator % $grossTotal;
        }

        $leftover = $discount - array_sum($allocations);
        arsort($remainders); // stabil: id lebih kecil menang saat seri

        foreach (array_keys($remainders) as $id) {
            if ($leftover-- <= 0) {
                break;
            }
            $allocations[$id]++;
        }

        return $allocations;
    }

    /**
     * Hitung nominal refund untuk item tertentu.
     *
     * Diskon dihitung secara kumulatif (berdasarkan qty_refunded SEBELUM refund
     * ini), sehingga akumulasi beberapa partial refund tidak pernah selisih
     * pembulatan: saat seluruh qty sudah direfund, total diskon yang dipotong
     * tepat sama dengan diskon yang dialokasikan ke item.
     *
     * Wajib dipanggil sebelum qty_refunded item diperbarui.
     */
    public function calculateItemRefundAmount(Order $order, OrderItem $item, int $refundQty): int
    {
        return $this->calculateNetAmount($order, $item, $refundQty);
    }

    /**
     * Hitung nilai bersih (setelah diskon proporsional) untuk unit yang
     * dibatalkan sebelum dikirim. Wajib dipanggil sebelum qty_cancelled diperbarui.
     */
    public function calculateItemCancelAmount(Order $order, OrderItem $item, int $cancelQty): int
    {
        return $this->calculateNetAmount($order, $item, $cancelQty);
    }

    /**
     * Unit yang direfund dan dibatalkan saling lepas, sehingga keduanya memakai
     * satu penghitung kumulatif (qty_refunded + qty_cancelled). Total diskon yang
     * "dikembalikan" dari semua refund + cancel tidak pernah melebihi alokasi item.
     */
    private function calculateNetAmount(Order $order, OrderItem $item, int $qty): int
    {
        $qtyOrdered = (int) $item->qty_ordered;

        if ($qty <= 0 || $qtyOrdered <= 0) {
            return 0;
        }

        $allocated = $this->allocate($order)[$item->id] ?? (int) $item->allocated_discount;
        $consumed = (int) $item->qty_refunded + (int) $item->qty_cancelled;

        $discountBefore = $this->cumulativeDiscount($allocated, $consumed, $qtyOrdered);
        $discountAfter = $this->cumulativeDiscount($allocated, $consumed + $qty, $qtyOrdered);

        return max(0, $item->unit_price * $qty - ($discountAfter - $discountBefore));
    }

    /**
     * Diskon kumulatif untuk $qty unit pertama (aritmatika integer, tanpa float).
     */
    private function cumulativeDiscount(int $allocated, int $qty, int $qtyOrdered): int
    {
        if ($qty >= $qtyOrdered) {
            return $allocated;
        }

        return intdiv($allocated * $qty, $qtyOrdered);
    }
}
