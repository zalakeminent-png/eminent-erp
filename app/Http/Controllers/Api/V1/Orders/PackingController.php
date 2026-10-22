<?php

namespace App\Http\Controllers\Api\V1\Orders;

use App\Http\Controllers\Controller;
use App\Models\Orders\Order;
use App\Services\ActivityLogger;
use App\Services\Orders\OrderNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Packing lists (box-wise, optionally on pallets) for an order or one of its
 * lots, export packing list details, and the Bill To / Ship To printed on them.
 * The JSON keeps OrderFlow's shape so the ported PDF code reads it unchanged.
 */
class PackingController extends Controller
{
    use Concerns\OrderAccess;

    private const EPSILON = 0.0005;

    public function __construct(private readonly ActivityLogger $activity) {}

    public function savePackingList(Request $request, Order $order): JsonResponse
    {
        $this->ensureCompany($order);
        $data = $request->validate([
            'lot_id' => ['nullable', 'string', 'max:100'],
            'boxes' => ['required', 'array', 'min:1', 'max:2000'],
            'boxes.*.id' => ['required', 'string', 'max:100'],
            'boxes.*.length' => ['required', 'numeric', 'gt:0'],
            'boxes.*.breadth' => ['required', 'numeric', 'gt:0'],
            'boxes.*.height' => ['required', 'numeric', 'gt:0'],
            'boxes.*.contents' => ['required', 'array', 'min:1', 'max:100'],
            'boxes.*.contents.*.itemId' => ['required', 'string', 'max:120'],
            'boxes.*.contents.*.quantity' => ['required', 'numeric', 'gt:0'],
            'boxes.*.contents.*.netWeight' => ['required', 'numeric', 'gt:0'],
            'boxes.*.contents.*.grossWeight' => ['required', 'numeric', 'gt:0', 'gte:boxes.*.contents.*.netWeight'],
            'use_pallets' => ['required', 'boolean'],
            'pallets' => ['present', 'array', 'max:500'],
            'pallets.*.id' => ['required', 'string', 'max:100'],
            'pallets.*.length' => ['required', 'numeric', 'gte:0'],
            'pallets.*.breadth' => ['required', 'numeric', 'gte:0'],
            'pallets.*.height' => ['required', 'numeric', 'gte:0'],
            'pallets.*.emptyWeight' => ['required', 'numeric', 'gte:0'],
            'pallets.*.boxIds' => ['present', 'array'],
        ], [
            'boxes.required' => 'Add at least one box before saving.',
            'boxes.*.contents.required' => 'Every box needs at least one product.',
            'boxes.*.contents.*.grossWeight.gte' => 'Gross weight cannot be less than net weight.',
        ]);

        $result = DB::transaction(function () use ($order, $data) {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $lots = $order->lots ?? [];
            $lotIndex = null;
            if (! empty($data['lot_id'])) {
                $lotIndex = collect($lots)->search(fn ($l) => ($l['id'] ?? null) === $data['lot_id']);
                abort_if($lotIndex === false, 404, 'Lot not found on this order.');
            }
            $rows = $this->packableRows($order, $lotIndex === null ? null : $lots[$lotIndex]);
            $boxes = $this->buildBoxes($data['boxes'], $rows);
            $pallets = $data['use_pallets'] ? $this->buildPallets($data['pallets'], $boxes) : [];

            $existing = $lotIndex === null ? ($order->packing_list ?? null) : ($lots[$lotIndex]['packingList'] ?? null);
            $now = now()->toIso8601String();
            $packingList = [
                'id' => $existing['id'] ?? 'pl_'.Str::uuid(), 'orderId' => (string) $order->id, 'boxes' => $boxes,
                'items' => self::summaryItems($boxes), 'pallets' => $pallets, 'usePallets' => (bool) $data['use_pallets'],
                'createdAt' => $existing['createdAt'] ?? $now, 'updatedAt' => $now,
            ];
            if ($lotIndex === null) {
                $order->packing_list = $packingList;
            } else {
                $lots[$lotIndex]['packingList'] = $packingList;
                $order->lots = $lots;
            }
            $order->save();

            return [$order, $lotIndex === null ? null : ($lots[$lotIndex]['lotNumber'] ?? $lotIndex + 1), count($boxes)];
        });
        [$order, $lotNumber, $count] = $result;
        $where = $lotNumber ? " (Lot {$lotNumber})" : '';
        $this->activity->log('order.packing-saved', $order, ['lot' => $lotNumber, 'boxes' => $count], "Saved packing list of order {$order->order_no}{$where}");
        OrderNotifier::send($order, $request->user(), 'packing', 'updated the packing list'.($lotNumber ? " for Lot {$lotNumber}" : ''), 'packing');

        return response()->json(['message' => "Packing list saved{$where}.", 'data' => ['updated_at' => now()->toIso8601String()]]);
    }

    public function saveExportDetails(Request $request, Order $order): JsonResponse
    {
        $this->ensureCompany($order);
        abort_unless($order->order_type === 'Export', 409, 'Export details apply to export orders only.');
        $text = ['nullable', 'string', 'max:2000'];
        $data = $request->validate([
            'export_details' => ['required', 'array'],
            ...collect(['invoiceNo', 'invoiceDate', 'exportLicenseNo', 'consignee', 'buyer', 'buyerTaxDetails', 'countryOfOrigin', 'countryOfFinalDestination',
                'portOfLoading', 'portOfDischarge', 'preCarriageBy', 'placeOfReceipt', 'vesselFlightNo', 'finalDestination', 'deliveryTerms', 'packageKind', 'jurisdiction'])
                ->mapWithKeys(fn ($k) => ["export_details.{$k}" => $text])->all(),
            'export_details.hsnCodes' => ['present', 'array'],
            'export_details.hsnCodes.*' => ['nullable', 'string', 'max:20'],
            'export_details.lotInvoices' => ['nullable', 'array'],
            'export_details.lotInvoices.*.invoiceNo' => ['nullable', 'string', 'max:100'],
            'export_details.lotInvoices.*.invoiceDate' => ['nullable', 'string', 'max:20'],
        ]);
        $details = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $data['export_details']);
        $order->export_details = $details;
        $order->save();
        $this->activity->log('order.export-details-saved', $order, [], "Saved export details of order {$order->order_no}");

        return response()->json(['message' => 'Export details saved.', 'data' => ['export_details' => $details]]);
    }

    public function saveBillShip(Request $request, Order $order): JsonResponse
    {
        $this->ensureCompany($order);
        $data = $request->validate([
            'bill_to' => ['required', 'string', 'max:2000'],
            'project_site_name' => ['nullable', 'string', 'max:255'],
            'ship_to' => ['nullable', 'string', 'max:2000'],
        ], ['bill_to.required' => 'Bill To cannot be empty.']);
        $order->fill(array_map(fn ($v) => is_string($v) && trim($v) !== '' ? trim($v) : null, $data))->save();
        $this->activity->log('order.updated', $order, ['bill_ship' => true], "Updated Bill To / Ship To of order {$order->order_no}");

        return response()->json(['message' => 'Bill To / Ship To saved to the order.']);
    }

    /**
     * What may be packed: each line (from the lot when given) plus its primer.
     *
     * @return array<string, array{code: string, description: string, unit: string, primer: bool, total: float}>
     */
    private function packableRows(Order $order, ?array $lot): array
    {
        $items = $order->items()->get()->keyBy('line_key');
        $source = $lot
            ? collect($lot['items'] ?? [])->map(fn ($li) => [$items->get($li['itemId'] ?? ''), (float) ($li['quantity'] ?? 0)])->filter(fn ($x) => $x[0])
            : $items->map(fn ($i) => [$i, (float) $i->quantity]);
        $rows = [];
        foreach ($source as [$item, $qty]) {
            $rows[$item->line_key] = ['code' => $item->product_code, 'description' => (string) $item->description, 'unit' => (string) $item->unit, 'primer' => false, 'total' => $qty];
            if ($item->primer_required && (float) $item->primer_qty > 0) {
                $rows["primer:{$item->line_key}"] = ['code' => "PRIMER-{$item->product_code}", 'description' => "Primer for {$item->product_code}", 'unit' => 'Ltr', 'primer' => true, 'total' => (float) $item->primer_qty];
            }
        }

        return $rows;
    }

    private function buildBoxes(array $input, array $rows): array
    {
        $packed = [];
        $boxes = [];
        foreach (array_values($input) as $n => $box) {
            $contents = [];
            foreach ($box['contents'] as $c) {
                $row = $rows[$c['itemId']] ?? null;
                if (! $row) {
                    throw ValidationException::withMessages(['boxes' => 'Box '.($n + 1).' contains a product that is not on this order or lot.']);
                }
                $packed[$c['itemId']] = ($packed[$c['itemId']] ?? 0) + (float) $c['quantity'];
                $contents[] = ['itemId' => $c['itemId'], 'productCode' => $row['code'], 'description' => $row['description'], 'quantity' => (float) $c['quantity'],
                    'unit' => $row['unit'], 'isPrimer' => $row['primer'], 'netWeight' => (float) $c['netWeight'], 'grossWeight' => (float) $c['grossWeight']];
            }
            $boxes[] = ['id' => $box['id'], 'boxNumber' => $n + 1, 'length' => (float) $box['length'], 'breadth' => (float) $box['breadth'], 'height' => (float) $box['height'],
                'netWeight' => array_sum(array_column($contents, 'netWeight')), 'grossWeight' => array_sum(array_column($contents, 'grossWeight')), 'contents' => $contents];
        }
        foreach ($packed as $itemId => $qty) {
            if ($qty > $rows[$itemId]['total'] + self::EPSILON) {
                throw ValidationException::withMessages(['boxes' => "Packed quantity of {$rows[$itemId]['code']} ({$qty}) is more than the {$rows[$itemId]['total']} to pack."]);
            }
        }

        return $boxes;
    }

    private function buildPallets(array $input, array $boxes): array
    {
        $boxIds = array_column($boxes, 'boxNumber', 'id');
        $seen = [];
        $pallets = [];
        foreach (array_values($input) as $n => $p) {
            $ids = array_values(array_unique(array_filter($p['boxIds'], fn ($id) => isset($boxIds[$id]))));
            foreach ($ids as $id) {
                if (isset($seen[$id])) {
                    throw ValidationException::withMessages(['pallets' => sprintf('Box No. %02d is on pallet %d and pallet %d. A box can be on one pallet only.', $boxIds[$id], $seen[$id], $n + 1)]);
                }
                $seen[$id] = $n + 1;
            }
            $pallets[] = ['id' => $p['id'], 'length' => (float) $p['length'], 'breadth' => (float) $p['breadth'], 'height' => (float) $p['height'],
                'emptyWeight' => (float) $p['emptyWeight'], 'boxIds' => $ids, 'boxCount' => count($ids)];
        }

        return $pallets;
    }

    /** Per-item summary kept for older reports (first box of each item). */
    private static function summaryItems(array $boxes): array
    {
        $items = [];
        foreach ($boxes as $b) {
            foreach ($b['contents'] as $c) {
                if ($c['isPrimer']) {
                    continue;
                }
                if (isset($items[$c['itemId']])) {
                    $items[$c['itemId']]['numberOfBoxes']++;

                    continue;
                }
                $items[$c['itemId']] = ['itemId' => $c['itemId'], 'productCode' => $c['productCode'], 'numberOfBoxes' => 1, 'piecesPerBox' => $c['quantity'],
                    'boxLength' => $b['length'], 'boxBreadth' => $b['breadth'], 'boxHeight' => $b['height'], 'netWeightPerBox' => $b['netWeight'], 'grossWeightPerBox' => $b['grossWeight']];
            }
        }

        return array_values($items);
    }

    private function ensureCompany(Order $order): void
    {
        $this->ensureOrder($order);
    }
}
