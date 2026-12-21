@extends('layouts.app')

@section('title', 'Alert Center')
@section('header_title', 'Alert Center')

@section('content')
<div id="sg-alerts-page" class="space-y-6">
    <!-- Summary Strip -->
    <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div class="sg-card p-5">
            <div class="text-xs font-semibold uppercase tracking-wider text-[#5b7367] dark:text-[#89a798]">Active Alerts</div>
            <div id="sg-count-active" class="sg-kpi-value mt-2 font-mono text-3xl font-bold text-rose-600 dark:text-rose-400">0</div>
        </div>
        <div class="sg-card p-5">
            <div class="text-xs font-semibold uppercase tracking-wider text-[#5b7367] dark:text-[#89a798]">Critical Active</div>
            <div id="sg-count-critical" class="sg-kpi-value mt-2 font-mono text-3xl font-bold text-rose-700 dark:text-rose-300">0</div>
        </div>
        <div class="sg-card p-5">
            <div class="text-xs font-semibold uppercase tracking-wider text-[#5b7367] dark:text-[#89a798]">Acknowledged</div>
            <div id="sg-count-ack" class="sg-kpi-value mt-2 font-mono text-3xl font-bold text-amber-600 dark:text-amber-400">0</div>
        </div>
        <div class="sg-card p-5">
            <div class="text-xs font-semibold uppercase tracking-wider text-[#5b7367] dark:text-[#89a798]">Resolved</div>
            <div id="sg-count-resolved" class="sg-kpi-value mt-2 font-mono text-3xl font-bold text-emerald-700 dark:text-emerald-400">0</div>
        </div>
    </section>

    <!-- Filters & Alert Table -->
    <section class="sg-card overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-[#e2eae0] p-4 sm:p-5 dark:border-[#1c2e26]">
            <div>
                <h2 class="text-sm font-bold">Deduplicated Alert Log</h2>
                <p class="text-xs text-[#5d7569] dark:text-[#86a495]">Backend owns persistent alert records; edge SMTP, Telegram, and ntfy deliveries are attached per alert.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <select id="sg-alert-device-filter" class="sg-input !w-auto !py-1.5 text-xs">
                    <option value="">All Devices</option>
                    @foreach ($devices as $d)
                        <option value="{{ $d->id }}">{{ $d->name }}</option>
                    @endforeach
                </select>
                <select id="sg-alert-status-filter" class="sg-input !w-auto !py-1.5 text-xs">
                    <option value="">All Statuses</option>
                    <option value="active" selected>Active</option>
                    <option value="acknowledged">Acknowledged</option>
                    <option value="resolved">Resolved</option>
                </select>
                <select id="sg-alert-severity-filter" class="sg-input !w-auto !py-1.5 text-xs">
                    <option value="">All Severities</option>
                    <option value="critical">Critical</option>
                    <option value="warning">Warning</option>
                    <option value="info">Info</option>
                </select>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full text-left text-sm">
                <thead class="bg-[#f5f8f3] text-[11px] font-semibold uppercase tracking-wider text-[#587064] dark:bg-[#0a1410] dark:text-[#82a091]">
                    <tr>
                        <th class="px-4 py-3">Condition</th>
                        <th class="px-4 py-3">Device</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3">Edge Channels</th>
                        <th class="px-4 py-3">Triggered</th>
                        <th class="px-4 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="sg-alerts-tbody">
                    <tr>
                        <td colspan="6" class="px-4 py-10 text-center text-sm text-[#587064]">Loading alerts...</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
