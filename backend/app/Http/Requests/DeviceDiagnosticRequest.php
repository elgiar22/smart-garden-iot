<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DeviceDiagnosticRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->get('device') !== null;
    }

    public function rules(): array
    {
        return [
            'level' => ['required', 'string', Rule::in(['info', 'warning', 'error', 'critical'])],
            'code' => ['required', 'string', 'min:2', 'max:64'],
            'message' => ['required', 'string', 'min:2', 'max:1000'],
            'context' => ['nullable', 'array'],
            'occurred_at' => ['nullable'],
        ];
    }
}
