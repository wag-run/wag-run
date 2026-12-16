{{--
    The root view of the React (Inertia) pages. The page's layout (resources/js/inertia/layouts)
    draws everything inside the body; the body's own background is set here too, so it's right
    before the page paints, and the layouts keep it in step as people move between pages.
--}}
@php
    $component = $page['component'] ?? '';
    $bodyClass = match (true) {
        str_starts_with($component, 'auth/'), str_starts_with($component, 'public/') => 'wag-brand-backdrop wag-noise min-h-screen antialiased',
        str_starts_with($component, 'errors/') => 'min-h-screen bg-zinc-50 antialiased dark:bg-zinc-900',
        default => 'min-h-screen bg-white dark:bg-zinc-800',
    };
    $title = $page['props']['title'] ?? null;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1.0" />

        <title>{{ filled($title) ? $title.' - '.config('app.name') : config('app.name') }}</title>

        @if (config('broadcasting.default') === 'reverb' && ($page['props']['liveUpdates'] ?? true) && auth()->check())
            <meta name="wag-reverb" content="{{ json_encode(['key' => config('broadcasting.connections.reverb.key'), 'port' => config('broadcasting.connections.reverb.browser_port') ? (int) config('broadcasting.connections.reverb.browser_port') : null]) }}" />
        @endif

        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        @fonts

        <style>
            :root.dark {
                color-scheme: dark;
            }
        </style>
        {{-- Light, dark or the system's, before the page paints. Same storage key as before, so people keep their choice. resources/js/inertia/lib/appearance.ts changes it. --}}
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
        {{-- The sidebar's width and whether it's collapsed, as the person last left them, before the page paints. The keys and limits match resources/js/inertia/layouts/sidebar.tsx. --}}
        <script>
            (() => {
                try {
                    const width = Number(window.localStorage.getItem('wag.sidebar-width'));

                    if (width >= 200 && width <= 360) {
                        document.documentElement.style.setProperty('--wag-sidebar-width', `${width}px`);
                    }
                } catch {}
            })();
        </script>

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/inertia/app.tsx'])
        <x-inertia::head />
    </head>
    <body class="{{ $bodyClass }}">
        <x-inertia::app />
    </body>
</html>
