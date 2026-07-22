<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_view_their_own_order(): void
    {
        $this->withExceptionHandling();
        $user = User::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id]);

        $this->actingAs($user)
            ->getJson("/api/orders/{$order->id}")
            ->assertOk();
    }

    public function test_customer_cannot_view_another_customers_order(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $order = Order::factory()->create(['user_id' => $owner->id]);

        $this->actingAs($intruder)
            ->getJson("/api/orders/{$order->id}")
            ->assertForbidden();
    }

    public function test_admin_can_view_any_order(): void
    {
        $admin = User::factory()->admin()->create();
        $order = Order::factory()->create();

        $this->actingAs($admin)
            ->getJson("/api/orders/{$order->id}")
            ->assertOk();
    }

    public function test_customer_cannot_refund_their_own_order(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'status' => Order::STATUS_PAID,
        ]);

        $this->actingAs($user)
            ->postJson("/api/orders/{$order->id}/refund")
            ->assertForbidden();
    }

    public function test_admin_can_refund_any_order(): void
    {
        $admin = User::factory()->admin()->create();
        $order = Order::factory()->create(['status' => Order::STATUS_PAID]);

        $this->actingAs($admin)
            ->postJson("/api/orders/{$order->id}/refund")
            ->assertOk();

        $this->assertSame(Order::STATUS_REFUNDED, $order->fresh()->status);
    }

    public function test_customer_can_cancel_own_unpaid_order_but_not_after_payment(): void
    {
        $user = User::factory()->create();
        $unpaid = Order::factory()->create([
            'user_id' => $user->id,
            'status' => Order::STATUS_PENDING_PAYMENT,
        ]);
        $paid = Order::factory()->create([
            'user_id' => $user->id,
            'status' => Order::STATUS_PAID,
        ]);

        $this->actingAs($user)->postJson("/api/orders/{$unpaid->id}/cancel")->assertOk();
        $this->actingAs($user)->postJson("/api/orders/{$paid->id}/cancel")->assertForbidden();
    }
}
