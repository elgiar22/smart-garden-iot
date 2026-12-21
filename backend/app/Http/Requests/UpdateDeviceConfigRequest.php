<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateDeviceConfigRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $minSleep = (int) config('smart_garden.sleep_bounds.min_sec', 15);
        $maxSleep = (int) config('smart_garden.sleep_bounds.max_sec', 86400);

        return [
            'operating_profile' => ['sometimes', 'string', Rule::in(['demo', 'power_saving'])],
            'apply_profile_defaults' => ['sometimes', 'boolean'],

            'sleep_normal_sec' => ['sometimes', 'integer', "min:{$minSleep}", "max:{$maxSleep}"],
            'sleep_warning_sec' => ['sometimes', 'integer', "min:{$minSleep}", "max:{$maxSleep}"],
            'sleep_critical_sec' => ['sometimes', 'integer', "min:{$minSleep}", "max:{$maxSleep}"],

            'soil_dry_raw' => ['sometimes', 'integer', 'min:1', 'max:4094'],
            'soil_wet_raw' => ['sometimes', 'integer', 'min:1', 'max:4094'],
            'soil_calibration_verified' => ['sometimes', 'boolean'],
            'soil_calibration_notes' => ['nullable', 'string', 'max:255'],

            'temp_crit_low' => ['sometimes', 'numeric', 'between:-20,60'],
            'temp_warn_low' => ['sometimes', 'numeric', 'between:-20,60'],
            'temp_warn_high' => ['sometimes', 'numeric', 'between:-20,70'],
            'temp_crit_high' => ['sometimes', 'numeric', 'between:-20,80'],

            'humidity_crit_low' => ['sometimes', 'numeric', 'between:0,100'],
            'humidity_warn_low' => ['sometimes', 'numeric', 'between:0,100'],
            'humidity_warn_high' => ['sometimes', 'numeric', 'between:0,100'],
            'humidity_crit_high' => ['sometimes', 'numeric', 'between:0,100'],

            'soil_crit_low' => ['sometimes', 'numeric', 'between:0,100'],
            'soil_warn_low' => ['sometimes', 'numeric', 'between:0,100'],
            'soil_warn_high' => ['sometimes', 'numeric', 'between:0,100'],

            'weight_soil' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'weight_temp' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'weight_humidity' => ['sometimes', 'integer', 'min:0', 'max:100'],

            'email_enabled' => ['sometimes', 'boolean'],
            'telegram_enabled' => ['sometimes', 'boolean'],
            'ntfy_enabled' => ['sometimes', 'boolean'],
            'alert_cooldown_sec' => ['sometimes', 'integer', 'min:0', 'max:86400'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $device = $this->route('device');
            $existing = $device?->config;
            $profileDefaults = null;

            if ($this->boolean('apply_profile_defaults') && $this->filled('operating_profile')) {
                $profileDefaults = config('smart_garden.profiles.'.$this->input('operating_profile'));
            }

            $val = function (string $key, mixed $fallback = null) use ($existing, $profileDefaults): mixed {
                if ($this->has($key)) {
                    return $this->input($key);
                }
                if ($profileDefaults !== null && array_key_exists($key, $profileDefaults)) {
                    return $profileDefaults[$key];
                }

                return $existing?->{$key} ?? $fallback;
            };

            $sleepNorm = (int) $val('sleep_normal_sec', 900);
            $sleepWarn = (int) $val('sleep_warning_sec', 300);
            $sleepCrit = (int) $val('sleep_critical_sec', 120);

            if ($sleepCrit > $sleepWarn || $sleepWarn > $sleepNorm) {
                $validator->errors()->add(
                    'sleep_normal_sec',
                    'Sleep intervals must satisfy critical <= warning <= normal (e.g., Demo 15/30/60 or Power Saving 120/300/900).',
                );
            }

            $dry = (int) $val('soil_dry_raw', 3200);
            $wet = (int) $val('soil_wet_raw', 1200);
            if ($dry === $wet) {
                $validator->errors()->add('soil_dry_raw', 'Soil dry and wet calibration ADC values must be distinct.');
            }

            $tCritLow = (float) $val('temp_crit_low', 5);
            $tWarnLow = (float) $val('temp_warn_low', 12);
            $tWarnHigh = (float) $val('temp_warn_high', 32);
            $tCritHigh = (float) $val('temp_crit_high', 38);
            if (! ($tCritLow < $tWarnLow && $tWarnLow < $tWarnHigh && $tWarnHigh < $tCritHigh)) {
                $validator->errors()->add('temp_warn_low', 'Temperature thresholds must follow crit_low < warn_low < warn_high < crit_high.');
            }

            $hCritLow = (float) $val('humidity_crit_low', 20);
            $hWarnLow = (float) $val('humidity_warn_low', 30);
            $hWarnHigh = (float) $val('humidity_warn_high', 80);
            $hCritHigh = (float) $val('humidity_crit_high', 90);
            if (! ($hCritLow < $hWarnLow && $hWarnLow < $hWarnHigh && $hWarnHigh < $hCritHigh)) {
                $validator->errors()->add('humidity_warn_low', 'Humidity thresholds must follow crit_low < warn_low < warn_high < crit_high.');
            }

            $sCritLow = (float) $val('soil_crit_low', 20);
            $sWarnLow = (float) $val('soil_warn_low', 35);
            $sWarnHigh = (float) $val('soil_warn_high', 85);
            if (! ($sCritLow < $sWarnLow && $sWarnLow < $sWarnHigh)) {
                $validator->errors()->add('soil_warn_low', 'Soil thresholds must follow crit_low < warn_low < warn_high.');
            }

            $weightSum = (int) $val('weight_soil', 50)
                + (int) $val('weight_temp', 30)
                + (int) $val('weight_humidity', 20);
            if ($weightSum !== 100) {
                $validator->errors()->add('weight_soil', "Plant Health Score weights must sum to 100 (currently {$weightSum}).");
            }
        });
    }
}
