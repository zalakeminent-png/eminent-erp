<?php

namespace App\Http\Controllers\Api\V1\Orders;

use App\Http\Controllers\Controller;
use App\Models\Orders\Order;
use App\Models\Orders\OrderDocument;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Files attached to an order by the office (PO copy, drawings, approvals…).
 * Stored on the private disk; both the extension and the detected content
 * must be PDF, JPG, PNG, XLS or XLSX.
 */
class OrderDocumentController extends Controller
{
    use Concerns\OrderAccess;

    private const FILE_RULES = ['required', 'file', 'max:10240', 'extensions:pdf,jpg,jpeg,png,xls,xlsx',
        'mimetypes:application/pdf,image/jpeg,image/png,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/zip,application/x-ole-storage,application/CDFV2,application/octet-stream'];

    private const MESSAGES = [
        'file.extensions' => 'Upload a PDF, JPG, PNG, XLS or XLSX file.',
        'file.mimetypes' => 'The file content does not match a PDF, image or Excel file.',
        'file.max' => 'The file must be 10 MB or smaller.',
        'name.required' => 'Give the document a name.',
    ];

    public function __construct(private readonly ActivityLogger $activity) {}

    public function store(Request $request, Order $order): JsonResponse
    {
        $this->ensureOrder($order);
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'file' => self::FILE_RULES], self::MESSAGES);
        $user = $request->user();
        $document = $order->documents()->create($this->stored($data['file'], $order) + [
            'name' => trim($data['name']), 'uploaded_by' => $user->id, 'uploaded_by_name' => $user->full_name,
        ]);
        $order->forceFill(['documents_updated_at' => now()])->save();
        $this->activity->log('order.document-uploaded', $order, ['document' => $document->name, 'file' => $document->original_name], "Uploaded \"{$document->name}\" to order {$order->order_no}");

        return response()->json(['data' => self::rowFor($document), 'message' => 'Document uploaded.'], 201);
    }

    /** Rename and/or replace the file (multipart POST). */
    public function update(Request $request, OrderDocument $document): JsonResponse
    {
        $order = $document->order;
        $this->ensureOrder($order);
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'file' => ['nullable', ...array_slice(self::FILE_RULES, 1)]], self::MESSAGES);
        $user = $request->user();
        $old = null;
        $document->name = trim($data['name']);
        if ($file = $request->file('file')) {
            $old = $document->path;
            $document->fill($this->stored($file, $order));
        }
        if (! $document->isDirty()) {
            return response()->json(['data' => self::rowFor($document), 'message' => 'Nothing changed.']);
        }
        $document->fill(['updated_by' => $user->id, 'updated_by_name' => $user->full_name])->save();
        if ($old) {
            Storage::disk(OrderDocument::DISK)->delete($old);
        }
        $order->forceFill(['documents_updated_at' => now()])->save();
        $this->activity->log('order.document-updated', $order, ['document' => $document->name, 'file_replaced' => (bool) $old], "Updated document \"{$document->name}\" of order {$order->order_no}");

        return response()->json(['data' => self::rowFor($document), 'message' => 'Document saved.']);
    }

    public function download(OrderDocument $document): StreamedResponse
    {
        $this->ensureOrder($document->order);
        abort_unless(Storage::disk(OrderDocument::DISK)->exists($document->path), 404, 'The file is missing from storage.');

        return Storage::disk(OrderDocument::DISK)->download($document->path, $document->original_name);
    }

    public function destroy(OrderDocument $document): JsonResponse
    {
        $order = $document->order;
        $this->ensureOrder($order);
        $document->delete();
        Storage::disk(OrderDocument::DISK)->delete($document->path);
        $order->forceFill(['documents_updated_at' => now()])->save();
        $this->activity->log('order.document-deleted', $order, ['document' => $document->name], "Deleted document \"{$document->name}\" of order {$order->order_no}");

        return response()->json(['message' => 'Document deleted.']);
    }

    private function stored(UploadedFile $file, Order $order): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        return [
            'path' => $file->store("order-documents/{$order->id}", OrderDocument::DISK),
            'original_name' => mb_substr(preg_replace('/[^\pL\pN._ -]+/u', '_', $file->getClientOriginalName()) ?: "document.{$extension}", 0, 255),
            'mime_type' => $file->getMimeType(), 'extension' => $extension, 'size' => $file->getSize(),
        ];
    }

    /** @return array<string, mixed> */
    public static function rowFor(OrderDocument $d): array
    {
        return $d->only(['id', 'name', 'original_name', 'mime_type', 'extension', 'size', 'uploaded_by_name', 'updated_by_name'])
            + ['uploaded_at' => $d->created_at?->toIso8601String(), 'updated_at' => $d->updated_at?->toIso8601String()];
    }
}
