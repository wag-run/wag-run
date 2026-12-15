@php
    /** @var \App\Engine\Definitions\Field $field */
    use App\Engine\Definitions\Field;

    $pickable = $field->takesPlaceholders();
    $previewWith = $field->eachItemOf ? 'previewItemTemplate' : 'previewTemplate';
    $description = $field->description
        ?? ($field->templated ? __('workflows.editor.use_placeholders_to_insert_data') : null);
@endphp

@if ($field->type === Field::BOOLEAN)
    <flux:switch wire:model.live="{{ $model }}" :label="$field->label" :description="$field->description" />
@elseif ($field->type === Field::SELECT)
    <flux:select wire:model.live="{{ $model }}" :label="$field->label" :description="$field->description">
        @foreach ($field->optionsFor($values ?? [], $siblings ?? []) as $optionValue => $optionLabel)
            <flux:select.option :value="$optionValue">{{ $optionLabel }}</flux:select.option>
        @endforeach
    </flux:select>
@elseif ($field->type === Field::VARIABLE)
    <flux:select wire:model.live="{{ $model }}" :label="$field->label" :description="$field->description" data-test="variable-field">
        <flux:select.option value="">{{ __('common.choose') }}</flux:select.option>
        @foreach ($variables ?? [] as $variable)
            <flux:select.option :value="$variable->name">{{ $variable->name }} · {{ $variable->valueType()?->label() ?? $variable->type }}</flux:select.option>
        @endforeach
        @if (filled($value) && ! isset(($variables ?? [])[$value]))
            <flux:select.option :value="$value">{{ __('workflows.editor.missing_variable', ['name' => $value]) }}</flux:select.option>
        @endif
    </flux:select>
@elseif ($field->type === Field::STORE_ENTRY)
    <flux:select wire:model.live="{{ $model }}" :label="$field->label" :description="$field->description" data-test="store-entry-field">
        <flux:select.option value="">{{ __('common.choose') }}</flux:select.option>
        @foreach ($choices['storeEntries'] as $entryKey => $entry)
            <flux:select.option :value="$entryKey">{{ $entryKey }} · {{ $entry['type']->label() }}{{ $entry['collection'] ? ' · '.__('workspaces.data_store.collection') : '' }}</flux:select.option>
        @endforeach
        @if (filled($value) && ! isset($choices['storeEntries'][$value]))
            <flux:select.option :value="$value">{{ __('workflows.editor.missing_entry', ['key' => $value]) }}</flux:select.option>
        @endif
    </flux:select>
@elseif (in_array($field->type, [Field::CREDENTIAL, Field::SECRET, Field::WORKFLOW, Field::USER], true))
    @php
        $options = match ($field->type) {
            Field::CREDENTIAL => collect($choices['credentials'])->filter(fn (array $credential) => $field->credentialTypes === [] || in_array($credential['type'], $field->credentialTypes, true))->map(fn (array $credential) => $credential['label'])->all(),
            Field::SECRET => $choices['secrets'],
            Field::WORKFLOW => $choices['workflows'],
            Field::USER => $choices['users'],
        };
    @endphp
    <flux:select wire:model.live="{{ $model }}" :label="$field->label" :description="$field->description">
        <flux:select.option value="">{{ __('common.choose') }}</flux:select.option>
        @foreach ($options as $optionValue => $optionLabel)
            <flux:select.option :value="$optionValue">{{ $optionLabel }}</flux:select.option>
        @endforeach
    </flux:select>
    @php
        // Accounts connect from the node only through the install's app. Without one, say what to set
        // only when the field has no other way in: no other type, and no app of its own on a credential.
        $oauthType = $field->type === Field::CREDENTIAL ? $field->connectableOAuthType() : null;
        $otherWaysIn = count($field->credentialTypes) > 1 || $oauthType?->fields() !== [];
        if ($oauthType && ! $oauthType->isConfigured() && $otherWaysIn) {
            $oauthType = null;
        }
    @endphp
    @if ($oauthType && ! $oauthType->isConfigured())
        <flux:text class="text-xs" data-test="oauth-not-set-up">{{ __('workflows.editor.provider_not_set_up', ['provider' => $oauthType->label(), 'keys' => implode(' and ', $oauthType->environmentKeys())]) }}</flux:text>
    @elseif ($oauthType && ($canConnectAccounts ?? false))
        <flux:button size="sm" icon="link" wire:click="connectAccount('{{ $field->name }}')" data-test="connect-account">
            {{ $options === [] ? __('workflows.editor.connect_provider', ['provider' => $oauthType->label()]) : __('workflows.editor.connect_another_provider_account', ['provider' => $oauthType->label()]) }}
        </flux:button>
    @elseif ($oauthType && $options === [])
        <flux:text class="text-xs">{{ __('workflows.editor.ask_an_admin_to_connect', ['provider' => $oauthType->label()]) }}</flux:text>
    @elseif ($options === [] && $field->type === Field::CREDENTIAL)
        <flux:text class="text-xs">{{ __('workflows.editor.add_one_under_credentials_first') }}</flux:text>
    @endif
@elseif ($field->type === Field::CRON)
    @php
        $expression = trim((string) $value);
        $timezone = trim((string) (($values ?? [])['timezone'] ?? '')) ?: 'UTC';
        $cronDescription = \App\Support\CronDescription::describe($expression);
        $knownTimezone = \App\Support\TimeZones::isKnown($timezone);
        $nextRuns = \App\Support\CronDescription::nextRuns($expression, $timezone);
        $presets = [
            '*/15 * * * *' => __('nodes.cron.preset_every_15_minutes'),
            '0 * * * *' => __('nodes.cron.preset_every_hour'),
            '0 9 * * *' => __('nodes.cron.preset_every_day_at_9'),
            '0 9 * * 1-5' => __('nodes.cron.preset_weekdays_at_9'),
            '0 9 * * 1' => __('nodes.cron.preset_mondays_at_9'),
            '0 0 1 * *' => __('nodes.cron.preset_first_of_the_month'),
        ];
    @endphp
    <div class="space-y-2" data-test="cron-field">
        <flux:input class="font-mono" wire:model.live.debounce.400ms="{{ $model }}" :label="$field->label" :description="$field->description" placeholder="0 9 * * 1-5" />
        <flux:dropdown position="bottom" align="start">
            <flux:button size="xs" variant="subtle" icon="clock" data-test="cron-presets">{{ __('nodes.cron.presets') }}</flux:button>
            <flux:menu>
                @foreach ($presets as $presetExpression => $presetLabel)
                    <flux:menu.item data-cron="{{ $presetExpression }}" x-on:click="$wire.set(@js($model), $el.dataset.cron)">
                        <span>{{ $presetLabel }}</span>
                        <span class="ms-auto ps-3 font-mono text-[10px] text-zinc-400">{{ $presetExpression }}</span>
                    </flux:menu.item>
                @endforeach
            </flux:menu>
        </flux:dropdown>
        @if ($expression !== '')
            <div class="rounded-lg border border-zinc-200 bg-zinc-50 p-3 text-xs dark:border-zinc-700 dark:bg-zinc-800/50" data-test="cron-preview">
                @if (! \App\Support\CronDescription::isValid($expression))
                    <p class="text-red-600 dark:text-red-400">{{ __('nodes.cron.not_a_valid_cron_expression') }}</p>
                @else
                    @if ($cronDescription)
                        <p class="font-medium text-zinc-800 dark:text-zinc-100" data-test="cron-description">{{ $cronDescription }}</p>
                    @endif
                    @if (! $knownTimezone)
                        <p class="text-red-600 dark:text-red-400">{{ __('nodes.cron.unknown_time_zone', ['timezone' => $timezone]) }}</p>
                    @elseif ($nextRuns === [])
                        <p class="text-red-600 dark:text-red-400">{{ __('nodes.cron.this_schedule_never_runs') }}</p>
                    @else
                        <p @class(['text-zinc-500', 'mt-2' => $cronDescription])>{{ __('nodes.cron.next_runs_in_timezone', ['timezone' => $timezone]) }}</p>
                        <ul class="mt-1 space-y-0.5 font-mono text-zinc-600 dark:text-zinc-300">
                            @foreach ($nextRuns as $run)
                                <li>{{ $run->locale(app()->getLocale())->isoFormat('ddd D MMM YYYY, HH:mm') }}</li>
                            @endforeach
                        </ul>
                    @endif
                @endif
            </div>
        @endif
    </div>
@elseif ($field->type === Field::AI_MODEL)
    @php
        $aiModels ??= [];
        $loadedModels = $aiModels['models'] ?? null;
        $chosenModel = trim((string) $value);
        $searchableModels = is_array($loadedModels) ? array_map(fn ($id, $name) => trim($id.' '.$name), array_keys($loadedModels), $loadedModels) : [];
    @endphp
    <div class="space-y-2" data-test="ai-model-field">
        <flux:input class="font-mono" wire:model.live.debounce.600ms="{{ $model }}" :label="$field->label" :description="$field->description" />
        <div class="flex flex-wrap items-center gap-2">
            <flux:button size="xs" variant="subtle" icon="arrow-path" wire:click="loadAiModels" wire:target="loadAiModels" wire:loading.attr="disabled" data-test="ai-load-models">
                {{ $loadedModels === null ? __('workflows.editor.ai_models.load_models') : __('workflows.editor.ai_models.reload_models') }}
            </flux:button>
            @if (is_array($loadedModels) && $loadedModels !== [])
                <flux:dropdown position="bottom" align="start">
                    <flux:button size="xs" variant="subtle" icon:trailing="chevron-down" data-test="ai-choose-model">{{ __('workflows.editor.ai_models.choose_a_model') }}</flux:button>
                    <flux:menu class="w-96 max-w-[90vw]" x-data="{
                        query: '',
                        models: @js($searchableModels),
                        matches(text) { return text.toLowerCase().includes(this.query.trim().toLowerCase()) },
                        get noneMatch() { return this.query.trim() !== '' && ! this.models.some(model => this.matches(model)) },
                        firstMatch() { return [...this.$root.querySelectorAll('[data-test=ai-model-option]')].find(option => option.offsetParent !== null) },
                    }" x-on:toggle="$event.newState === 'open' && (query = '')" x-on:focus.self="$root.querySelector('input[data-test=ai-model-search], [data-test=ai-model-search] input')?.focus()">
                        {{-- Letters typed here stay in the box: the menu would otherwise jump to an item starting with them. Down moves to the first match, and Enter picks it. --}}
                        <div class="p-1" x-on:keydown="$event.key.length === 1 && $event.stopPropagation()" x-on:keydown.down.prevent.stop="firstMatch()?.focus()" x-on:keydown.enter.prevent.stop="firstMatch()?.click()">
                            <flux:input size="sm" icon="magnifying-glass" x-model="query" clearable :placeholder="__('workflows.editor.ai_models.search_models')" data-test="ai-model-search" />
                        </div>
                        <div class="max-h-72 overflow-y-auto">
                            @foreach ($loadedModels as $modelId => $modelName)
                                <flux:menu.item wire:key="ai-model-{{ $modelId }}" x-show="matches(@js(trim($modelId.' '.$modelName)))" wire:click="pickAiModel(@js((string) $modelId))" data-test="ai-model-option">
                                    <span class="truncate font-mono">{{ $modelId }}</span>
                                    @if (filled($modelName))
                                        <span class="ms-auto ps-3 text-xs text-zinc-500 dark:text-zinc-400">{{ $modelName }}</span>
                                    @endif
                                </flux:menu.item>
                            @endforeach
                            <flux:text x-show="noneMatch" x-cloak class="px-2 py-1.5 text-xs">{{ __('workflows.editor.ai_models.no_matching_models') }}</flux:text>
                        </div>
                    </flux:menu>
                </flux:dropdown>
            @endif
        </div>
        @if (filled($aiModels['error'] ?? null))
            <flux:text class="text-xs text-red-600 dark:text-red-400" data-test="ai-models-error">{{ $aiModels['error'] }}</flux:text>
        @elseif ($loadedModels === [])
            <flux:text class="text-xs">{{ __('workflows.editor.ai_models.no_models') }}</flux:text>
        @elseif (is_array($loadedModels) && $chosenModel !== '' && ! array_key_exists($chosenModel, $loadedModels))
            <flux:text class="text-xs text-amber-600 dark:text-amber-400" data-test="ai-model-not-listed">{{ __('workflows.editor.ai_models.not_listed') }}</flux:text>
        @endif
    </div>
@elseif ($field->type === Field::MCP_TOOL)
    @php
        $mcpTools ??= [];
        $loadedTools = $mcpTools['tools'] ?? null;
        $chosenTool = is_array($loadedTools) ? ($loadedTools[trim((string) $value)] ?? null) : null;
    @endphp
    <div class="space-y-2" data-test="mcp-tool-field">
        <flux:input class="font-mono" wire:model.live.debounce.600ms="{{ $model }}" :label="$field->label" :description="$field->description" />
        <div class="flex flex-wrap items-center gap-2">
            <flux:button size="xs" variant="subtle" icon="arrow-path" wire:click="loadMcpTools" wire:target="loadMcpTools" wire:loading.attr="disabled" data-test="mcp-load-tools">
                {{ $loadedTools === null ? __('workflows.editor.mcp_tools.load_tools') : __('workflows.editor.mcp_tools.reload_tools') }}
            </flux:button>
            @if (is_array($loadedTools) && $loadedTools !== [])
                <flux:dropdown position="bottom" align="start">
                    <flux:button size="xs" variant="subtle" icon:trailing="chevron-down" data-test="mcp-choose-tool">{{ __('workflows.editor.mcp_tools.choose_a_tool') }}</flux:button>
                    <flux:menu class="max-h-80 overflow-y-auto">
                        @foreach ($loadedTools as $toolName => $tool)
                            <flux:menu.item wire:click="pickMcpTool(@js($toolName))" data-test="mcp-tool-option">
                                <span class="font-mono">{{ $toolName }}</span>
                                @if (filled($tool['title']) && $tool['title'] !== $toolName)
                                    <span class="ms-auto ps-3 text-xs text-zinc-500 dark:text-zinc-400">{{ $tool['title'] }}</span>
                                @endif
                            </flux:menu.item>
                        @endforeach
                    </flux:menu>
                </flux:dropdown>
            @endif
        </div>
        @if (filled($mcpTools['error'] ?? null))
            <flux:text class="text-xs text-red-600 dark:text-red-400" data-test="mcp-tools-error">{{ $mcpTools['error'] }}</flux:text>
        @elseif ($loadedTools === [])
            <flux:text class="text-xs">{{ __('workflows.editor.mcp_tools.no_tools') }}</flux:text>
        @elseif (is_array($loadedTools) && filled($value) && ! $chosenTool)
            <flux:text class="text-xs text-amber-600 dark:text-amber-400" data-test="mcp-tool-not-listed">{{ __('workflows.editor.mcp_tools.not_listed') }}</flux:text>
        @endif
        @if ($chosenTool)
            <div class="space-y-2 rounded-lg border border-zinc-200 bg-zinc-50 p-3 text-xs dark:border-zinc-700 dark:bg-zinc-800/50" data-test="mcp-tool-details">
                @if (filled($chosenTool['description']))
                    <p class="whitespace-pre-line text-zinc-700 dark:text-zinc-200">{{ $chosenTool['description'] }}</p>
                @endif
                @if ($chosenTool['parameters'] !== [])
                    <p class="font-medium text-zinc-800 dark:text-zinc-100">{{ __('workflows.editor.mcp_tools.parameters') }}</p>
                    <ul class="space-y-1">
                        @foreach ($chosenTool['parameters'] as $parameter)
                            <li>
                                <span class="font-mono text-zinc-800 dark:text-zinc-100">{{ $parameter['name'] }}</span>
                                <span class="font-mono text-zinc-500 dark:text-zinc-400">{{ $parameter['type'] }}</span>
                                <span class="text-zinc-500 dark:text-zinc-400">· {{ $parameter['required'] ? __('workflows.editor.mcp_tools.required') : __('workflows.editor.mcp_tools.optional') }}</span>
                                @if (filled($parameter['description']))
                                    <span class="block text-zinc-600 dark:text-zinc-300">{{ $parameter['description'] }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif
    </div>
@elseif ($field->type === Field::TIMEZONE)
    @php
        $currentTimezone = trim((string) $value);
    @endphp
    <flux:select wire:model.live="{{ $model }}" :label="$field->label" :description="$field->description" data-test="timezone-field">
        @if ($currentTimezone !== '' && ! \App\Support\TimeZones::isKnown($currentTimezone))
            <flux:select.option :value="$currentTimezone">{{ __('workflows.editor.unknown_time_zone_option', ['timezone' => $currentTimezone]) }}</flux:select.option>
        @endif
        <flux:select.option value="UTC">UTC</flux:select.option>
        @foreach (\App\Support\TimeZones::grouped() as $region => $zones)
            <optgroup label="{{ $region }}">
                @foreach ($zones as $zone => $place)
                    <flux:select.option :value="$zone">{{ $place }}</flux:select.option>
                @endforeach
            </optgroup>
        @endforeach
    </flux:select>
@elseif ($field->type === Field::USERS)
    <flux:checkbox.group wire:model.live="{{ $model }}" :label="$field->label" :description="$field->description">
        <div class="max-h-48 space-y-2 overflow-y-auto rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
            @forelse ($choices['users'] as $optionValue => $optionLabel)
                <flux:checkbox :value="(string) $optionValue" :label="$optionLabel" />
            @empty
                <flux:text class="text-xs">{{ __('workflows.editor.no_people_to_choose') }}</flux:text>
            @endforelse
        </div>
    </flux:checkbox.group>
@elseif ($field->type === Field::KEY_VALUE)
    <flux:field>
        <flux:label>{{ $field->label }}</flux:label>
        @if ($field->description)
            <flux:description>{{ $field->description }}</flux:description>
        @endif
        <div class="space-y-2">
            @foreach ((array) $value as $index => $row)
                <div class="flex items-start gap-2" wire:key="{{ $model }}-{{ $index }}">
                    <div class="w-28 shrink-0">
                        <flux:input size="sm" class="font-mono" wire:model.live.debounce.600ms="{{ $model }}.{{ $index }}.key" :placeholder="__('workflows.editor.key')" />
                    </div>
                    <div class="min-w-0 flex-1">
                        @if ($pickable)
                            @include('partials.template-editor', ['model' => "{$model}.{$index}.value", 'single' => true, 'size' => 'sm', 'picker' => $picker, 'previewWith' => $previewWith,
                                'label' => null, 'description' => null, 'placeholder' => __('workflows.editor.value')])
                        @else
                            <flux:input size="sm" class="font-mono" wire:model.live.debounce.600ms="{{ $model }}.{{ $index }}.value" :placeholder="__('workflows.editor.value')" />
                        @endif
                    </div>
                    <flux:button size="sm" variant="ghost" icon="x-mark" class="shrink-0" wire:click="removeRow('{{ $field->name }}', {{ $index }})" :aria-label="__('common.remove')" />
                </div>
            @endforeach
            <flux:button size="sm" icon="plus" wire:click="addRow('{{ $field->name }}')">{{ __('common.add') }}</flux:button>
        </div>
    </flux:field>
@elseif (in_array($field->type, [Field::LIST, Field::SCHEMA], true))
    @php($rowCount = count(array_filter((array) $value, 'is_array')))
    <flux:field @class(['border-t border-zinc-200 pt-4 dark:border-zinc-700' => $field->foldRows]) data-test="list-{{ $field->name }}">
        <div class="flex items-center justify-between gap-2">
            <flux:label>
                {{ $field->label }}
                @if ($field->foldRows)
                    <flux:badge size="sm" class="ms-2" data-test="list-count">{{ $rowCount }}</flux:badge>
                @endif
            </flux:label>
            @if ($field->foldRows)
                <flux:button size="xs" variant="ghost" icon="plus" wire:click="addRow('{{ $field->name }}')">{{ $field->addLabel ?? __('common.add') }}</flux:button>
            @endif
        </div>
        @if ($field->description)
            <flux:description>{{ $field->description }}</flux:description>
        @endif
        <div @class(['space-y-3' => ! $field->foldRows, 'space-y-2' => $field->foldRows])>
            @foreach ((array) $value as $index => $row)
                @continue($field->foldRows && ! is_array($row))
                @php($open = ! $field->foldRows || in_array("{$field->name}.{$index}", $openRows ?? [], true))
                @if (! $open)
                    {{-- A folded row: its first value and the node's summary, opened with a click. A div, so it still opens while the form is read-only. --}}
                    <div role="button" tabindex="0" aria-expanded="false" class="flex items-center gap-2 rounded-lg border border-zinc-200 px-3 py-2 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800"
                        wire:key="{{ $model }}-{{ $index }}-folded" wire:click="toggleRow('{{ $field->name }}', {{ $index }})" wire:keydown.enter="toggleRow('{{ $field->name }}', {{ $index }})" data-test="folded-row">
                        <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 text-zinc-400" />
                        <div class="min-w-0 flex-1">
                            <div class="truncate text-sm font-medium">{{ filled($row[$field->fields[0]->name] ?? null) ? $row[$field->fields[0]->name] : __('workflows.editor.untitled') }}</div>
                            @if (filled($summary = ($definition ?? null)?->rowSummary($field->name, $row) ?? ''))
                                <div class="truncate text-xs text-zinc-500 dark:text-zinc-400">{{ $summary }}</div>
                            @endif
                        </div>
                    </div>
                    @continue
                @endif
                <div class="space-y-2 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700" wire:key="{{ $model }}-{{ $index }}">
                    @if ($field->foldRows)
                        <div role="button" tabindex="0" aria-expanded="true" class="-m-1 flex items-center gap-2 rounded-md p-1 hover:bg-zinc-50 dark:hover:bg-zinc-800"
                            wire:click="toggleRow('{{ $field->name }}', {{ $index }})" wire:keydown.enter="toggleRow('{{ $field->name }}', {{ $index }})" data-test="open-row">
                            <flux:icon.chevron-down variant="micro" class="size-4 shrink-0 text-zinc-400" />
                            <span class="min-w-0 flex-1 truncate text-sm font-medium">{{ filled($row[$field->fields[0]->name] ?? null) ? $row[$field->fields[0]->name] : __('workflows.editor.untitled') }}</span>
                        </div>
                    @endif
                    @foreach ($field->fields as $sub)
                        @continue(! $sub->isVisible((array) $row, $field->fields))
                        @if ($sub->type === Field::KEY_VALUE && $pickable)
                            @include('partials.template-editor', ['model' => "{$model}.{$index}.{$sub->name}", 'single' => false, 'rows' => 2, 'picker' => $picker,
                                'label' => $sub->label, 'description' => __('workflows.editor.one_per_line_as_value'), 'placeholder' => null])
                        @elseif ($sub->type === Field::KEY_VALUE)
                            <flux:textarea size="sm" rows="2" class="font-mono" wire:model.live.debounce.600ms="{{ $model }}.{{ $index }}.{{ $sub->name }}"
                                :label="$sub->label" :description="__('workflows.editor.one_per_line_as_value')" />
                        @elseif ($sub->type === Field::BOOLEAN)
                            <flux:switch wire:model.live="{{ $model }}.{{ $index }}.{{ $sub->name }}" :label="$sub->label" :description="$sub->description" />
                        @elseif ($sub->type === Field::SELECT)
                            <flux:select size="sm" wire:model.live="{{ $model }}.{{ $index }}.{{ $sub->name }}" :label="$sub->label" :description="$sub->description">
                                @foreach ($sub->options as $optionValue => $optionLabel)
                                    <flux:select.option :value="$optionValue">{{ $optionLabel }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @elseif ($sub->type === Field::TEXTAREA)
                            <flux:textarea size="sm" rows="3" wire:model.live.debounce.600ms="{{ $model }}.{{ $index }}.{{ $sub->name }}" :label="$sub->label" :description="$sub->description" data-test="list-sub-textarea" />
                        @elseif ($sub->type === Field::LIST)
                            {{-- A list inside a row, such as a tool's arguments, as compact rows: its first text field, selects, and remove on one line,
                                 any other text fields and switches on a second --}}
                            @php($firstLine = array_values(array_filter($sub->fields, fn ($nested, $i) => $i === 0 || $nested->type === Field::SELECT, ARRAY_FILTER_USE_BOTH)))
                            @php($secondLine = array_values(array_filter($sub->fields, fn ($nested) => ! in_array($nested, $firstLine, true))))
                            <flux:field data-test="nested-list">
                                <flux:label>{{ $sub->label }}</flux:label>
                                <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
                                    @foreach ((array) ($row[$sub->name] ?? []) as $nestedIndex => $nestedRow)
                                        @continue(! is_array($nestedRow))
                                        @php($nestedPrefix = "{$model}.{$index}.{$sub->name}.{$nestedIndex}")
                                        <div class="space-y-1.5 py-2" wire:key="{{ $model }}-{{ $index }}-{{ $sub->name }}-{{ $nestedIndex }}" data-test="nested-row">
                                            <div class="flex items-center gap-2">
                                                @foreach ($firstLine as $nested)
                                                    @if ($nested->type === Field::SELECT)
                                                        <div class="w-36 shrink-0">
                                                            <flux:select size="sm" wire:model.live="{{ $nestedPrefix }}.{{ $nested->name }}" :aria-label="$nested->label">
                                                                @foreach ($nested->options as $optionValue => $optionLabel)
                                                                    <flux:select.option :value="$optionValue">{{ $optionLabel }}</flux:select.option>
                                                                @endforeach
                                                            </flux:select>
                                                        </div>
                                                    @else
                                                        <div class="min-w-0 flex-1">
                                                            <flux:input size="sm" class="font-mono" wire:model.live.debounce.600ms="{{ $nestedPrefix }}.{{ $nested->name }}" :aria-label="$nested->label" :placeholder="$nested->label" />
                                                        </div>
                                                    @endif
                                                @endforeach
                                                <flux:button size="xs" variant="ghost" icon="x-mark" :aria-label="__('common.remove')" wire:click="removeRow('{{ $field->name }}.{{ $index }}.{{ $sub->name }}', {{ $nestedIndex }})" />
                                            </div>
                                            @if ($secondLine !== [])
                                                <div class="flex items-center gap-3">
                                                    @foreach ($secondLine as $nested)
                                                        @if ($nested->type === Field::BOOLEAN)
                                                            <flux:checkbox wire:model.live="{{ $nestedPrefix }}.{{ $nested->name }}" :label="$nested->label" class="shrink-0" />
                                                        @else
                                                            <div class="min-w-0 flex-1">
                                                                <flux:input size="sm" wire:model.live.debounce.600ms="{{ $nestedPrefix }}.{{ $nested->name }}" :aria-label="$nested->label" :placeholder="$nested->label" />
                                                            </div>
                                                        @endif
                                                    @endforeach
                                                </div>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                                <div>
                                    <flux:button size="xs" variant="ghost" icon="plus" wire:click="addRow('{{ $field->name }}.{{ $index }}.{{ $sub->name }}')" data-test="nested-list-add">{{ $sub->addLabel ?? __('common.add') }}</flux:button>
                                </div>
                            </flux:field>
                        @else
                            <div data-test="list-sub-field"{{ $pickable ? ' data-templated' : '' }}>
                                @if ($pickable)
                                    @include('partials.template-editor', ['model' => "{$model}.{$index}.{$sub->name}", 'single' => true, 'size' => 'sm', 'picker' => $picker,
                                        'label' => $sub->label, 'description' => $sub->description, 'placeholder' => null])
                                @else
                                    <flux:input size="sm" wire:model.live.debounce.600ms="{{ $model }}.{{ $index }}.{{ $sub->name }}" :label="$sub->label" :description="$sub->description" />
                                @endif
                            </div>
                        @endif
                    @endforeach
                    <flux:button size="sm" variant="ghost" icon="trash" wire:click="removeRow('{{ $field->name }}', {{ $index }})">{{ __('common.remove') }}</flux:button>
                </div>
            @endforeach
            @unless ($field->foldRows)
                <flux:button size="sm" icon="plus" wire:click="addRow('{{ $field->name }}')">{{ $field->addLabel ?? __('common.add') }}</flux:button>
            @endunless
        </div>
    </flux:field>
@elseif ($field->isJson($values ?? []))
    @include('partials.json-editor', ['model' => $model, 'label' => $field->label, 'description' => $description, 'picker' => $pickable ? $picker : null])
@elseif ($pickable)
    @include('partials.template-editor', ['model' => $model, 'single' => $field->type !== Field::TEXTAREA, 'size' => null, 'picker' => $picker, 'previewWith' => $previewWith,
        'label' => $field->label, 'description' => $description, 'placeholder' => null])
@elseif ($field->type === Field::TEXTAREA)
    <flux:textarea rows="4" wire:model.live.debounce.600ms="{{ $model }}" :label="$field->label" :description="$description" />
@else
    <flux:input :type="$field->type === Field::NUMBER ? 'number' : 'text'" wire:model.live.debounce.600ms="{{ $model }}" :label="$field->label" :description="$description" />
@endif
