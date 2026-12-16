{{--
    TEMPORARY (local only): every Flux component and variant the app uses,
    to compare side by side with the React kit at /dev/ui. Remove once the
    React migration is done.
--}}
@php
    $section = 'border-b border-zinc-200 py-8 dark:border-zinc-700';
    $label = 'mb-6 font-mono text-xs text-zinc-500 dark:text-zinc-400';
@endphp
<!DOCTYPE html>
<html lang="en" class="dark">
    <head>
        @include('partials.head', ['title' => 'Flux gallery'])
        @livewireStyles
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <main class="mx-auto w-[1200px] px-8 pb-64">
            <section data-section="buttons" class="{{ $section }}">
                <div class="{{ $label }}">Buttons</div>
                <div class="space-y-4">
                    @foreach (['base', 'sm', 'xs'] as $size)
                        <div class="flex items-center gap-3">
                            @foreach (['primary', 'filled', 'outline', 'ghost', 'subtle', 'danger'] as $variant)
                                <flux:button :variant="$variant" :size="$size">Button</flux:button>
                            @endforeach
                        </div>
                    @endforeach
                </div>
            </section>

            <section data-section="button-icons" class="{{ $section }}">
                <div class="{{ $label }}">Button icons</div>
                <div class="flex items-center gap-3">
                    <flux:button variant="primary" icon="plus">New workflow</flux:button>
                    <flux:button icon="arrow-down-tray">Export</flux:button>
                    <flux:button icon:trailing="chevron-down">Options</flux:button>
                    <flux:button variant="ghost" icon="ellipsis-horizontal" />
                    <flux:button size="sm" icon="arrow-uturn-left" />
                    <flux:button size="sm" icon="play-circle">Runs</flux:button>
                    <flux:button size="xs" icon="trash">Delete</flux:button>
                    <flux:button size="xs" variant="ghost" icon="x-mark" />
                    <flux:button variant="primary" :loading="true" data-loading>Saving</flux:button>
                    <flux:button disabled>Disabled</flux:button>
                </div>
            </section>

            <section data-section="button-groups" class="{{ $section }}">
                <div class="{{ $label }}">Button groups</div>
                <div class="flex items-center gap-6">
                    <flux:button.group>
                        <flux:button size="sm" icon="arrow-uturn-left" />
                        <flux:button size="sm" icon="arrow-uturn-right" />
                    </flux:button.group>
                    <flux:button.group>
                        <flux:button>One</flux:button>
                        <flux:button>Two</flux:button>
                        <flux:button>Three</flux:button>
                    </flux:button.group>
                    <flux:button.group>
                        <flux:button variant="primary">Save</flux:button>
                        <flux:button variant="primary" icon="chevron-down" />
                    </flux:button.group>
                </div>
            </section>

            <section data-section="badges" class="{{ $section }}">
                <div class="{{ $label }}">Badges</div>
                <div class="space-y-4">
                    <div class="flex items-center gap-3">
                        @foreach (['zinc', 'green', 'amber', 'red', 'blue', 'violet'] as $color)
                            <flux:badge :color="$color">{{ ucfirst($color) }}</flux:badge>
                        @endforeach
                    </div>
                    <div class="flex items-center gap-3">
                        @foreach (['zinc', 'green', 'amber', 'red', 'blue', 'violet'] as $color)
                            <flux:badge :color="$color" size="sm">{{ ucfirst($color) }}</flux:badge>
                        @endforeach
                    </div>
                    <div class="flex items-center gap-3">
                        <flux:badge size="lg">Large</flux:badge>
                        <flux:badge size="sm" icon="pause-circle">Disabled</flux:badge>
                        <flux:badge color="blue">Tag <flux:badge.close /></flux:badge>
                        <flux:badge color="green" variant="pill">Pill</flux:badge>
                        <flux:badge color="green" variant="solid">Solid</flux:badge>
                    </div>
                </div>
            </section>

            <section data-section="callouts" class="{{ $section }}">
                <div class="{{ $label }}">Callouts</div>
                <div class="grid grid-cols-2 gap-4">
                    <flux:callout icon="information-circle" heading="Default callout" text="Something worth knowing about this page." />
                    <flux:callout variant="secondary" icon="information-circle" heading="Secondary callout" text="Something worth knowing about this page." />
                    <flux:callout variant="success" icon="check-circle" heading="Success callout" text="The workflow was published." />
                    <flux:callout variant="warning" icon="exclamation-triangle" heading="Warning callout" text="This key expires in three days." />
                    <flux:callout variant="danger" icon="x-circle" heading="Danger callout" text="The run failed at Send email." />
                    <flux:callout variant="warning" icon="exclamation-triangle" heading="Heading only" />
                </div>
            </section>

            <section data-section="typography" class="{{ $section }}">
                <div class="{{ $label }}">Typography</div>
                <div class="grid grid-cols-2 gap-8">
                    <div class="space-y-4">
                        <flux:heading size="xl" level="1">Heading xl</flux:heading>
                        <flux:heading size="lg" level="2">Heading lg</flux:heading>
                        <flux:heading level="3">Heading base</flux:heading>
                        <div>
                            <flux:heading size="xl" level="1">Page heading</flux:heading>
                            <flux:subheading size="lg">Subheading lg under a heading</flux:subheading>
                        </div>
                        <flux:subheading>Subheading base</flux:subheading>
                    </div>
                    <div class="space-y-4">
                        <flux:text>Text: the quick brown fox jumps over the lazy dog.</flux:text>
                        <flux:text size="sm">Text sm: the quick brown fox jumps over the lazy dog.</flux:text>
                        <flux:text size="lg">Text lg: the quick brown fox.</flux:text>
                        <flux:text variant="subtle">Text subtle: the quick brown fox.</flux:text>
                        <flux:text variant="strong">Text strong: the quick brown fox.</flux:text>
                        <flux:text color="red">Text red: the quick brown fox.</flux:text>
                        <flux:text>A <flux:link href="#">default link</flux:link>, a <flux:link variant="subtle" href="#">subtle link</flux:link> and a <flux:link variant="ghost" href="#">ghost link</flux:link>.</flux:text>
                    </div>
                </div>
            </section>

            <section data-section="inputs" class="{{ $section }}">
                <div class="{{ $label }}">Inputs</div>
                <div class="grid grid-cols-3 gap-6">
                    <flux:input label="Name" placeholder="Your name" />
                    <flux:input label="Email" type="email" value="ada@example.com" description="We never share it." />
                    <flux:input label="Webhook URL" badge="Required" placeholder="https://" />
                    <flux:input size="sm" placeholder="Small input" />
                    <flux:input size="sm" icon="magnifying-glass" placeholder="Search nodes" />
                    <flux:input icon="magnifying-glass" placeholder="Search" clearable value="Gmail" />
                    <flux:input label="Token" value="wag_1234567890" copyable readonly />
                    <flux:input label="Password" type="password" value="secret-password" viewable />
                    <flux:input label="Disabled" value="Can't change this" disabled />
                    <flux:field>
                        <flux:label>Invalid</flux:label>
                        <flux:input value="not an email" invalid />
                        <flux:error message="Enter a valid email address." />
                    </flux:field>
                    <flux:input label="Number" type="number" value="42" />
                    <flux:input label="File" type="file" />
                </div>
            </section>

            <section data-section="textarea-select" class="{{ $section }}">
                <div class="{{ $label }}">Textarea and select</div>
                <div class="grid grid-cols-3 gap-6">
                    <flux:textarea label="Description" placeholder="What does this workflow do?" rows="3" />
                    <flux:textarea label="Read only" rows="3" readonly>Sends a Slack message when a form is submitted.</flux:textarea>
                    <div class="space-y-6">
                        <flux:select label="Trigger">
                            <flux:select.option>Webhook</flux:select.option>
                            <flux:select.option>Schedule</flux:select.option>
                            <flux:select.option>Form</flux:select.option>
                        </flux:select>
                        <flux:select size="sm" placeholder="Choose…">
                            <flux:select.option>Webhook</flux:select.option>
                            <flux:select.option>Schedule</flux:select.option>
                        </flux:select>
                    </div>
                </div>
            </section>

            <section data-section="choices" class="{{ $section }}">
                <div class="{{ $label }}">Checkboxes, radios and switches</div>
                <div class="grid grid-cols-3 gap-8">
                    <div class="space-y-6">
                        <flux:checkbox label="Remember me" />
                        <flux:checkbox label="Send a digest" description="Once a day, at nine." checked />
                        <flux:checkbox label="Disabled" disabled />
                        <flux:checkbox.group label="Notify me about" description="Pick as many as you like.">
                            <flux:checkbox label="Failed runs" value="failed" checked />
                            <flux:checkbox label="Approvals" value="approvals" />
                            <flux:checkbox label="Invitations" value="invitations" />
                        </flux:checkbox.group>
                    </div>
                    <div class="space-y-6">
                        <flux:radio.group label="Who can run it">
                            <flux:radio value="everyone" label="Everyone" description="Anyone in the workspace." checked />
                            <flux:radio value="editors" label="Editors" description="People who can edit workflows." />
                            <flux:radio value="nobody" label="Nobody" />
                        </flux:radio.group>
                    </div>
                    <div class="space-y-6">
                        <flux:radio.group variant="segmented">
                            <flux:radio value="light" icon="sun">Light</flux:radio>
                            <flux:radio value="dark" icon="moon">Dark</flux:radio>
                            <flux:radio value="system" icon="computer-desktop" checked>System</flux:radio>
                        </flux:radio.group>
                        <flux:radio.group variant="segmented" size="sm">
                            <flux:radio value="day" checked>Day</flux:radio>
                            <flux:radio value="week">Week</flux:radio>
                        </flux:radio.group>
                        <flux:switch label="Enabled" description="Runs when its trigger fires." checked />
                        <flux:switch label="Off" />
                    </div>
                </div>
            </section>

            <section data-section="otp-fields" class="{{ $section }}">
                <div class="{{ $label }}">OTP and fields</div>
                <div class="grid grid-cols-3 gap-8">
                    <flux:otp length="6" label="Code" label:sr-only />
                    <flux:field variant="inline">
                        <flux:checkbox />
                        <flux:label>Inline field</flux:label>
                    </flux:field>
                    <flux:fieldset>
                        <flux:legend>Fieldset legend</flux:legend>
                        <flux:description>A description for the group.</flux:description>
                        <div class="mt-4 space-y-4">
                            <flux:input label="City" />
                        </div>
                    </flux:fieldset>
                </div>
            </section>

            <section data-section="separators" class="{{ $section }}">
                <div class="{{ $label }}">Separators and spacer</div>
                <div class="space-y-6">
                    <flux:separator />
                    <flux:separator text="or" />
                    <flux:separator variant="subtle" />
                    <div class="flex h-8 items-center gap-3">
                        <flux:text>Left</flux:text>
                        <flux:separator vertical />
                        <flux:text>Middle</flux:text>
                        <flux:spacer />
                        <flux:text>Right</flux:text>
                    </div>
                </div>
            </section>

            <section data-section="avatars" class="{{ $section }}">
                <div class="{{ $label }}">Avatars and cards</div>
                <div class="grid grid-cols-2 gap-8">
                    <div class="space-y-6">
                        <div class="flex items-center gap-3">
                            @foreach (['xs', 'sm', null, 'lg', 'xl'] as $size)
                                <flux:avatar :size="$size" name="Ada Lovelace" />
                            @endforeach
                            <flux:avatar circle size="xs" initials="AL" />
                            <flux:avatar circle name="Grace Hopper" />
                        </div>
                        <flux:profile name="Ada Lovelace" initials="AL" />
                        <flux:profile circle initials="AL" />
                    </div>
                    <div class="space-y-4">
                        <flux:card>
                            <flux:heading size="lg">Card heading</flux:heading>
                            <flux:text class="mt-2">A card groups related content.</flux:text>
                        </flux:card>
                        <flux:card size="sm">
                            <flux:heading>Small card</flux:heading>
                        </flux:card>
                    </div>
                </div>
            </section>

            <section data-section="skeleton" class="{{ $section }}">
                <div class="{{ $label }}">Skeleton</div>
                <div class="grid grid-cols-2 gap-8">
                    <div class="space-y-3">
                        <flux:skeleton.line />
                        <flux:skeleton.line class="w-1/2" />
                        <flux:skeleton.line size="lg" />
                    </div>
                    <flux:skeleton class="size-16 rounded-lg" />
                </div>
            </section>

            <section data-section="table" class="{{ $section }}">
                <div class="{{ $label }}">Table and pagination</div>
                <flux:table :paginate="new \Illuminate\Pagination\LengthAwarePaginator(range(1, 10), 95, 10, 4, ['path' => '/dev/flux'])">
                    <flux:table.columns>
                        <flux:table.column>Name</flux:table.column>
                        <flux:table.column>Status</flux:table.column>
                        <flux:table.column>Runs</flux:table.column>
                        <flux:table.column align="end">Owner</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        <flux:table.row>
                            <flux:table.cell variant="strong">Welcome email</flux:table.cell>
                            <flux:table.cell><flux:badge size="sm" color="green">Published v3</flux:badge></flux:table.cell>
                            <flux:table.cell>128</flux:table.cell>
                            <flux:table.cell align="end">Ada Lovelace</flux:table.cell>
                        </flux:table.row>
                        <flux:table.row>
                            <flux:table.cell variant="strong">Nightly report</flux:table.cell>
                            <flux:table.cell><flux:badge size="sm">Draft</flux:badge></flux:table.cell>
                            <flux:table.cell>0</flux:table.cell>
                            <flux:table.cell align="end">Grace Hopper</flux:table.cell>
                        </flux:table.row>
                    </flux:table.rows>
                </flux:table>
                <div class="mt-8 space-y-6">
                    <flux:pagination :paginator="new \Illuminate\Pagination\LengthAwarePaginator(range(1, 10), 25, 10, 1, ['path' => '/dev/flux'])" />
                    <flux:pagination :paginator="new \Illuminate\Pagination\Paginator(range(1, 11), 10, 2, ['path' => '/dev/flux'])" />
                </div>
            </section>

            <section data-section="navigation" class="{{ $section }}">
                <div class="{{ $label }}">Tabs and navigation</div>
                <div class="grid grid-cols-2 gap-8">
                    <div>
                        <x-tabs :tabs="['overview' => 'Overview', 'members' => 'Members', 'settings' => 'Settings']" selected="members" :invalid="['settings']">
                            <x-tabs.panel name="overview"><flux:text>Overview panel</flux:text></x-tabs.panel>
                            <x-tabs.panel name="members"><flux:text>Members panel</flux:text></x-tabs.panel>
                            <x-tabs.panel name="settings"><flux:text>Settings panel</flux:text></x-tabs.panel>
                        </x-tabs>
                        <x-tabs :tabs="['overview' => 'Overview', 'members' => 'Members']" selected="members">
                            <x-tabs.panel name="overview"><flux:text>Overview panel</flux:text></x-tabs.panel>
                            <x-tabs.panel name="members"><flux:text>Members panel</flux:text></x-tabs.panel>
                        </x-tabs>
                    </div>
                    <div class="w-56">
                        <flux:navlist>
                            <flux:navlist.item href="#" current>Profile</flux:navlist.item>
                            <flux:navlist.item href="#">Security</flux:navlist.item>
                            <flux:navlist.item href="#" icon="bell">Notifications</flux:navlist.item>
                        </flux:navlist>
                    </div>
                </div>
                <div class="mt-6 border-b border-zinc-200 dark:border-zinc-700">
                    <flux:navbar scrollable class="-mb-px">
                        <flux:navbar.item href="#" current>Workspaces</flux:navbar.item>
                        <flux:navbar.item href="#">Users</flux:navbar.item>
                        <flux:navbar.item href="#">Sign-in providers</flux:navbar.item>
                        <flux:spacer />
                        <flux:navbar.item href="#" icon:trailing="arrow-up-right" :current="false">Audit log</flux:navbar.item>
                    </flux:navbar>
                </div>
                <flux:navbar class="mt-4">
                    <flux:navbar.item icon="layout-grid" href="#" current>Dashboard</flux:navbar.item>
                    <flux:navbar.item class="!h-10 [&>div>svg]:size-5" icon="magnifying-glass" href="#" label="Search" />
                    <flux:navbar.item class="h-10 [&>div>svg]:size-5" icon="folder-git-2" href="#" label="Repository" />
                    <flux:navbar.item class="h-10 [&>div>svg]:size-5" icon="book-open-text" href="#" label="Documentation" />
                </flux:navbar>
            </section>

            <section data-section="overlays" class="{{ $section }}">
                <div class="{{ $label }}">Menus, tooltips, modals and toasts</div>
                <div class="flex items-start gap-6">
                    <div data-open="tooltip">
                        <flux:tooltip content="Undo (Ctrl+Z)">
                            <flux:button icon="arrow-uturn-left" />
                        </flux:tooltip>
                    </div>
                    <div data-open="tooltip-bottom">
                        <flux:tooltip content="Search" position="bottom">
                            <flux:button variant="ghost" icon="magnifying-glass" />
                        </flux:tooltip>
                    </div>
                    <div data-open="menu">
                        <flux:dropdown>
                            <flux:button icon:trailing="chevron-down">Menu</flux:button>
                            <flux:menu>
                                <flux:menu.heading>Signed in as Ada</flux:menu.heading>
                                <flux:menu.item icon="pencil-square">Open editor</flux:menu.item>
                                <flux:menu.item icon="arrow-down-tray" kbd="⌘E">Export JSON</flux:menu.item>
                                <flux:menu.item>No icon</flux:menu.item>
                                <flux:menu.item icon="lock-closed" disabled>Disabled</flux:menu.item>
                                <flux:menu.submenu heading="Move to">
                                    <flux:menu.item>Marketing</flux:menu.item>
                                    <flux:menu.item>Sales</flux:menu.item>
                                </flux:menu.submenu>
                                <flux:menu.group heading="Workspace">
                                    <flux:menu.item icon="cog">Settings</flux:menu.item>
                                </flux:menu.group>
                                <flux:menu.radio.group>
                                    <flux:menu.radio checked>Newest first</flux:menu.radio>
                                    <flux:menu.radio>Oldest first</flux:menu.radio>
                                </flux:menu.radio.group>
                                <flux:menu.separator />
                                <flux:menu.checkbox checked>Show disabled</flux:menu.checkbox>
                                <flux:menu.separator />
                                <flux:menu.item variant="danger" icon="trash">Delete</flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    </div>
                    <div data-open="menu-end" class="ms-auto">
                        <flux:dropdown align="end">
                            <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" />
                            <flux:menu>
                                <flux:menu.item icon="pencil-square">Open editor</flux:menu.item>
                                <flux:menu.item icon="arrow-down-tray">Export JSON</flux:menu.item>
                                <flux:menu.separator />
                                <flux:menu.item variant="danger" icon="trash">Delete</flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    </div>
                    <div data-open="modal">
                        <flux:modal.trigger name="gallery-modal">
                            <flux:button>Modal</flux:button>
                        </flux:modal.trigger>
                    </div>
                    <div data-open="confirm">
                        <flux:modal.trigger name="confirm-dialog">
                            <flux:button>Confirm</flux:button>
                        </flux:modal.trigger>
                    </div>
                    <div data-open="toasts" x-data>
                        <flux:button x-on:click="galleryToasts()">Toasts</flux:button>
                    </div>
                </div>

                <flux:modal name="gallery-modal" class="md:w-lg">
                    <div class="space-y-6">
                        <div>
                            <flux:heading size="lg">New workflow</flux:heading>
                            <flux:text class="mt-2">Give it a name. You can change it later.</flux:text>
                        </div>
                        <flux:input label="Name" value="Welcome email" />
                        <div class="flex justify-end gap-2">
                            <flux:modal.close>
                                <flux:button variant="ghost">Cancel</flux:button>
                            </flux:modal.close>
                            <flux:button variant="primary">Create and open</flux:button>
                        </div>
                    </div>
                </flux:modal>

                <flux:modal name="confirm-dialog" class="md:w-md">
                    <div class="space-y-6">
                        <div>
                            <flux:heading size="lg">Delete this workflow?</flux:heading>
                            <flux:text class="mt-2">Its runs are deleted too. This can't be undone.</flux:text>
                        </div>
                        <div class="flex justify-end gap-2">
                            <flux:button variant="ghost">Cancel</flux:button>
                            <flux:button variant="danger">Delete</flux:button>
                        </div>
                    </div>
                </flux:modal>
            </section>
        </main>

        <flux:toast.group>
            <flux:toast />
        </flux:toast.group>

        @livewireScripts
        @fluxScripts
        <script>
            function galleryToasts() {
                Flux.toast({ text: 'Plain toast', duration: 0 });
                Flux.toast({ heading: 'Changes saved', text: 'Your workflow was published.', variant: 'success', duration: 0 });
                Flux.toast({ text: 'This key expires soon.', variant: 'warning', duration: 0 });
                Flux.toast({ text: 'The run failed.', variant: 'danger', duration: 0 });
            }
        </script>
    </body>
</html>
