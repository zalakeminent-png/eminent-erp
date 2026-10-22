<?php

namespace App\Http\Controllers\Api\V1\Sales;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Sales\Customer;
use App\Models\Sales\CustomerDocument;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Customer documents: PDF or image files on the private disk, downloaded through the API only. */
class CustomerDocumentController extends Controller
{
    public const FILE_RULES = ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png', 'extensions:pdf,jpg,jpeg,png'];

    public function __construct(private readonly ActivityLogger $activity) {}

    public function store(Request $request, Customer $customer): JsonResponse
    {
        $this->ensureCompany($customer);
        $data = $request->validate([
            'type' => ['required', Rule::in(Customer::DOCUMENT_TYPES)],
            'label' => ['nullable', 'required_if:type,Other', 'string', 'max:150'],
            'file' => self::FILE_RULES,
        ], ['file.mimes' => 'Upload a PDF, JPG or PNG file.', 'file.extensions' => 'Upload a PDF, JPG or PNG file.', 'file.max' => 'The file must be 10 MB or smaller.',
            'label.required_if' => 'Describe the document.']);
        $file = $request->file('file');
        $document = $customer->documents()->create([
            'type' => $data['type'], 'label' => isset($data['label']) && trim($data['label']) !== '' ? trim($data['label']) : null,
            'file_name' => mb_substr($file->getClientOriginalName(), 0, 255), 'path' => $file->store("customer-documents/{$customer->id}", CustomerDocument::DISK),
            'mime_type' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $request->user()->id,
        ]);
        $this->activity->log('customer.document-uploaded', $customer, ['type' => $document->type, 'file' => $document->file_name], "Uploaded {$document->type} for {$customer->name}");

        return response()->json(['data' => self::rowFor($document->load('uploader:id,first_name,last_name')), 'message' => 'Document uploaded.'], 201);
    }

    public function download(CustomerDocument $document): StreamedResponse
    {
        $this->ensureCompany($document->customer);
        abort_unless(Storage::disk(CustomerDocument::DISK)->exists($document->path), 404, 'The file is missing from storage.');

        return Storage::disk(CustomerDocument::DISK)->download($document->path, $document->file_name);
    }

    public function destroy(CustomerDocument $document): JsonResponse
    {
        $customer = $document->customer;
        $this->ensureCompany($customer);
        $document->delete();
        Storage::disk(CustomerDocument::DISK)->delete($document->path);
        $this->activity->log('customer.document-deleted', $customer, ['type' => $document->type, 'file' => $document->file_name], "Deleted {$document->type} of {$customer->name}");

        return response()->json(['message' => 'Document deleted.']);
    }

    private function ensureCompany(Customer $customer): void
    {
        abort_unless($customer->company_id === Company::current()?->id, 404);
    }

    /** @return array<string, mixed> */
    public static function rowFor(CustomerDocument $d): array
    {
        return [
            'id' => $d->id, 'type' => $d->type, 'label' => $d->label, 'file_name' => $d->file_name, 'mime_type' => $d->mime_type, 'size' => $d->size,
            'uploaded_by' => $d->uploader?->full_name ?? $d->uploaded_by_name, 'uploaded_at' => $d->created_at?->toIso8601String(),
        ];
    }
}
