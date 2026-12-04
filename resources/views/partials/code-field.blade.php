{{-- A field that is a code editor: an input or textarea that CodeMirror
     takes the place of once its script has loaded. The field keeps the
     value for Livewire, and stays the field if the script never loads.
     Goes inside an x-data="wagCode" element, which runs it.

     $model: the wire:model path; $live: send changes as you type; $label
     and $description, if the field has them; $single: one line, as an
     input; $size: the input's Flux size; $rows: the fewest lines shown,
     after which the editor grows with its text; $small: the smaller type
     JSON is set in; $placeholder. --}}
@php
    $live ??= true;
    $single ??= false;
    $rows ??= 4;
    $size ??= null;
    $wireModel = $live ? 'wire:model.live.debounce.600ms' : 'wire:model';
    $classes = \Illuminate\Support\Arr::toCssClasses(['font-mono', 'text-xs' => $small ?? false]);
    $hostClasses = \Illuminate\Support\Arr::toCssClasses(['wag-code-host wag-code-edit', 'wag-code-single' => $single, 'wag-code-sm' => $size === 'sm', 'wag-code-small' => $small ?? false]);
@endphp
<flux:field>
    @if (filled($label ?? null))
        <flux:label>{{ $label }}</flux:label>
    @endif
    @if (filled($description ?? null))
        <flux:description>{{ $description }}</flux:description>
    @endif
    <div class="wag-code" @if ($errors->has($model)) data-invalid @endif>
        @if ($single)
            <flux:input x-ref="input" :size="$size" :class="$classes" autocomplete="off" :placeholder="$placeholder ?? null" :attributes="new \Illuminate\View\ComponentAttributeBag([$wireModel => $model])" />
        @else
            <flux:textarea x-ref="input" :rows="$rows" :class="$classes" spellcheck="false" autocomplete="off" :placeholder="$placeholder ?? null" :attributes="new \Illuminate\View\ComponentAttributeBag([$wireModel => $model])" />
        @endif
        <div wire:ignore x-ref="editor" class="{{ $hostClasses }}"></div>
    </div>
    <flux:error :name="$model" />
</flux:field>
