<?php

namespace App\Services\Import;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Copies a file referenced by OrderFlow into ERP storage. OrderFlow stored
 * either a base64 data URL or a public URL like
 * https://erp.tactileindicators.in/storage/<path>. The file is looked up in
 * a local copy of OrderFlow's storage folder first, then optionally downloaded.
 */
class LegacyFiles
{
    /** @var list<array{disk: string, path: string}> files written in this run */
    private array $written = [];

    /** @var list<string> */
    public array $warnings = [];

    public function __construct(
        private readonly ?string $localRoot = null,
        private readonly bool $download = false,
        private readonly ?string $baseUrl = null,
    ) {}

    /**
     * @return array{path: string, mime: string|null, size: int, name: string}|null
     */
    public function store(?string $reference, string $disk, string $directory, string $label): ?array
    {
        $reference = trim((string) $reference);
        if ($reference === '') {
            return null;
        }

        [$contents, $mime, $name] = str_starts_with($reference, 'data:')
            ? $this->fromDataUrl($reference)
            : $this->fromUrl($reference, $label);
        if ($contents === null) {
            return null;
        }

        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: $this->extensionFor($mime);
        $path = trim($directory, '/').'/'.Str::random(40).($extension ? ".{$extension}" : '');
        Storage::disk($disk)->put($path, $contents);
        $this->written[] = ['disk' => $disk, 'path' => $path];

        return ['path' => $path, 'mime' => $mime, 'size' => strlen($contents), 'name' => $name];
    }

    /** Removes every file written in this run (dry run or failure). */
    public function rollback(): void
    {
        foreach ($this->written as $file) {
            Storage::disk($file['disk'])->delete($file['path']);
        }
        $this->written = [];
    }

    public function count(): int
    {
        return count($this->written);
    }

    /** @return array{0: string|null, 1: string|null, 2: string} */
    private function fromDataUrl(string $reference): array
    {
        if (! preg_match('#^data:([\w.+/-]+)?(;base64)?,(.*)$#s', $reference, $m)) {
            return [null, null, ''];
        }
        $contents = $m[2] ? base64_decode($m[3], true) : rawurldecode($m[3]);

        return [$contents === false ? null : $contents, $m[1] ?: null, 'file'];
    }

    /** @return array{0: string|null, 1: string|null, 2: string} */
    private function fromUrl(string $reference, string $label): array
    {
        $path = (string) parse_url($reference, PHP_URL_PATH);
        $relative = str_contains($path, '/storage/') ? Str::after($path, '/storage/') : ltrim($path, '/');
        $relative = rawurldecode($relative);
        $name = basename($relative);
        // OrderFlow prefixed stored names with "<uuid>_"; show the original name.
        $display = preg_replace('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}_/i', '', $name) ?: $name;

        if ($this->localRoot && ! str_contains($relative, '..')) {
            foreach (["app/public/{$relative}", "app/private/{$relative}", "app/{$relative}", "public/{$relative}", $relative] as $candidate) {
                $file = rtrim($this->localRoot, '/').'/'.$candidate;
                if (is_file($file)) {
                    return [file_get_contents($file), mime_content_type($file) ?: null, $display];
                }
            }
        }

        // Private files (order documents) were never public, so they cannot be downloaded.
        if ($this->download && (str_starts_with($reference, 'http') || str_contains($path, '/storage/'))) {
            $url = str_starts_with($reference, 'http') ? $reference : rtrim((string) $this->baseUrl, '/').'/storage/'.$relative;
            try {
                $response = Http::timeout(30)->get($url);
                if ($response->successful()) {
                    return [$response->body(), strtok((string) $response->header('Content-Type'), ';') ?: null, $display];
                }
                $this->warnings[] = "{$label}: download failed (HTTP {$response->status()}) for {$url}";
            } catch (\Throwable $e) {
                $this->warnings[] = "{$label}: download failed for {$url} ({$e->getMessage()})";
            }

            return [null, null, $display];
        }

        $this->warnings[] = "{$label}: file {$relative} not found locally (use --files=<OrderFlow storage folder> or --download)";

        return [null, null, $display];
    }

    private function extensionFor(?string $mime): string
    {
        return match ($mime) {
            'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif',
            'application/pdf' => 'pdf', default => '',
        };
    }
}
