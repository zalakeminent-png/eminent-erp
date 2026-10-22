<?php

namespace App\Http\Controllers\Api\V1\Stock;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Stock\Sku;
use App\Models\Stock\SkuDrawing;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Product image and revisioned engineering drawings on a SKU. */
class SkuMediaController extends Controller
{
    private const DRAWING_RULES = ['file', 'max:20480', 'extensions:pdf,jpg,jpeg,png,dwg,dxf'];

    public function __construct(private readonly ActivityLogger $activity) {}

    public function uploadImage(Request $request, Sku $sku): JsonResponse
    {
        $this->ensureCompany($sku);
        $request->validate(['image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120']],
            ['image.mimes' => 'Upload a JPG, PNG or WebP image.', 'image.max' => 'The image must be 5 MB or smaller.']);
        $old = $sku->image_path;
        $sku->forceFill(['image_path' => $request->file('image')->store('sku-images', Sku::IMAGE_DISK)])->save();
        if ($old) {
            Storage::disk(Sku::IMAGE_DISK)->delete($old);
        }
        $this->activity->log('sku.updated', $sku, ['image' => 'replaced'], "Updated image of SKU {$sku->sku}");

        return response()->json(['data' => SkuController::rowFor($sku), 'message' => 'Image updated.']);
    }

    public function removeImage(Sku $sku): JsonResponse
    {
        $this->ensureCompany($sku);
        if ($old = $sku->image_path) {
            $sku->forceFill(['image_path' => null])->save();
            Storage::disk(Sku::IMAGE_DISK)->delete($old);
            $this->activity->log('sku.updated', $sku, ['image' => 'removed'], "Removed image of SKU {$sku->sku}");
        }

        return response()->json(['data' => SkuController::rowFor($sku), 'message' => 'Image removed.']);
    }

    public function storeDrawing(Request $request, Sku $sku): JsonResponse
    {
        $this->ensureCompany($sku);
        $data = $request->validate(['revision' => ['required', 'string', 'max:30'], 'file' => ['required', ...self::DRAWING_RULES]], self::messages());
        $file = $request->file('file');
        $drawing = $sku->drawings()->create([
            'revision' => trim($data['revision']), 'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'path' => $file->store("sku-drawings/{$sku->id}", SkuDrawing::DISK), 'mime_type' => $file->getMimeType(), 'size' => $file->getSize(),
            'uploaded_by' => $request->user()->id, 'updated_by' => $request->user()->id,
        ]);
        $this->activity->log('sku.drawing-uploaded', $sku, ['revision' => $drawing->revision, 'file' => $drawing->file_name], "Uploaded drawing rev {$drawing->revision} for SKU {$sku->sku}");

        return response()->json(['data' => self::drawingRow($drawing->load('uploader', 'updater')), 'message' => 'Drawing uploaded.'], 201);
    }

    /** Changes the revision and/or replaces the file (multipart POST so a file can be sent). */
    public function updateDrawing(Request $request, SkuDrawing $drawing): JsonResponse
    {
        $this->ensureCompany($drawing->sku);
        $data = $request->validate(['revision' => ['required', 'string', 'max:30'], 'file' => ['nullable', ...self::DRAWING_RULES]], self::messages());
        $old = null;
        $changes = ['revision' => ['from' => $drawing->revision, 'to' => trim($data['revision'])]];
        $drawing->revision = trim($data['revision']);
        if ($file = $request->file('file')) {
            $old = $drawing->path;
            $changes['file'] = ['from' => $drawing->file_name, 'to' => $file->getClientOriginalName()];
            $drawing->fill(['file_name' => mb_substr($file->getClientOriginalName(), 0, 255), 'path' => $file->store("sku-drawings/{$drawing->sku_id}", SkuDrawing::DISK),
                'mime_type' => $file->getMimeType(), 'size' => $file->getSize()]);
        }
        $drawing->updated_by = $request->user()->id;
        $drawing->save();
        if ($old) {
            Storage::disk(SkuDrawing::DISK)->delete($old);
        }
        $this->activity->log('sku.drawing-updated', $drawing->sku, ['changes' => $changes], "Updated drawing of SKU {$drawing->sku->sku}");

        return response()->json(['data' => self::drawingRow($drawing->load('uploader', 'updater')), 'message' => 'Drawing saved.']);
    }

    public function downloadDrawing(SkuDrawing $drawing): StreamedResponse
    {
        $this->ensureCompany($drawing->sku);
        abort_unless(Storage::disk(SkuDrawing::DISK)->exists($drawing->path), 404, 'The file is missing from storage.');

        return Storage::disk(SkuDrawing::DISK)->download($drawing->path, $drawing->file_name);
    }

    public function destroyDrawing(SkuDrawing $drawing): JsonResponse
    {
        $sku = $drawing->sku;
        $this->ensureCompany($sku);
        $drawing->delete();
        Storage::disk(SkuDrawing::DISK)->delete($drawing->path);
        $this->activity->log('sku.drawing-deleted', $sku, ['revision' => $drawing->revision, 'file' => $drawing->file_name], "Deleted drawing rev {$drawing->revision} of SKU {$sku->sku}");

        return response()->json(['message' => 'Drawing deleted.']);
    }

    private function ensureCompany(Sku $sku): void
    {
        abort_unless($sku->company_id === Company::current()?->id, 404);
    }

    private static function messages(): array
    {
        return ['file.extensions' => 'Upload a PDF, JPG, PNG, DWG or DXF file.', 'file.max' => 'The file must be 20 MB or smaller.'];
    }

    /** @return array<string, mixed> */
    public static function drawingRow(SkuDrawing $d): array
    {
        return [
            'id' => $d->id, 'revision' => $d->revision, 'file_name' => $d->file_name, 'mime_type' => $d->mime_type, 'size' => $d->size,
            'uploaded_by' => $d->uploader?->full_name ?? $d->uploaded_by_name, 'uploaded_at' => $d->created_at?->toIso8601String(),
            'updated_by' => $d->updater?->full_name ?? $d->uploaded_by_name, 'updated_at' => $d->updated_at?->toIso8601String(),
        ];
    }
}
