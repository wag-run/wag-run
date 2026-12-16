/*
 * Tabs that switch between panels on the page, with a marker that slides to
 * the selected tab, as resources/views/components/tabs.blade.php drew them.
 * Give the tabs as name => label, then one <TabPanel> per name. The first tab
 * is selected unless `selected` says otherwise; pass `onSelect` to keep the
 * choice yourself. Name tabs in `invalid` to mark them as having a problem,
 * such as a validation error: they show a red mark and the first of them
 * opens. With a single tab there is nothing to switch to, so only its panel
 * shows.
 *
 *     <Tabs tabs={{ overview: __('…'), members: __('…') }}>
 *         <TabPanel name="overview">…</TabPanel>
 *         <TabPanel name="members">…</TabPanel>
 *     </Tabs>
 *
 * For sections that are pages of their own, with their own URLs, use a
 * navbar instead, as Org settings does.
 *
 * Based on the tabs from Pines (https://devdojo.com/pines/docs/tabs):
 *
 * The MIT License (MIT)
 *
 * Copyright (c) DevDojo
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to
 * deal in the Software without restriction, including without limitation the
 * rights to use, copy, modify, merge, publish, distribute, sublicense, and/or
 * sell copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
 * FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS
 * IN THE SOFTWARE.
 */
import { ExclamationCircleIcon } from '@heroicons/react/16/solid';
import { createContext, useContext, useEffect, useId, useLayoutEffect, useRef, useState, type HTMLAttributes, type KeyboardEvent, type ReactNode } from 'react';
import { cn } from '@/lib/utils';

type TabsState = { selected: string; idFor: (kind: 'tab' | 'panel', name: string) => string; single: boolean };

const TabsContext = createContext<TabsState | null>(null);

type TabsProps = {
    tabs: Record<string, string>;
    selected?: string | null;
    onSelect?: (name: string) => void;
    label?: string;
    invalid?: string[];
    className?: string;
    children: ReactNode;
} & Omit<HTMLAttributes<HTMLDivElement>, 'onSelect'>;

export function Tabs({ tabs, selected: wanted = null, onSelect, label, invalid = [], className, children, ...attributes }: TabsProps) {
    const names = Object.keys(tabs);
    const problems = invalid.filter((name) => name in tabs);
    const initial = problems[0] ?? (wanted !== null && wanted in tabs ? wanted : names[0]);
    const [own, setOwn] = useState(initial);
    const selected = onSelect && wanted !== null && wanted in tabs ? wanted : own;
    const base = useId();
    const list = useRef<HTMLDivElement>(null);
    const marker = useRef<HTMLDivElement>(null);

    const select = (name: string) => {
        setOwn(name);
        onSelect?.(name);
    };

    // A new or changed problem opens its tab.
    const firstProblem = problems[0];

    useEffect(() => {
        if (firstProblem) {
            select(firstProblem);
        }
    }, [firstProblem]); // eslint-disable-line react-hooks/exhaustive-deps

    const buttonFor = (name: string) => list.current?.querySelector<HTMLButtonElement>(`[role=tab][data-tab="${CSS.escape(name)}"]`) ?? null;

    useLayoutEffect(() => {
        const move = () => {
            const button = buttonFor(selected);

            if (!button || !marker.current) {
                return;
            }

            marker.current.style.width = `${button.offsetWidth}px`;
            marker.current.style.height = `${button.offsetHeight}px`;
            marker.current.style.left = `${button.offsetLeft}px`;
            marker.current.hidden = false;
        };

        move();
        window.addEventListener('resize', move);

        return () => window.removeEventListener('resize', move);
    }, [selected, names.join('\u0000')]); // eslint-disable-line react-hooks/exhaustive-deps

    const step = (event: KeyboardEvent, by: number) => {
        event.preventDefault();

        const next = names[(names.indexOf(selected) + by + names.length) % names.length];

        select(next);
        requestAnimationFrame(() => buttonFor(next)?.focus());
    };

    const idFor = (kind: 'tab' | 'panel', name: string) => `${base}-${kind}-${name}`;

    return (
        <TabsContext.Provider value={{ selected, idFor, single: names.length < 2 }}>
            <div {...attributes} className={cn('w-full', className)} data-tabs="">
                {names.length > 1 && (
                    <div className="mb-6 max-w-full overflow-x-auto [scrollbar-width:none]">
                        <div
                            ref={list}
                            role="tablist"
                            aria-label={label}
                            onKeyDown={(event) => {
                                if (event.key === 'ArrowRight') {
                                    step(event, 1);
                                } else if (event.key === 'ArrowLeft') {
                                    step(event, -1);
                                }
                            }}
                            className="relative inline-flex h-10 items-center rounded-lg bg-zinc-100 p-1 text-zinc-500 select-none dark:bg-zinc-800 dark:text-zinc-400"
                        >
                            {names.map((name) => (
                                <button
                                    key={name}
                                    type="button"
                                    role="tab"
                                    data-tab={name}
                                    id={idFor('tab', name)}
                                    aria-controls={idFor('panel', name)}
                                    aria-selected={selected === name}
                                    tabIndex={selected === name ? 0 : -1}
                                    onClick={() => select(name)}
                                    className={cn(
                                        'relative z-20 inline-flex h-8 items-center justify-center rounded-md px-3 text-sm font-medium whitespace-nowrap transition-colors hover:text-zinc-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-zinc-800 dark:hover:text-white dark:focus-visible:outline-white',
                                        selected === name && 'text-zinc-900 dark:text-white',
                                    )}
                                >
                                    {tabs[name]}
                                    {problems.includes(name) && <ExclamationCircleIcon className="ms-1 size-4 text-red-500 dark:text-red-400" aria-hidden="true" data-slot="icon" />}
                                </button>
                            ))}

                            <div
                                ref={marker}
                                hidden
                                aria-hidden="true"
                                className="absolute left-0 z-10 h-8 transition-[left,width] duration-300 ease-out motion-reduce:transition-none"
                            >
                                <div className="size-full rounded-md bg-white shadow-sm dark:bg-zinc-600" />
                            </div>
                        </div>
                    </div>
                )}

                {problems.length > 0 && <span hidden data-tabs-opens={problems[0]} />}

                {children}
            </div>
        </TabsContext.Provider>
    );
}

/** One tab's panel. It stays mounted while hidden, so what's typed in it survives switching tabs. */
export function TabPanel({ name, className, children, ...attributes }: { name: string; className?: string; children: ReactNode } & HTMLAttributes<HTMLDivElement>) {
    const tabs = useContext(TabsContext);

    if (!tabs) {
        throw new Error('<TabPanel> must be inside <Tabs>.');
    }

    const shown = tabs.selected === name;

    return (
        <div
            {...attributes}
            role="tabpanel"
            data-tab-panel={name}
            id={tabs.idFor('panel', name)}
            aria-labelledby={tabs.single ? undefined : tabs.idFor('tab', name)}
            tabIndex={0}
            hidden={!shown}
            className={cn('focus:outline-none', className)}
        >
            {children}
        </div>
    );
}
