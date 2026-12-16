import { router, usePage } from '@inertiajs/react';
import { Icon } from '@/components/icon';
import { PageHeading } from '@/components/page-heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Pagination } from '@/components/ui/pagination';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { SharedProps } from '@/types';

type BadgeColor = 'amber' | 'green' | 'red' | 'zinc';

type Item = {
    id: string;
    icon: string;
    title: string;
    body: string;
    read: boolean;
    created: string;
    badge: { test: string; label: string; color: BadgeColor } | null;
    openUrl: string;
};

type Props = {
    items: {
        data: Item[];
        current_page: number;
        last_page: number;
        total: number;
        from: number | null;
        to: number | null;
    };
    markAllReadUrl: string;
};

/**
 * The inbox: every notification, newest first. The list is a live prop, so
 * it refreshes when an item lands or is read on another page; the shared
 * unread count says whether there's anything to mark read.
 */
export default function Inbox({ items, markAllReadUrl }: Props) {
    const __ = useTrans();
    const { inboxUnread } = usePage<SharedProps>().props;

    const open = (item: Item) => router.post(item.openUrl);

    const markAllRead = () => router.post(markAllReadUrl, {}, { preserveScroll: true });

    const goToPage = (page: number) => router.get(window.location.pathname, { page }, { preserveScroll: false });

    return (
        <section className="w-full max-w-3xl">
            <PageHeading
                heading={__('common.inbox')}
                subheading={__('inbox.index.subheading')}
                actions={
                    inboxUnread > 0 && (
                        <Button size="sm" variant="outline" onClick={markAllRead} data-test="mark-all-read">
                            {__('inbox.index.mark_all_read')}
                        </Button>
                    )
                }
            />

            <div className="divide-y divide-zinc-200 rounded-xl border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                {items.data.length ? (
                    items.data.map((item) => (
                        <button
                            key={item.id}
                            type="button"
                            onClick={() => open(item)}
                            data-test="inbox-item"
                            className={cn('flex w-full items-start gap-3 px-4 py-3 text-start hover:bg-zinc-50 dark:hover:bg-zinc-700/40', item.read && 'opacity-60')}
                        >
                            <Icon name={item.icon} variant="mini" className={cn('mt-0.5', item.read ? 'text-zinc-400' : 'text-accent')} />
                            <span className="min-w-0 flex-1">
                                <span className={cn('block truncate', item.read ? 'text-zinc-500' : 'font-semibold')}>{item.title}</span>
                                <span className="block truncate text-sm text-zinc-500">{item.body}</span>
                            </span>
                            {item.badge && (
                                <Badge size="sm" variant={item.badge.color} data-test={item.badge.test}>
                                    {item.badge.label}
                                </Badge>
                            )}
                            <span className="shrink-0 text-xs text-zinc-500">{item.created}</span>
                        </button>
                    ))
                ) : (
                    <div className="p-8 text-center text-sm text-zinc-500" data-test="inbox-empty">
                        {__('inbox.index.nothing_here_yet')}
                    </div>
                )}
            </div>

            {items.last_page > 1 && (
                <div className="mt-4">
                    <Pagination paginator={items} onPageChange={goToPage} />
                </div>
            )}
        </section>
    );
}
