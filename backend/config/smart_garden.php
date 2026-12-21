<?php

return [
    'profiles' => [
        'demo' => [
            'label' => 'Demo Mode',
            'description' => 'Fast polling intervals tailored for live university presentations and bench demonstrations.',
            'sleep_normal_sec' => 60,
            'sleep_warning_sec' => 30,
            'sleep_critical_sec' => 15,
        ],
        'power_saving' => [
            'label' => 'Power Saving Mode',
            'description' => 'Extended deep-sleep intervals designed for battery-powered garden deployments.',
            'sleep_normal_sec' => 900,
            'sleep_warning_sec' => 300,
            'sleep_critical_sec' => 120,
        ],
    ],

    'sleep_bounds' => [
        'min_sec' => 15,
        'max_sec' => 86400,
    ],

    'security' => [
        'require_https_in_production' => (bool) env('SMART_GARDEN_FORCE_HTTPS', true),
        'device_tls_verification_required' => true,
        'token_prefix' => 'sg_',
        'trusted_proxies' => env('TRUSTED_PROXIES'),
    ],

    'timestamp' => [
        'min_valid_year' => 2024,
        'max_future_drift_sec' => 300,
        'stale_multiplier' => 2,
        'min_stale_window_sec' => 300,
    ],

    'presence' => [
        'online_active_window_sec' => 90,
        'default_offline_grace_sec' => 120,
    ],

    'soil_calibration' => [
        'provisional_dry_raw' => 3200,
        'provisional_wet_raw' => 1200,
        'provisional_notice' => 'Provisional calibration defaults active — verify dry and wet ADC bounds using the physical soil moisture sensor before relying on calibrated percentages.',
    ],

    'health_score' => [
        'disclaimer' => 'Configurable environmental heuristic indicator (0–100) computed from soil moisture, temperature, and humidity. It is not a scientifically validated botanical diagnosis.',
        'default_weights' => [
            'soil' => 50,
            'temp' => 30,
            'humidity' => 20,
        ],
    ],

    'alert_ownership' => [
        'persistent_alert_system_of_record' => 'backend',
        'edge_notification_dispatcher' => 'firmware',
        'rule_summary' => 'Backend owns persistent alert records, deduplication, resolution, and offline detection. Firmware fetches remote thresholds/cooldown before evaluation to drive edge SMTP/Telegram/ntfy notifications and reports notified_channels back to prevent duplicate alerts.',
    ],

    'sensor_fault_bits' => [
        'dht_read_failed' => 1,
        'dht_out_of_range' => 2,
        'soil_adc_fault' => 4,
        'potentiometer_fault' => 8,
    ],
];
