{{--
    Prototype: the root view for the React (Inertia) pages. They render
    inside the same Blade sidebar as the Livewire pages, so both can live
    side by side while pages move over one at a time.
--}}
<x-layouts::app.sidebar :title="$page['props']['title'] ?? null">
    <flux:main>
        @viteReactRefresh
        @vite('resources/js/inertia/app.tsx')
        @inertia
    </flux:main>
</x-layouts::app.sidebar>
