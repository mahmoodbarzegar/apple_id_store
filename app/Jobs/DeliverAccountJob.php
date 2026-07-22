<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\AccountDeliveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class DeliverAccountJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * 1 initial attempt + 3 retries = 4 total tries, matching
     * "retry up to three times" from the assignment.
     */
    public int $tries = 4;

    public function __construct(public readonly int $orderId)
    {
    }

    /**
     * Exponential backoff between attempts: 10s, 30s, 90s.
     * Returning an array lets Laravel use a different delay per attempt
     * instead of a single fixed delay.
     */
    public function backoff(): array
    {
        return [10, 30, 90];
    }

    public function handle(AccountDeliveryService $delivery): void
    {
        $order = Order::find($this->orderId);

        $deliverableStatuses = [Order::STATUS_PAID, Order::STATUS_DELIVERING];

        if (! $order || ! in_array($order->status, $deliverableStatuses, true)) {
            // Order was cancelled/refunded, or already delivered by a
            // previous (now-stale) attempt. Nothing to do.
            return;
        }

        $order->update(['status' => Order::STATUS_DELIVERING]);
        $order->increment('delivery_attempts');

        $accountReference = $delivery->deliver($order);

        $order->update([
            'status' => Order::STATUS_DELIVERED,
            'delivered_payload' => $accountReference,
            'delivery_error' => null,
        ]);
    }

    /**
     * Called once after all `tries` attempts (including retries with
     * backoff) have been exhausted.
     */
    public function failed(Throwable $exception): void
    {
        $order = Order::find($this->orderId);

        if (! $order) {
            return;
        }

        $order->update([
            'status' => Order::STATUS_FAILED,
            'delivery_error' => $exception->getMessage(),
        ]);

        Log::error('Account delivery permanently failed.', [
            'order_id' => $this->orderId,
            'error' => $exception->getMessage(),
        ]);

        // In production: notify customer support / trigger a refund flow.
    }
}
