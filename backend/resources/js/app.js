import Chart from 'chart.js/auto';

const csrfToken = () =>
    document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

async function apiFetch(url, options = {}) {
    const headers = {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken(),
        ...(options.body ? { 'Content-Type': 'application/json' } : {}),
        ...(options.headers || {}),
    };
    const response = await fetch(url, {
        credentials: 'same-origin',
        ...options,
        headers,
    });
    const text = await response.text();
    let json = {};
    try {
        json = text ? JSON.parse(text) : {};
    } catch {
        json = { message: text };
    }
    if (!response.ok) {
        const err = new Error(json.message || `Request failed (${response.status})`);
        err.status = response.status;
        err.data = json;
        throw err;
    }
    return json;
}

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function formatDateTime(iso) {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    return d.toLocaleString(undefined, {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    });
}

function formatDuration(sec) {
    if (sec === null || sec === undefined) return '—';
    const s = Math.max(0, Math.round(Number(sec)));
    if (s < 60) return `${s}s`;
    const m = Math.floor(s / 60);
    const r = s % 60;
    if (m < 60) return r > 0 ? `${m}m ${r}s` : `${m}m`;
    const h = Math.floor(m / 60);
    const rm = m % 60;
    return rm > 0 ? `${h}h ${rm}m` : `${h}h`;
}

function showToast(message, variant = 'success') {
    const container = document.getElementById('sg-toast-root');
    if (!container) return;
    const el = document.createElement('div');
    const palette = {
        success: 'border-emerald-500/40 bg-emerald-950 text-emerald-100 dark:bg-emerald-900',
        error: 'border-rose-500/40 bg-rose-950 text-rose-100 dark:bg-rose-900',
        info: 'border-teal-500/40 bg-slate-900 text-slate-100',
    };
    el.className = `pointer-events-auto flex items-center gap-2.5 rounded-xl border px-4 py-3 text-sm font-medium shadow-xl transition-all duration-200 ${palette[variant] || palette.info}`;
    el.textContent = message;
    container.appendChild(el);
    setTimeout(() => {
        el.classList.add('opacity-0', 'translate-y-2');
        setTimeout(() => el.remove(), 220);
    }, 3600);
}

function isDarkMode() {
    return document.documentElement.classList.contains('dark');
}

function chartPalette() {
    const dark = isDarkMode();
    return {
        grid: dark ? 'rgba(148, 189, 168, 0.11)' : 'rgba(20, 48, 34, 0.08)',
        tick: dark ? '#8fb0a0' : '#4d6659',
        tooltipBg: dark ? '#0b1712' : '#11221a',
        tooltipBorder: dark ? '#244033' : '#1f3b2e',
        temp: dark ? '#fb923c' : '#ea580c',
        tempFill: dark ? 'rgba(251, 146, 60, 0.14)' : 'rgba(234, 88, 12, 0.10)',
        humidity: dark ? '#38bdf8' : '#0284c7',
        humidityFill: dark ? 'rgba(56, 189, 248, 0.12)' : 'rgba(2, 132, 199, 0.09)',
        soil: dark ? '#34d399' : '#059669',
        soilFill: dark ? 'rgba(52, 211, 153, 0.16)' : 'rgba(5, 150, 105, 0.11)',
        health: dark ? '#a78bfa' : '#7c3aed',
        pot: dark ? '#facc15' : '#ca8a04',
        potFill: dark ? 'rgba(250, 204, 21, 0.14)' : 'rgba(202, 138, 4, 0.10)',
    };
}

function initThemeAndNavigation() {
    const toggleBtns = document.querySelectorAll('[data-theme-toggle]');
    toggleBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            const dark = document.documentElement.classList.toggle('dark');
            localStorage.setItem('sg-theme', dark ? 'dark' : 'light');
            window.dispatchEvent(new CustomEvent('sg:theme-changed', { detail: { dark } }));
        });
    });

    const mobileOpen = document.getElementById('sg-mobile-menu-open');
    const mobileClose = document.getElementById('sg-mobile-menu-close');
    const mobileDrawer = document.getElementById('sg-mobile-drawer');
    const mobileBackdrop = document.getElementById('sg-mobile-backdrop');

    const closeDrawer = () => {
        mobileDrawer?.classList.add('-translate-x-full');
        mobileBackdrop?.classList.add('hidden');
    };
    const openDrawer = () => {
        mobileDrawer?.classList.remove('-translate-x-full');
        mobileBackdrop?.classList.remove('hidden');
    };

    mobileOpen?.addEventListener('click', openDrawer);
    mobileClose?.addEventListener('click', closeDrawer);
    mobileBackdrop?.addEventListener('click', closeDrawer);
}

/* ============================================================================
 * DASHBOARD OVERVIEW PAGE
 * ========================================================================== */
function initOverviewPage() {
    const root = document.getElementById('sg-overview-page');
    if (!root) return;

    const state = {
        deviceId: Number(root.dataset.deviceId || 0),
        range: '24h',
        from: '',
        to: '',
        refreshMs: 30000,
        timer: null,
        charts: {},
        lastReadings: [],
    };

    const deviceSelect = document.getElementById('sg-device-selector');
    const refreshSelect = document.getElementById('sg-refresh-interval');
    const manualRefreshBtn = document.getElementById('sg-manual-refresh');
    const exportCsvLink = document.getElementById('sg-export-csv');
    const rangeButtons = document.querySelectorAll('[data-range-btn]');
    const customFrom = document.getElementById('sg-custom-from');
    const customTo = document.getElementById('sg-custom-to');
    const applyCustomBtn = document.getElementById('sg-apply-custom-range');

    function updateCsvHref() {
        if (!exportCsvLink || !state.deviceId) return;
        const params = new URLSearchParams();
        if (state.range === 'custom' && state.from && state.to) {
            params.set('from', state.from);
            params.set('to', state.to);
        } else {
            params.set('range', state.range);
        }
        exportCsvLink.href = `/api/v1/devices/${state.deviceId}/readings/export.csv?${params.toString()}`;
    }

    function setActiveRangeButton(range) {
        rangeButtons.forEach((btn) => {
            const active = btn.dataset.rangeBtn === range;
            btn.className = active
                ? 'rounded-lg bg-emerald-700 px-3 py-1.5 text-xs font-semibold text-white shadow-xs dark:bg-emerald-600'
                : 'rounded-lg px-3 py-1.5 text-xs font-medium text-[#4a6256] transition hover:bg-emerald-50 hover:text-emerald-900 dark:text-[#96b4a5] dark:hover:bg-[#172a22] dark:hover:text-emerald-200';
        });
    }

    function presenceBadgeHtml(presence) {
        if (!presence) return '';
        const map = {
            online: {
                cls: 'border-emerald-500/30 bg-emerald-500/12 text-emerald-800 dark:text-emerald-300',
                dot: 'bg-emerald-500 animate-pulse',
            },
            sleeping: {
                cls: 'border-sky-500/30 bg-sky-500/12 text-sky-800 dark:text-sky-300',
                dot: 'bg-sky-500',
            },
            offline: {
                cls: 'border-rose-500/30 bg-rose-500/12 text-rose-800 dark:text-rose-300',
                dot: 'bg-rose-500',
            },
        };
        const style = map[presence.status] || map.offline;
        const extra =
            presence.status === 'sleeping' && presence.seconds_until_wake !== null
                ? ` · next wake ~${formatDuration(presence.seconds_until_wake)}`
                : presence.is_overdue
                  ? ` · overdue ${formatDuration(presence.overdue_seconds)}`
                  : '';

        return `<span class="inline-flex items-center gap-2 rounded-full border px-3 py-1 text-xs font-semibold ${style.cls}">
            <span class="h-2 w-2 rounded-full ${style.dot}"></span>
            ${escapeHtml(presence.label)}${escapeHtml(extra)}
        </span>`;
    }

    function renderHeroAndKpis(device, config) {
        const heroName = document.getElementById('sg-hero-name');
        const heroMeta = document.getElementById('sg-hero-meta');
        const heroPresence = document.getElementById('sg-hero-presence');
        const heroProfile = document.getElementById('sg-hero-profile');
        const heroSync = document.getElementById('sg-hero-sync');
        const heroRssi = document.getElementById('sg-hero-rssi');
        const heroSynthetic = document.getElementById('sg-hero-synthetic');
        const calBanner = document.getElementById('sg-provisional-cal-banner');

        if (heroName) heroName.textContent = device.name;
        if (heroMeta) {
            heroMeta.textContent = `${device.uid} · ${device.location || 'Unassigned location'} · FW ${device.firmware_version || 'unreported'}`;
        }
        if (heroPresence) heroPresence.innerHTML = presenceBadgeHtml(device.presence);
        if (heroProfile) {
            const isDemo = device.operating_profile === 'demo';
            const sleepLabel = config
                ? `${config.sleep_normal_sec}s / ${config.sleep_warning_sec}s / ${config.sleep_critical_sec}s`
                : formatDuration(device.expected_sleep_sec);
            heroProfile.innerHTML = `<span class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium ${
                isDemo
                    ? 'border-amber-500/35 bg-amber-500/12 text-amber-800 dark:text-amber-300'
                    : 'border-teal-500/35 bg-teal-500/12 text-teal-800 dark:text-teal-300'
            }">${isDemo ? 'Demo Mode' : 'Power Saving'} (${escapeHtml(sleepLabel)})</span>`;
        }
        if (heroSync) heroSync.textContent = formatDateTime(device.last_sync_at || device.last_seen_at);
        if (heroRssi) heroRssi.textContent = device.last_rssi !== null ? `${device.last_rssi} dBm` : '—';
        if (heroSynthetic) heroSynthetic.classList.toggle('hidden', !device.is_synthetic);
        if (calBanner) calBanner.classList.toggle('hidden', Boolean(device.soil_calibration_verified));

        const r = device.latest_reading;
        const setText = (id, text) => {
            const el = document.getElementById(id);
            if (el) el.textContent = text;
        };

        setText('sg-kpi-temp', r && r.temperature_c !== null ? `${Number(r.temperature_c).toFixed(1)}°C` : '—');
        setText('sg-kpi-humidity', r && r.humidity_pct !== null ? `${Number(r.humidity_pct).toFixed(1)}%` : '—');
        setText('sg-kpi-soil-pct', r && r.soil_pct !== null ? `${Number(r.soil_pct).toFixed(1)}%` : '—');
        setText('sg-kpi-soil-raw', r && r.soil_raw !== null ? `Raw ADC: ${r.soil_raw} / 4095` : 'Raw ADC: —');
        setText('sg-kpi-pot', r && r.potentiometer_raw !== null ? `${r.potentiometer_raw}` : '—');
        const potPct = r && r.potentiometer_raw !== null ? Math.round((r.potentiometer_raw / 4095) * 100) : 0;
        setText('sg-kpi-pot-pct', r && r.potentiometer_raw !== null ? `${potPct}% of 12-bit scale` : '—');
        const potBar = document.getElementById('sg-kpi-pot-bar');
        if (potBar) potBar.style.width = `${potPct}%`;

        const calTag = document.getElementById('sg-kpi-soil-cal-tag');
        if (calTag) {
            calTag.textContent = device.soil_calibration_verified ? 'Verified Calibration' : 'Provisional Calibration';
            calTag.className = device.soil_calibration_verified
                ? 'rounded-md bg-emerald-500/15 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 dark:text-emerald-300'
                : 'rounded-md bg-amber-500/15 px-2 py-0.5 text-[11px] font-semibold text-amber-800 dark:text-amber-300';
        }

        // Plant Health Score Gauge
        const score = r && r.health_score !== null ? Number(r.health_score) : null;
        setText('sg-health-score', score !== null ? String(score) : '—');
        const statusEl = document.getElementById('sg-health-status');
        const ringEl = document.getElementById('sg-health-ring');
        const summaryEl = document.getElementById('sg-health-summary');

        const statusMap = {
            healthy: { label: 'Healthy Band', color: '#10b981', pill: 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300' },
            warning: { label: 'Warning Band', color: '#f59e0b', pill: 'bg-amber-500/15 text-amber-800 dark:text-amber-300' },
            critical: { label: 'Critical Band', color: '#ef4444', pill: 'bg-rose-500/15 text-rose-700 dark:text-rose-300' },
            unknown: { label: 'Unavailable', color: '#64748b', pill: 'bg-slate-500/15 text-slate-600 dark:text-slate-300' },
        };
        const st = statusMap[r?.health_status || 'unknown'] || statusMap.unknown;

        if (statusEl) {
            statusEl.textContent = st.label;
            statusEl.className = `inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold ${st.pill}`;
        }
        if (ringEl) {
            const circumference = 2 * Math.PI * 42;
            const offset = score !== null ? circumference * (1 - Math.max(0, Math.min(100, score)) / 100) : circumference;
            ringEl.style.strokeDasharray = `${circumference}`;
            ringEl.style.strokeDashoffset = `${offset}`;
            ringEl.style.stroke = st.color;
        }
        if (summaryEl) {
            summaryEl.textContent = r?.health_summary || 'Awaiting first sensor reading.';
        }

        // Component weights breakdown
        const breakdownEl = document.getElementById('sg-health-breakdown');
        if (breakdownEl && r?.health_breakdown?.components) {
            const comps = r.health_breakdown.components;
            const rows = [
                { label: 'Soil', c: comps.soil },
                { label: 'Temp', c: comps.temperature },
                { label: 'Humidity', c: comps.humidity },
            ];
            breakdownEl.innerHTML = rows
                .map(({ label, c }) => {
                    const val = c?.score !== null && c?.score !== undefined ? `${c.score}` : '—';
                    return `<div class="flex items-center justify-between text-xs">
                        <span class="text-[#546d60] dark:text-[#8aa899]">${label} (${c?.weight ?? 0}%)</span>
                        <span class="font-mono font-semibold text-[#12211a] dark:text-[#e7f1ec]">${val}/100</span>
                    </div>`;
                })
                .join('');
        }

        // Reading timestamp & clock status indicator
        const tsEl = document.getElementById('sg-latest-timestamp');
        if (tsEl) {
            if (!r) {
                tsEl.textContent = 'No readings yet';
            } else if (r.timestamp_status === 'verified') {
                tsEl.textContent = `Measured ${formatDateTime(r.recorded_at)} (verified RTC/NTP)`;
            } else {
                tsEl.textContent = `Received ${formatDateTime(r.received_at)} — device timestamp ${r.timestamp_status} (not fabricated)`;
            }
        }
    }

    function buildCharts(readings) {
        state.lastReadings = readings;
        const p = chartPalette();

        const labels = readings.map((r) => {
            const d = new Date(r.effective_time);
            const t = d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
            const day = d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
            return state.range === '7d' || state.range === '30d' ? `${day} ${t}` : t;
        });

        const baseOptions = (extraScales = {}) => ({
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: {
                    labels: {
                        color: p.tick,
                        usePointStyle: true,
                        boxWidth: 8,
                        font: { size: 12, weight: '500' },
                    },
                },
                tooltip: {
                    backgroundColor: p.tooltipBg,
                    borderColor: p.tooltipBorder,
                    borderWidth: 1,
                    padding: 10,
                    titleColor: '#f0fdf4',
                    bodyColor: '#d1fae5',
                    callbacks: {
                        afterTitle(items) {
                            const idx = items[0]?.dataIndex;
                            const rec = readings[idx];
                            if (!rec) return '';
                            const tags = [];
                            if (rec.is_buffered) tags.push('Buffered Sync');
                            if (rec.is_stale) tags.push('Historical');
                            if (rec.timestamp_status !== 'verified') tags.push(`Clock: ${rec.timestamp_status}`);
                            return tags.length ? `[${tags.join(' · ')}]` : '';
                        },
                    },
                },
            },
            scales: {
                x: {
                    grid: { color: p.grid },
                    ticks: { color: p.tick, maxTicksLimit: 8, font: { size: 11 } },
                },
                ...extraScales,
            },
        });

        Object.values(state.charts).forEach((ch) => ch?.destroy());
        state.charts = {};

        const tempCanvas = document.getElementById('sg-chart-temp-hum');
        if (tempCanvas) {
            state.charts.tempHum = new Chart(tempCanvas, {
                type: 'line',
                data: {
                    labels,
                    datasets: [
                        {
                            label: 'Temperature (°C)',
                            data: readings.map((r) => r.temperature_c),
                            borderColor: p.temp,
                            backgroundColor: p.tempFill,
                            fill: true,
                            tension: 0.32,
                            pointRadius: readings.length > 60 ? 0 : 2.5,
                            yAxisID: 'y',
                        },
                        {
                            label: 'Humidity (%)',
                            data: readings.map((r) => r.humidity_pct),
                            borderColor: p.humidity,
                            backgroundColor: p.humidityFill,
                            fill: true,
                            tension: 0.32,
                            pointRadius: readings.length > 60 ? 0 : 2.5,
                            yAxisID: 'y1',
                        },
                    ],
                },
                options: baseOptions({
                    y: {
                        position: 'left',
                        grid: { color: p.grid },
                        ticks: { color: p.tick, callback: (v) => `${v}°C` },
                    },
                    y1: {
                        position: 'right',
                        min: 0,
                        max: 100,
                        grid: { drawOnChartArea: false },
                        ticks: { color: p.tick, callback: (v) => `${v}%` },
                    },
                }),
            });
        }

        const soilCanvas = document.getElementById('sg-chart-soil-health');
        if (soilCanvas) {
            state.charts.soilHealth = new Chart(soilCanvas, {
                type: 'line',
                data: {
                    labels,
                    datasets: [
                        {
                            label: 'Soil Moisture (%)',
                            data: readings.map((r) => r.soil_pct),
                            borderColor: p.soil,
                            backgroundColor: p.soilFill,
                            fill: true,
                            tension: 0.32,
                            pointRadius: readings.length > 60 ? 0 : 2.5,
                        },
                        {
                            label: 'Plant Health Heuristic (0–100)',
                            data: readings.map((r) => r.health_score),
                            borderColor: p.health,
                            borderDash: [5, 4],
                            fill: false,
                            tension: 0.32,
                            pointRadius: readings.length > 60 ? 0 : 2,
                        },
                    ],
                },
                options: baseOptions({
                    y: {
                        min: 0,
                        max: 100,
                        grid: { color: p.grid },
                        ticks: { color: p.tick },
                    },
                }),
            });
        }

        const potCanvas = document.getElementById('sg-chart-pot');
        if (potCanvas) {
            state.charts.pot = new Chart(potCanvas, {
                type: 'line',
                data: {
                    labels,
                    datasets: [
                        {
                            label: 'Potentiometer (12-bit ADC)',
                            data: readings.map((r) => r.potentiometer_raw),
                            borderColor: p.pot,
                            backgroundColor: p.potFill,
                            fill: true,
                            tension: 0.25,
                            pointRadius: readings.length > 60 ? 0 : 2,
                        },
                    ],
                },
                options: baseOptions({
                    y: {
                        min: 0,
                        max: 4095,
                        grid: { color: p.grid },
                        ticks: { color: p.tick },
                    },
                }),
            });
        }

        const countBadge = document.getElementById('sg-readings-count');
        if (countBadge) {
            const bufferedCount = readings.filter((r) => r.is_buffered).length;
            const missingTs = readings.filter((r) => r.timestamp_status !== 'verified').length;
            let text = `${readings.length} readings`;
            if (bufferedCount > 0) text += ` · ${bufferedCount} offline-buffered`;
            if (missingTs > 0) text += ` · ${missingTs} unverified clock`;
            countBadge.textContent = text;
        }
    }

    function renderRecentAlerts(alerts) {
        const container = document.getElementById('sg-recent-alerts');
        if (!container) return;

        if (!alerts.length) {
            container.innerHTML = `<div class="rounded-xl border border-dashed border-[#ced9ca] p-6 text-center text-sm text-[#587064] dark:border-[#243a30] dark:text-[#86a394]">No open alerts for this device.</div>`;
            return;
        }

        container.innerHTML = alerts
            .slice(0, 6)
            .map((a) => {
                const sevCls =
                    a.severity === 'critical'
                        ? 'bg-rose-500/15 text-rose-700 dark:text-rose-300'
                        : 'bg-amber-500/15 text-amber-800 dark:text-amber-300';
                return `<div class="flex flex-col gap-2 rounded-xl border border-[#e0e8dd] p-3.5 dark:border-[#1c3027]">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="rounded-md px-2 py-0.5 text-[11px] font-semibold uppercase ${sevCls}">${escapeHtml(a.severity)}</span>
                                <span class="text-sm font-semibold">${escapeHtml(a.title)}</span>
                            </div>
                            <p class="mt-1 text-xs text-[#546d60] dark:text-[#93b0a1]">${escapeHtml(a.message)}</p>
                        </div>
                        <span class="shrink-0 font-mono text-[11px] text-[#6a8175]">${formatDateTime(a.triggered_at)}</span>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-2 pt-1 text-xs">
                        <span class="text-[#6a8175]">Status: <strong class="capitalize">${escapeHtml(a.status)}</strong> · Seen ${a.occurrence_count}x</span>
                        ${
                            a.status !== 'resolved'
                                ? `<div class="flex gap-2">
                                    ${
                                        a.status === 'active'
                                            ? `<button data-quick-ack="${a.id}" class="rounded-lg border border-[#ced9ca] px-2.5 py-1 text-xs font-medium hover:bg-emerald-50 dark:border-[#253c31] dark:hover:bg-[#172b22]">Acknowledge</button>`
                                            : ''
                                    }
                                    <button data-quick-resolve="${a.id}" class="rounded-lg bg-emerald-700 px-2.5 py-1 text-xs font-medium text-white hover:bg-emerald-800">Resolve</button>
                                </div>`
                                : ''
                        }
                    </div>
                </div>`;
            })
            .join('');

        container.querySelectorAll('[data-quick-ack]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                try {
                    await apiFetch(`/api/v1/alerts/${btn.dataset.quickAck}/acknowledge`, { method: 'POST' });
                    showToast('Alert acknowledged');
                    loadAll();
                } catch (e) {
                    showToast(e.message, 'error');
                }
            });
        });

        container.querySelectorAll('[data-quick-resolve]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                try {
                    await apiFetch(`/api/v1/alerts/${btn.dataset.quickResolve}/resolve`, { method: 'POST' });
                    showToast('Alert resolved');
                    loadAll();
                } catch (e) {
                    showToast(e.message, 'error');
                }
            });
        });
    }

    function renderConnections(events, diagnostics) {
        const container = document.getElementById('sg-recent-events');
        if (!container) return;

        const merged = [
            ...events.slice(0, 8).map((ev) => ({
                time: ev.occurred_at,
                kind: 'event',
                badge: ev.event_type.replaceAll('_', ' '),
                level: ev.event_type === 'offline_detected' ? 'error' : 'info',
                detail: `${ev.sleep_sec ? `Sleep ${formatDuration(ev.sleep_sec)}` : ''}${ev.buffered_count ? ` · Buffered ${ev.buffered_count}` : ''}${ev.wifi_rssi ? ` · ${ev.wifi_rssi} dBm` : ''}`.replace(/^ · /, '') || 'Device sync recorded',
            })),
            ...diagnostics.slice(0, 5).map((d) => ({
                time: d.received_at,
                kind: 'diag',
                badge: d.code,
                level: d.level,
                detail: d.message,
            })),
        ]
            .sort((a, b) => new Date(b.time) - new Date(a.time))
            .slice(0, 10);

        if (!merged.length) {
            container.innerHTML = `<div class="rounded-xl border border-dashed border-[#ced9ca] p-6 text-center text-sm text-[#587064] dark:border-[#243a30] dark:text-[#86a394]">No connection events or diagnostics yet.</div>`;
            return;
        }

        container.innerHTML = merged
            .map((item) => {
                const badgeCls =
                    item.level === 'error' || item.level === 'critical'
                        ? 'bg-rose-500/15 text-rose-700 dark:text-rose-300'
                        : item.level === 'warning'
                          ? 'bg-amber-500/15 text-amber-800 dark:text-amber-300'
                          : 'bg-teal-500/15 text-teal-800 dark:text-teal-300';
                return `<div class="flex items-start justify-between gap-3 rounded-xl border border-[#e0e8dd] px-3.5 py-2.5 text-xs dark:border-[#1c3027]">
                    <div>
                        <span class="inline-block rounded-md px-2 py-0.5 font-mono text-[11px] font-semibold uppercase ${badgeCls}">${escapeHtml(item.badge)}</span>
                        <p class="mt-1 text-[#334b3f] dark:text-[#b4cdc0]">${escapeHtml(item.detail)}</p>
                    </div>
                    <span class="shrink-0 font-mono text-[11px] text-[#6a8175]">${formatDateTime(item.time)}</span>
                </div>`;
            })
            .join('');
    }

    async function loadAll() {
        if (!state.deviceId) return;
        updateCsvHref();

        const params = new URLSearchParams();
        if (state.range === 'custom' && state.from && state.to) {
            params.set('from', state.from);
            params.set('to', state.to);
        } else {
            params.set('range', state.range);
        }

        try {
            const [deviceRes, readingsRes, alertsRes, connRes] = await Promise.all([
                apiFetch(`/api/v1/devices/${state.deviceId}`),
                apiFetch(`/api/v1/devices/${state.deviceId}/readings?${params.toString()}`),
                apiFetch(`/api/v1/alerts?device_id=${state.deviceId}&limit=12`),
                apiFetch(`/api/v1/devices/${state.deviceId}/connections`),
            ]);

            renderHeroAndKpis(deviceRes.device, deviceRes.config);
            buildCharts(readingsRes.readings || []);
            renderRecentAlerts(alertsRes.alerts || []);
            renderConnections(connRes.connection_events || [], connRes.diagnostics || []);
        } catch (err) {
            showToast(`Refresh failed: ${err.message}`, 'error');
        }
    }

    function scheduleAutoRefresh() {
        if (state.timer) clearInterval(state.timer);
        state.timer = null;
        if (state.refreshMs > 0) {
            state.timer = setInterval(loadAll, state.refreshMs);
        }
    }

    deviceSelect?.addEventListener('change', (e) => {
        state.deviceId = Number(e.target.value);
        const url = new URL(window.location.href);
        url.searchParams.set('device', String(state.deviceId));
        window.history.replaceState({}, '', url);
        loadAll();
    });

    rangeButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            state.range = btn.dataset.rangeBtn;
            setActiveRangeButton(state.range);
            loadAll();
        });
    });

    applyCustomBtn?.addEventListener('click', () => {
        if (!customFrom?.value || !customTo?.value) {
            showToast('Select both start and end timestamps for custom filtering.', 'info');
            return;
        }
        state.range = 'custom';
        state.from = new Date(customFrom.value).toISOString();
        state.to = new Date(customTo.value).toISOString();
        setActiveRangeButton('custom');
        loadAll();
    });

    refreshSelect?.addEventListener('change', (e) => {
        state.refreshMs = Number(e.target.value);
        scheduleAutoRefresh();
    });

    manualRefreshBtn?.addEventListener('click', () => loadAll());

    window.addEventListener('sg:theme-changed', () => {
        if (state.lastReadings.length) buildCharts(state.lastReadings);
    });

    setActiveRangeButton(state.range);
    loadAll();
    scheduleAutoRefresh();
}

/* ============================================================================
 * ALERT CENTER PAGE
 * ========================================================================== */
function initAlertsPage() {
    const root = document.getElementById('sg-alerts-page');
    if (!root) return;

    const deviceFilter = document.getElementById('sg-alert-device-filter');
    const statusFilter = document.getElementById('sg-alert-status-filter');
    const severityFilter = document.getElementById('sg-alert-severity-filter');
    const tbody = document.getElementById('sg-alerts-tbody');

    async function loadAlerts() {
        const params = new URLSearchParams();
        if (deviceFilter?.value) params.set('device_id', deviceFilter.value);
        if (statusFilter?.value) params.set('status', statusFilter.value);
        if (severityFilter?.value) params.set('severity', severityFilter.value);

        try {
            const data = await apiFetch(`/api/v1/alerts?${params.toString()}`);
            const counts = data.counts || {};
            const set = (id, v) => {
                const el = document.getElementById(id);
                if (el) el.textContent = String(v ?? 0);
            };
            set('sg-count-active', counts.active);
            set('sg-count-critical', counts.critical_active);
            set('sg-count-ack', counts.acknowledged);
            set('sg-count-resolved', counts.resolved);

            const alerts = data.alerts || [];
            if (!alerts.length) {
                tbody.innerHTML = `<tr><td colspan="6" class="px-4 py-10 text-center text-sm text-[#587064] dark:text-[#86a394]">No alerts match the selected filters.</td></tr>`;
                return;
            }

            tbody.innerHTML = alerts
                .map((a) => {
                    const sevCls =
                        a.severity === 'critical'
                            ? 'bg-rose-500/15 text-rose-700 dark:text-rose-300'
                            : a.severity === 'warning'
                              ? 'bg-amber-500/15 text-amber-800 dark:text-amber-300'
                              : 'bg-sky-500/15 text-sky-700 dark:text-sky-300';
                    const stCls =
                        a.status === 'active'
                            ? 'bg-rose-500/15 text-rose-700 dark:text-rose-300'
                            : a.status === 'acknowledged'
                              ? 'bg-amber-500/15 text-amber-800 dark:text-amber-300'
                              : 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300';
                    const channels = (a.notified_channels || []).length
                        ? a.notified_channels
                              .map(
                                  (c) =>
                                      `<span class="rounded bg-emerald-500/10 px-1.5 py-0.5 font-mono text-[10px] uppercase text-emerald-800 dark:text-emerald-300">${escapeHtml(c)}</span>`,
                              )
                              .join(' ')
                        : '<span class="text-xs text-[#6a8175]">Backend only</span>';

                    return `<tr class="border-t border-[#e2eae0] transition hover:bg-emerald-50/40 dark:border-[#1c2e26] dark:hover:bg-[#13221b]">
                        <td class="px-4 py-3.5 align-top">
                            <span class="inline-flex rounded-md px-2 py-0.5 text-[11px] font-semibold uppercase ${sevCls}">${escapeHtml(a.severity)}</span>
                            <div class="mt-1 font-medium">${escapeHtml(a.title)}</div>
                            <div class="mt-0.5 text-xs text-[#546d60] dark:text-[#93b0a1]">${escapeHtml(a.message)}</div>
                        </td>
                        <td class="px-4 py-3.5 align-top text-sm">
                            <div class="font-medium">${escapeHtml(a.device?.name || 'Unknown')}</div>
                            <div class="font-mono text-xs text-[#6a8175]">${escapeHtml(a.device?.uid || '')}</div>
                        </td>
                        <td class="px-4 py-3.5 align-top">
                            <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold capitalize ${stCls}">${escapeHtml(a.status)}</span>
                            <div class="mt-1 text-xs text-[#6a8175]">Seen ${a.occurrence_count}x</div>
                        </td>
                        <td class="px-4 py-3.5 align-top">${channels}</td>
                        <td class="px-4 py-3.5 align-top font-mono text-xs text-[#546d60] dark:text-[#93b0a1]">
                            <div>${formatDateTime(a.triggered_at)}</div>
                            ${a.resolved_at ? `<div class="mt-0.5 text-emerald-700 dark:text-emerald-400">Resolved ${formatDateTime(a.resolved_at)}</div>` : ''}
                        </td>
                        <td class="px-4 py-3.5 align-top text-right">
                            ${
                                a.status !== 'resolved'
                                    ? `<div class="flex justify-end gap-2">
                                        ${a.status === 'active' ? `<button data-alert-ack="${a.id}" class="sg-btn-secondary !px-2.5 !py-1 !text-xs">Acknowledge</button>` : ''}
                                        <button data-alert-resolve="${a.id}" class="sg-btn-primary !px-2.5 !py-1 !text-xs">Resolve</button>
                                    </div>`
                                    : '<span class="text-xs text-[#6a8175]">Closed</span>'
                            }
                        </td>
                    </tr>`;
                })
                .join('');

            tbody.querySelectorAll('[data-alert-ack]').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    try {
                        await apiFetch(`/api/v1/alerts/${btn.dataset.alertAck}/acknowledge`, { method: 'POST' });
                        showToast('Alert acknowledged');
                        loadAlerts();
                    } catch (e) {
                        showToast(e.message, 'error');
                    }
                });
            });
            tbody.querySelectorAll('[data-alert-resolve]').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    try {
                        await apiFetch(`/api/v1/alerts/${btn.dataset.alertResolve}/resolve`, { method: 'POST' });
                        showToast('Alert resolved');
                        loadAlerts();
                    } catch (e) {
                        showToast(e.message, 'error');
                    }
                });
            });
        } catch (err) {
            showToast(err.message, 'error');
        }
    }

    [deviceFilter, statusFilter, severityFilter].forEach((el) => el?.addEventListener('change', loadAlerts));
    loadAlerts();
}

/* ============================================================================
 * DEVICES & REMOTE CONFIGURATION PAGE
 * ========================================================================== */
function initDevicesPage() {
    const root = document.getElementById('sg-devices-page');
    if (!root) return;

    const profiles = JSON.parse(root.dataset.profiles || '{}');
    const tokenModal = document.getElementById('sg-token-modal');
    const tokenValueEl = document.getElementById('sg-token-value');
    const tokenNoticeEl = document.getElementById('sg-token-notice');
    const copyTokenBtn = document.getElementById('sg-copy-token');
    const closeTokenBtn = document.getElementById('sg-close-token-modal');

    const registerModal = document.getElementById('sg-register-modal');
    const registerForm = document.getElementById('sg-register-form');
    const openRegisterBtn = document.getElementById('sg-open-register');
    const closeRegisterBtns = document.querySelectorAll('[data-close-register]');

    const configModal = document.getElementById('sg-config-modal');
    const configForm = document.getElementById('sg-config-form');
    const configTitle = document.getElementById('sg-config-modal-title');
    const configPreview = document.getElementById('sg-config-json-preview');
    const closeConfigBtns = document.querySelectorAll('[data-close-config]');
    const weightSumEl = document.getElementById('sg-weight-sum');

    function openTokenModal(token, notice) {
        if (!tokenModal) return;
        tokenValueEl.textContent = token;
        tokenNoticeEl.textContent = notice || 'Copy this token now. It cannot be retrieved again.';
        tokenModal.classList.remove('hidden');
        tokenModal.classList.add('flex');
    }

    closeTokenBtn?.addEventListener('click', () => {
        tokenModal.classList.add('hidden');
        tokenModal.classList.remove('flex');
        window.location.reload();
    });

    copyTokenBtn?.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(tokenValueEl.textContent || '');
            showToast('Device token copied to clipboard');
        } catch {
            showToast('Copy failed — select and copy manually.', 'info');
        }
    });

    openRegisterBtn?.addEventListener('click', () => {
        registerModal?.classList.remove('hidden');
        registerModal?.classList.add('flex');
    });
    closeRegisterBtns.forEach((b) =>
        b.addEventListener('click', () => {
            registerModal?.classList.add('hidden');
            registerModal?.classList.remove('flex');
        }),
    );

    registerForm?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(registerForm);
        const payload = Object.fromEntries(fd.entries());
        payload.offline_grace_sec = Number(payload.offline_grace_sec || 120);

        try {
            const res = await apiFetch('/api/v1/devices', {
                method: 'POST',
                body: JSON.stringify(payload),
            });
            registerModal?.classList.add('hidden');
            registerModal?.classList.remove('flex');
            registerForm.reset();
            openTokenModal(res.api_token, res.token_notice);
        } catch (err) {
            showToast(err.message, 'error');
        }
    });

    // Token Rotate & Revoke
    document.querySelectorAll('[data-rotate-token]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            if (!window.confirm('Rotate device token? The previous token will stop working immediately.')) return;
            try {
                const res = await apiFetch(`/api/v1/devices/${btn.dataset.rotateToken}/token/rotate`, {
                    method: 'POST',
                });
                openTokenModal(res.api_token, res.token_notice);
            } catch (err) {
                showToast(err.message, 'error');
            }
        });
    });

    document.querySelectorAll('[data-revoke-token]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            if (!window.confirm('Revoke this device token? The ESP32 will be rejected until a new token is issued.')) return;
            try {
                await apiFetch(`/api/v1/devices/${btn.dataset.revokeToken}/token/revoke`, {
                    method: 'POST',
                });
                showToast('Device token revoked');
                window.location.reload();
            } catch (err) {
                showToast(err.message, 'error');
            }
        });
    });

    // Remote Configuration Modal
    let activeConfigDeviceId = null;

    function updateWeightSum() {
        if (!configForm || !weightSumEl) return;
        const sum =
            Number(configForm.elements.weight_soil.value || 0) +
            Number(configForm.elements.weight_temp.value || 0) +
            Number(configForm.elements.weight_humidity.value || 0);
        weightSumEl.textContent = `${sum}%`;
        weightSumEl.className =
            sum === 100
                ? 'font-mono font-semibold text-emerald-700 dark:text-emerald-400'
                : 'font-mono font-semibold text-rose-600 dark:text-rose-400';
    }

    ['weight_soil', 'weight_temp', 'weight_humidity'].forEach((name) => {
        configForm?.elements[name]?.addEventListener('input', updateWeightSum);
    });

    // Profile quick-apply buttons inside Remote Config modal
    document.querySelectorAll('[data-apply-profile]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const key = btn.dataset.applyProfile;
            const spec = profiles[key];
            if (!spec || !configForm) return;
            configForm.elements.operating_profile.value = key;
            configForm.elements.sleep_normal_sec.value = spec.sleep_normal_sec;
            configForm.elements.sleep_warning_sec.value = spec.sleep_warning_sec;
            configForm.elements.sleep_critical_sec.value = spec.sleep_critical_sec;
            configForm.elements.alert_cooldown_sec.value = key === 'demo' ? 120 : 1800;
            showToast(`Loaded ${spec.label} defaults (${spec.sleep_normal_sec}s / ${spec.sleep_warning_sec}s / ${spec.sleep_critical_sec}s)`, 'info');
        });
    });

    document.querySelectorAll('[data-open-config]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            activeConfigDeviceId = Number(btn.dataset.openConfig);
            const name = btn.dataset.deviceName || `Device #${activeConfigDeviceId}`;
            if (configTitle) configTitle.textContent = `Remote Config — ${name}`;

            try {
                const res = await apiFetch(`/api/v1/devices/${activeConfigDeviceId}/config`);
                const c = res.config;
                const fields = [
                    'operating_profile',
                    'sleep_normal_sec',
                    'sleep_warning_sec',
                    'sleep_critical_sec',
                    'soil_dry_raw',
                    'soil_wet_raw',
                    'soil_calibration_notes',
                    'temp_crit_low',
                    'temp_warn_low',
                    'temp_warn_high',
                    'temp_crit_high',
                    'humidity_crit_low',
                    'humidity_warn_low',
                    'humidity_warn_high',
                    'humidity_crit_high',
                    'soil_crit_low',
                    'soil_warn_low',
                    'soil_warn_high',
                    'weight_soil',
                    'weight_temp',
                    'weight_humidity',
                    'alert_cooldown_sec',
                ];
                fields.forEach((f) => {
                    if (configForm.elements[f]) configForm.elements[f].value = c[f] ?? '';
                });
                ['soil_calibration_verified', 'email_enabled', 'telegram_enabled', 'ntfy_enabled'].forEach((b) => {
                    if (configForm.elements[b]) configForm.elements[b].checked = Boolean(c[b]);
                });
                if (configPreview) {
                    configPreview.textContent = JSON.stringify(res.device_payload, null, 2);
                }
                updateWeightSum();
                configModal?.classList.remove('hidden');
                configModal?.classList.add('flex');
            } catch (err) {
                showToast(err.message, 'error');
            }
        });
    });

    closeConfigBtns.forEach((b) =>
        b.addEventListener('click', () => {
            configModal?.classList.add('hidden');
            configModal?.classList.remove('flex');
        }),
    );

    configForm?.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (!activeConfigDeviceId) return;

        const payload = {
            operating_profile: configForm.elements.operating_profile.value,
            sleep_normal_sec: Number(configForm.elements.sleep_normal_sec.value),
            sleep_warning_sec: Number(configForm.elements.sleep_warning_sec.value),
            sleep_critical_sec: Number(configForm.elements.sleep_critical_sec.value),
            soil_dry_raw: Number(configForm.elements.soil_dry_raw.value),
            soil_wet_raw: Number(configForm.elements.soil_wet_raw.value),
            soil_calibration_verified: Boolean(configForm.elements.soil_calibration_verified.checked),
            soil_calibration_notes: configForm.elements.soil_calibration_notes.value || null,
            temp_crit_low: Number(configForm.elements.temp_crit_low.value),
            temp_warn_low: Number(configForm.elements.temp_warn_low.value),
            temp_warn_high: Number(configForm.elements.temp_warn_high.value),
            temp_crit_high: Number(configForm.elements.temp_crit_high.value),
            humidity_crit_low: Number(configForm.elements.humidity_crit_low.value),
            humidity_warn_low: Number(configForm.elements.humidity_warn_low.value),
            humidity_warn_high: Number(configForm.elements.humidity_warn_high.value),
            humidity_crit_high: Number(configForm.elements.humidity_crit_high.value),
            soil_crit_low: Number(configForm.elements.soil_crit_low.value),
            soil_warn_low: Number(configForm.elements.soil_warn_low.value),
            soil_warn_high: Number(configForm.elements.soil_warn_high.value),
            weight_soil: Number(configForm.elements.weight_soil.value),
            weight_temp: Number(configForm.elements.weight_temp.value),
            weight_humidity: Number(configForm.elements.weight_humidity.value),
            email_enabled: Boolean(configForm.elements.email_enabled.checked),
            telegram_enabled: Boolean(configForm.elements.telegram_enabled.checked),
            ntfy_enabled: Boolean(configForm.elements.ntfy_enabled.checked),
            alert_cooldown_sec: Number(configForm.elements.alert_cooldown_sec.value),
        };

        try {
            const res = await apiFetch(`/api/v1/devices/${activeConfigDeviceId}/config`, {
                method: 'PUT',
                body: JSON.stringify(payload),
            });
            if (configPreview) {
                configPreview.textContent = JSON.stringify(res.device_payload, null, 2);
            }
            showToast(`Saved config v${res.config.version} — ESP32 will pull it on next wake`);
            setTimeout(() => window.location.reload(), 700);
        } catch (err) {
            const firstError = err.data?.errors ? Object.values(err.data.errors).flat()[0] : err.message;
            showToast(firstError || err.message, 'error');
        }
    });
}

document.addEventListener('DOMContentLoaded', () => {
    initThemeAndNavigation();
    initOverviewPage();
    initAlertsPage();
    initDevicesPage();
});
