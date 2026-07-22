<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'user_id' => User::factory(),
            'product_id' => Product::factory(),
            'quantity' => 1,
            'total_cents' => 1000,
            'status' => Order::STATUS_PENDING_PAYMENT,
        ];
    }
}
