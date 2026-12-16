/*
 * TEMPORARY (local only): the React kit, laid out exactly as the Flux
 * gallery at /dev/flux so the two can be screenshotted and compared. The
 * text is sample text, not UI copy, so it isn't in lang/. Remove once the
 * React migration is done.
 */
import { useState, type ReactNode } from 'react';
import { useConfirm } from '@/components/confirm';
import { Avatar, Profile } from '@/components/ui/avatar';
import { Badge, BadgeClose } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { Checkbox, CheckboxGroup } from '@/components/ui/checkbox';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuHeading,
    DropdownMenuItem,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuSub,
    DropdownMenuSubContent,
    DropdownMenuSubTrigger,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Description, Field, FieldError, Fieldset, Label, Legend } from '@/components/ui/field';
import { Heading, Subheading } from '@/components/ui/heading';
import { FileInput, Input } from '@/components/ui/input';
import { TextLink } from '@/components/ui/link';
import { Navbar, NavbarItem, Navlist, NavlistItem } from '@/components/ui/navbar';
import { Otp } from '@/components/ui/otp';
import { Pagination } from '@/components/ui/pagination';
import { Radio, RadioGroup } from '@/components/ui/radio-group';
import { Select, SelectOption } from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Skeleton, SkeletonLine } from '@/components/ui/skeleton';
import { showToast } from '@/components/ui/sonner';
import { Spacer } from '@/components/ui/spacer';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs, TabsPanel } from '@/components/ui/tabs';
import { Text } from '@/components/ui/text';
import { Textarea } from '@/components/ui/textarea';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';

const colors = ['zinc', 'green', 'amber', 'red', 'blue', 'violet'] as const;

function Section({ name, label, children }: { name: string; label: string; children: ReactNode }) {
    return (
        <section data-section={name} className="border-b border-zinc-200 py-8 dark:border-zinc-700">
            <div className="mb-6 font-mono text-xs text-zinc-500 dark:text-zinc-400">{label}</div>
            {children}
        </section>
    );
}

export default function UiGallery() {
    const confirm = useConfirm();
    const [page, setPage] = useState(4);

    return (
        <main className="mx-auto w-[1200px] px-8 pb-64">
            <Section name="buttons" label="Buttons">
                <div className="space-y-4">
                    {(['default', 'sm', 'xs'] as const).map((size) => (
                        <div key={size} className="flex items-center gap-3">
                            {(['primary', 'filled', 'outline', 'ghost', 'subtle', 'danger'] as const).map((variant) => (
                                <Button key={variant} variant={variant} size={size}>Button</Button>
                            ))}
                        </div>
                    ))}
                </div>
            </Section>

            <Section name="button-icons" label="Button icons">
                <div className="flex items-center gap-3">
                    <Button variant="primary" icon="plus">New workflow</Button>
                    <Button variant="outline" icon="arrow-down-tray">Export</Button>
                    <Button variant="outline" iconTrailing="chevron-down">Options</Button>
                    <Button variant="ghost" icon="ellipsis-horizontal" />
                    <Button variant="outline" size="sm" icon="arrow-uturn-left" />
                    <Button variant="outline" size="sm" icon="play-circle">Runs</Button>
                    <Button variant="outline" size="xs" icon="trash">Delete</Button>
                    <Button variant="ghost" size="xs" icon="x-mark" />
                    <Button variant="primary" loading>Saving</Button>
                    <Button variant="outline" disabled>Disabled</Button>
                </div>
            </Section>

            <Section name="button-groups" label="Button groups">
                <div className="flex items-center gap-6">
                    <ButtonGroup>
                        <Button variant="outline" size="sm" icon="arrow-uturn-left" />
                        <Button variant="outline" size="sm" icon="arrow-uturn-right" />
                    </ButtonGroup>
                    <ButtonGroup>
                        <Button variant="outline">One</Button>
                        <Button variant="outline">Two</Button>
                        <Button variant="outline">Three</Button>
                    </ButtonGroup>
                    <ButtonGroup>
                        <Button variant="primary">Save</Button>
                        <Button variant="primary" icon="chevron-down" />
                    </ButtonGroup>
                </div>
            </Section>

            <Section name="badges" label="Badges">
                <div className="space-y-4">
                    <div className="flex items-center gap-3">
                        {colors.map((color) => <Badge key={color} variant={color}>{color.charAt(0).toUpperCase() + color.slice(1)}</Badge>)}
                    </div>
                    <div className="flex items-center gap-3">
                        {colors.map((color) => <Badge key={color} variant={color} size="sm">{color.charAt(0).toUpperCase() + color.slice(1)}</Badge>)}
                    </div>
                    <div className="flex items-center gap-3">
                        <Badge size="lg">Large</Badge>
                        <Badge size="sm" icon="pause-circle">Disabled</Badge>
                        <Badge variant="blue">Tag <BadgeClose /></Badge>
                        <Badge variant="green" pill>Pill</Badge>
                        <Badge variant="green" solid>Solid</Badge>
                    </div>
                </div>
            </Section>

            <Section name="callouts" label="Callouts">
                <div className="grid grid-cols-2 gap-4">
                    <Callout icon="information-circle" heading="Default callout" text="Something worth knowing about this page." />
                    <Callout variant="secondary" icon="information-circle" heading="Secondary callout" text="Something worth knowing about this page." />
                    <Callout variant="success" icon="check-circle" heading="Success callout" text="The workflow was published." />
                    <Callout variant="warning" icon="exclamation-triangle" heading="Warning callout" text="This key expires in three days." />
                    <Callout variant="danger" icon="x-circle" heading="Danger callout" text="The run failed at Send email." />
                    <Callout variant="warning" icon="exclamation-triangle" heading="Heading only" />
                </div>
            </Section>

            <Section name="typography" label="Typography">
                <div className="grid grid-cols-2 gap-8">
                    <div className="space-y-4">
                        <Heading size="xl" level={1}>Heading xl</Heading>
                        <Heading size="lg" level={2}>Heading lg</Heading>
                        <Heading level={3}>Heading base</Heading>
                        <div>
                            <Heading size="xl" level={1}>Page heading</Heading>
                            <Subheading size="lg">Subheading lg under a heading</Subheading>
                        </div>
                        <Subheading>Subheading base</Subheading>
                    </div>
                    <div className="space-y-4">
                        <Text>Text: the quick brown fox jumps over the lazy dog.</Text>
                        <Text size="sm">Text sm: the quick brown fox jumps over the lazy dog.</Text>
                        <Text size="lg">Text lg: the quick brown fox.</Text>
                        <Text variant="subtle">Text subtle: the quick brown fox.</Text>
                        <Text variant="strong">Text strong: the quick brown fox.</Text>
                        <Text color="red">Text red: the quick brown fox.</Text>
                        <Text>A <TextLink href="#">default link</TextLink>, a <TextLink variant="subtle" href="#">subtle link</TextLink> and a <TextLink variant="ghost" href="#">ghost link</TextLink>.</Text>
                    </div>
                </div>
            </Section>

            <Section name="inputs" label="Inputs">
                <div className="grid grid-cols-3 gap-6">
                    <Input label="Name" placeholder="Your name" />
                    <Input label="Email" type="email" defaultValue="ada@example.com" description="We never share it." />
                    <Input label="Webhook URL" badge="Required" placeholder="https://" />
                    <Input size="sm" placeholder="Small input" />
                    <Input size="sm" icon="magnifying-glass" placeholder="Search nodes" />
                    <Input icon="magnifying-glass" placeholder="Search" clearable defaultValue="Gmail" />
                    <Input label="Token" defaultValue="wag_1234567890" copyable readOnly />
                    <Input label="Password" type="password" defaultValue="secret-password" viewable />
                    <Input label="Disabled" defaultValue="Can't change this" disabled />
                    <Field>
                        <Label>Invalid</Label>
                        <Input defaultValue="not an email" invalid />
                        <FieldError message="Enter a valid email address." />
                    </Field>
                    <Input label="Number" type="number" defaultValue="42" />
                    <Field>
                        <Label>File</Label>
                        <FileInput />
                    </Field>
                </div>
            </Section>

            <Section name="textarea-select" label="Textarea and select">
                <div className="grid grid-cols-3 gap-6">
                    <Textarea label="Description" placeholder="What does this workflow do?" rows={3} />
                    <Textarea label="Read only" rows={3} readOnly defaultValue="Sends a Slack message when a form is submitted." />
                    <div className="space-y-6">
                        <Select label="Trigger">
                            <SelectOption>Webhook</SelectOption>
                            <SelectOption>Schedule</SelectOption>
                            <SelectOption>Form</SelectOption>
                        </Select>
                        <Select size="sm" placeholder="Choose…">
                            <SelectOption>Webhook</SelectOption>
                            <SelectOption>Schedule</SelectOption>
                        </Select>
                    </div>
                </div>
            </Section>

            <Section name="choices" label="Checkboxes, radios and switches">
                <div className="grid grid-cols-3 gap-8">
                    <div className="space-y-6">
                        <Checkbox label="Remember me" />
                        <Checkbox label="Send a digest" description="Once a day, at nine." defaultChecked />
                        <Checkbox label="Disabled" disabled />
                        <CheckboxGroup label="Notify me about" description="Pick as many as you like." defaultValue={['failed']}>
                            <Checkbox label="Failed runs" value="failed" />
                            <Checkbox label="Approvals" value="approvals" />
                            <Checkbox label="Invitations" value="invitations" />
                        </CheckboxGroup>
                    </div>
                    <div className="space-y-6">
                        <RadioGroup label="Who can run it" defaultValue="everyone">
                            <Radio value="everyone" label="Everyone" description="Anyone in the workspace." />
                            <Radio value="editors" label="Editors" description="People who can edit workflows." />
                            <Radio value="nobody" label="Nobody" />
                        </RadioGroup>
                    </div>
                    <div className="space-y-6">
                        <RadioGroup variant="segmented" defaultValue="system">
                            <Radio value="light" icon="sun">Light</Radio>
                            <Radio value="dark" icon="moon">Dark</Radio>
                            <Radio value="system" icon="computer-desktop">System</Radio>
                        </RadioGroup>
                        <RadioGroup variant="segmented" size="sm" defaultValue="day">
                            <Radio value="day">Day</Radio>
                            <Radio value="week">Week</Radio>
                        </RadioGroup>
                        <Switch label="Enabled" description="Runs when its trigger fires." defaultChecked />
                        <Switch label="Off" />
                    </div>
                </div>
            </Section>

            <Section name="otp-fields" label="OTP and fields">
                <div className="grid grid-cols-3 gap-8">
                    <Otp length={6} label="Code" labelSrOnly />
                    <Field variant="inline">
                        <Checkbox />
                        <Label>Inline field</Label>
                    </Field>
                    <Fieldset>
                        <Legend>Fieldset legend</Legend>
                        <Description>A description for the group.</Description>
                        <div className="mt-4 space-y-4">
                            <Input label="City" />
                        </div>
                    </Fieldset>
                </div>
            </Section>

            <Section name="separators" label="Separators and spacer">
                <div className="space-y-6">
                    <Separator />
                    <Separator text="or" />
                    <Separator variant="subtle" />
                    <div className="flex h-8 items-center gap-3">
                        <Text>Left</Text>
                        <Separator orientation="vertical" />
                        <Text>Middle</Text>
                        <Spacer />
                        <Text>Right</Text>
                    </div>
                </div>
            </Section>

            <Section name="avatars" label="Avatars and cards">
                <div className="grid grid-cols-2 gap-8">
                    <div className="space-y-6">
                        <div className="flex items-center gap-3">
                            {(['xs', 'sm', 'md', 'lg', 'xl'] as const).map((size) => <Avatar key={size} size={size} name="Ada Lovelace" />)}
                            <Avatar circle size="xs" initials="AL" />
                            <Avatar circle name="Grace Hopper" />
                        </div>
                        <Profile name="Ada Lovelace" initials="AL" />
                        <Profile circle initials="AL" />
                    </div>
                    <div className="space-y-4">
                        <Card>
                            <Heading size="lg">Card heading</Heading>
                            <Text className="mt-2">A card groups related content.</Text>
                        </Card>
                        <Card size="sm">
                            <Heading>Small card</Heading>
                        </Card>
                    </div>
                </div>
            </Section>

            <Section name="skeleton" label="Skeleton">
                <div className="grid grid-cols-2 gap-8">
                    <div className="space-y-3">
                        <SkeletonLine />
                        <SkeletonLine className="w-1/2" />
                        <SkeletonLine size="lg" />
                    </div>
                    <Skeleton className="size-16 rounded-lg" />
                </div>
            </Section>

            <Section name="table" label="Table and pagination">
                <Table paginator={{ current_page: page, last_page: 10, from: (page - 1) * 10 + 1, to: page * 10, total: 95 }} onPageChange={setPage}>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Name</TableHead>
                            <TableHead>Status</TableHead>
                            <TableHead>Runs</TableHead>
                            <TableHead align="end">Owner</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow>
                            <TableCell variant="strong">Welcome email</TableCell>
                            <TableCell><Badge size="sm" variant="green">Published v3</Badge></TableCell>
                            <TableCell>128</TableCell>
                            <TableCell align="end">Ada Lovelace</TableCell>
                        </TableRow>
                        <TableRow>
                            <TableCell variant="strong">Nightly report</TableCell>
                            <TableCell><Badge size="sm">Draft</Badge></TableCell>
                            <TableCell>0</TableCell>
                            <TableCell align="end">Grace Hopper</TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
                <div className="mt-8 space-y-6">
                    <Pagination paginator={{ current_page: 1, last_page: 3, from: 1, to: 10, total: 25 }} onPageChange={() => {}} />
                    <Pagination paginator={{ current_page: 2, next_page_url: '/dev/ui?page=3' }} onPageChange={() => {}} />
                </div>
            </Section>

            <Section name="navigation" label="Tabs and navigation">
                <div className="grid grid-cols-2 gap-8">
                    <div>
                        <Tabs tabs={{ overview: 'Overview', members: 'Members', settings: 'Settings' }} defaultValue="members" invalid={['settings']}>
                            <TabsPanel name="overview"><Text>Overview panel</Text></TabsPanel>
                            <TabsPanel name="members"><Text>Members panel</Text></TabsPanel>
                            <TabsPanel name="settings"><Text>Settings panel</Text></TabsPanel>
                        </Tabs>
                        <Tabs tabs={{ overview: 'Overview', members: 'Members' }} defaultValue="members">
                            <TabsPanel name="overview"><Text>Overview panel</Text></TabsPanel>
                            <TabsPanel name="members"><Text>Members panel</Text></TabsPanel>
                        </Tabs>
                    </div>
                    <div className="w-56">
                        <Navlist>
                            <NavlistItem href="#" current>Profile</NavlistItem>
                            <NavlistItem href="#">Security</NavlistItem>
                            <NavlistItem href="#" icon="bell">Notifications</NavlistItem>
                        </Navlist>
                    </div>
                </div>
                <div className="mt-6 border-b border-zinc-200 dark:border-zinc-700">
                    <Navbar scrollable className="-mb-px">
                        <NavbarItem href="#" current>Workspaces</NavbarItem>
                        <NavbarItem href="#">Users</NavbarItem>
                        <NavbarItem href="#">Sign-in providers</NavbarItem>
                        <Spacer />
                        <NavbarItem href="#" iconTrailing="arrow-up-right">Audit log</NavbarItem>
                    </Navbar>
                </div>
                <Navbar className="mt-4">
                    <NavbarItem icon="layout-grid" href="#" current>Dashboard</NavbarItem>
                    <NavbarItem className="!h-10 [&>div>svg]:size-5" icon="magnifying-glass" href="#" aria-label="Search" />
                    <NavbarItem className="h-10 [&>div>svg]:size-5" icon="folder-git-2" href="#" aria-label="Repository" />
                    <NavbarItem className="h-10 [&>div>svg]:size-5" icon="book-open-text" href="#" aria-label="Documentation" />
                </Navbar>
            </Section>

            <Section name="overlays" label="Menus, tooltips, modals and toasts">
                <div className="flex items-start gap-6">
                    <div data-open="tooltip">
                        <Button variant="outline" icon="arrow-uturn-left" tooltip="Undo (Ctrl+Z)" />
                    </div>
                    <div data-open="tooltip-bottom">
                        <Tooltip>
                            <TooltipTrigger render={<Button variant="ghost" icon="magnifying-glass" />} />
                            <TooltipContent side="bottom">Search</TooltipContent>
                        </Tooltip>
                    </div>
                    <div data-open="menu">
                        <DropdownMenu>
                            <DropdownMenuTrigger render={<Button variant="outline" iconTrailing="chevron-down">Menu</Button>} />
                            <DropdownMenuContent>
                                <DropdownMenuHeading>Signed in as Ada</DropdownMenuHeading>
                                <DropdownMenuItem icon="pencil-square">Open editor</DropdownMenuItem>
                                <DropdownMenuItem icon="arrow-down-tray" kbd="⌘E">Export JSON</DropdownMenuItem>
                                <DropdownMenuItem>No icon</DropdownMenuItem>
                                <DropdownMenuItem icon="lock-closed" disabled>Disabled</DropdownMenuItem>
                                <DropdownMenuSub>
                                    <DropdownMenuSubTrigger>Move to</DropdownMenuSubTrigger>
                                    <DropdownMenuSubContent>
                                        <DropdownMenuItem>Marketing</DropdownMenuItem>
                                        <DropdownMenuItem>Sales</DropdownMenuItem>
                                    </DropdownMenuSubContent>
                                </DropdownMenuSub>
                                <DropdownMenuGroup heading="Workspace">
                                    <DropdownMenuItem icon="cog">Settings</DropdownMenuItem>
                                </DropdownMenuGroup>
                                <DropdownMenuRadioGroup defaultValue="newest">
                                    <DropdownMenuRadioItem value="newest">Newest first</DropdownMenuRadioItem>
                                    <DropdownMenuRadioItem value="oldest">Oldest first</DropdownMenuRadioItem>
                                </DropdownMenuRadioGroup>
                                <DropdownMenuSeparator />
                                <DropdownMenuCheckboxItem defaultChecked>Show disabled</DropdownMenuCheckboxItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem variant="danger" icon="trash">Delete</DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                    <div data-open="menu-end" className="ms-auto">
                        <DropdownMenu>
                            <DropdownMenuTrigger render={<Button variant="ghost" size="sm" icon="ellipsis-horizontal" />} />
                            <DropdownMenuContent align="end">
                                <DropdownMenuItem icon="pencil-square">Open editor</DropdownMenuItem>
                                <DropdownMenuItem icon="arrow-down-tray">Export JSON</DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem variant="danger" icon="trash">Delete</DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                    <div data-open="modal">
                        <Dialog>
                            <DialogTrigger render={<Button variant="outline">Modal</Button>} />
                            <DialogContent size="lg">
                                <div className="space-y-6">
                                    <DialogHeader className="block">
                                        <DialogTitle>New workflow</DialogTitle>
                                        <DialogDescription className="mt-2">Give it a name. You can change it later.</DialogDescription>
                                    </DialogHeader>
                                    <Input label="Name" defaultValue="Welcome email" />
                                    <DialogFooter>
                                        <DialogClose render={<Button variant="ghost" />}>Cancel</DialogClose>
                                        <Button variant="primary">Create and open</Button>
                                    </DialogFooter>
                                </div>
                            </DialogContent>
                        </Dialog>
                    </div>
                    <div data-open="confirm">
                        <Button variant="outline" onClick={() => confirm({ title: 'Delete this workflow?', message: "Its runs are deleted too. This can't be undone.", confirm: 'Delete' })}>Confirm</Button>
                    </div>
                    <div data-open="toasts">
                        <Button
                            variant="outline"
                            onClick={() => {
                                showToast({ text: 'Plain toast', duration: 0 });
                                showToast({ heading: 'Changes saved', text: 'Your workflow was published.', variant: 'success', duration: 0 });
                                showToast({ text: 'This key expires soon.', variant: 'warning', duration: 0 });
                                showToast({ text: 'The run failed.', variant: 'danger', duration: 0 });
                            }}
                        >
                            Toasts
                        </Button>
                    </div>
                </div>
            </Section>
        </main>
    );
}
