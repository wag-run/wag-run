import { useRef, type ReactNode, type RefObject } from 'react';
import { VariableIcon } from '@heroicons/react/16/solid';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuGroup, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSub, DropdownMenuSubContent, DropdownMenuSubTrigger, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { insertFunction, insertReference, type InsertTarget } from './insert';
import type { HelperFunctionCategory, PickerGroup } from './types';

/**
 * Marks a data picker's menu with the id of the field it belongs to. The
 * menu is rendered in a portal, outside the field's element, so the field
 * reads this to know that focus moving into the menu hasn't left it.
 */
export const PICKER_OWNER_ATTRIBUTE = 'data-wag-picker-owner';

export interface DataPickerProps {
    /** The data picker's groups: DataPicker::optionsFor() and the like. An empty list says to connect the node to a trigger. */
    groups: PickerGroup[];
    /** HelperFunctions::catalog(). */
    functions: HelperFunctionCategory[];
    /** Where picks go: a CodeEditor's ref, or inputTarget() around a plain input. */
    target: RefObject<InsertTarget | null> | (() => InsertTarget | null);
    /** The button sits in a row of buttons, so it takes no space above it. */
    inRow?: boolean;
    /** The id of the field it belongs to (see PICKER_OWNER_ATTRIBUTE). */
    owner?: string;
}

/**
 * The Insert data menu: inserts a reference to an earlier output or
 * workspace value at the cursor of its field, or a call to a helper function
 * on the value there. Inside an existing {{ }} placeholder they go in bare
 * (see insert.ts).
 */
export function DataPicker({ groups, functions, target, inRow = false, owner }: DataPickerProps) {
    const __ = useTrans();
    const picked = useRef<InsertTarget | null>(null);

    const resolve = () => (typeof target === 'function' ? target() : target.current);

    /*
     * The pick goes in at once. The menu then leaves focus alone rather than
     * returning it to the button, and once it has closed, focus goes back to
     * the field, so the person can carry on typing.
     */
    const pick = (insert: (into: InsertTarget) => void) => {
        const into = resolve();

        picked.current = into;

        if (into) {
            insert(into);
        }
    };

    return (
        // flux:dropdown's inline-flex wrapper, so the button sits in the line the same way.
        <span className="inline-flex">
        <DropdownMenu modal={false} onOpenChange={(open) => { if (open) { picked.current = null; } }} onOpenChangeComplete={(open) => { if (! open) { picked.current?.focus?.(); } }}>
            <DropdownMenuTrigger render={<Button size="xs" variant="subtle" className={cn(! inRow && 'mt-1')} data-test="data-picker" />}>
                <VariableIcon data-icon="inline-start" className="size-4" />
                {__('workflows.editor.insert_data')}
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="start"
                side="bottom"
                sideOffset={5}
                className="max-h-96 w-80 overflow-y-auto"
                finalFocus={() => picked.current === null}
                {...{ [PICKER_OWNER_ATTRIBUTE]: owner }}
            >
                {groups.length > 0 ? (
                    groups.map((group, index) => (
                        <MenuGroup key={`${index}-${group.label}`} heading={group.label}>
                            {group.items.map((item) => (
                                <DropdownMenuItem
                                    key={item.path}
                                    className={itemClasses}
                                    data-token={`{{ ${item.path} }}`}
                                    data-path={item.path}
                                    data-label={item.label}
                                    data-type={item.type}
                                    onClick={() => pick((into) => insertReference(into, item.path))}
                                >
                                    <span className="truncate">{item.label}</span>
                                    <span className="ms-auto ps-2 font-mono text-[10px] text-zinc-400">{item.type}</span>
                                </DropdownMenuItem>
                            ))}
                        </MenuGroup>
                    ))
                ) : (
                    <DropdownMenuItem className={itemClasses} disabled>{__('workflows.editor.connect_this_node_to_a')}</DropdownMenuItem>
                )}
                <MenuGroup heading={__('workflows.editor.functions')} data-test="function-picker">
                    {functions.map((category) => (
                        <DropdownMenuSub key={category.label}>
                            <DropdownMenuSubTrigger className={subTriggerClasses}>{category.label}</DropdownMenuSubTrigger>
                            <DropdownMenuSubContent className={subContentClasses}>
                                {category.items.map((helper) => (
                                    <DropdownMenuItem
                                        key={helper.name}
                                        className={cn(itemClasses, 'max-w-80')}
                                        data-function={helper.name}
                                        data-signature={helper.signature}
                                        data-description={helper.description}
                                        data-on-value={helper.on_value ? 'true' : 'false'}
                                        data-takes-arguments={helper.takes_arguments ? 'true' : 'false'}
                                        onClick={() => pick((into) => insertFunction(into, helper.name, helper.on_value, helper.takes_arguments))}
                                    >
                                        <span className="min-w-0">
                                            <span className="block font-mono text-xs">{helper.signature}</span>
                                            <span className="block text-xs font-normal text-zinc-500 dark:text-zinc-400">{helper.description}</span>
                                        </span>
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuSubContent>
                        </DropdownMenuSub>
                    ))}
                </MenuGroup>
            </DropdownMenuContent>
        </DropdownMenu>
        </span>
    );
}

/* flux:menu.item, which has no gap between its parts. */
const itemClasses = 'gap-0';

/* flux:menu.submenu's item: a flux:menu.item with a chevron. */
const subTriggerClasses = cn(
    'gap-0 px-2 py-1.5 text-sm font-medium text-zinc-800 dark:text-white',
    'focus:bg-zinc-50 data-popup-open:bg-zinc-50 data-open:bg-zinc-50 dark:focus:bg-zinc-600 dark:data-popup-open:bg-zinc-600 dark:data-open:bg-zinc-600',
    "[&_svg:not([class*='size-'])]:size-5 [&_svg]:text-zinc-400",
);

/* A submenu is a flux:menu like the one it opens from. */
const subContentClasses = 'w-auto min-w-48 rounded-lg border border-zinc-200 bg-white p-[.3125rem] shadow-xs ring-0 dark:border-zinc-600 dark:bg-zinc-700';

/**
 * flux:menu.group: a heading, with a separator above and below that only
 * shows between groups.
 */
function MenuGroup({ heading, children, ...props }: { heading: string; children: ReactNode; 'data-test'?: string }) {
    return (
        <DropdownMenuGroup
            className="-mx-[.3125rem] px-[.3125rem] [&+&>[data-flux-menu-separator-top]]:hidden [&:first-child>[data-flux-menu-separator-top]]:hidden [&:last-child>[data-flux-menu-separator-bottom]]:hidden"
            {...props}
        >
            <MenuSeparator data-flux-menu-separator-top="" />
            <DropdownMenuLabel className="flex w-full items-center p-2 pb-1 text-start text-xs font-medium text-zinc-500 dark:text-zinc-300">{heading}</DropdownMenuLabel>
            {children}
            <MenuSeparator data-flux-menu-separator-bottom="" />
        </DropdownMenuGroup>
    );
}

function MenuSeparator(props: Record<string, string>) {
    return (
        <div className="-mx-[.3125rem] my-[.3125rem] h-px" role="none" {...props}>
            <div className="h-px w-full shrink-0 border-0 bg-zinc-800/15 dark:bg-zinc-600!" />
        </div>
    );
}
