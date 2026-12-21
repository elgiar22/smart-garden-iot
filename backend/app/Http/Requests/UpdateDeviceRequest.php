<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'location' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'firmware_version' => ['nullable', 'string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
            'offline_grace_sec' => ['sometimes', 'integer', 'min:15', 'max:3600'],
        ];
    }
}
