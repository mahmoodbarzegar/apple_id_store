<?php

namespace App\Services;

use App\Exceptions\OutOfStockException;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CheckoutService
{
    /**
     * Create an order while guaranteeing we never sell more units than
     * are in stock, even when many requests hit this method at the same
     * instant for the same product.
     *
     * Strategy: PESSIMISTIC LOCKING (`SELECT ... FOR UPDATE`).
     *
     * Why pessimistic and not optimistic here:
     *   - Contention on a single hot row (the last unit of a popular
     *     product) is expected to be HIGH under a flash-sale-style load.
     *   - Under high contention, optimistic locking (version column +
     *     retry-on-conflict) wastes work: most competing transactions
     *     would fail their CAS check and have to retry, multiplying DB
     *     round trips exactly when the DB is busiest.
     *   - Pessimistic locking simply serializes access to that one row:
     *     every other transaction trying to touch the same product row
     *     just waits at the DB level for a few milliseconds until the
     *     lock is released, then reads the up-to-date stock. No retry
     *     loop needed in application code, and the row lock is scoped
     *     to a single product, so orders for OTHER products are not
     *     blocked at all.
     *
     * This requires a transactional storage engine with real row locks
     * (MySQL/InnoDB, PostgreSQL). SQLite does not support row-level
     * locking; it upgrades to a full database lock, which is fine for
     * functional tests but does not exercise true per-row concurrency
     * (documented further in README.md).
     */
    public function checkout(User $user, int $productId, int $quantity = 1): Order
    {
        return DB::transaction(function () use ($user, $productId, $quantity) {
            /** @var Product $product */
            $product = Product::query()
                ->where('id', $productId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($product->stock < $quantity) {
                throw new OutOfStockException("Product [{$product->sku}] has insufficient stock.");
            }

            $product->decrement('stock', $quantity);

            Cache::forget("products:item:{$product->id}");
            Cache::forget('products:list');

            return Order::create([
                'uuid' => (string) Str::uuid(),
                'user_id' => $user->id,
                'product_id' => $product->id,
                'quantity' => $quantity,
                'total_cents' => $product->price_cents * $quantity,
                'status' => Order::STATUS_PENDING_PAYMENT,
            ]);
        }, attempts: 3); // retry automatically on deadlock, per Laravel's DB::transaction
    }
}
