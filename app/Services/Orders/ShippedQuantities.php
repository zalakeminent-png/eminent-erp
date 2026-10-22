<?php

namespace App\Services\Orders;

use App\Models\Orders\Order;

/** Shipped quantity per order line, as OrderFlow's reports counted it. */
class ShippedQuantities
{
    /** @return array<string, float> line_key => shipped quantity */
    public static function forOrder(Order $order): array
    {
        if ($order->dispatch_summary) {
            return array_map('floatval', (array) ($order->dispatch_summary['items'] ?? []));
        }
        $items = $order->relationLoaded('items') ? $order->items : $order->items()->get();
        // Marked fully dispatched before dispatch records existed: everything shipped.
        if (in_array($order->status, ['Fully Dispatched', 'Completed'], true)) {
            return $items->mapWithKeys(fn ($i) => [$i->line_key => (float) $i->quantity])->all();
        }
        $out = [];
        foreach ($order->lots ?? [] as $lot) {
            if (in_array($lot['status'] ?? '', ['Dispatched', 'Fully Dispatched', 'Partially Dispatched'], true)) {
                foreach ($lot['items'] ?? [] as $li) {
                    $out[$li['itemId']] = ($out[$li['itemId']] ?? 0) + (float) ($li['quantity'] ?? 0);
                }
            }
        }

        return $out;
    }
}
