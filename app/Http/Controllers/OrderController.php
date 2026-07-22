<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class OrderController extends Controller
{
    public function show(Request $request, Order $order): JsonResponse
    {
        $this->authorize('view', $order);

        return response()->json(['order' => $order]);
    }

    public function cancel(Request $request, Order $order): JsonResponse
    {
        $this->authorize('cancel', $order);

        $order->update([
            'status' => Order::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ]);

        // Restock, since payment was never captured.
        $order->product()->increment('stock', $order->quantity);

        Cache::forget("products:item:{$order->product_id}");
        Cache::forget('products:list');

        return response()->json(['order' => $order]);
    }

    public function refund(Request $request, Order $order): JsonResponse
    {
        $this->authorize('refund', $order);

        $order->update([
            'status' => Order::STATUS_REFUNDED,
            'refunded_at' => now(),
        ]);

        return response()->json(['order' => $order]);
    }
}
