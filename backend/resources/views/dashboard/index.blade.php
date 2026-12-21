@extends('layouts.app')

@section('title', 'Live Telemetry')
@section('header_title', 'Live Telemetry & Energy Overview')

@section('header_actions')
    @if ($devices->isNotEmpty())
        <select id="sg-device-selector" class="sg-input !w-auto max-w-[200px] !py-1.5 text-xs font-medium sm:max-w-[240px]">
            @foreach ($devices as $dev)
                <option value="{{ $dev->id }}" @selected($selectedDevice && $selectedDevice->id === $dev->id)>
                    {{ $dev->name }} ({{ $presenceMap[$dev->id]['status'] ?? 'offline' }})
                </option>
            @endforeach
        </select>

        <select id="sg-refresh-interval" class="sg-input hidden !w-auto !py-1.5 text-xs sm:block" title="Auto-refresh interval">
            <option value="15000">Refresh 15s</option>
            <option value="30000" selected>Refresh 30s</option>
            <option value="60000">Refresh 60s</option>
            <option value="0">Manual</option>
        </select>

        <button id="sg-manual-refresh" type="button" class="sg-btn-secondary !px-3 !py-1.5 text-xs">
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/></svg>
            <span class="hidden sm:inline">Refresh</span>
        </button>
    @endif
@endsection

@section('content')
@if (! $selectedDevice)
    <div class="sg-card p-10 text-center">
        <h2 class="text-lg font-bold">No ESP32 Devices Registered Yet</h2>
        <p class="mt-2 text-sm text-[#546d60] dark:text-[#8aa899]">Register your first Smart Garden ESP32 node to generate an API token and begin streaming telemetry.</p>
        <a href="{{ route('dashboard.devices') }}" class="sg-btn-primary mt-5">Go to Device Management</a>
    </div>
@else
    <div id="sg-overview-page" data-device-id="{{ $selectedDevice->id }}" class="space-y-6">
        <!-- Hero Device Presence & Sync Strip -->
        <section class="sg-card p-5 sm:p-6">
            <div class="flex flex-col justify-between gap-4 lg:flex-row lg:items-center">
                <div>
                    <div class="flex flex-wrap items-center gap-2.5">
                        <h2 id="sg-hero-name" class="text-xl font-bold tracking-tight sm:text-2xl">{{ $selectedDevice->name }}</h2>
                        <span id="sg-hero-synthetic" class="@if (! $selectedDevice->is_synthetic) hidden @endif rounded-md border border-amber-500/35 bg-amber-500/15 px-2 py-0.5 font-mono text-[10px] font-bold uppercase text-amber-800 dark:text-amber-300">
                            Synthetic Demo Node
                        </span>
                        <div id="sg-hero-presence"></div>
                        <div id="sg-hero-profile"></div>
                    </div>
                    <p id="sg-hero-meta" class="mt-1.5 font-mono text-xs text-[#5b7367] dark:text-[#88a697]">
                        {{ $selectedDevice->uid }} · {{ $selectedDevice->location ?? 'Unassigned' }}
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-4 text-xs sm:gap-6">
                    <div>
                        <div class="text-[11px] uppercase tracking-wider text-[#6a8175]">Last Sync</div>
                        <div id="sg-hero-sync" class="sg-kpi-value mt-0.5 font-mono font-semibold">—</div>
                    </div>
                    <div>
                        <div class="text-[11px] uppercase tracking-wider text-[#6a8175]">Wi-Fi Signal</div>
                        <div id="sg-hero-rssi" class="sg-kpi-value mt-0.5 font-mono font-semibold">—</div>
                    </div>
                    <a href="{{ route('dashboard.devices') }}" class="sg-btn-secondary !py-1.5 text-xs">
                        Configure Node
                    </a>
                </div>
            </div>

            <div id="sg-provisional-cal-banner" class="mt-4 @if ($selectedDevice->config?->soil_calibration_verified) hidden @endif flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-500/35 bg-amber-500/10 px-4 py-2.5 text-xs text-amber-950 dark:text-amber-200">
                <div class="flex items-center gap-2">
                    <span class="rounded bg-amber-500/25 px-1.5 py-0.5 font-mono text-[10px] font-bold uppercase">Provisional Calibration</span>
                    <span>{{ $calibrationNotice }}</span>
                </div>
                <a href="{{ route('dashboard.devices') }}" class="font-semibold underline decoration-amber-600/60 underline-offset-2">Verify in Device Config →</a>
            </div>
        </section>

        <!-- Primary Sensor & Plant Health Grid -->
        <section class="grid gap-4 md:grid-cols-2 xl:grid-cols-12">
            <!-- Plant Health Heuristic Card -->
            <div class="sg-card flex flex-col justify-between p-5 xl:col-span-4">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <div class="text-xs font-semibold uppercase tracking-wider text-[#5b7367] dark:text-[#89a798]">Plant Health Score</div>
                        <div class="mt-1 flex items-center gap-2">
                            <span id="sg-health-status" class="inline-flex rounded-full bg-slate-500/15 px-2.5 py-0.5 text-xs font-semibold text-slate-600 dark:text-slate-300">Loading</span>
                            <span class="rounded bg-violet-500/10 px-2 py-0.5 font-mono text-[10px] font-semibold uppercase text-violet-700 dark:text-violet-300">Heuristic</span>
                        </div>
                    </div>
                </div>

                <div class="my-4 flex items-center gap-5">
                    <div class="relative flex h-24 w-24 shrink-0 items-center justify-center">
                        <svg class="h-24 w-24 -rotate-90" viewBox="0 0 100 100">
                            <circle cx="50" cy="50" r="42" fill="none" stroke="currentColor" stroke-width="8" class="text-[#e3ebe0] dark:text-[#192b23]" />
                            <circle id="sg-health-ring" cx="50" cy="50" r="42" fill="none" stroke="#10b981" stroke-width="8" stroke-linecap="round" style="transition: stroke-dashoffset 400ms ease, stroke 300ms ease;" />
                        </svg>
                        <div class="absolute inset-0 flex flex-col items-center justify-center">
                            <span id="sg-health-score" class="sg-kpi-value font-mono text-2xl font-bold">—</span>
                            <span class="text-[10px] text-[#6a8175]">/ 100</span>
                        </div>
                    </div>

                    <div class="min-w-0 flex-1 space-y-2">
                        <p id="sg-health-summary" class="text-xs leading-relaxed text-[#385044] dark:text-[#b4cdc0]">Loading breakdown...</p>
                        <div id="sg-health-breakdown" class="space-y-1 border-t border-[#e2eae0] pt-2 dark:border-[#1c3027]"></div>
                    </div>
                </div>

                <p class="rounded-lg bg-[#f4f7f2] px-3 py-2 text-[11px] leading-snug text-[#5a7266] dark:bg-[#0a1410] dark:text-[#84a293]">
                    {{ $healthDisclaimer }}
                </p>
            </div>

            <!-- 4 Hardware Sensor KPI Cards -->
            <div class="grid gap-4 sm:grid-cols-2 xl:col-span-8">
                <div class="sg-card flex flex-col justify-between p-5">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold uppercase tracking-wider text-[#5b7367] dark:text-[#89a798]">Temperature</span>
                        <span class="rounded-lg bg-orange-500/12 px-2 py-0.5 font-mono text-[11px] font-semibold text-orange-700 dark:text-orange-300">DHT11</span>
                    </div>
                    <div id="sg-kpi-temp" class="sg-kpi-value mt-4 font-mono text-4xl font-bold tracking-tight">—</div>
                    <div class="mt-4 flex items-center justify-between text-xs text-[#60786c] dark:text-[#89a798]">
                        <span>Ambient air sensor</span>
                        <span class="font-mono">Ideal: {{ $selectedDevice->config?->temp_warn_low ?? 12 }}–{{ $selectedDevice->config?->temp_warn_high ?? 32 }}°C</span>
                    </div>
                </div>

                <div class="sg-card flex flex-col justify-between p-5">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold uppercase tracking-wider text-[#5b7367] dark:text-[#89a798]">Humidity</span>
                        <span class="rounded-lg bg-sky-500/12 px-2 py-0.5 font-mono text-[11px] font-semibold text-sky-700 dark:text-sky-300">DHT11</span>
                    </div>
                    <div id="sg-kpi-humidity" class="sg-kpi-value mt-4 font-mono text-4xl font-bold tracking-tight">—</div>
                    <div class="mt-4 flex items-center justify-between text-xs text-[#60786c] dark:text-[#89a798]">
                        <span>Relative humidity</span>
                        <span class="font-mono">Ideal: {{ $selectedDevice->config?->humidity_warn_low ?? 30 }}–{{ $selectedDevice->config?->humidity_warn_high ?? 80 }}%</span>
                    </div>
                </div>

                <div class="sg-card flex flex-col justify-between p-5">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold uppercase tracking-wider text-[#5b7367] dark:text-[#89a798]">Soil Moisture</span>
                        <span id="sg-kpi-soil-cal-tag" class="rounded-md bg-amber-500/15 px-2 py-0.5 text-[11px] font-semibold text-amber-800 dark:text-amber-300">Provisional</span>
                    </div>
                    <div id="sg-kpi-soil-pct" class="sg-kpi-value mt-4 font-mono text-4xl font-bold tracking-tight">—</div>
                    <div class="mt-4 flex items-center justify-between text-xs text-[#60786c] dark:text-[#89a798]">
                        <span id="sg-kpi-soil-raw" class="font-mono">Raw ADC: —</span>
                        <span class="font-mono">Warn &lt; {{ $selectedDevice->config?->soil_warn_low ?? 35 }}%</span>
                    </div>
                </div>

                <div class="sg-card flex flex-col justify-between p-5">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold uppercase tracking-wider text-[#5b7367] dark:text-[#89a798]">Potentiometer</span>
                        <span class="rounded-lg bg-yellow-500/15 px-2 py-0.5 font-mono text-[11px] font-semibold text-yellow-800 dark:text-yellow-300">12-bit ADC</span>
                    </div>
                    <div id="sg-kpi-pot" class="sg-kpi-value mt-4 font-mono text-4xl font-bold tracking-tight">—</div>
                    <div class="mt-3">
                        <div class="h-2 w-full overflow-hidden rounded-full bg-[#e4ece1] dark:bg-[#192b23]">
                            <div id="sg-kpi-pot-bar" class="h-full rounded-full bg-gradient-to-r from-emerald-500 to-amber-400 transition-all duration-300" style="width: 0%"></div>
                        </div>
                        <div id="sg-kpi-pot-pct" class="mt-2 font-mono text-xs text-[#60786c] dark:text-[#89a798]">—</div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Historical Range Filter & CSV Export Bar -->
        <section class="sg-card p-4 sm:p-5">
            <div class="flex flex-col justify-between gap-3 lg:flex-row lg:items-center">
                <div class="flex flex-wrap items-center gap-2">
                    <div class="inline-flex rounded-xl border border-[#dce4d9] bg-[#f5f8f3] p-1 dark:border-[#1e3229] dark:bg-[#0a1410]">
                        @foreach (['1h' => '1H', '6h' => '6H', '24h' => '24H', '7d' => '7D', '30d' => '30D'] as $key => $label)
                            <button type="button" data-range-btn="{{ $key }}">{{ $label }}</button>
                        @endforeach
                    </div>

                    <div class="flex flex-wrap items-center gap-1.5 text-xs">
                        <input id="sg-custom-from" type="datetime-local" class="sg-input !w-auto !py-1.5 text-xs" aria-label="From date">
                        <span class="text-[#6a8175]">to</span>
                        <input id="sg-custom-to" type="datetime-local" class="sg-input !w-auto !py-1.5 text-xs" aria-label="To date">
                        <button id="sg-apply-custom-range" type="button" class="sg-btn-secondary !py-1.5 text-xs">Apply</button>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <span id="sg-readings-count" class="font-mono text-xs text-[#5d7569] dark:text-[#89a798]">Loading...</span>
                    <a id="sg-export-csv" href="#" class="sg-btn-primary !py-1.5 text-xs">
                        <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        <span>Export CSV</span>
                    </a>
                </div>
            </div>
            <div id="sg-latest-timestamp" class="mt-3 border-t border-[#e4ece1] pt-2.5 font-mono text-[11px] text-[#5e766a] dark:border-[#1b2e26] dark:text-[#85a394]">
                —
            </div>
        </section>

        <!-- Charts Grid -->
        <section class="grid gap-5 xl:grid-cols-2">
            <div class="sg-card p-5">
                <div class="mb-4 flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-bold">Temperature &amp; Humidity Trend</h3>
                        <p class="text-xs text-[#5d7569] dark:text-[#86a495]">Dual-axis DHT11 historical series</p>
                    </div>
                </div>
                <div class="h-72"><canvas id="sg-chart-temp-hum"></canvas></div>
            </div>

            <div class="sg-card p-5">
                <div class="mb-4 flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-bold">Soil Moisture &amp; Plant Health Heuristic</h3>
                        <p class="text-xs text-[#5d7569] dark:text-[#86a495]">Calibrated moisture (%) vs. 0–100 environmental score</p>
                    </div>
                </div>
                <div class="h-72"><canvas id="sg-chart-soil-health"></canvas></div>
            </div>

            <div class="sg-card p-5 xl:col-span-2">
                <div class="mb-4 flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-bold">Potentiometer Auxiliary Input</h3>
                        <p class="text-xs text-[#5d7569] dark:text-[#86a495]">Raw 12-bit ADC readings (0–4095)</p>
                    </div>
                </div>
                <div class="h-52"><canvas id="sg-chart-pot"></canvas></div>
            </div>
        </section>

        <!-- Alerts & Sync Diagnostics Split -->
        <section class="grid gap-5 lg:grid-cols-2">
            <div class="sg-card p-5">
                <div class="mb-4 flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-bold">Device Alerts</h3>
                        <p class="text-xs text-[#5d7569] dark:text-[#86a495]">Deduplicated backend alerts (stale buffered readings excluded)</p>
                    </div>
                    <a href="{{ route('dashboard.alerts') }}" class="text-xs font-semibold text-emerald-700 hover:underline dark:text-emerald-400">Open Alert Center →</a>
                </div>
                <div id="sg-recent-alerts" class="space-y-3"></div>
            </div>

            <div class="sg-card p-5">
                <div class="mb-4 flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-bold">Connection History &amp; Diagnostics</h3>
                        <p class="text-xs text-[#5d7569] dark:text-[#86a495]">Adaptive sleep cycles, offline batch syncs, and fault logs</p>
                    </div>
                </div>
                <div id="sg-recent-events" class="space-y-2.5"></div>
            </div>
        </section>
    </div>
@endif
@endsection
