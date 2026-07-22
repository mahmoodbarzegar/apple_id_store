<?php

namespace App\Http\Controllers;

use App\Exceptions\OutOfStockException;
use App\Http\Requests\StoreOrderRequest;
use App\Models\Order;
use App\Services\CheckoutService;
use App\Services\IdempotencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    private const TTL_SECONDS = 60;

    public function index(): JsonResponse
    {
        $products = Cache::remember(
            'products:list',
            self::TTL_SECONDS,
            fn () => Product::query()->orderBy('name')->get(),
        );

        return response()->json(['products' => $products]);
    }

    public function show(Product $product): JsonResponse
    {
        $cached = Cache::remember(
            "products:item:{$product->id}",
            self::TTL_SECONDS,
            fn () => Product::findOrFail($product->id),
        );

        return response()->json(['product' => $cached]);
    }
}
