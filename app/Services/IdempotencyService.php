<?php

namespace App\Services;

use App\Models\IdempotencyKey;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class IdempotencyService
{
    /**
     * Run $callback exactly once per (user, route, idempotency key).
     *
     * On a repeated request with the same key + same body, we return the
     * ORIGINAL response without re-running $callback (so no duplicate
     * order is created).
     *
     * If the same key is reused with a DIFFERENT body, that's a client
     * error (422) - reusing a key for a different request defeats the
     * purpose of idempotency and we'd rather fail loudly than silently
     * return a mismatched cached response.
     *
     * If a second request with the same key arrives WHILE the first one
     * is still being processed (a true race between two identical
     * retries), it is rejected with 409 so the client retries shortly
     * after, rather than the two requests both running $callback.
     */
    public function handle(User $user, string $route, string $key, array $payload, callable $callback): JsonResponse
    {
        $requestHash = hash('sha256', json_encode($payload));

        // Row lock on the idempotency key row (or its absence) makes the
        // "insert-if-missing" check atomic across concurrent duplicate
        // requests.
        return DB::transaction(function () use ($user, $route, $key, $requestHash, $callback) {
            $existing = IdempotencyKey::query()
                ->where('user_id', $user->id)
                ->where('route', $route)
                ->where('key', $key)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if ($existing->request_hash !== $requestHash) {
                    return response()->json([
                        'message' => 'Idempotency-Key was already used with a different request payload.',
                    ], 422);
                }

                if ($existing->state === 'processing') {
                    return response()->json([
                        'message' => 'A request with this Idempotency-Key is already being processed.',
                    ], 409);
                }

                return response()->json(
                    json_decode($existing->response_body, true),
                    $existing->response_status
                );
            }

            $record = IdempotencyKey::create([
                'key' => $key,
                'user_id' => $user->id,
                'route' => $route,
                'request_hash' => $requestHash,
                'state' => 'processing',
            ]);

            // Run the actual business logic (e.g. checkout) inside the
            // same transaction as the lock, then persist its response so
            // future duplicates can be replayed verbatim.
            $response = $callback();

            $record->update([
                'response_status' => $response->getStatusCode(),
                'response_body' => $response->getContent(),
                'state' => 'completed',
            ]);

            return $response;
        });
    }
}
