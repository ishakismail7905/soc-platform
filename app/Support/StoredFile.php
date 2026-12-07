<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A file on the private disk that must still be the one recorded in the database (review finding F6). */
final class StoredFile
{
    /**
     * Null when the file matches its recorded size and SHA-256, otherwise what was expected and
     * found, for the activity log (the "actual" values are null when the file is missing).
     *
     * @return array{expected_size: int, actual_size: ?int, expected_sha256: string, actual_sha256: ?string}|null
     */
    public static function mismatch(string $path, int $size, string $sha256): ?array
    {
        $disk = Storage::disk('local');
        $actualSize = $actualHash = null;

        if ($disk->exists($path)) {
            $actualSize = (int) $disk->size($path);
            // Read as a stream, so a large file is not loaded into memory.
            $stream = $disk->readStream($path);
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);
            fclose($stream);
            $actualHash = hash_final($context);

            if ($actualSize === $size && hash_equals($sha256, $actualHash)) {
                return null;
            }
        }

        return ['expected_size' => $size, 'actual_size' => $actualSize, 'expected_sha256' => $sha256, 'actual_sha256' => $actualHash];
    }

    /** Always an attachment with nosniff, never cached. */
    public static function download(string $path, string $name, int $size, string $contentType): StreamedResponse
    {
        return response()->streamDownload(function () use ($path) {
            $stream = Storage::disk('local')->readStream($path);
            fpassthru($stream);
            fclose($stream);
        }, $name, [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Length' => (string) $size,
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
