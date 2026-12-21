<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Smart Garden IoT') — Telemetry & Energy Platform</title>
    <script>
        (function () {
            const stored = localStorage.getItem('sg-theme');
            const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
            if (stored === 'dark' || (!stored && prefersDark)) {
                document.documentElement.classList.add('dark');
            }
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="sg-grid-bg min-h-full">
    <div id="sg-toast-root" class="pointer-events-none fixed right-4 bottom-4 z-50 flex max-w-sm flex-col gap-2"></div>

    <!-- Mobile drawer backdrop -->
    <div id="sg-mobile-backdrop" class="fixed inset-0 z-40 hidden bg-black/55 backdrop-blur-xs lg:hidden"></div>

    <!-- Sidebar -->
    <aside id="sg-mobile-drawer"
        class="fixed inset-y-0 left-0 z-50 flex w-72 -translate-x-full flex-col border-r border-[#dce4d9] bg-white/95 backdrop-blur-md transition-transform duration-200 lg:translate-x-0 dark:border-[#1c2e26] dark:bg-[#0c1612]/95">
        <div class="flex h-16 items-center justify-between border-b border-[#e2eae0] px-5 dark:border-[#1b2d25]">
            <a href="{{ route('dashboard') }}" class="flex items-center gap-3">
                <div class="flex h-9 w-9 items-center justify-center rounded-xl bg-gradient-to-br from-emerald-600 to-teal-700 text-white shadow-sm">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z" />
                        <path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12" />
                    </svg>
                </div>
                <div>
                    <div class="text-sm font-bold tracking-tight">Smart Garden</div>
                    <div class="font-mono text-[10px] uppercase tracking-wider text-emerald-700 dark:text-emerald-400">IoT Telemetry</div>
                </div>
            </a>
            <button id="sg-mobile-menu-close" class="rounded-lg p-1.5 text-[#546d60] hover:bg-emerald-50 lg:hidden dark:text-[#8aa899] dark:hover:bg-[#172b22]" aria-label="Close menu">
                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6 6 18M6 6l12 12"/></svg>
            </button>
        </div>

        <nav class="flex-1 space-y-1.5 px-3.5 py-5">
            @php
                $navItem = fn (string $routeName) => request()->routeIs($routeName)
                    ? 'bg-emerald-700 text-white shadow-xs dark:bg-emerald-600'
                    : 'text-[#314a3e] hover:bg-emerald-50 hover:text-emerald-950 dark:text-[#a8c4b6] dark:hover:bg-[#14251e] dark:hover:text-emerald-100';
            @endphp

            <a href="{{ route('dashboard') }}" class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-semibold transition {{ $navItem('dashboard') }}">
                <svg class="h-4.5 w-4.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/></svg>
                <span>Live Telemetry</span>
            </a>

            <a href="{{ route('dashboard.alerts') }}" class="flex items-center justify-between rounded-xl px-3.5 py-2.5 text-sm font-semibold transition {{ $navItem('dashboard.alerts') }}">
                <span class="flex items-center gap-3">
                    <svg class="h-4.5 w-4.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                    <span>Alert Center</span>
                </span>
                @if (($activeAlertCount ?? 0) > 0)
                    <span class="rounded-full bg-rose-500 px-2 py-0.5 font-mono text-[11px] font-bold text-white">{{ $activeAlertCount }}</span>
                @endif
            </a>

            <a href="{{ route('dashboard.devices') }}" class="flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-semibold transition {{ $navItem('dashboard.devices') }}">
                <svg class="h-4.5 w-4.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="4" y="4" width="16" height="16" rx="2"/><rect x="9" y="9" width="6" height="6"/><path d="M15 2v2M15 20v2M2 15h2M2 9h2M20 15h2M20 9h2M9 2v2M9 20v2"/></svg>
                <span>Devices &amp; Config</span>
            </a>

            <div class="pt-5">
                <div class="px-3.5 pb-2 font-mono text-[10px] font-semibold uppercase tracking-widest text-[#6b8377] dark:text-[#6e8c7d]">
                    Platform Architecture
                </div>
                <div class="rounded-xl border border-[#e0e8dd] bg-[#f8faf6] p-3.5 text-xs text-[#4b6458] dark:border-[#1c3027] dark:bg-[#0a1410] dark:text-[#89a798]">
                    <div class="flex items-center justify-between">
                        <span>Storage</span>
                        <span class="font-mono font-semibold text-emerald-700 dark:text-emerald-400">Self-Hosted DB</span>
                    </div>
                    <div class="mt-1.5 flex items-center justify-between">
                        <span>TLS Policy</span>
                        <span class="font-mono font-semibold text-emerald-700 dark:text-emerald-400">Verified HTTPS</span>
                    </div>
                    <div class="mt-1.5 flex items-center justify-between">
                        <span>InfluxDB</span>
                        <span class="font-mono text-[#6a8175]">Not Required</span>
                    </div>
                </div>
            </div>
        </nav>

        <div class="border-t border-[#e2eae0] p-4 dark:border-[#1b2d25]">
            <div class="flex items-center justify-between gap-2">
                <div class="min-w-0">
                    <div class="truncate text-sm font-semibold">{{ auth()->user()?->name }}</div>
                    <div class="truncate text-xs text-[#5d7569] dark:text-[#83a192]">{{ auth()->user()?->email }}</div>
                </div>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="rounded-lg border border-[#ced9ca] px-2.5 py-1.5 text-xs font-medium text-[#3c5448] transition hover:border-rose-300 hover:bg-rose-50 hover:text-rose-700 dark:border-[#243a30] dark:text-[#a6c2b4] dark:hover:border-rose-900 dark:hover:bg-rose-950/50 dark:hover:text-rose-300">
                        Sign out
                    </button>
                </form>
            </div>
        </div>
    </aside>

    <!-- Main Column -->
    <div class="flex min-h-screen flex-col lg:pl-72">
        @if ($hasSyntheticDemo ?? false)
            <div class="border-b border-amber-500/30 bg-amber-50/95 px-4 py-2 text-xs text-amber-950 dark:border-amber-500/25 dark:bg-amber-950/45 dark:text-amber-200">
                <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <span class="inline-flex rounded-md bg-amber-500/20 px-2 py-0.5 font-mono text-[10px] font-bold uppercase tracking-wide text-amber-900 dark:text-amber-300">Synthetic Demo Data</span>
                        <span>This workspace includes clearly labeled synthetic telemetry seeded for local acceptance — not physical ESP32 hardware measurements.</span>
                    </div>
                </div>
            </div>
        @endif

        <header class="sticky top-0 z-30 border-b border-[#dce4d9] bg-white/85 backdrop-blur-md dark:border-[#1c2e26] dark:bg-[#0b1511]/85">
            <div class="mx-auto flex h-16 max-w-7xl items-center justify-between gap-3 px-4 sm:px-6 lg:px-8">
                <div class="flex items-center gap-3">
                    <button id="sg-mobile-menu-open" class="rounded-xl border border-[#ced9ca] p-2 text-[#2b4237] lg:hidden dark:border-[#243a30] dark:text-[#b4cdc0]" aria-label="Open menu">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
                    </button>
                    <div>
                        <h1 class="text-base font-bold tracking-tight sm:text-lg">@yield('header_title', 'Smart Garden Overview')</h1>
                    </div>
                </div>

                <div class="flex items-center gap-2 sm:gap-3">
                    @yield('header_actions')
                    <button type="button" data-theme-toggle class="sg-btn-secondary !px-2.5 !py-2" title="Toggle light/dark mode" aria-label="Toggle theme">
                        <svg class="hidden h-4 w-4 dark:block" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2m-7.07-14.93 1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>
                        <svg class="block h-4 w-4 dark:hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
                    </button>
                </div>
            </div>
        </header>

        <main class="mx-auto w-full max-w-7xl flex-1 px-4 py-6 sm:px-6 lg:px-8">
            @yield('content')
        </main>
    </div>
</body>
</html>
