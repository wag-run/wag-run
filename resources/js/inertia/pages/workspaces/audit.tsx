import { Link, router } from '@inertiajs/react';
import { PageHeading } from '@/components/page-heading';
import { Badge, type BadgeColor } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuHeading, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import type { Paginator } from '@/components/ui/pagination';
import { Select, SelectOption } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useTrans } from '@/lib/i18n';

type Entry = {
    id: number;
    when: string;
    at: string;
    who: string;
    action: string;
    color: BadgeColor;
    subject: string | null;
    workspace: string;
    details: string[];
};

type Props = {
    scope: '' | 'organization';
    action: string;
    scopeLabel: string;
    workspaces: Array<{ id: string; name: string; url: string; current: boolean }>;
    organizationUrl: string | null;
    actionFilters: Array<{ value: string; label: string }>;
    url: string;
    entries: Entry[];
    paginator: Paginator;
};

export default function WorkspaceAudit({ scope, action, scopeLabel, workspaces, organizationUrl, actionFilters, url, entries, paginator }: Props) {
    const __ = useTrans();
    const showWorkspace = scope !== '';

    const visit = (query: { action?: string; page?: number }) => {
        router.get(url, { ...(scope ? { scope } : {}), ...(query.action ? { action: query.action } : {}), ...(query.page && query.page > 1 ? { page: query.page } : {}) }, { preserveScroll: true, preserveState: true });
    };

    return (
        <section className="w-full">
            <PageHeading
                heading={__('common.audit_log')}
                subheading={scope === 'organization' ? __('workspaces.audit.every_audited_change_in_the') : __('workspaces.audit.changes_to_this_workspace_s')}
            />

            <div className="mb-4 flex flex-wrap gap-3">
                <DropdownMenu>
                    <DropdownMenuTrigger render={<Button variant="outline" iconTrailing="chevron-down" aria-label={__('workspaces.audit.show_log_for')} data-test="audit-scope" />}>
                        {scopeLabel}
                    </DropdownMenuTrigger>

                    <DropdownMenuContent align="start" side="bottom">
                        <DropdownMenuHeading>{__('common.workspaces')}</DropdownMenuHeading>
                        {workspaces.map((option) => (
                            <DropdownMenuItem key={option.id} render={<Link href={option.url} />} icon={option.current ? 'check' : undefined}>
                                {option.name}
                            </DropdownMenuItem>
                        ))}

                        {organizationUrl && (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem render={<Link href={organizationUrl} />} icon={scope === 'organization' ? 'check' : undefined}>
                                    {__('workspaces.audit.org_wide')}
                                </DropdownMenuItem>
                            </>
                        )}
                    </DropdownMenuContent>
                </DropdownMenu>

                <Select value={action} onChange={(event) => visit({ action: event.target.value })} className="w-48" aria-label={__('common.action')}>
                    <SelectOption value="">{__('workspaces.audit.all_actions')}</SelectOption>
                    {actionFilters.map((filter) => (
                        <SelectOption key={filter.value} value={filter.value}>{filter.label}</SelectOption>
                    ))}
                </Select>
            </div>

            <Table paginator={paginator} onPageChange={(page) => visit({ action, page })}>
                <TableHeader>
                    <TableRow>
                        <TableHead>{__('ui.when')}</TableHead>
                        <TableHead>{__('ui.who')}</TableHead>
                        <TableHead>{__('common.action')}</TableHead>
                        <TableHead>{__('common.subject')}</TableHead>
                        {showWorkspace && <TableHead>{__('common.workspace')}</TableHead>}
                        <TableHead>{__('common.details')}</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {entries.length ? (
                        entries.map((entry) => (
                            <TableRow key={entry.id}>
                                <TableCell className="whitespace-nowrap" title={entry.at}>{entry.when}</TableCell>
                                <TableCell>{entry.who}</TableCell>
                                <TableCell>
                                    <Badge size="sm" variant={entry.color}>{entry.action}</Badge>
                                </TableCell>
                                <TableCell>{entry.subject}</TableCell>
                                {showWorkspace && <TableCell>{entry.workspace}</TableCell>}
                                <TableCell className="text-xs text-zinc-500">
                                    {entry.details.map((detail, index) => (
                                        <span key={index} className="me-2">{detail}</span>
                                    ))}
                                </TableCell>
                            </TableRow>
                        ))
                    ) : (
                        <TableRow>
                            <TableCell colSpan={6} className="text-center text-zinc-500">{__('ui.no_entries_yet')}</TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>
        </section>
    );
}
