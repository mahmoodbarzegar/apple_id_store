<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

class OrderPolicy
{
    /**
     * Runs before every other method on this policy. Admins can do
     * anything with any order, so individual ability checks below only
     * need to handle the "regular customer" case.
     */
    public function before(User $user, string $ability): ?bool
    {
        return $user->is_admin ? true : null;
    }

    public function view(User $user, Order $order): bool
    {
        return $user->id === $order->user_id;
    }

    public function cancel(User $user, Order $order): bool
    {
        // Customers may only cancel their own orders, and only before
        // payment has been captured.
        return $user->id === $order->user_id
            && $order->status === Order::STATUS_PENDING_PAYMENT;
    }

    public function refund(User $user, Order $order): bool
    {
        // Only admins can refund - the `before()` hook already grants
        // that, so a regular customer always falls through to false here.
        return false;
    }
}
