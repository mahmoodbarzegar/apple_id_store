<?php

namespace Tests\Feature;

use App\Exceptions\AccountDeliveryException;
use App\Jobs\DeliverAccountJob;
use App\Models\Order;
use App\Services\AccountDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class DeliverAccountJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_delivery_marks_order_delivered(): void
    {
        $order = Order::factory()->create(['status' => Order::STATUS_PAID]);

        $this->mock(AccountDeliveryService::class, function ($mock) {
            $mock->shouldReceive('deliver')->once()->andReturn('acct_test123');
        });

        (new DeliverAccountJob($order->id))->handle(app(AccountDeliveryService::class));

        $order->refresh();
        $this->assertSame(Order::STATUS_DELIVERED, $order->status);
        $this->assertSame('acct_test123', $order->delivered_payload);
    }

    public function test_job_marks_order_failed_after_exhausting_retries(): void
    {
        $order = Order::factory()->create(['status' => Order::STATUS_PAID]);

        $job = new DeliverAccountJob($order->id);

        // Simulate the queue worker having exhausted all `tries` attempts
        // and invoking the failed() callback, as Laravel does automatically.
        $job->failed(new AccountDeliveryException('upstream timed out'));

        $order->refresh();
        $this->assertSame(Order::STATUS_FAILED, $order->status);
        $this->assertSame('upstream timed out', $order->delivery_error);
    }

    public function test_backoff_schedule_is_exponential(): void
    {
        $job = new DeliverAccountJob(1);

        $this->assertSame([10, 30, 90], $job->backoff());
        $this->assertSame(4, $job->tries); // 1 initial + 3 retries
    }
}
