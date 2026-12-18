<?php

namespace App\Http\Controllers\Api;

use App\Actions\Orders\CancelUnshippedItemsAction;
use App\Actions\Orders\ProcessPartialRefundAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Orders\CancelUnshippedItemsRequest;
use App\Http\Requests\Orders\PartialRefundRequest;
use App\Models\Order;
use DomainException;
use Illuminate\Http\JsonResponse;

class OrderController extends Controller
{
    public function index(): JsonResponse
    {
        $orders = Order::with('customer:id,name,credit_limit,credit_used')
            ->latest()
            ->get();

        return response()->json(['data' => $orders]);
    }

    public function show(Order $order): JsonResponse
    {
        $order->load([
            'customer:id,name,email,credit_limit,credit_used',
            'items.product:id,sku,name',
            'items.warehouse:id,code,name',
        ]);

        return response()->json(['data' => $order]);
    }

    public function refund(
        PartialRefundRequest $request,
        Order $order,
        ProcessPartialRefundAction $action
    ): JsonResponse {
        try {
            $updatedOrder = $action->execute(
                order: $order,
                items: $request->validated('items'),
                idempotencyKey: $request->validated('idempotency_key') ?? $request->header('Idempotency-Key'),
                userId: $request->user()?->id,
            );

            return response()->json([
                'message' => 'Partial refund berhasil diproses.',
                'data' => $updatedOrder,
            ]);
        } catch (DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 409);
        }
    }

    public function cancelUnshipped(
        CancelUnshippedItemsRequest $request,
        Order $order,
        CancelUnshippedItemsAction $action
    ): JsonResponse {
        try {
            $updatedOrder = $action->execute(
                order: $order,
                reason: $request->validated('reason'),
                userId: $request->user()?->id,
            );

            return response()->json([
                'message' => 'Sisa item yang belum dikirim berhasil dibatalkan.',
                'data' => $updatedOrder,
            ]);
        } catch (DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 409);
        }
    }
}
