<?php

namespace App\Http\Requests\Portal;

use App\Support\Settings;
use Illuminate\Foundation\Http\FormRequest;

/** "Add a comment" (wireframe 17), only while the Super Admin has comments switched on (D-3). */
class StoreCommentRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The route checks portal.comment; the controller looks the case up in the viewer's own scope.
        return Settings::fresh(Settings::PORTAL_COMMENTS);
    }

    public function rules(): array
    {
        return ['body' => ['required', 'string', 'max:2000']];
    }

    public function messages(): array
    {
        return [
            'body.required' => 'Write a comment first.',
            'body.max' => 'A comment can be at most 2000 characters.',
        ];
    }
}
