{{--
    The error page for a full page load, and the fallback when the React one can't render (the error
    may come from the database). Plain HTML with no scripts but the colour mode, so it stands alone;
    it matches resources/js/inertia/pages/errors/error.tsx, which an Inertia visit shows instead.
    The text comes from App\Support\ErrorPage, the same as the React page's.
--}}
@php
    $page = \App\Support\ErrorPage::for((int) $code);
    $button = 'relative inline-flex h-10 items-center justify-center gap-2 whitespace-nowrap rounded-lg ps-4 pe-4 text-sm font-medium';
    $primary = $button.' border border-black/10 bg-[var(--color-accent)] text-[var(--color-accent-foreground)] shadow-[inset_0px_1px_--theme(--color-white/.2)] hover:bg-[color-mix(in_oklab,_var(--color-accent),_transparent_10%)] dark:border-0';
    $ghost = $button.' bg-transparent text-zinc-800 hover:bg-zinc-800/5 dark:text-white dark:hover:bg-white/15';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1.0" />

        <title>{{ $page['title'] }} - {{ config('app.name') }}</title>

        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        @fonts

        <style>
            :root.dark {
                color-scheme: dark;
            }
        </style>
        {{-- Light, dark or the system's, as the person chose it (resources/js/inertia/lib/appearance.ts). --}}
        <script>
            (() => {
                let appearance = 'system';

                try {
                    appearance = window.localStorage.getItem('flux.appearance') || 'system';
                } catch {}

                const dark = appearance === 'dark' || (appearance === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);

                document.documentElement.classList.toggle('dark', dark);
            })();
        </script>

        @vite(['resources/css/app.css'])
    </head>
    <body class="min-h-screen bg-zinc-50 antialiased dark:bg-zinc-900">
        <div class="flex min-h-svh flex-col">
            <header class="flex h-20 shrink-0 items-center px-6 md:px-10">
                <a href="{{ route('home') }}">
                    <x-app-logo-wordmark class="h-8 w-auto text-black dark:text-white" />
                </a>
            </header>

            <main class="flex flex-1 flex-col items-center justify-center gap-6 px-6 pb-20 text-center">
                <x-app-logo-mark aria-hidden="true" class="size-32 text-zinc-300 dark:text-zinc-700" />

                <div class="flex max-w-md flex-col items-center gap-2">
                    <p class="text-sm font-medium text-zinc-500 dark:text-white/70">{{ $page['label'] }}</p>
                    <h1 class="text-2xl font-medium text-zinc-800 dark:text-white">{{ $page['title'] }}</h1>
                    <p class="text-sm text-zinc-500 dark:text-white/70">{{ $page['message'] }}</p>
                </div>

                <div class="flex flex-wrap justify-center gap-2">
                    @if ($page['retry'])
                        <button type="button" class="{{ $primary }}" onclick="window.location.reload()">{{ $page['retry'] }}</button>

                        @if ($page['dashboard'])
                            <a href="{{ $page['dashboardUrl'] }}" class="{{ $ghost }}">{{ $page['dashboard'] }}</a>
                        @endif
                    @else
                        <a href="{{ $page['dashboardUrl'] }}" class="{{ $primary }}">{{ $page['dashboard'] }}</a>
                        <button type="button" class="{{ $ghost }}" onclick="history.back()">{{ $page['back'] }}</button>
                    @endif
                </div>
            </main>
        </div>
    </body>
</html>
