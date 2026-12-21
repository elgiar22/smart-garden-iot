@extends('layouts.app')

@section('title', 'Devices & Remote Config')
@section('header_title', 'ESP32 Fleet & Remote Configuration')

@section('header_actions')
    <button id="sg-open-register" type="button" class="sg-btn-primary !py-1.5 text-xs">
        + Register ESP32 Device
    </button>
@endsection

@section('content')
<div id="sg-devices-page" data-profiles='@json($profiles)' class="space-y-6">
    <!-- Security & Profile Reference Banner -->
    <section class="grid gap-4 lg:grid-cols-2">
        <div class="sg-card p-5">
            <div class="text-xs font-semibold uppercase tracking-wider text-emerald-700 dark:text-emerald-400">Operating Profiles</div>
            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                @foreach ($profiles as $key => $p)
                    <div class="rounded-xl border border-[#dfe7dc] bg-[#f8faf6] p-3.5 dark:border-[#1c3027] dark:bg-[#0a1410]">
                        <div class="text-sm font-bold">{{ $p['label'] }}</div>
                        <div class="mt-1 font-mono text-xs text-emerald-700 dark:text-emerald-400">
                            Normal {{ $p['sleep_normal_sec'] }}s · Warn {{ $p['sleep_warning_sec'] }}s · Crit {{ $p['sleep_critical_sec'] }}s
                        </div>
                        <p class="mt-1 text-xs text-[#597165] dark:text-[#86a495]">{{ $p['description'] }}</p>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="sg-card flex flex-col justify-between p-5">
            <div>
                <div class="text-xs font-semibold uppercase tracking-wider text-teal-700 dark:text-teal-400">Production Security &amp; Sync Policy</div>
                <ul class="mt-2.5 space-y-1.5 text-xs text-[#435b4f] dark:text-[#a2bfb0]">
                    <li>• <strong>Verified TLS Required:</strong> Production API traffic enforces HTTPS with certificate verification (no insecure fallback).</li>
                    <li>• <strong>Config-First Wake Cycle:</strong> ESP32 retrieves <code class="font-mono">GET /api/v1/device/config</code> before evaluating sensors, health score, alerts, and sleep interval.</li>
                    <li>• <strong>Revocable Tokens:</strong> Device Bearer tokens are stored as SHA-256 hashes and shown once on issue/rotation.</li>
                </ul>
            </div>
        </div>
    </section>

    <!-- Devices Grid -->
    <section class="grid gap-5 md:grid-cols-2">
        @forelse ($devices as $device)
            @php
                $presence = $presenceMap[$device->id] ?? ['status' => 'offline', 'label' => 'Offline'];
                $cfg = $device->config;
                $statusStyle = match ($presence['status']) {
                    'online' => 'border-emerald-500/30 bg-emerald-500/12 text-emerald-800 dark:text-emerald-300',
                    'sleeping' => 'border-sky-500/30 bg-sky-500/12 text-sky-800 dark:text-sky-300',
                    default => 'border-rose-500/30 bg-rose-500/12 text-rose-800 dark:text-rose-300',
                };
            @endphp
            <div class="sg-card flex flex-col justify-between p-5">
                <div>
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="text-base font-bold">{{ $device->name }}</h3>
                                @if ($device->is_synthetic)
                                    <span class="rounded bg-amber-500/15 px-1.5 py-0.5 font-mono text-[10px] font-bold uppercase text-amber-800 dark:text-amber-300">Synthetic</span>
                                @endif
                            </div>
                            <div class="mt-0.5 font-mono text-xs text-[#60786c] dark:text-[#86a495]">
                                {{ $device->uid }} · {{ $device->location ?? 'No location' }}
                            </div>
                        </div>
                        <span class="rounded-full border px-2.5 py-0.5 text-xs font-semibold {{ $statusStyle }}">
                            {{ $presence['label'] }}
                        </span>
                    </div>

                    <div class="mt-4 grid grid-cols-2 gap-3 rounded-xl border border-[#e2eae0] bg-[#f8faf6] p-3.5 text-xs sm:grid-cols-3 dark:border-[#1c3027] dark:bg-[#0a1410]">
                        <div>
                            <div class="text-[10px] uppercase text-[#6a8175]">Profile</div>
                            <div class="mt-0.5 font-semibold">{{ $cfg?->operating_profile === 'demo' ? 'Demo Mode' : 'Power Saving' }}</div>
                        </div>
                        <div>
                            <div class="text-[10px] uppercase text-[#6a8175]">Sleep (N/W/C)</div>
                            <div class="mt-0.5 font-mono font-semibold">{{ $cfg?->sleep_normal_sec }}s / {{ $cfg?->sleep_warning_sec }}s / {{ $cfg?->sleep_critical_sec }}s</div>
                        </div>
                        <div>
                            <div class="text-[10px] uppercase text-[#6a8175]">Config Rev</div>
                            <div class="mt-0.5 font-mono font-semibold">v{{ $cfg?->version ?? 1 }}</div>
                        </div>
                        <div>
                            <div class="text-[10px] uppercase text-[#6a8175]">Soil Calibration</div>
                            <div class="mt-0.5 font-semibold {{ $cfg?->soil_calibration_verified ? 'text-emerald-700 dark:text-emerald-400' : 'text-amber-700 dark:text-amber-300' }}">
                                {{ $cfg?->soil_calibration_verified ? 'Verified' : 'Provisional' }}
                            </div>
                        </div>
                        <div>
                            <div class="text-[10px] uppercase text-[#6a8175]">API Token</div>
                            <div class="mt-0.5 font-mono">{{ $device->token_prefix ? $device->token_prefix.'••••' : 'Revoked' }}</div>
                        </div>
                        <div>
                            <div class="text-[10px] uppercase text-[#6a8175]">Readings / Alerts</div>
                            <div class="mt-0.5 font-mono">{{ $device->readings_count }} / {{ $device->active_alerts_count }} active</div>
                        </div>
                    </div>
                </div>

                <div class="mt-4 flex flex-wrap items-center justify-between gap-2 border-t border-[#e2eae0] pt-4 dark:border-[#1c3027]">
                    <div class="flex flex-wrap gap-2">
                        <a href="{{ route('dashboard', ['device' => $device->id]) }}" class="sg-btn-secondary !px-3 !py-1.5 text-xs">View Telemetry</a>
                        <button type="button" data-open-config="{{ $device->id }}" data-device-name="{{ $device->name }}" class="sg-btn-primary !px-3 !py-1.5 text-xs">
                            Remote Config
                        </button>
                    </div>
                    <div class="flex gap-2">
                        <button type="button" data-rotate-token="{{ $device->id }}" class="sg-btn-secondary !px-2.5 !py-1.5 text-xs">Rotate Token</button>
                        <button type="button" data-revoke-token="{{ $device->id }}" class="sg-btn-danger !px-2.5 !py-1.5 text-xs">Revoke</button>
                    </div>
                </div>
            </div>
        @empty
            <div class="sg-card col-span-2 p-10 text-center text-sm text-[#587064]">No devices registered yet.</div>
        @endforelse
    </section>
</div>

<!-- Register Device Modal -->
<div id="sg-register-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/60 p-4 backdrop-blur-xs">
    <div class="sg-card w-full max-w-lg p-6">
        <div class="flex items-center justify-between">
            <h3 class="text-base font-bold">Register New ESP32 Node</h3>
            <button type="button" data-close-register class="rounded-lg p-1 text-[#60786c] hover:bg-emerald-50 dark:hover:bg-[#172b22]">✕</button>
        </div>
        <form id="sg-register-form" class="mt-4 space-y-4">
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold">Device UID</label>
                    <input name="uid" required class="sg-input font-mono" placeholder="esp32-garden-03">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold">Display Name</label>
                    <input name="name" required class="sg-input" placeholder="Balcony Herb Planter">
                </div>
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold">Location</label>
                    <input name="location" class="sg-input" placeholder="Greenhouse Zone B">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold">Operating Profile</label>
                    <select name="operating_profile" class="sg-input">
                        <option value="demo">Demo Mode (60 / 30 / 15s)</option>
                        <option value="power_saving" selected>Power Saving (900 / 300 / 120s)</option>
                    </select>
                </div>
            </div>
            <div>
                <label class="mb-1 block text-xs font-semibold">Offline Grace Window (seconds)</label>
                <input name="offline_grace_sec" type="number" min="15" max="3600" value="120" class="sg-input font-mono">
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" data-close-register class="sg-btn-secondary">Cancel</button>
                <button type="submit" class="sg-btn-primary">Create &amp; Issue Token</button>
            </div>
        </form>
    </div>
</div>

<!-- One-Time Token Reveal Modal -->
<div id="sg-token-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/65 p-4 backdrop-blur-xs">
    <div class="sg-card w-full max-w-lg p-6">
        <div class="flex items-center gap-2 text-emerald-700 dark:text-emerald-400">
            <span class="rounded-full bg-emerald-500/15 px-2.5 py-0.5 text-xs font-bold uppercase">One-Time Device Secret</span>
        </div>
        <h3 class="mt-2 text-base font-bold">Store Your ESP32 API Bearer Token</h3>
        <p id="sg-token-notice" class="mt-1 text-xs text-[#546d60] dark:text-[#8aa899]"></p>
        <div class="mt-4 rounded-xl border border-emerald-500/35 bg-[#0c1a14] p-3.5 font-mono text-xs break-all text-emerald-300" id="sg-token-value"></div>
        <div class="mt-5 flex justify-end gap-2">
            <button id="sg-copy-token" type="button" class="sg-btn-secondary">Copy Token</button>
            <button id="sg-close-token-modal" type="button" class="sg-btn-primary">I Have Saved It</button>
        </div>
    </div>
</div>

<!-- Remote Configuration Modal -->
<div id="sg-config-modal" class="fixed inset-0 z-50 hidden items-center justify-center overflow-y-auto bg-black/65 p-4 backdrop-blur-xs">
    <div class="sg-card my-8 max-h-[90vh] w-full max-w-3xl overflow-y-auto p-6">
        <div class="flex items-center justify-between border-b border-[#e2eae0] pb-3 dark:border-[#1c3027]">
            <div>
                <h3 id="sg-config-modal-title" class="text-base font-bold">Remote Configuration</h3>
                <p class="text-xs text-[#5d7569] dark:text-[#86a495]">Retrieved and validated by ESP32 on wakeup before sensor/alert evaluation.</p>
            </div>
            <button type="button" data-close-config class="rounded-lg p-1 text-[#60786c] hover:bg-emerald-50 dark:hover:bg-[#172b22]">✕</button>
        </div>

        <form id="sg-config-form" class="mt-5 space-y-6">
            <!-- Profile & Sleep Intervals -->
            <div>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h4 class="text-xs font-bold uppercase tracking-wider text-emerald-700 dark:text-emerald-400">1. Operating Profile &amp; Adaptive Deep Sleep</h4>
                    <div class="flex gap-2">
                        <button type="button" data-apply-profile="demo" class="sg-btn-secondary !px-2.5 !py-1 text-xs">Apply Demo (60/30/15s)</button>
                        <button type="button" data-apply-profile="power_saving" class="sg-btn-secondary !px-2.5 !py-1 text-xs">Apply Power Saving (900/300/120s)</button>
                    </div>
                </div>
                <div class="mt-3 grid gap-3 sm:grid-cols-4">
                    <div>
                        <label class="mb-1 block text-xs font-medium">Profile</label>
                        <select name="operating_profile" class="sg-input">
                            <option value="demo">Demo Mode</option>
                            <option value="power_saving">Power Saving</option>
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Normal Sleep (s)</label>
                        <input name="sleep_normal_sec" type="number" min="15" max="86400" class="sg-input font-mono">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Warning Sleep (s)</label>
                        <input name="sleep_warning_sec" type="number" min="15" max="86400" class="sg-input font-mono">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Critical Sleep (s)</label>
                        <input name="sleep_critical_sec" type="number" min="15" max="86400" class="sg-input font-mono">
                    </div>
                </div>
            </div>

            <!-- Provisional Soil Calibration -->
            <div class="rounded-xl border border-amber-500/30 bg-amber-500/5 p-4">
                <h4 class="text-xs font-bold uppercase tracking-wider text-amber-800 dark:text-amber-300">2. Soil Sensor Calibration (Provisional Until Physical Check)</h4>
                <div class="mt-3 grid gap-3 sm:grid-cols-3">
                    <div>
                        <label class="mb-1 block text-xs font-medium">Dry Air Raw ADC</label>
                        <input name="soil_dry_raw" type="number" min="1" max="4094" class="sg-input font-mono">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Wet Water Raw ADC</label>
                        <input name="soil_wet_raw" type="number" min="1" max="4094" class="sg-input font-mono">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Calibration Notes</label>
                        <input name="soil_calibration_notes" type="text" class="sg-input" placeholder="e.g. Verified in air + wet soil">
                    </div>
                </div>
                <label class="mt-3 flex items-center gap-2 text-xs font-medium">
                    <input type="checkbox" name="soil_calibration_verified" class="rounded border-amber-500 text-emerald-700">
                    <span>Mark calibration as verified using the physical soil moisture sensor</span>
                </label>
            </div>

            <!-- Sensor Thresholds -->
            <div>
                <h4 class="text-xs font-bold uppercase tracking-wider text-emerald-700 dark:text-emerald-400">3. Alert Thresholds</h4>
                <div class="mt-3 grid gap-3 sm:grid-cols-4">
                    <div><label class="mb-1 block text-xs">Temp Crit Low (°C)</label><input name="temp_crit_low" type="number" step="0.5" class="sg-input font-mono"></div>
                    <div><label class="mb-1 block text-xs">Temp Warn Low (°C)</label><input name="temp_warn_low" type="number" step="0.5" class="sg-input font-mono"></div>
                    <div><label class="mb-1 block text-xs">Temp Warn High (°C)</label><input name="temp_warn_high" type="number" step="0.5" class="sg-input font-mono"></div>
                    <div><label class="mb-1 block text-xs">Temp Crit High (°C)</label><input name="temp_crit_high" type="number" step="0.5" class="sg-input font-mono"></div>

                    <div><label class="mb-1 block text-xs">Hum Crit Low (%)</label><input name="humidity_crit_low" type="number" step="0.5" class="sg-input font-mono"></div>
                    <div><label class="mb-1 block text-xs">Hum Warn Low (%)</label><input name="humidity_warn_low" type="number" step="0.5" class="sg-input font-mono"></div>
                    <div><label class="mb-1 block text-xs">Hum Warn High (%)</label><input name="humidity_warn_high" type="number" step="0.5" class="sg-input font-mono"></div>
                    <div><label class="mb-1 block text-xs">Hum Crit High (%)</label><input name="humidity_crit_high" type="number" step="0.5" class="sg-input font-mono"></div>

                    <div><label class="mb-1 block text-xs">Soil Crit Low (%)</label><input name="soil_crit_low" type="number" step="0.5" class="sg-input font-mono"></div>
                    <div><label class="mb-1 block text-xs">Soil Warn Low (%)</label><input name="soil_warn_low" type="number" step="0.5" class="sg-input font-mono"></div>
                    <div><label class="mb-1 block text-xs">Soil Warn High (%)</label><input name="soil_warn_high" type="number" step="0.5" class="sg-input font-mono"></div>
                </div>
            </div>

            <!-- Heuristic Weights & Notification Channels -->
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <div class="flex items-center justify-between">
                        <h4 class="text-xs font-bold uppercase tracking-wider text-emerald-700 dark:text-emerald-400">4. Health Score Weights</h4>
                        <span class="text-xs">Total: <span id="sg-weight-sum">100%</span></span>
                    </div>
                    <div class="mt-2 grid grid-cols-3 gap-2">
                        <div><label class="mb-1 block text-xs">Soil %</label><input name="weight_soil" type="number" min="0" max="100" class="sg-input font-mono"></div>
                        <div><label class="mb-1 block text-xs">Temp %</label><input name="weight_temp" type="number" min="0" max="100" class="sg-input font-mono"></div>
                        <div><label class="mb-1 block text-xs">Humidity %</label><input name="weight_humidity" type="number" min="0" max="100" class="sg-input font-mono"></div>
                    </div>
                </div>

                <div>
                    <h4 class="text-xs font-bold uppercase tracking-wider text-emerald-700 dark:text-emerald-400">5. Edge Notifications &amp; Cooldown</h4>
                    <div class="mt-2 flex flex-wrap gap-4 text-xs">
                        <label class="flex items-center gap-1.5"><input type="checkbox" name="email_enabled" class="rounded text-emerald-700"> SMTP Email</label>
                        <label class="flex items-center gap-1.5"><input type="checkbox" name="telegram_enabled" class="rounded text-emerald-700"> Telegram</label>
                        <label class="flex items-center gap-1.5"><input type="checkbox" name="ntfy_enabled" class="rounded text-emerald-700"> ntfy</label>
                    </div>
                    <div class="mt-2">
                        <label class="mb-1 block text-xs">Notification Cooldown (seconds)</label>
                        <input name="alert_cooldown_sec" type="number" min="0" max="86400" class="sg-input font-mono">
                    </div>
                </div>
            </div>

            <details class="rounded-xl border border-[#e0e8dd] p-3 text-xs dark:border-[#1c3027]">
                <summary class="cursor-pointer font-semibold">Preview ESP32 JSON Payload (GET /api/v1/device/config)</summary>
                <pre id="sg-config-json-preview" class="mt-2 max-h-48 overflow-auto rounded-lg bg-[#0a1410] p-3 font-mono text-[11px] text-emerald-300"></pre>
            </details>

            <div class="flex justify-end gap-2 border-t border-[#e2eae0] pt-4 dark:border-[#1c3027]">
                <button type="button" data-close-config class="sg-btn-secondary">Cancel</button>
                <button type="submit" class="sg-btn-primary">Save &amp; Increment Config Version</button>
            </div>
        </form>
    </div>
</div>
@endsection
