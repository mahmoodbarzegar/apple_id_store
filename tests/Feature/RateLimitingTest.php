<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RateLimitingTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_is_rate_limited_per_user(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create(['stock' => 100]);

        // Limiter allows 10/minute (see AppServiceProvider::boot).
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($user)
                ->withHeader('Idempotency-Key', "key-{$i}")
                ->postJson('/api/orders', ['product_id' => $product->id, 'quantity' => 1])
                ->assertCreated();
        }

        // The 11th request in the same window should be throttled.
        $response = $this->actingAs($user)
            ->withHeader('Idempotency-Key', 'key-11')
            ->postJson('/api/orders', ['product_id' => $product->id, 'quantity' => 1]);

        $response->assertStatus(429);
    }

    public function test_rate_limit_is_scoped_per_user_not_global(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $product = Product::factory()->create(['stock' => 100]);

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($userA)
                ->withHeader('Idempotency-Key', "a-key-{$i}")
                ->postJson('/api/orders', ['product_id' => $product->id, 'quantity' => 1])
                ->assertCreated();
        }

        // User A is now throttled, but User B should be unaffected.
        $this->actingAs($userB)
            ->withHeader('Idempotency-Key', 'b-key-1')
            ->postJson('/api/orders', ['product_id' => $product->id, 'quantity' => 1])
            ->assertCreated();
    }
}
