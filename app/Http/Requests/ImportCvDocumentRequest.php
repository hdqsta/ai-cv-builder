<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ImportCvDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'cv_file' => ['required', 'file', 'extensions:html,htm,pdf', 'max:2048'],
            'name' => ['nullable', 'string', 'max:255'],
        ];
    }
}
