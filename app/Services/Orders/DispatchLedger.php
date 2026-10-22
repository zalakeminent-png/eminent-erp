<?php

namespace App\Services\Orders;

use App\Models\Orders\Dispatch;
use App\Models\Orders\DispatchItem;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use Illuminate\Validation\ValidationException;

/**
 * Quantities that can be dispatched for an order, and the order's dispatch
 * state derived from shipped (approved or delivered) dispatches. The order
 * status, lot statuses, lot shipped dates and dispatch_summary are written
 * only here (ported from OrderFlow).
 *
 * A "line" is one order item, from one lot when the order has lots, keyed
 * "<lot key>|<line key>" (lot key empty when the order has no lots).
 */
class DispatchLedger
{
    public const PARTIAL = 'Partially Dispatched';

    public const FULL = 'Fully Dispatched';

    private const EPSILON = 0.0005;

    public static function key(?string $lotKey, string $lineKey): string
    {
        return ($lotKey ?? '').'|'.$lineKey;
    }

    /** @return array<string, array{order_item_id: int, line_key: string, lot_key: ?string, lot_number: ?int, product_code: string, description: ?string, unit: ?string, planned: float}> */
    public static function eligibleLines(Order $order): array
    {
        $items = $order->items()->get()->keyBy('line_key');
        $lines = [];
        if ($lots = $order->lots ?? []) {
            foreach ($lots as $lot) {
                foreach ($lot['items'] ?? [] as $li) {
                    $item = $items->get($li['itemId'] ?? null);
                    $planned = (float) ($li['quantity'] ?? 0);
                    if ($item && $planned > 0) {
                        $lines[self::key($lot['id'], $item->line_key)] = self::line($item, $planned, $lot['id'], (int) ($lot['lotNumber'] ?? 0));
                    }
                }
            }
        } else {
            foreach ($items as $item) {
                if ((float) $item->quantity > 0) {
                    $lines[self::key(null, $item->line_key)] = self::line($item, (float) $item->quantity, null, null);
                }
            }
        }

        return $lines;
    }

    private static function line(OrderItem $item, float $planned, ?string $lotKey, ?int $lotNumber): array
    {
        return ['order_item_id' => $item->id, 'line_key' => $item->line_key, 'lot_key' => $lotKey, 'lot_number' => $lotNumber,
            'product_code' => $item->product_code, 'description' => $item->description, 'unit' => $item->unit, 'planned' => $planned];
    }

    /** @return array<string, float> quantity per line in dispatches with these statuses */
    public static function quantities(Order $order, array $statuses, ?int $exceptDispatchId = null): array
    {
        $rows = DispatchItem::query()->join('dispatches', 'dispatches.id', '=', 'dispatch_items.dispatch_id')
            ->where('dispatches.order_id', $order->id)->whereIn('dispatches.status', $statuses)
            ->when($exceptDispatchId, fn ($q) => $q->where('dispatches.id', '!=', $exceptDispatchId))
            ->get(['dispatch_items.lot_key', 'dispatch_items.line_key', 'dispatch_items.quantity']);
        $out = [];
        foreach ($rows as $row) {
            $k = self::key($row->lot_key, $row->line_key);
            $out[$k] = ($out[$k] ?? 0) + (float) $row->quantity;
        }

        return $out;
    }

    /**
     * Lines with planned, shipped, pending and remaining quantities, for the submit form.
     *
     * @return list<array<string, mixed>>
     */
    public static function overview(Order $order): array
    {
        $shipped = self::quantities($order, Dispatch::SHIPPED);
        $pending = self::quantities($order, [Dispatch::PENDING]);

        return array_values(array_map(function (array $line, string $key) use ($shipped, $pending) {
            $s = $shipped[$key] ?? 0;
            $p = $pending[$key] ?? 0;

            return $line + ['key' => $key, 'shipped' => round($s, 3), 'pending' => round($p, 3), 'remaining' => round(max(0, $line['planned'] - $s - $p), 3)];
        }, $lines = self::eligibleLines($order), array_keys($lines)));
    }

    /**
     * Checks submitted lines against what is still available and returns them with item details.
     *
     * @param  list<array{line_key: string, lot_key?: ?string, quantity: float|string}>  $lines
     * @param  array<string, float>  $taken  quantities already claimed by other dispatches
     */
    public static function validateLines(Order $order, array $lines, string $kind, array $taken): array
    {
        $eligible = self::eligibleLines($order);
        $ordered = $order->items()->pluck('quantity', 'line_key')->map(fn ($q) => (float) $q);
        $errors = [];
        $result = [];

        foreach ($lines as $i => $line) {
            $key = self::key($line['lot_key'] ?? null, $line['line_key']);
            $qty = round((float) $line['quantity'], 3);
            $info = $eligible[$key] ?? null;
            if (! $info) {
                $errors["lines.{$i}"] = 'This item or lot is not part of the order.';

                continue;
            }
            if (isset($result[$key])) {
                $errors["lines.{$i}"] = "{$info['product_code']} is listed twice for the same lot.";

                continue;
            }
            $remaining = max(0, $info['planned'] - ($taken[$key] ?? 0));
            if ($qty > $remaining + self::EPSILON) {
                $where = $info['lot_number'] ? " in Lot {$info['lot_number']}" : '';
                $errors["lines.{$i}.quantity"] = 'Only '.Dispatch::formatQty($remaining)." {$info['unit']} of {$info['product_code']}{$where} remain to be dispatched.";

                continue;
            }
            $result[$key] = $info + ['quantity' => $qty];
        }

        // A lot plan could add up to more than was ordered; never ship more than the order.
        if (! $errors) {
            $takenPerLine = [];
            foreach ($taken as $k => $q) {
                $lineKey = explode('|', $k, 2)[1];
                $takenPerLine[$lineKey] = ($takenPerLine[$lineKey] ?? 0) + $q;
            }
            foreach (collect($result)->groupBy('line_key') as $lineKey => $group) {
                if ($group->sum('quantity') + ($takenPerLine[$lineKey] ?? 0) > ($ordered[$lineKey] ?? 0) + self::EPSILON) {
                    $errors['lines'] = "{$group->first()['product_code']}: the total dispatched would exceed the ordered quantity of ".Dispatch::formatQty($ordered[$lineKey] ?? 0).'.';
                }
            }
        }

        if (! $errors && $kind === 'full') {
            foreach ($eligible as $key => $info) {
                $remaining = $info['planned'] - ($taken[$key] ?? 0);
                if ($remaining > self::EPSILON && abs(($result[$key]['quantity'] ?? 0) - $remaining) > self::EPSILON) {
                    $errors['kind'] = 'A Full Order Dispatched submission must include every remaining quantity. Choose Partially Dispatched to send only some of it.';

                    break;
                }
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return array_values($result);
    }

    /** Recalculates the order's dispatch state from its shipped dispatches and saves it. */
    public static function apply(Order $order): void
    {
        $items = [];
        $lotsDone = [];
        foreach (self::quantities($order, Dispatch::SHIPPED) as $key => $qty) {
            [$lotKey, $lineKey] = explode('|', $key, 2);
            $items[$lineKey] = round(($items[$lineKey] ?? 0) + $qty, 3);
            if ($lotKey !== '') {
                $lotsDone[$lotKey][$lineKey] = round($qty, 3);
            }
        }
        $shipped = Dispatch::query()->where('order_id', $order->id)->whereIn('status', Dispatch::SHIPPED)->with('items')->get();

        $lots = array_map(function (array $lot) use ($lotsDone, $shipped) {
            $done = $lotsDone[$lot['id']] ?? [];
            if (! $done) {
                return $lot; // nothing shipped from this lot through dispatches (may be imported history)
            }
            $complete = collect($lot['items'] ?? [])->every(fn ($li) => ($done[$li['itemId']] ?? 0) + self::EPSILON >= (float) ($li['quantity'] ?? 0));
            $lot['status'] = $complete ? 'Dispatched' : self::PARTIAL;
            $dates = $shipped->filter(fn (Dispatch $d) => $d->items->contains('lot_key', $lot['id']))->pluck('approved_dispatch_date')->filter();
            if ($dates->isNotEmpty()) {
                $lot['actualDispatchDate'] = $dates->max()->format('Y-m-d');
            }

            return $lot;
        }, $order->lots ?? []);

        $ordered = $order->items()->get()->filter(fn (OrderItem $i) => (float) $i->quantity > 0);
        $allShipped = $ordered->isNotEmpty() && $ordered->every(fn (OrderItem $i) => ($items[$i->line_key] ?? 0) + self::EPSILON >= (float) $i->quantity);
        $anyShipped = array_sum($items) > 0;

        $order->dispatch_summary = ['items' => (object) $items, 'lots' => (object) $lotsDone];
        $order->lots = $lots;
        if ($allShipped) {
            $order->status = self::FULL;
        } elseif ($anyShipped) {
            $order->status = self::PARTIAL;
        }

        // Keep the order's summary dispatch fields in step with the latest real shipment.
        $real = $shipped->where('is_legacy', false);
        if ($latest = $real->sortBy(fn (Dispatch $d) => [$d->approved_dispatch_date?->format('Y-m-d'), $d->approved_at?->timestamp])->last()) {
            $order->dispatch_date = $latest->approved_dispatch_date;
            $order->lr_no = $latest->lr_number;
        }
        $invoices = $real->where('document_type', 'tax_invoice')->pluck('document_number')->filter();
        if ($invoices->isNotEmpty()) {
            $order->invoice_nos = collect($order->invoice_nos ?? [])->merge($invoices)->unique()->values()->all();
        }
        $order->save();
    }
}
