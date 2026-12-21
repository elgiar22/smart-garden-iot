<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Sign In — Smart Garden IoT</title>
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
<body class="sg-grid-bg flex min-h-full items-center justify-center px-4 py-10">
    <div class="grid w-full max-w-4xl overflow-hidden rounded-3xl border border-[#d6e0d2] bg-white shadow-2xl md:grid-cols-12 dark:border-[#1e332a] dark:bg-[#0d1914]">
        <div class="relative flex flex-col justify-between bg-gradient-to-br from-[#0f3d2e] via-[#12533e] to-[#0d6e5b] p-8 text-emerald-50 md:col-span-5">
            <div>
                <div class="inline-flex items-center gap-2 rounded-full border border-emerald-300/25 bg-white/10 px-3 py-1 text-xs font-medium text-emerald-100">
                    Self-Hosted IoT Platform
                </div>
                <h1 class="mt-5 text-2xl font-bold tracking-tight">Smart Garden IoT</h1>
                <p class="mt-2 text-sm leading-relaxed text-emerald-100/85">
                    Adaptive deep-sleep energy management, remote ESP32 configuration, offline-resilient telemetry, and explainable environmental health scoring.
                </p>
            </div>

            <div class="mt-8 space-y-2.5 text-xs text-emerald-100/85">
                <div class="flex items-center gap-2">
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-300"></span>
                    <span>Laravel 13 · PHP 8.4 · MariaDB · HTTPS REST API</span>
                </div>
                <div class="flex items-center gap-2">
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-300"></span>
                    <span>Demo Mode (60/30/15s) &amp; Power Saving (900/300/120s)</span>
                </div>
                <div class="flex items-center gap-2">
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-300"></span>
                    <span>Per-device revocable SHA-256 hashed Bearer tokens</span>
                </div>
            </div>
        </div>

        <div class="p-8 md:col-span-7 sm:p-10">
            <div class="flex items-center justify-between">
                <div>
                    <h2 class="text-xl font-bold tracking-tight">Dashboard Sign In</h2>
                    <p class="mt-1 text-sm text-[#546d60] dark:text-[#8aa899]">Authenticate to monitor devices and manage remote configurations.</p>
                </div>
                <button type="button" data-theme-toggle class="sg-btn-secondary !p-2" aria-label="Toggle theme">
                    <svg class="hidden h-4 w-4 dark:block" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2m-7.07-14.93 1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2"/></svg>
                    <svg class="block h-4 w-4 dark:hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
                </button>
            </div>

            @if ($errors->any())
                <div class="mt-5 rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/50 dark:text-rose-200">
                    {{ $errors->first() }}
                </div>
            @endif

            <form method="POST" action="{{ route('login.attempt') }}" class="mt-6 space-y-4">
                @csrf
                <div>
                    <label for="email" class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-[#4a6256] dark:text-[#8aa899]">Email</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus class="sg-input" placeholder="admin@smart-garden.local">
                </div>

                <div>
                    <label for="password" class="mb-1.5 block text-xs font-semibold uppercase tracking-wide text-[#4a6256] dark:text-[#8aa899]">Password</label>
                    <input id="password" name="password" type="password" required class="sg-input" placeholder="••••••••••••">
                </div>

                <label class="flex items-center gap-2 text-sm text-[#4a6256] dark:text-[#96b4a5]">
                    <input type="checkbox" name="remember" class="rounded border-[#ced9ca] text-emerald-700 focus:ring-emerald-500">
                    <span>Keep me signed in</span>
                </label>

                <button type="submit" class="sg-btn-primary w-full py-2.5">Sign in to Dashboard</button>
            </form>
        </div>
    </div>
</body>
</html>
