{{-- An editor for text that takes {{ }} placeholders, over one line or
     several: it colours the placeholders, suggests data and functions
     inside them and previews what the text would become.

     $model: the wire:model path; $live: send changes as you type; $label
     and $description, if the field has them; $single: one line, as an
     input, with $size its Flux size; $rows; $placeholder; $picker: the
     data picker's groups; $previewWith: the Livewire method that works out
     the preview; $jsonWhen: a JavaScript condition under which the text is
     edited as JSON. --}}
@php
    $config = [
        'language' => 'text',
        'templated' => true,
        'label' => $label ?? $placeholder ?? '',
        'previewWith' => $previewWith ?? 'previewTemplate',
    ];
@endphp
<div x-data="wagCode({{ \Illuminate\Support\Js::from($config) }})" wire:key="{{ $model }}-text"
    @isset($jsonWhen) x-effect="setLanguage({{ $jsonWhen }} ? 'json' : 'text')" @endisset
    data-unclosed="{{ __('workflows.editor.placeholder_never_closes') }}" data-test="template-editor">
    @include('partials.code-field', ['model' => $model, 'live' => $live ?? true, 'single' => $single ?? false, 'size' => $size ?? null, 'rows' => $rows ?? 4,
        'small' => false, 'label' => $label ?? null, 'description' => $description ?? null, 'placeholder' => $placeholder ?? null])
    @include('partials.workflow-picker', ['picker' => $picker])
    @include('partials.expression-preview')
</div>
