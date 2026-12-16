import { router, useForm } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { StoreValueInput, type StoreValueType } from '@/components/code';
import { useConfirm } from '@/components/confirm';
import { PageHeading } from '@/components/page-heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import type { Paginator } from '@/components/ui/pagination';
import { Select, SelectOption } from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Text } from '@/components/ui/text';
import { useTrans } from '@/lib/i18n';

type Entry = {
    id: number;
    key: string;
    description: string | null;
    type: StoreValueType;
    typeLabel: string;
    isCollection: boolean;
    itemCount: string | null;
    value: string | null;
    title: string | null;
    readOnly: boolean;
    updateUrl: string;
    readOnlyUrl: string;
    destroyUrl: string;
};

type Browsing = { id: number; key: string; type: StoreValueType; typeLabel: string; storeItemUrl: string };

type Item = { id: number; key: string; value: string; title: string; updateUrl: string; destroyUrl: string };

type Props = {
    canManage: boolean;
    search: string;
    valueCount: string;
    types: Array<{ value: StoreValueType; label: string }>;
    entries: Entry[];
    paginator: Paginator;
    browsing: Browsing | null;
    itemSearch: string;
    items: Item[];
    itemsPaginator: Paginator | null;
    storeUrl: string;
    url: string;
    editing?: { id: number; value: string } | null;
    editingItem?: { id: number; value: string } | null;
};

type Query = { q?: string; page?: number; browse?: number | null; items_q?: string; items?: number };

/** A search box's text, passed on once typing pauses (wire:model.live.debounce.300ms). */
function useDebounced(value: string, onSettle: (value: string) => void, delay = 300) {
    const first = useRef(true);
    const settle = useRef(onSettle);
    settle.current = onSettle;

    useEffect(() => {
        if (first.current) {
            first.current = false;

            return;
        }

        const timer = setTimeout(() => settle.current(value), delay);

        return () => clearTimeout(timer);
    }, [value, delay]);
}

export default function DataStore(props: Props) {
    const { canManage, search, valueCount, types, entries, paginator, browsing, itemSearch, items, itemsPaginator, storeUrl, url } = props;
    const __ = useTrans();
    const confirm = useConfirm();

    const current: Query = { q: search, page: paginator.current_page, browse: browsing?.id, items_q: itemSearch, items: itemsPaginator?.current_page };

    const visit = (changes: Query, only?: string[]) => {
        const next = { ...current, ...changes };
        const query = Object.fromEntries(
            Object.entries(next).filter(([name, value]) => value !== undefined && value !== null && value !== '' && ! ((name === 'page' || name === 'items') && value === 1))
        );

        router.get(url, query, { preserveState: true, preserveScroll: true, replace: true, only });
    };

    const itemProps = ['browsing', 'items', 'itemsPaginator', 'itemSearch'];

    // Searching entries.
    const [searchText, setSearchText] = useState(search);
    useDebounced(searchText, (value) => visit({ q: value, page: 1 }));

    // The entry form.
    const [entryOpen, setEntryOpen] = useState(false);
    const [editingId, setEditingId] = useState<number | null>(null);
    const entryForm = useForm({ key: '', type: 'string' as StoreValueType, holds: 'single', value: '', readOnly: false, description: '' });

    const create = () => {
        entryForm.clearErrors();
        entryForm.setData({ key: '', type: 'string', holds: 'single', value: '', readOnly: false, description: '' });
        setEditingId(null);
        setEntryOpen(true);
    };

    const edit = (entry: Entry) => {
        router.reload({
            only: ['editing'],
            data: { edit: entry.id },
            onSuccess: (page) => {
                const editing = (page.props as unknown as Props).editing;

                entryForm.clearErrors();
                entryForm.setData({
                    key: entry.key,
                    type: entry.type,
                    holds: entry.isCollection ? 'collection' : 'single',
                    value: editing?.value ?? '',
                    readOnly: entry.readOnly,
                    description: entry.description ?? '',
                });
                setEditingId(entry.id);
                setEntryOpen(true);
            },
        });
    };

    const save = (event: FormEvent) => {
        event.preventDefault();

        const options = { preserveScroll: true, preserveState: true, onSuccess: () => setEntryOpen(false) };
        const editing = entries.find((entry) => entry.id === editingId);

        if (editing) {
            entryForm.put(editing.updateUrl, options);
        } else {
            entryForm.post(storeUrl, options);
        }
    };

    const destroy = async (entry: Entry) => {
        if (await confirm({ title: __('workspaces.data_store.delete_entry'), message: __('workspaces.data_store.delete_entry_message', { key: entry.key }), confirm: __('common.delete'), danger: true })) {
            router.delete(entry.destroyUrl, { preserveScroll: true, preserveState: true });
        }
    };

    // A collection's items.
    const [lastBrowsing, setLastBrowsing] = useState<Browsing | null>(browsing);
    const [itemsOpen, setItemsOpen] = useState(browsing !== null);
    const [itemSearchText, setItemSearchText] = useState(itemSearch);
    const [editingItemId, setEditingItemId] = useState<number | null>(null);
    const itemForm = useForm({ itemKey: '', itemValue: '' });
    useDebounced(itemSearchText, (value) => visit({ items_q: value, items: 1 }, itemProps));

    useEffect(() => {
        if (browsing) {
            setLastBrowsing(browsing);
        }
    }, [browsing]);

    const shown = browsing ?? lastBrowsing;

    const resetItemForm = () => {
        itemForm.clearErrors();
        itemForm.setData({ itemKey: '', itemValue: '' });
        setEditingItemId(null);
    };

    const browse = (entry: Entry) => {
        resetItemForm();
        setItemSearchText('');
        visit({ browse: entry.id, items_q: '', items: 1 }, itemProps);
        setItemsOpen(true);
    };

    const closeItems = (open: boolean) => {
        setItemsOpen(open);

        if (! open) {
            visit({ browse: null, items_q: '', items: 1 }, itemProps);
        }
    };

    const editItem = (item: Item) => {
        router.reload({
            only: ['editingItem'],
            data: { edit_item: item.id },
            onSuccess: (page) => {
                const editing = (page.props as unknown as Props).editingItem;

                itemForm.clearErrors();
                itemForm.setData({ itemKey: item.key, itemValue: editing?.value ?? '' });
                setEditingItemId(item.id);
            },
        });
    };

    const saveItem = (event: FormEvent) => {
        event.preventDefault();

        if (! browsing) {
            return;
        }

        const options = { preserveScroll: true, preserveState: true, onSuccess: resetItemForm };
        const editing = items.find((item) => item.id === editingItemId);

        if (editing) {
            itemForm.put(editing.updateUrl, options);
        } else {
            itemForm.post(browsing.storeItemUrl, options);
        }
    };

    const destroyItem = async (item: Item) => {
        if (await confirm({ title: __('workspaces.data_store.delete_item'), message: __('workspaces.data_store.delete_item_message', { key: item.key }), confirm: __('common.delete'), danger: true })) {
            router.delete(item.destroyUrl, { preserveScroll: true, preserveState: true, onSuccess: resetItemForm });
        }
    };

    const formType: StoreValueType = types.some((type) => type.value === entryForm.data.type) ? entryForm.data.type : 'string';

    return (
        <section className="w-full">
            <PageHeading
                heading={__('common.data_store')}
                subheading={__('workspaces.data_store.subheading')}
                actions={canManage && (
                    <Button variant="primary" icon="plus" onClick={create} data-test="add-entry">{__('workspaces.data_store.add_entry')}</Button>
                )}
            />

            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <Input
                    value={searchText}
                    onChange={(event) => setSearchText(event.target.value)}
                    icon="magnifying-glass"
                    placeholder={__('workspaces.data_store.search_entries')}
                    clearable
                    className="max-w-64"
                    data-test="search-entries"
                />
                <Text className="text-xs" data-test="value-count">{valueCount}</Text>
            </div>

            <Table paginator={paginator} onPageChange={(page) => visit({ page })}>
                <TableHeader>
                    <TableRow>
                        <TableHead>{__('common.name')}</TableHead>
                        <TableHead>{__('common.type')}</TableHead>
                        <TableHead>{__('common.value')}</TableHead>
                        <TableHead>{__('workspaces.data_store.read_only')}</TableHead>
                        <TableHead />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {entries.length ? (
                        entries.map((entry) => (
                            <TableRow key={entry.id}>
                                <TableCell>
                                    <div className="font-mono">{entry.key}</div>
                                    {entry.description && <div className="text-xs text-zinc-500 dark:text-zinc-400">{entry.description}</div>}
                                </TableCell>
                                <TableCell>
                                    {entry.typeLabel}
                                    {entry.isCollection && (
                                        <>
                                            {' '}
                                            <Badge size="sm" variant="zinc" className="ms-1">{__('workspaces.data_store.collection')}</Badge>
                                        </>
                                    )}
                                </TableCell>
                                {entry.isCollection ? (
                                    <TableCell>
                                        <Button size="sm" variant="ghost" icon="list-bullet" onClick={() => browse(entry)} data-test="browse-items">{entry.itemCount}</Button>
                                    </TableCell>
                                ) : (
                                    <TableCell className="max-w-xs truncate font-mono" title={entry.title ?? ''}>{entry.value}</TableCell>
                                )}
                                <TableCell>
                                    {canManage ? (
                                        <Switch
                                            checked={entry.readOnly}
                                            onCheckedChange={() => router.patch(entry.readOnlyUrl, {}, { preserveScroll: true, preserveState: true })}
                                            aria-label={__('workspaces.data_store.read_only')}
                                            data-test="read-only-toggle"
                                        />
                                    ) : (
                                        entry.readOnly && <Badge size="sm" variant="zinc">{__('workspaces.data_store.read_only')}</Badge>
                                    )}
                                </TableCell>
                                <TableCell align="end">
                                    {canManage && (
                                        <>
                                            <Button size="sm" variant="ghost" icon="pencil-square" onClick={() => edit(entry)} aria-label={__('common.edit')} data-test="edit-entry" />
                                            {' '}
                                            <Button size="sm" variant="ghost" icon="trash" onClick={() => destroy(entry)} aria-label={__('common.delete')} data-test="delete-entry" />
                                        </>
                                    )}
                                </TableCell>
                            </TableRow>
                        ))
                    ) : (
                        <TableRow>
                            <TableCell colSpan={5} className="text-center text-zinc-500">
                                {search.trim() === '' ? __('workspaces.data_store.no_entries_yet') : __('workspaces.data_store.no_matching_entries')}
                            </TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>

            <Dialog open={entryOpen} onOpenChange={setEntryOpen}>
                <DialogContent className="md:w-lg">
                    <form onSubmit={save} className="space-y-6">
                        <DialogTitle render={<Heading size="lg" />}>{editingId ? __('workspaces.data_store.edit_entry') : __('workspaces.data_store.add_entry')}</DialogTitle>

                        <Input
                            value={entryForm.data.key}
                            onChange={(event) => entryForm.setData('key', event.target.value)}
                            label={__('common.name')}
                            className="font-mono"
                            placeholder="api_base_url"
                            disabled={!! editingId}
                            description={editingId ? __('workspaces.data_store.fixed_once_created') : __('workspaces.data_store.name_help')}
                            error={entryForm.errors.key}
                            required
                        />

                        <div className="grid grid-cols-2 gap-3">
                            <Select value={entryForm.data.type} onChange={(event) => entryForm.setData('type', event.target.value as StoreValueType)} label={__('common.type')} disabled={!! editingId} error={entryForm.errors.type}>
                                {types.map((type) => (
                                    <SelectOption key={type.value} value={type.value}>{type.label}</SelectOption>
                                ))}
                            </Select>
                            <Select value={entryForm.data.holds} onChange={(event) => entryForm.setData('holds', event.target.value)} label={__('workspaces.data_store.holds')} disabled={!! editingId}>
                                <SelectOption value="single">{__('workspaces.data_store.a_single_value')}</SelectOption>
                                <SelectOption value="collection">{__('workspaces.data_store.a_collection')}</SelectOption>
                            </Select>
                        </div>

                        {entryForm.data.holds === 'collection' ? (
                            <Text className="text-xs">{__('workspaces.data_store.collection_help')}</Text>
                        ) : (
                            <StoreValueInput
                                key={formType}
                                type={formType}
                                value={entryForm.data.value}
                                onChange={(value) => entryForm.setData('value', value)}
                                label={__('workspaces.data_store.current_value')}
                                error={entryForm.errors.value}
                            />
                        )}

                        <Input value={entryForm.data.description} onChange={(event) => entryForm.setData('description', event.target.value)} label={__('common.description')} error={entryForm.errors.description} />

                        <Switch
                            checked={entryForm.data.readOnly}
                            onCheckedChange={(checked) => entryForm.setData('readOnly', checked)}
                            label={__('workspaces.data_store.read_only')}
                            description={__('workspaces.data_store.read_only_help')}
                        />

                        <div className="flex justify-end gap-2">
                            <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                            <Button type="submit" variant="primary" loading={entryForm.processing}>{__('common.save')}</Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog open={itemsOpen} onOpenChange={closeItems}>
                <DialogContent className="md:w-xl">
                    {shown && (
                        <div className="space-y-6">
                            <div>
                                <DialogTitle render={<Heading size="lg" className="font-mono" />}>{shown.key}</DialogTitle>
                                <Text className="text-xs">{__('workspaces.data_store.items_help', { type: shown.typeLabel, key: shown.key })}</Text>
                            </div>

                            <Input
                                value={itemSearchText}
                                onChange={(event) => setItemSearchText(event.target.value)}
                                icon="magnifying-glass"
                                placeholder={__('workspaces.data_store.search_items')}
                                clearable
                                data-test="search-items"
                            />

                            <Table paginator={itemsPaginator ?? undefined} onPageChange={(page) => visit({ items: page }, itemProps)}>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{__('workspaces.data_store.item_key')}</TableHead>
                                        <TableHead>{__('common.value')}</TableHead>
                                        <TableHead />
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {items.length ? (
                                        items.map((item) => (
                                            <TableRow key={item.id}>
                                                <TableCell className="max-w-40 truncate font-mono" title={item.key}>{item.key}</TableCell>
                                                <TableCell className="max-w-48 truncate font-mono" title={item.title}>{item.value}</TableCell>
                                                <TableCell align="end">
                                                    {canManage && (
                                                        <>
                                                            <Button size="sm" variant="ghost" icon="pencil-square" onClick={() => editItem(item)} aria-label={__('common.edit')} data-test="edit-item" />
                                                            {' '}
                                                            <Button size="sm" variant="ghost" icon="trash" onClick={() => destroyItem(item)} aria-label={__('common.delete')} data-test="delete-item" />
                                                        </>
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    ) : (
                                        <TableRow>
                                            <TableCell colSpan={3} className="text-center text-zinc-500">
                                                {itemSearch.trim() === '' ? __('workspaces.data_store.no_items_yet') : __('workspaces.data_store.no_matching_items')}
                                            </TableCell>
                                        </TableRow>
                                    )}
                                </TableBody>
                            </Table>

                            {canManage && (
                                <>
                                    <Separator />
                                    <form onSubmit={saveItem} className="space-y-4" data-test="item-form">
                                        <Heading>{editingItemId ? __('workspaces.data_store.edit_item') : __('workspaces.data_store.add_item')}</Heading>
                                        <Input
                                            value={itemForm.data.itemKey}
                                            onChange={(event) => itemForm.setData('itemKey', event.target.value)}
                                            label={__('workspaces.data_store.item_key')}
                                            className="font-mono"
                                            disabled={!! editingItemId}
                                            maxLength={191}
                                            error={itemForm.errors.itemKey}
                                        />
                                        <StoreValueInput
                                            key={shown.type}
                                            type={shown.type}
                                            value={itemForm.data.itemValue}
                                            onChange={(value) => itemForm.setData('itemValue', value)}
                                            label={__('common.value')}
                                            error={itemForm.errors.itemValue}
                                        />
                                        <div className="flex justify-end gap-2">
                                            {editingItemId && (
                                                <Button size="sm" variant="ghost" onClick={resetItemForm}>{__('common.cancel')}</Button>
                                            )}
                                            <Button size="sm" type="submit" variant="primary" loading={itemForm.processing}>
                                                {editingItemId ? __('common.save') : __('workspaces.data_store.add_item')}
                                            </Button>
                                        </div>
                                    </form>
                                </>
                            )}
                        </div>
                    )}
                </DialogContent>
            </Dialog>
        </section>
    );
}
