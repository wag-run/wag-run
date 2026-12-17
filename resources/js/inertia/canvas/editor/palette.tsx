import { useState } from 'react';
import { Icon } from '@/components/icon';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Text } from '@/components/ui/text';
import { useTrans } from '@/lib/i18n';
import type { PaletteFolder } from './types';

/** The data type a palette item carries while it is dragged onto the canvas. */
export const PALETTE_DRAG_TYPE = 'application/wag-node';

/**
 * The palette, in two levels: the groups, then the nodes of the open group.
 * Searching lists the matching nodes of every group under its folder's
 * path. Click a node to add it after the selected one, or drag it onto the
 * canvas.
 */
export function Palette({ width, folders, onAdd }: { width: number; folders: PaletteFolder[]; onAdd: (type: string) => void }) {
    const __ = useTrans();
    const [folder, setFolder] = useState('');
    const [query, setQuery] = useState('');
    const needle = query.trim().toLowerCase();
    const matches = (text: string) => text.toLowerCase().includes(needle);
    const up = () => setFolder(folder.split(' › ').slice(0, -1).join(' › '));
    const anyMatch = folders.some((candidate) => candidate.items.some((item) => matches(`${item.label} ${item.description}`)));

    return (
        <aside
            style={{ width }}
            className="shrink-0 overflow-y-auto border-e border-zinc-200 bg-zinc-50 p-3 dark:border-zinc-700 dark:bg-zinc-900"
            data-test="palette"
            onKeyDown={(event) => {
                if (event.key === 'Escape') {
                    if (query) {
                        setQuery('');
                    } else {
                        up();
                    }
                }
            }}
        >
            <Input size="sm" icon="magnifying-glass" value={query} onChange={(event) => setQuery(event.target.value)} placeholder={__('workflows.edit.search_nodes')} clearable className="mb-3" data-test="palette-search" />

            {!query && folder !== '' && (
                <button
                    type="button"
                    onClick={up}
                    className="mb-2 flex w-full items-center gap-1 rounded-md px-2 py-1.5 text-start text-xs font-medium tracking-wide text-zinc-600 uppercase hover:bg-zinc-200/70 hover:text-zinc-900 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-100"
                    data-test="palette-back"
                >
                    <Icon name="chevron-left" variant="micro" className="size-3.5" />
                    <span>{folder.split(' › ').pop()}</span>
                </button>
            )}

            {folders.map((current) => {
                const shown = query ? current.items.some((item) => matches(`${item.label} ${item.description}`)) : folder === current.key;

                return shown && (
                    <div key={current.key} data-test="palette-folder" data-folder={current.key}>
                        {query && <Heading className="mt-3 mb-1 text-xs tracking-wide text-zinc-600 uppercase dark:text-zinc-400">{current.key}</Heading>}
                        {current.items.filter((item) => !query || matches(`${item.label} ${item.description}`)).map((item) => (
                            <button
                                key={item.type}
                                type="button"
                                onClick={() => onAdd(item.type)}
                                title={item.description}
                                draggable
                                onDragStart={(event) => {
                                    event.dataTransfer.setData(PALETTE_DRAG_TYPE, item.type);
                                    event.dataTransfer.effectAllowed = 'move';
                                }}
                                className="flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-start text-sm hover:bg-zinc-200/70 dark:hover:bg-zinc-800"
                                data-test={`palette-${item.type}`}
                            >
                                <Icon name={item.icon} variant="mini" className="size-4 text-zinc-500" />
                                <span>{item.label}</span>
                            </button>
                        ))}
                        {!query && current.groups.map((group) => (
                            <button
                                key={group.key}
                                type="button"
                                onClick={() => setFolder(group.key)}
                                className="flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-start text-sm hover:bg-zinc-200/70 dark:hover:bg-zinc-800"
                                data-test="palette-group"
                            >
                                <Icon name={group.icon} variant="mini" className="size-4 text-zinc-500" />
                                <span className="flex-1 truncate">{group.name}</span>
                                <span className="text-xs text-zinc-500 dark:text-zinc-400">{group.count}</span>
                                <Icon name="chevron-right" variant="micro" className="size-3.5 text-zinc-400" />
                            </button>
                        ))}
                    </div>
                );
            })}
            {query && !anyMatch && <Text className="px-2 text-xs">{__('workflows.edit.no_matching_nodes')}</Text>}

            <Text className="mt-4 text-xs">{__('workflows.edit.click_or_drag_to_add')}</Text>
            <Text className="mt-2 text-xs" data-test="multi-select-hint">{__('workflows.edit.select_several_hint')}</Text>
        </aside>
    );
}
