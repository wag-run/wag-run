{{-- TEMPORARY, local only: the root view of the React code widget gallery (/dev/code), with no sidebar, so it needs no sign-in. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1.0" />
        <title>Code widgets (React)</title>
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        @fonts
        @vite(['resources/css/app.css'])
        @fluxAppearance
        @viteReactRefresh
        @vite('resources/js/inertia/app.tsx')
    </head>
    <body class="min-h-screen bg-white antialiased dark:bg-zinc-800">
        @inertia
    </body>
</html>
