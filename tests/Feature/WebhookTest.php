<?php

namespace Tests\Feature;

use App\Jobs\DeliverAccountJob;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private function sign(string $body): string
    {
        return hash_hmac('sha256', $body, config('services.payment_webhook.secret'));
    }

    public function test_invalid_signature_is_rejected_with_401(): void
    {
        $order = Order::factory()->create(['status' => Order::STATUS_PENDING_PAYMENT]);
        $body = json_encode(['event' => 'payment.succeeded', 'order_uuid' => $order->uuid]);

        $response = $this->call('POST', '/api/webhooks/payment', [], [], [], [
            'HTTP_X-Signature' => 'not-a-real-signature',
            'CONTENT_TYPE' => 'application/json',
        ], $body);

        $response->assertStatus(401);
    }

    public function test_missing_signature_is_rejected_with_401(): void
    {
        $order = Order::factory()->create();
        $body = json_encode(['event' => 'payment.succeeded', 'order_uuid' => $order->uuid]);

        $response = $this->postJson('/api/webhooks/payment', json_decode($body, true));

        $response->assertStatus(401);
    }

    public function test_valid_signature_marks_order_paid_and_queues_delivery(): void
    {
        Queue::fake();

        $order = Order::factory()->create(['status' => Order::STATUS_PENDING_PAYMENT]);
        $body = json_encode(['event' => 'payment.succeeded', 'order_uuid' => $order->uuid]);

        $response = $this->call('POST', '/api/webhooks/payment', [], [], [], [
            'HTTP_X-Signature' => $this->sign($body),
            'CONTENT_TYPE' => 'application/json',
        ], $body);

        $response->assertOk();
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);

        Queue::assertPushed(DeliverAccountJob::class, fn ($job) => $job->orderId === $order->id);
    }

    public function test_duplicate_webhook_delivery_does_not_double_process(): void
    {
        Queue::fake();

        $order = Order::factory()->create(['status' => Order::STATUS_PENDING_PAYMENT]);
        $body = json_encode(['event' => 'payment.succeeded', 'order_uuid' => $order->uuid]);
        $signature = $this->sign($body);

        $this->call('POST', '/api/webhooks/payment', [], [], [], [
            'HTTP_X-Signature' => $signature, 'CONTENT_TYPE' => 'application/json',
        ], $body)->assertOk();

        $this->call('POST', '/api/webhooks/payment', [], [], [], [
            'HTTP_X-Signature' => $signature, 'CONTENT_TYPE' => 'application/json',
        ], $body)->assertOk();

        Queue::assertPushed(DeliverAccountJob::class, 1);
    }
}
