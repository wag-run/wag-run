{{-- JSON to read, such as a step's output: a pre that becomes a read-only
     editor once its script has loaded, so long data folds and can be
     searched (Cmd/Ctrl+F). It stays a pre if the script never loads.

     $json: the JSON text; $label: what it is, for screen readers; $test:
     its data-test name; $maxHeight: how tall it gets, in pixels, before it
     scrolls. --}}
@php
    $maxHeight ??= 320;
@endphp
<div x-data="wagCodeViewer({{ \Illuminate\Support\Js::from(['label' => $label ?? '', 'maxHeight' => $maxHeight]) }})" class="wag-code">
    <pre x-ref="source" class="overflow-auto rounded-lg whitespace-pre-wrap break-words bg-zinc-50 p-3 font-mono text-xs dark:bg-zinc-800" style="max-height: {{ $maxHeight }}px"
        @isset($test) data-test="{{ $test }}" @endisset>{{ $json }}</pre>
    <div wire:ignore x-ref="editor" class="wag-code-host wag-code-view"></div>
</div>
