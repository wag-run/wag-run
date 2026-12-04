{{-- One panel of x-tabs, shown while its tab is selected. --}}
@aware(['tabs' => [], 'selected' => null, 'invalid' => []])
@props(['name'])

@php
    $invalid = array_values(array_filter(array_map('strval', $invalid), fn (string $name): bool => array_key_exists($name, $tabs)));
    $selected = $invalid[0] ?? (array_key_exists((string) $selected, $tabs) ? $selected : array_key_first($tabs));
@endphp

<div
    role="tabpanel"
    data-tab-panel="{{ $name }}"
    :id="$id('tab-panel', @js((string) $name))"
    :aria-labelledby="$id('tab', @js((string) $name))"
    x-show="selected === @js((string) $name)"
    tabindex="0"
    @if ((string) $name !== (string) $selected) style="display: none" @endif
    {{ $attributes->class('focus:outline-none') }}
>
    {{ $slot }}
</div>
