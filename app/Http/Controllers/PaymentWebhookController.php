<?php

namespace App\Http\Controllers;

use App\Jobs\DeliverAccountJob;
use App\Models\Order;
use App\Services\WebhookSignatureVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentWebhookController extends Controller
{
    public function __construct(private readonly WebhookSignatureVerifier $verifier)
    {
    }

    /**
     * Payment gateways typically sign the RAW request body, so signature
     * verification must happen against $request->getContent() and NOT
     * against re-encoded/parsed JSON (whitespace or key order differences
     * would break the signature).
     */
    public function handle(Request $request): JsonResponse
    {
        $signature = $request->header('X-Signature');

        if (! $this->verifier->isValid($request->getContent(), $signature)) {
            Log::warning('Rejected payment webhook: invalid HMAC signature.', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $payload = $request->validate([
            'event' => ['required', 'string'],
            'order_uuid' => ['required', 'string'],
        ]);

        if ($payload['event'] !== 'payment.succeeded') {
            // Acknowledge other event types so the gateway doesn't retry
            // forever, but there's nothing else to do with them here.
            return response()->json(['message' => 'Event ignored.'], 200);
        }

        $order = Order::where('uuid', $payload['order_uuid'])->first();

        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        // Idempotent against webhook re-delivery: gateways commonly send
        // the same event more than once, so only act the first time.
        if ($order->status === Order::STATUS_PENDING_PAYMENT) {
            $order->update([
                'status' => Order::STATUS_PAID,
                'paid_at' => now(),
            ]);

            DeliverAccountJob::dispatch($order->id);
        }

        return response()->json(['message' => 'Webhook processed.'], 200);
    }
}
