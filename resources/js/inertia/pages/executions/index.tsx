import { Link, router, usePoll } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { PageHeading } from '@/components/page-heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Input } from '@/components/ui/input';
import { TextLink } from '@/components/ui/link';
import type { Paginator } from '@/components/ui/pagination';
import { Select, SelectOption } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useTrans } from '@/lib/i18n';
import { useDebounced } from '@/lib/use-debounced';

type BadgeColor = React.ComponentProps<typeof Badge>['variant'];

type Run = {
    id: string;
    reference: string;
    url: string;
    workflow: string;
    version: string;
    isTest: boolean;
    status: { label: string; color: BadgeColor };
    trigger: string;
    triggeredBy: string | null;
    started: string | null;
    queued: string | null;
    duration: string | null;
    isUnfinished: boolean;
    cancelUrl: string | null;
};

type Props = {
    runRemoved: boolean;
    filters: { workflow: string; status: string; q: string; from: string; to: string };
    workflows: Array<{ id: string; name: string }>;
    statuses: Array<{ value: string; label: string }>;
    canCancel: boolean;
    executions: Paginator & { data: Run[] };
    urls: { self: string };
};

/**
 * Every run of the workspace, newest first. The list is a live prop that
 * reloads when a run starts, is queued, or changes status, and polls every
 * five seconds while a run on it is still going (for its duration).
 */
export default function RunsIndex({ runRemoved, filters, workflows, statuses, canCancel, executions, urls }: Props) {
    const __ = useTrans();
    const hasRunsInProgress = executions.data.some((run) => run.isUnfinished);
    const { start, stop } = usePoll(5000, { only: ['executions'] }, { autoStart: false });

    useEffect(() => {
        if (hasRunsInProgress) {
            start();
        } else {
            stop();
        }

        return stop;
    }, [hasRunsInProgress]);

    const filter = (changes: Partial<Props['filters']>) => {
        const next = { ...filters, ...changes };

        router.get(urls.self, Object.fromEntries(Object.entries(next).filter(([, value]) => value !== '')), { preserveState: true, preserveScroll: true, replace: true });
    };

    const goToPage = (page: number) => {
        router.get(urls.self, { ...Object.fromEntries(Object.entries(filters).filter(([, value]) => value !== '')), page }, { preserveState: true });
    };

    const [searchText, setSearchText] = useState(filters.q);
    useDebounced(searchText, (q) => filter({ q }));
    const isFiltered = Object.values(filters).some((value) => value !== '');

    const cancel = (run: Run) => {
        router.post(run.cancelUrl!, {}, { preserveScroll: true });
    };

    return (
        <section className="w-full">
            <PageHeading heading={__('common.runs')} subheading={__('runs.index.every_run_of_this_workspace')} />

            {runRemoved && (
                <Callout
                    className="mb-4"
                    variant="secondary"
                    icon="information-circle"
                    heading={__('runs.index.that_run_no_longer_exists')}
                    text={__('runs.index.runs_are_removed_after_retention')}
                    data-test="run-removed"
                />
            )}

            <div className="mb-4 flex flex-wrap gap-3">
                <Input
                    value={searchText}
                    onChange={(event) => setSearchText(event.target.value)}
                    icon="magnifying-glass"
                    placeholder={__('runs.index.search')}
                    aria-label={__('runs.index.search')}
                    title={__('runs.index.search_description')}
                    clearable
                    className="max-w-64"
                    data-test="search-runs"
                />
                <Select value={filters.workflow} onChange={(event) => filter({ workflow: event.target.value })} className="max-w-64" data-test="workflow-filter">
                    <SelectOption value="">{__('common.all_workflows')}</SelectOption>
                    {workflows.map((workflow) => (
                        <SelectOption key={workflow.id} value={workflow.id}>{workflow.name}</SelectOption>
                    ))}
                </Select>
                <Select value={filters.status} onChange={(event) => filter({ status: event.target.value })} className="max-w-48">
                    <SelectOption value="">{__('runs.index.any_status')}</SelectOption>
                    {statuses.map((status) => (
                        <SelectOption key={status.value} value={status.value}>{status.label}</SelectOption>
                    ))}
                </Select>
                <div className="flex items-center gap-2 text-sm text-zinc-500 dark:text-zinc-400">
                    <label className="flex items-center gap-2">
                        {__('runs.index.from')}
                        <Input type="date" value={filters.from} max={filters.to || undefined} onChange={(event) => filter({ from: event.target.value })} className="w-40" data-test="from-filter" />
                    </label>
                    <label className="flex items-center gap-2">
                        {__('runs.index.to')}
                        <Input type="date" value={filters.to} min={filters.from || undefined} onChange={(event) => filter({ to: event.target.value })} className="w-40" data-test="to-filter" />
                    </label>
                </div>
            </div>

            <Table paginator={executions} onPageChange={goToPage}>
                <TableHeader>
                    <TableRow>
                        <TableHead>{__('common.run')}</TableHead>
                        <TableHead>{__('common.workflow')}</TableHead>
                        <TableHead>{__('common.status')}</TableHead>
                        <TableHead>{__('runs.index.trigger')}</TableHead>
                        <TableHead>{__('runs.index.started')}</TableHead>
                        <TableHead>{__('runs.index.duration')}</TableHead>
                        {canCancel && (
                            <TableHead><span className="sr-only">{__('common.actions')}</span></TableHead>
                        )}
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {executions.data.length ? executions.data.map((run) => (
                        <TableRow key={run.id}>
                            <TableCell>
                                <TextLink render={<Link href={run.url} />} data-test="run-link">#{run.reference}</TextLink>
                            </TableCell>
                            <TableCell>
                                {run.workflow} <span className="text-xs text-zinc-500">{run.version}</span>
                                {run.isTest && <Badge size="sm" variant="violet" className="ms-1" data-test="test-run-badge">{__('runs.test')}</Badge>}
                            </TableCell>
                            <TableCell><Badge size="sm" variant={run.status.color}>{run.status.label}</Badge></TableCell>
                            <TableCell>
                                {run.trigger}
                                {run.triggeredBy && <> <span className="text-xs text-zinc-500">· {run.triggeredBy}</span></>}
                            </TableCell>
                            <TableCell>
                                {run.queued !== null ? <span className="text-zinc-500 dark:text-zinc-400">{run.queued}</span> : run.started}
                            </TableCell>
                            <TableCell>{run.duration}</TableCell>
                            {canCancel && (
                                <TableCell align="end">
                                    {run.isUnfinished && run.cancelUrl && (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            icon="stop"
                                            onClick={() => cancel(run)}
                                            aria-label={__('runs.show.cancel_run')}
                                            tooltip={__('runs.show.cancel_run')}
                                            data-test="cancel-run-button"
                                        />
                                    )}
                                </TableCell>
                            )}
                        </TableRow>
                    )) : (
                        <TableRow>
                            <TableCell colSpan={canCancel ? 7 : 6} className="text-center text-zinc-500">{isFiltered ? __('runs.index.no_matching_runs') : __('runs.index.no_runs_yet')}</TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>
        </section>
    );
}
