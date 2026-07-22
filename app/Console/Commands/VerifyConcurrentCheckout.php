<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Utils;
use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Fires N real, simultaneous HTTP requests (via Guzzle's async pool -
 * actual concurrent sockets, not a for-loop) against a *running* instance
 * of this app to prove oversell prevention end-to-end, including the
 * HTTP/PHP-FPM layer, not just the service class in isolation.
 *
 * Usage:
 *   php artisan serve &
 *   php artisan app:verify-concurrent-checkout --requests=20 --stock=1
 *
 * Requires DB_CONNECTION=mysql (or pgsql). Run against sqlite and you'll
 * see requests serialize on the whole-database lock instead of the
 * per-row lock - which is exactly the difference this command is meant
 * to demonstrate.
 */
class VerifyConcurrentCheckout extends Command
{
    protected $signature = 'app:verify-concurrent-checkout
        {--requests=20 : number of simultaneous checkout requests to fire}
        {--stock=1 : starting stock for the test product}
        {--base-url=http://127.0.0.1:8000 : base URL of the running app}';

    protected $description = 'Fire real concurrent HTTP requests at /api/orders to verify oversell prevention';

    public function handle(): int
    {
        $requestCount = (int) $this->option('requests');
        $stock = (int) $this->option('stock');
        $baseUrl = rtrim((string) $this->option('base-url'), '/');

        $product = Product::create([
            'sku' => 'VERIFY-' . uniqid(),
            'name' => 'Concurrency test product',
            'type' => 'apple_id',
            'price_cents' => 1000,
            'stock' => $stock,
        ]);

        $client = new Client(['base_uri' => $baseUrl, 'http_errors' => false]);
        $promises = [];

        for ($i = 0; $i < $requestCount; $i++) {
            $user = User::factory()->create();
            $token = $user->createToken('verify')->plainTextToken;

            $promises[] = $client->postAsync('/api/orders', [
                'headers' => [
                    'Authorization' => "Bearer {$token}",
                    'Idempotency-Key' => 'verify-' . $i,
                    'Accept' => 'application/json',
                ],
                'json' => [
                    'product_id' => $product->id,
                    'quantity' => 1,
                ],
            ]);
        }

        $responses = Utils::settle($promises)->wait();

        $created = 0;
        $rejected = 0;

        foreach ($responses as $result) {
            $status = $result['value']?->getStatusCode();
            if ($status === 201) {
                $created++;
            } else {
                $rejected++;
            }
        }

        $finalStock = $product->fresh()->stock;

        $this->info("Requests fired: {$requestCount}, starting stock: {$stock}");
        $this->info("Orders created: {$created}, rejected: {$rejected}, final stock: {$finalStock}");

        if ($created === $stock && $finalStock === 0) {
            $this->info('PASS: exactly the available stock was sold, no oversell.');

            return self::SUCCESS;
        }

        $this->error('FAIL: oversell detected or stock accounting is wrong.');

        return self::FAILURE;
    }
}
