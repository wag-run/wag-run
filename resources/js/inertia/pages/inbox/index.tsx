import { router, usePage } from '@inertiajs/react';
import { Icon } from '@/components/icon';
import { PageHeading } from '@/components/page-heading';
import { Badge } from '@/components/ui/badge';
import { Item, ItemActions, ItemContent, ItemDescription, ItemGroup, ItemMedia, ItemTitle } from '@/components/ui/item';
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

            <ItemGroup className="rounded-xl">
                {items.data.length ? (
                    items.data.map((item) => (
                        <Item key={item.id} onClick={() => open(item)} data-test="inbox-item" className={cn('items-start', item.read && 'opacity-60')}>
                            <ItemMedia>
                                <Icon name={item.icon} variant="mini" className={cn('mt-0.5', item.read ? 'text-zinc-400' : 'text-accent')} />
                            </ItemMedia>
                            <ItemContent>
                                <ItemTitle className={item.read ? 'font-normal text-zinc-500' : 'font-semibold'}>{item.title}</ItemTitle>
                                <ItemDescription className="text-sm">{item.body}</ItemDescription>
                            </ItemContent>
                            <ItemActions>
                                {item.badge && (
                                    <Badge size="sm" variant={item.badge.color} data-test={item.badge.test}>
                                        {item.badge.label}
                                    </Badge>
                                )}
                                <span className="text-xs text-zinc-500">{item.created}</span>
                            </ItemActions>
                        </Item>
                    ))
                ) : (
                    <div className="p-8 text-center text-sm text-zinc-500" data-test="inbox-empty">
                        {__('inbox.index.nothing_here_yet')}
                    </div>
                )}
            </ItemGroup>

            {items.last_page > 1 && (
                <div className="mt-4">
                    <Pagination paginator={items} onPageChange={goToPage} />
                </div>
            )}
        </section>
    );
}
