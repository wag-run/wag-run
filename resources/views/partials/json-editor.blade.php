{{-- An editor for JSON: it checks the JSON as you type, underlines what is
     wrong and formats it on request. With a data picker, {{ }}
     placeholders count as values, so a templated body can still be
     checked, and the editor suggests data inside them.

     $model: the wire:model path; $live: send changes as you type;
     $label, $description, $placeholder; $picker: the data picker's groups,
     if the field takes placeholders. The status starts hidden, so a page
     without the script never claims the JSON is valid. --}}
@php
    $live ??= true;
    $rows ??= 8;
    $picker ??= null;
    $config = ['language' => 'json', 'templated' => $picker !== null, 'label' => $label];
@endphp
<div x-data="wagCode({{ \Illuminate\Support\Js::from($config) }})" x-on:keydown.enter="newLine($event)" wire:key="{{ $model }}-json"
    data-unclosed="{{ __('workflows.editor.placeholder_never_closes') }}" data-test="json-editor">
    @include('partials.code-field', ['model' => $model, 'live' => $live, 'single' => false, 'size' => null, 'rows' => $rows, 'small' => true,
        'label' => $label, 'description' => $description ?? null, 'placeholder' => $placeholder ?? null])
    <div class="mt-1 flex flex-wrap items-center gap-2">
        <flux:button size="xs" variant="subtle" icon="code-bracket" x-on:click="format()" data-test="json-format">{{ __('workflows.editor.format_json') }}</flux:button>
        @if ($picker !== null)
            @include('partials.workflow-picker', ['picker' => $picker, 'inRow' => true])
        @endif
        <span class="text-xs text-green-600 dark:text-green-400" style="display: none" x-show="state === 'valid'" data-test="json-valid">{{ __('workflows.editor.valid_json') }}</span>
        <span class="text-xs text-red-600 dark:text-red-400" style="display: none" x-show="state === 'invalid'" data-test="json-invalid"
            data-template="{{ __('workflows.editor.not_valid_json', ['error' => '__error__']) }}" x-text="$el.dataset.template.replace('__error__', error)"></span>
    </div>
    @if ($picker !== null)
        @include('partials.expression-preview')
    @endif
</div>
