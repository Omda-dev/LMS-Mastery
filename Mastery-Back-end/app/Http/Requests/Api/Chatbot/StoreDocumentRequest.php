<?php

namespace App\Http\Requests\Api\Chatbot;

use Illuminate\Foundation\Http\FormRequest;

class StoreDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('material.create') ?? false;
    }

    public function rules(): array
    {
        return [
            'diploma_id' => ['nullable', 'string', 'max:255'],
            'module_id' => ['nullable', 'integer'],
            'session_id' => ['nullable', 'string', 'max:255'],
            'source_file' => ['required', 'string', 'max:1000'],
            'file_type' => ['nullable', 'string', 'max:100'],
            'content_type' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:pending,processing,ready,failed'],
            'release_date' => ['nullable', 'date'],
            'content' => ['required', 'string'],
            'metadata' => ['nullable', 'array'],
            'file_hash' => ['required', 'string', 'max:255'],
            'session_num' => ['nullable', 'integer'],
        ];
    }
}