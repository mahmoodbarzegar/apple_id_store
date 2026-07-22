<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IdempotencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_idempotency_key_is_rejected(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create(['stock' => 5]);

        $response = $this->actingAs($user)->postJson('/api/orders', [
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        $response->assertStatus(400);
    }

    public function test_repeating_the_same_key_and_body_does_not_duplicate_the_order(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create(['stock' => 5]);

        $payload = ['product_id' => $product->id, 'quantity' => 1];
        $headers = ['Idempotency-Key' => 'same-key'];

        $first = $this->actingAs($user)->withHeaders($headers)->postJson('/api/orders', $payload);
        $second = $this->actingAs($user)->withHeaders($headers)->postJson('/api/orders', $payload);

        $first->assertCreated();
        $second->assertCreated();

        // Same cached response replayed, not a second order.
        $this->assertSame(
            $first->json('order.uuid'),
            $second->json('order.uuid')
        );

        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(4, $product->fresh()->stock); // decremented only once
    }

    public function test_reusing_key_with_different_payload_is_rejected(): void
    {
        $user = User::factory()->create();
        $productA = Product::factory()->create(['stock' => 5]);
        $productB = Product::factory()->create(['stock' => 5]);

        $headers = ['Idempotency-Key' => 'same-key'];

        $this->actingAs($user)->withHeaders($headers)->postJson('/api/orders', [
            'product_id' => $productA->id,
            'quantity' => 1,
        ])->assertCreated();

        $second = $this->actingAs($user)->withHeaders($headers)->postJson('/api/orders', [
            'product_id' => $productB->id,
            'quantity' => 1,
        ]);

        $second->assertStatus(422);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_different_users_can_reuse_the_same_key_value(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $product = Product::factory()->create(['stock' => 5]);

        $payload = ['product_id' => $product->id, 'quantity' => 1];
        $headers = ['Idempotency-Key' => 'shared-literal-key'];

        $this->actingAs($userA)->withHeaders($headers)->postJson('/api/orders', $payload)->assertCreated();
        $this->actingAs($userB)->withHeaders($headers)->postJson('/api/orders', $payload)->assertCreated();

        $this->assertDatabaseCount('orders', 2);
        $this->assertSame(3, $product->fresh()->stock);
    }
}
