import { useRef, useState } from 'react';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useTrans } from '@/lib/i18n';

const keyStep = 16;

type PanelWidth = {
    /** Where the width is remembered in this browser. */
    storageKey: string;
    initial: number;
    min: number;
    max: number;
};

/**
 * A panel's width that the person can change with a PanelResizeHandle,
 * remembered in this browser.
 */
export function usePanelWidth({ storageKey, initial, min, max }: PanelWidth) {
    const clamp = (value: number) => Math.round(Math.min(max, Math.max(min, value)));
    const [width, setWidth] = useState(() => {
        try {
            const saved = Number(window.localStorage.getItem(storageKey));

            return saved ? clamp(saved) : initial;
        } catch {
            return initial;
        }
    });

    const save = (value: number) => {
        try {
            window.localStorage.setItem(storageKey, String(value));
        } catch {
            // Storage can be refused; the width then lasts for this page only.
        }
    };

    return { width, setWidth: (value: number) => setWidth(clamp(value)), save, clamp, initial, min, max };
}

type HandleProps = {
    panel: ReturnType<typeof usePanelWidth>;
    /** Which side of the handle the panel is on: dragging away from it widens it. */
    panelSide: 'start' | 'end';
    label: string;
    /** For a panel that can be hidden: double-click or Enter hides it instead of resetting its width. */
    onCollapse?: () => void;
    test?: string;
};

/**
 * The knob on a panel's edge, as on the sidebar's: drag to resize, arrow keys
 * to step, double-click or Enter to hide the panel (onCollapse) or else to go
 * back to its usual width. It
 * takes no room: it sits on the border between the panel and its neighbour.
 */
export function PanelResizeHandle({ panel, panelSide, label, onCollapse, test }: HandleProps) {
    const __ = useTrans();
    const [dragging, setDragging] = useState(false);
    const drag = useRef<{ x: number; from: number; direction: number; moved: boolean; latest: number } | null>(null);

    /** +1 when moving right widens the panel, in either writing direction. */
    const grows = (element: HTMLElement) => (getComputedStyle(element).direction === 'rtl' ? -1 : 1) * (panelSide === 'start' ? 1 : -1);

    const reset = () => {
        panel.setWidth(panel.initial);
        panel.save(panel.initial);
    };
    const toggle = onCollapse ?? reset;

    return (
        <div className="relative z-20 w-0 shrink-0">
            <div
                role="separator"
                aria-orientation="vertical"
                tabIndex={0}
                aria-label={label}
                aria-valuenow={panel.width}
                aria-valuemin={panel.min}
                aria-valuemax={panel.max}
                data-dragging={dragging}
                data-test={test}
                className="group/resize absolute inset-y-0 -start-1.5 hidden w-3 cursor-col-resize touch-none focus:outline-hidden lg:block"
                onPointerDown={(event) => {
                    if (event.button !== 0) {
                        return;
                    }

                    event.preventDefault();
                    event.currentTarget.setPointerCapture(event.pointerId);
                    drag.current = { x: event.clientX, from: panel.width, direction: grows(event.currentTarget), moved: false, latest: panel.width };
                }}
                onPointerMove={(event) => {
                    const current = drag.current;

                    if (!current) {
                        return;
                    }

                    const distance = (event.clientX - current.x) * current.direction;

                    if (!current.moved && Math.abs(distance) < 3) {
                        return;
                    }

                    if (!current.moved) {
                        current.moved = true;
                        setDragging(true);
                        document.body.classList.add('wag-sidebar-resizing');
                    }

                    current.latest = panel.clamp(current.from + distance);
                    panel.setWidth(current.latest);
                }}
                onPointerUp={end}
                onPointerCancel={end}
                onDoubleClick={toggle}
                onKeyDown={(event) => {
                    if (event.key === 'Enter' || event.key === ' ') {
                        event.preventDefault();
                        toggle();

                        return;
                    }

                    const step = { ArrowLeft: -keyStep, ArrowRight: keyStep }[event.key];

                    if (!step) {
                        return;
                    }

                    event.preventDefault();

                    const next = panel.clamp(panel.width + step * grows(event.currentTarget));

                    panel.setWidth(next);
                    panel.save(next);
                }}
            >
                <div className="absolute inset-y-0 start-1/2 w-0.5 -translate-x-1/2 transition-colors group-hover/resize:bg-zinc-400 group-focus-visible/resize:bg-zinc-400 group-data-[dragging=true]/resize:bg-zinc-400 dark:group-hover/resize:bg-zinc-500 dark:group-focus-visible/resize:bg-zinc-500 dark:group-data-[dragging=true]/resize:bg-zinc-500" />
                <Tooltip>
                    <TooltipTrigger
                        render={
                            <div className="absolute start-1/2 top-1/2 h-10 w-2 -translate-1/2 rounded-full border border-zinc-400 bg-white opacity-0 transition-opacity group-hover/resize:opacity-100 group-focus-visible/resize:opacity-100 group-data-[dragging=true]/resize:opacity-100 dark:border-zinc-500 dark:bg-zinc-800" />
                        }
                    />
                    {!dragging && <TooltipContent side={panelSide === 'start' ? 'right' : 'left'}>{onCollapse ? __('common.double_click_to_collapse_panel') : __('common.double_click_to_reset_width')}</TooltipContent>}
                </Tooltip>
            </div>
        </div>
    );

    function end() {
        const current = drag.current;

        if (current?.moved) {
            panel.save(current.latest);
        }

        drag.current = null;
        setDragging(false);
        document.body.classList.remove('wag-sidebar-resizing');
    }
}
