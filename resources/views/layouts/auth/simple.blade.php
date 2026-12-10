<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    {{-- The brand's navy with the sidebar's film grain behind the page, and the form on a card: white in light mode, and in dark mode the marketing site's navy product window. --}}
    <body class="wag-brand-backdrop wag-noise min-h-screen antialiased">
        <div class="flex min-h-svh flex-col items-center justify-center gap-6 p-6 md:p-10">
            <div class="flex w-full max-w-md flex-col gap-6">
                <a href="{{ route('home') }}" class="flex flex-col items-center gap-2 font-medium" wire:navigate>
                    <x-app-logo-wordmark class="h-12 w-auto text-white" />
                </a>
                <div class="wag-brand-card flex flex-col gap-6 rounded-xl border px-6 py-8 shadow-lg sm:px-10">
                    {{ $slot }}
                </div>
            </div>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
