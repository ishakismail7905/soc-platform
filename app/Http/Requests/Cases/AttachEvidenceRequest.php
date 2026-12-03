<?php

namespace App\Http\Requests\Cases;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * Evidence upload (D-4): PNG, JPG, PDF, TXT, LOG or CSV, up to 10 MB. The extension must be on the
 * list AND the content PHP detects (finfo) must match it, so an HTML page renamed screenshot.png or
 * an image renamed notes.txt is refused. Files are never served inline anyway (Review Focus 2).
 */
class AttachEvidenceRequest extends FormRequest
{
    /** Allowed extension => the detected content types that may carry it. */
    public const TYPES = [
        'png' => ['image/png'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'pdf' => ['application/pdf'],
        'txt' => ['text/plain'],
        'log' => ['text/plain'],
        'csv' => ['text/plain', 'text/csv', 'application/csv'],
    ];

    public const MAX_KB = 10240;

    public function authorize(): bool
    {
        return true; // the controller applies the case policy (assignee only)
    }

    public function rules(): array
    {
        return [
            'file' => [
                'required', 'file', 'max:'.self::MAX_KB,
                'extensions:'.implode(',', array_keys(self::TYPES)),
                function (string $attribute, mixed $value, Closure $fail) {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }
                    $allowed = self::TYPES[strtolower($value->getClientOriginalExtension())] ?? [];
                    if (! in_array(self::detectedType($value), $allowed, true)) {
                        $fail('The file content does not match its .'.strtolower($value->getClientOriginalExtension()).' extension. Upload PNG, JPG, PDF, TXT, LOG or CSV files only.');
                    }
                },
            ],
        ];
    }

    /**
     * The type finfo reads from the bytes themselves. Not getMimeType(): that can come from the
     * file name (test files do), and the name is exactly what an attacker controls.
     */
    public static function detectedType(UploadedFile $file): string
    {
        return (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
    }

    public function messages(): array
    {
        return [
            'file.required' => 'Choose a file to attach.',
            'file.max' => 'Evidence files can be at most 10 MB.',
            'file.extensions' => 'Upload PNG, JPG, PDF, TXT, LOG or CSV files only.',
        ];
    }
}
