<?php

namespace App\Services;

use App\Exceptions\AccountDeliveryException;
use App\Models\Order;

/**
 * Stands in for a real third-party API call (e.g. a vendor endpoint that
 * hands back Apple ID credentials). Simulates realistic network latency
 * and a ~30% transient failure rate, as required by the assignment.
 */
class AccountDeliveryService
{
    public function deliver(Order $order): string
    {
        // Artificial latency, 200-800ms, standing in for a real HTTP call.
        usleep(random_int(200_000, 800_000));

        if (random_int(1, 100) <= 30) {
            throw new AccountDeliveryException(
                "Upstream delivery provider timed out for order [{$order->uuid}]."
            );
        }

        // In a real integration this would be the credentials/reference
        // returned by the vendor. We just return an opaque reference.
        return 'acct_' . bin2hex(random_bytes(8));
    }
}
