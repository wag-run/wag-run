@props([
    'code',
    'title',
    'message',
    'retry' => false,
    'dashboard' => true,
])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        {{-- No live updates: they check who's signed in, which can fail again when the error came from the database. --}}
        @include('partials.head', ['title' => $title, 'liveUpdates' => false])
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
                    <flux:text class="font-medium">{{ __('errors.error_code', ['code' => $code]) }}</flux:text>
                    <flux:heading size="xl" level="1">{{ $title }}</flux:heading>
                    <flux:text>{{ $message }}</flux:text>
                </div>

                <div class="flex flex-wrap justify-center gap-2">
                    @if ($retry)
                        <flux:button variant="primary" onclick="window.location.reload()">{{ __('errors.try_again') }}</flux:button>

                        @if ($dashboard)
                            <flux:button variant="ghost" :href="route('dashboard')">{{ __('errors.go_to_the_dashboard') }}</flux:button>
                        @endif
                    @else
                        <flux:button variant="primary" :href="route('dashboard')">{{ __('errors.go_to_the_dashboard') }}</flux:button>
                        <flux:button variant="ghost" onclick="history.back()">{{ __('errors.go_back') }}</flux:button>
                    @endif
                </div>
            </main>
        </div>
    </body>
</html>
