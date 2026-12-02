<?php

namespace App\Http\Requests;

use App\Enums\AlertChannel;
use App\Models\Client;
use App\Services\AlertIngestor;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AlertUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('alerts.upload');
    }

    public function rules(): array
    {
        return [
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->where('is_active', true)],
            // Extension and detected content type both checked; 2 MB is far above 1,000 alert rows.
            'file' => ['required', 'file', 'max:2048', 'extensions:csv,json',
                'mimetypes:text/plain,text/csv,application/csv,text/x-csv,application/json'],
        ];
    }

    public function messages(): array
    {
        return [
            'client_id.exists' => 'Choose an active client.',
            'file.extensions' => 'Upload a .csv or .json file.',
            'file.mimetypes' => 'Upload a .csv or .json file.',
            'file.max' => 'The file must not be larger than 2 MB.',
        ];
    }

    /** A file refused for its type or size is a rejection too, and every rejection is logged (FR-1). */
    protected function failedValidation(Validator $validator): void
    {
        $file = $this->file('file');

        if ($validator->errors()->has('file') && $file?->isValid()) {
            app(AlertIngestor::class)->rejected(AlertChannel::Upload, 422, 'invalid_file', [
                'client' => Client::find((int) $this->input('client_id')),
                'filename' => mb_substr(basename($file->getClientOriginalName()), 0, 100),
                'sha256' => hash_file('sha256', $file->getRealPath()),
                'errors' => [['errors' => ['file' => $validator->errors()->first('file')]]],
            ]);
        }

        parent::failedValidation($validator);
    }
}
