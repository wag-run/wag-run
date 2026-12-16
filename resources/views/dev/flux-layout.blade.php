{{-- TEMPORARY, local only: the layout of the Blade code widget gallery (/dev/code-flux), with no sidebar, so it needs no sign-in. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head', ['title' => 'Code widgets (Blade)'])
    </head>
    <body class="min-h-screen bg-white antialiased dark:bg-zinc-800">
        {{ $slot }}
        @fluxScripts
    </body>
</html>
