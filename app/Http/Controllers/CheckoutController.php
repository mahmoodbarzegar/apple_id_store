<?php

namespace App\Http\Controllers;

use App\Exceptions\OutOfStockException;
use App\Http\Requests\StoreOrderRequest;
use App\Models\Order;
use App\Services\CheckoutService;
use App\Services\IdempotencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutController extends Controller
{
    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly IdempotencyService $idempotency,
    ) {
    }

    public function store(StoreOrderRequest $request): JsonResponse
    {
        $idempotencyKey = $request->header('Idempotency-Key');
        if (! $idempotencyKey) {
            return response()->json([
                'message' => 'The Idempotency-Key header is required.',
            ], 400);
        }

        $data = $request->validated();

        return $this->idempotency->handle(
            user: $request->user(),
            route: 'orders.store',
            key: $idempotencyKey,
            payload: $data,
            callback: function () use ($request, $data) {
                try {
                    $order = $this->checkout->checkout(
                        user: $request->user(),
                        productId: $data['product_id'],
                        quantity: $data['quantity'],
                    );

                    return response()->json([
                        'order' => [
                            'id' => $order->id,
                            'uuid' => $order->uuid,
                            'status' => $order->status,
                            'total_cents' => $order->total_cents,
                        ],
                    ], 201);
                } catch (OutOfStockException $e) {
                    return response()->json(['message' => $e->getMessage()], 409);
                }
            },
        );
    }
}
