{{--
    Tabs that switch between panels on the page, with a marker that slides to
    the selected tab. Give the tabs as name => label, then one x-tabs.panel per
    name. The first tab is selected unless `selected` says otherwise. To keep
    the choice in a Livewire property, add wire:model (and #[Url] on the
    property to keep it in the address bar too). Name tabs in `invalid` to mark
    them as having a problem, such as a validation error: they show a red mark
    and the first of them opens. With a single tab there is nothing to switch
    to, so only its panel shows.

        <x-tabs :tabs="['overview' => $overviewLabel, 'members' => $membersLabel]" :selected="$tab" wire:model="tab">
            <x-tabs.panel name="overview">…</x-tabs.panel>
            <x-tabs.panel name="members">…</x-tabs.panel>
        </x-tabs>

    For sections that are pages of their own, with their own URLs, use a
    flux:navbar instead, as Org settings does.

    Based on the tabs from Pines (https://devdojo.com/pines/docs/tabs):

    The MIT License (MIT)

    Copyright (c) DevDojo

    Permission is hereby granted, free of charge, to any person obtaining a copy
    of this software and associated documentation files (the "Software"), to
    deal in the Software without restriction, including without limitation the
    rights to use, copy, modify, merge, publish, distribute, sublicense, and/or
    sell copies of the Software, and to permit persons to whom the Software is
    furnished to do so, subject to the following conditions:

    The above copyright notice and this permission notice shall be included in
    all copies or substantial portions of the Software.

    THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
    IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
    FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
    AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
    LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
    FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS
    IN THE SOFTWARE.
--}}
@props(['tabs', 'selected' => null, 'label' => null, 'invalid' => []])

@php
    $invalid = array_values(array_filter(array_map('strval', $invalid), fn (string $name): bool => array_key_exists($name, $tabs)));
    $selected = $invalid[0] ?? (array_key_exists((string) $selected, $tabs) ? $selected : array_key_first($tabs));
@endphp

<div
    {{ $attributes->class('w-full') }}
    x-data="{
        names: @js(array_map('strval', array_keys($tabs))),
        selected: @js((string) $selected),
        select(name) {
            this.selected = name;
        },
        step(by) {
            const index = (this.names.indexOf(this.selected) + by + this.names.length) % this.names.length;
            this.select(this.names[index]);
            this.$nextTick(() => this.buttonFor(this.selected)?.focus());
        },
        buttonFor(name) {
            return [...(this.$refs.tabList?.querySelectorAll('[role=tab]') ?? [])].find((button) => button.dataset.tab === name);
        },
        moveMarker() {
            const button = this.buttonFor(this.selected);

            if (! button) {
                return;
            }

            this.$refs.marker.style.width = button.offsetWidth + 'px';
            this.$refs.marker.style.height = button.offsetHeight + 'px';
            this.$refs.marker.style.left = button.offsetLeft + 'px';
        },
    }"
    x-modelable="selected"
    x-id="['tab', 'tab-panel']"
    x-init="$nextTick(() => moveMarker()); $watch('selected', () => moveMarker())"
    x-on:resize.window="moveMarker()"
    data-tabs
>
    @if (count($tabs) > 1)
        <div class="mb-6 max-w-full overflow-x-auto [scrollbar-width:none]">
            <div
                x-ref="tabList"
                role="tablist"
                @if ($label) aria-label="{{ $label }}" @endif
                x-on:keydown.right.prevent="step(1)"
                x-on:keydown.left.prevent="step(-1)"
                class="relative inline-flex h-10 items-center rounded-lg bg-zinc-100 p-1 text-zinc-500 select-none dark:bg-zinc-800 dark:text-zinc-400"
            >
                @foreach ($tabs as $name => $tabLabel)
                    <button
                        type="button"
                        role="tab"
                        data-tab="{{ $name }}"
                        :id="$id('tab', @js((string) $name))"
                        :aria-controls="$id('tab-panel', @js((string) $name))"
                        :aria-selected="selected === @js((string) $name) ? 'true' : 'false'"
                        :tabindex="selected === @js((string) $name) ? 0 : -1"
                        x-on:click="select(@js((string) $name))"
                        :class="selected === @js((string) $name) ? 'text-zinc-900 dark:text-white' : ''"
                        aria-selected="{{ (string) $name === (string) $selected ? 'true' : 'false' }}"
                        tabindex="{{ (string) $name === (string) $selected ? 0 : -1 }}"
                        class="relative z-20 inline-flex h-8 items-center justify-center rounded-md px-3 text-sm font-medium whitespace-nowrap transition-colors hover:text-zinc-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-800 dark:hover:text-white dark:focus-visible:outline-white"
                    >
                        {{ $tabLabel }}
                        @if (in_array((string) $name, $invalid, true))
                            <flux:icon.exclamation-circle variant="micro" class="ms-1 text-red-500 dark:text-red-400" />
                        @endif
                    </button>
                @endforeach

                {{-- wire:ignore.self keeps a Livewire update from resetting where the marker sits. --}}
                <div
                    x-ref="marker"
                    wire:ignore.self
                    aria-hidden="true"
                    class="absolute left-0 z-10 h-8 transition-[left,width] duration-300 ease-out motion-reduce:transition-none"
                    x-cloak
                >
                    <div class="size-full rounded-md bg-white shadow-sm dark:bg-zinc-600"></div>
                </div>
            </div>
        </div>
    @endif

    {{-- A new or changed problem opens its tab, even after a Livewire update. --}}
    @if ($invalid !== [])
        <span hidden x-init="select(@js($invalid[0]))" data-tabs-opens="{{ $invalid[0] }}"></span>
    @endif

    {{ $slot }}
</div>
