import { Link } from '@inertiajs/react';
import { Icon } from '@/components/icon';
import { PageHeading } from '@/components/page-heading';
import { Badge, type BadgeColor } from '@/components/ui/badge';
import { Heading } from '@/components/ui/heading';
import { TextLink } from '@/components/ui/link';
import { Text } from '@/components/ui/text';
import { useTrans } from '@/lib/i18n';

type Assignment = {
    id: number;
    title: string;
    icon: string;
    typeLabel: string;
    workflowName: string;
    due: string | null;
    statusLabel: string;
    statusColor: BadgeColor;
    url: string;
};

type Card = { key: string; label: string; count: number; url: string; icon: string };

type Workflow = { id: string; name: string; version: number | null; url: string };

type Props = {
    workspaceName: string;
    inboxUrl: string;
    pendingAssignments: Assignment[];
    canViewWorkflows: boolean;
    cards: Card[];
    workflowsUrl: string;
    workflows: Workflow[];
};

/** partials/assignment-row: one approval or task waiting on the signed-in person. */
function AssignmentRow({ assignment }: { assignment: Assignment }) {
    const __ = useTrans();

    return (
        <Link href={assignment.url} className="flex items-center gap-3 px-4 py-3 hover:bg-zinc-50 dark:hover:bg-zinc-700/40" data-test="assignment-row">
            <Icon name={assignment.icon} variant="mini" className="text-zinc-400" />
            <div className="min-w-0 flex-1">
                <div className="truncate font-medium">{assignment.title}</div>
                <div className="truncate text-xs text-zinc-500">
                    {assignment.typeLabel} · {assignment.workflowName}
                    {assignment.due && <> · {__('common.due_time', { time: assignment.due })}</>}
                </div>
            </div>
            <Badge size="sm" variant={assignment.statusColor}>{assignment.statusLabel}</Badge>
        </Link>
    );
}

export default function WorkspaceOverview({ workspaceName, inboxUrl, pendingAssignments, canViewWorkflows, cards, workflowsUrl, workflows }: Props) {
    const __ = useTrans();

    return (
        <section className="w-full">
            <PageHeading heading={workspaceName} />

            {pendingAssignments.length > 0 && (
                <div className="mb-8">
                    <div className="mb-2 flex items-center justify-between">
                        <Heading>{__('common.waiting_on_you')}</Heading>
                        <TextLink render={<Link href={inboxUrl} />} className="text-sm">{__('common.inbox')}</TextLink>
                    </div>
                    <div className="divide-y divide-zinc-200 rounded-xl border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                        {pendingAssignments.map((assignment) => (
                            <AssignmentRow key={assignment.id} assignment={assignment} />
                        ))}
                    </div>
                </div>
            )}

            {canViewWorkflows ? (
                <>
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        {cards.map((card) => (
                            <Link key={card.key} href={card.url} className="rounded-xl border border-zinc-200 p-4 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-700/40">
                                <div className="flex items-center gap-2 text-zinc-500">
                                    <Icon name={card.icon} variant="mini" />
                                    <span className="text-sm">{card.label}</span>
                                </div>
                                <div className="mt-2 text-2xl font-semibold">{card.count}</div>
                            </Link>
                        ))}
                    </div>

                    <div className="mt-8">
                        <div className="mb-2 flex items-center justify-between">
                            <Heading>{__('common.workflows')}</Heading>
                            <TextLink render={<Link href={workflowsUrl} />} className="text-sm">{__('common.all_workflows')}</TextLink>
                        </div>
                        <div className="divide-y divide-zinc-200 rounded-xl border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                            {workflows.length ? (
                                workflows.map((workflow) => (
                                    <Link key={workflow.id} href={workflow.url} className="flex items-center justify-between px-4 py-3 hover:bg-zinc-50 dark:hover:bg-zinc-700/40">
                                        <span className="font-medium">{workflow.name}</span>
                                        {workflow.version !== null ? (
                                            <Badge size="sm" variant="green">{__('common.version_short', { n: workflow.version })}</Badge>
                                        ) : (
                                            <Badge size="sm">{__('common.draft')}</Badge>
                                        )}
                                    </Link>
                                ))
                            ) : (
                                <div className="p-8 text-center text-sm text-zinc-500">{__('workspaces.overview.this_workspace_has_no_workflows')}</div>
                            )}
                        </div>
                    </div>
                </>
            ) : (
                pendingAssignments.length === 0 && (
                    <div className="rounded-xl border border-dashed border-zinc-300 p-10 text-center dark:border-zinc-600">
                        <Heading>{__('workspaces.overview.your_approvals_and_tasks')}</Heading>
                        <Text className="mt-1">{__('workspaces.overview.approvals_and_tasks_assigned_to')}</Text>
                    </div>
                )
            )}
        </section>
    );
}
