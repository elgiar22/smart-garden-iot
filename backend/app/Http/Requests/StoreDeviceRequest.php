<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'uid' => ['required', 'string', 'min:3', 'max:64', 'regex:/^[a-zA-Z0-9._-]+$/', Rule::unique('devices', 'uid')],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'location' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'firmware_version' => ['nullable', 'string', 'max:32'],
            'operating_profile' => ['sometimes', 'string', Rule::in(['demo', 'power_saving'])],
            'offline_grace_sec' => ['sometimes', 'integer', 'min:15', 'max:3600'],
        ];
    }
}
