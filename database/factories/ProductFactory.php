<?php

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        return [
            'sku' => strtoupper($this->faker->unique()->bothify('APL-####')),
            'name' => 'Apple ID - ' . $this->faker->country(),
            'type' => 'apple_id',
            'price_cents' => $this->faker->numberBetween(500, 5000),
            'currency' => 'USD',
            'stock' => 10,
        ];
    }
}
