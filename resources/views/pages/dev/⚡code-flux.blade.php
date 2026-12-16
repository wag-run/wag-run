<?php

use App\Http\Controllers\Dev\CodeGalleryController;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/*
 * TEMPORARY, local only: the Blade code widgets with the same data as the
 * React gallery (/dev/code), for comparing the two during the move to
 * React. Remove with the Livewire pages.
 */
new #[Layout('dev.flux-layout')] class extends Component {
    public string $subject = 'Order {{ steps.fetch_order.body.id }} for {{ trigger.body.name }}';

    public string $row = '{{ trigger.body.plan }}';

    public string $message = "Hi {{ trigger.body.name.upper() }},\n\nThanks for your order. Reply to {{ store.support_email }} with questions.";

    public string $variableType = 'object';

    public string $startingValue = "{\n  \"seats\": {{ trigger.body.seats }}\n}";

    public string $body = "{\n  \"email\": \"{{ trigger.body.email }}\",\n  \"seats\": {{ trigger.body.seats }},\n  \"plan\": \"pro\"\n}";

    public string $payload = "{\n  \"name\": \"Ada\",\n  \"email\": \"ada@example.com\",\n}";

    public string $url = 'http://example.com/{{ trigger.body.plan }}';

    public string $unconnected = '';

    public string $storeString = 'Hello';

    public string $storeNumber = '42';

    public string $storeBoolean = 'true';

    public string $storeDate = '';

    public string $storeObject = "{\n  \"plan\": \"pro\"\n}";

    public string $storeArray = '';

    public function mount(): void
    {
        $this->addError('url', 'The URL must start with https://.');
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function fixtures(): array
    {
        return CodeGalleryController::fixtures();
    }

    /**
     * @return array{status: 'value'|'empty'|'error', value: string, type: string, source: string}|null
     */
    #[Renderless]
    public function previewTemplate(string $template): ?array
    {
        return CodeGalleryController::previewOf($template);
    }
}; ?>

<div class="mx-auto max-w-xl space-y-10 p-8">
    <section class="space-y-6">
        <flux:heading size="lg">Template editors</flux:heading>
        @include('partials.template-editor', ['model' => 'subject', 'single' => true, 'picker' => $this->fixtures['picker'],
            'label' => 'Subject', 'description' => 'Placeholders can be used in this field.'])
        <div class="flex items-start gap-2">
            <div class="w-28 shrink-0"><flux:input size="sm" class="font-mono" value="plan" /></div>
            <div class="min-w-0 flex-1">
                @include('partials.template-editor', ['model' => 'row', 'single' => true, 'size' => 'sm', 'picker' => $this->fixtures['picker'], 'placeholder' => __('workflows.editor.value')])
            </div>
        </div>
        @include('partials.template-editor', ['model' => 'message', 'picker' => $this->fixtures['picker'], 'label' => 'Message'])
        @include('partials.template-editor', ['model' => 'url', 'single' => true, 'picker' => $this->fixtures['picker'], 'label' => 'URL'])
        @include('partials.template-editor', ['model' => 'unconnected', 'single' => true, 'picker' => [], 'label' => 'Not connected'])
        <flux:select wire:model.live="variableType" label="Type">
            <flux:select.option value="string">String</flux:select.option>
            <flux:select.option value="object">Object</flux:select.option>
        </flux:select>
        @include('partials.template-editor', ['model' => 'startingValue', 'live' => false, 'rows' => 3, 'picker' => $this->fixtures['picker'],
            'label' => __('workflows.edit.starting_value'), 'description' => __('workflows.edit.starting_value_help'),
            'jsonWhen' => "['object', 'array'].includes(\$wire.variableType)"])
    </section>

    <section class="space-y-6">
        <flux:heading size="lg">JSON editors</flux:heading>
        @include('partials.json-editor', ['model' => 'body', 'label' => 'Body', 'description' => 'What to send.', 'picker' => $this->fixtures['picker']])
        @include('partials.json-editor', ['model' => 'payload', 'live' => false, 'rows' => 10, 'label' => 'Sample data for Webhook', 'description' => 'What the trigger receives.'])
    </section>

    <section class="space-y-6">
        <flux:heading size="lg">Data store values</flux:heading>
        @include('partials.store-value-input', ['type' => \App\Enums\ValueType::String, 'model' => 'storeString', 'label' => 'String'])
        @include('partials.store-value-input', ['type' => \App\Enums\ValueType::Number, 'model' => 'storeNumber', 'label' => 'Number'])
        @include('partials.store-value-input', ['type' => \App\Enums\ValueType::Boolean, 'model' => 'storeBoolean', 'label' => 'Boolean'])
        @include('partials.store-value-input', ['type' => \App\Enums\ValueType::DateTime, 'model' => 'storeDate', 'label' => 'Date and time'])
        @include('partials.store-value-input', ['type' => \App\Enums\ValueType::Object, 'model' => 'storeObject', 'label' => 'Object'])
        @include('partials.store-value-input', ['type' => \App\Enums\ValueType::Array, 'model' => 'storeArray', 'label' => 'Array'])
    </section>

    <section class="space-y-6">
        <flux:heading size="lg">JSON viewer</flux:heading>
        @include('partials.json-viewer', ['json' => $this->fixtures['json'], 'label' => 'Step output', 'test' => 'step-output'])
    </section>
</div>
