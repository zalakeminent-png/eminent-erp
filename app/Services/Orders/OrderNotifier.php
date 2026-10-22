<?php

namespace App\Services\Orders;

use App\Models\Orders\Order;
use App\Models\Orders\OrderNotification;
use App\Models\User;
use Throwable;

/**
 * Notifications for order activity (ported from OrderFlow). A notification
 * goes to the other side of the person who acted: office actions (users who
 * can update orders) notify the factory of the order, factory actions notify
 * the office. Never addressed to the actor. Failing to notify never fails
 * the action itself.
 *
 * Targets are order tabs: items, packing, dispatches, materials, comments, documents.
 */
class OrderNotifier
{
    public static function send(Order $order, ?User $actor, string $type, string $text, ?string $target = null, string $priority = 'medium', bool $officeOnly = false): void
    {
        if (! $actor) {
            return;
        }
        $fromOffice = $actor->can('orders.update');
        if ($fromOffice && $officeOnly) {
            return; // office information, not shared with the factory
        }
        $name = $actor->full_name;
        $message = str_contains($text, ':order') ? "{$name} ".str_replace(':order', $order->order_no, $text) : "{$name} {$text} on order {$order->order_no}";
        try {
            OrderNotification::create([
                'company_id' => $order->company_id, 'order_id' => $order->id, 'factory_id' => $order->factory_id,
                'audience' => $fromOffice ? OrderNotification::FACTORY : OrderNotification::OFFICE,
                'type' => $type, 'priority' => $priority, 'message' => mb_substr($message, 0, 500), 'target' => $target, 'actor_id' => $actor->id,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
