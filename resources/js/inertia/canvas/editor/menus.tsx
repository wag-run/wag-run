import { useNodes, useReactFlow, useViewport, type Edge } from '@xyflow/react';
import { useEffect, useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { Icon } from '@/components/icon';
import { useTrans } from '@/lib/i18n';

export type ContextMenu =
    | { scope: 'node'; x: number; y: number; node: string }
    | { scope: 'selection'; x: number; y: number }
    | { scope: 'pane'; x: number; y: number; position: { x: number; y: number } }
    | { scope: 'edge'; x: number; y: number; edge: string };

/**
 * A right-click menu on the canvas, at the pointer, as WireFlow's
 * x-flow-context-menu drew it. It closes on a click elsewhere or Escape.
 */
export function CanvasMenu({ menu, onClose, children }: { menu: ContextMenu; onClose: () => void; children: ReactNode }) {
    const ref = useRef<HTMLDivElement>(null);
    const [position, setPosition] = useState({ left: menu.x, top: menu.y });

    // Keep the menu inside the canvas: moved up or left just enough when it would run past an edge.
    useLayoutEffect(() => {
        const element = ref.current;
        const canvas = element?.parentElement;

        if (!element || !canvas) {
            return;
        }

        const room = { width: canvas.clientWidth, height: canvas.clientHeight };
        const left = Math.max(4, Math.min(menu.x, room.width - element.offsetWidth - 4));
        const top = Math.max(4, Math.min(menu.y, room.height - element.offsetHeight - 4));

        setPosition({ left, top });
    }, [menu.x, menu.y]);

    useEffect(() => {
        const onPointerDown = (event: PointerEvent) => {
            if (!ref.current?.contains(event.target as Node)) {
                onClose();
            }
        };
        const onKeyDown = (event: KeyboardEvent) => event.key === 'Escape' && onClose();

        window.addEventListener('pointerdown', onPointerDown, true);
        window.addEventListener('keydown', onKeyDown);

        return () => {
            window.removeEventListener('pointerdown', onPointerDown, true);
            window.removeEventListener('keydown', onKeyDown);
        };
    }, [onClose]);

    return (
        <div ref={ref} className="wag-menu absolute" style={position} role="menu" onContextMenu={(event) => event.preventDefault()}>
            {children}
        </div>
    );
}

export function MenuItem({ icon, label, keys, danger = false, disabled = false, onClick, test }: { icon: string; label: string; keys?: string; danger?: boolean; disabled?: boolean; onClick: () => void; test?: string }) {
    return (
        <button type="button" className={danger ? 'wag-menu-item is-danger' : 'wag-menu-item'} disabled={disabled} onClick={onClick} data-test={test} role="menuitem">
            <Icon name={icon} variant="micro" />
            <span className="flex-1">{label}</span>
            {keys && <kbd className="wag-kbd">{keys}</kbd>}
        </button>
    );
}

export function MenuSeparator() {
    return <div className="wag-menu-separator" role="separator" />;
}

/**
 * A delete button on each selected connection, centred on its line, that
 * follows it as the canvas pans, zooms or nodes move (wagEdgeTrash).
 */
export function EdgeTrash({ edges, onRemove }: { edges: Edge[]; onRemove: (id: string) => void }) {
    const __ = useTrans();
    const { x, y, zoom } = useViewport();
    const flow = useReactFlow();
    const nodePositions = useNodes();
    const selected = edges.filter((edge) => edge.selected);
    const [buttons, setButtons] = useState<Array<{ id: string; left: number; top: number }>>([]);

    useLayoutEffect(() => {
        const frame = requestAnimationFrame(() => {
            const container = flow.getNodes().length ? document.querySelector('.react-flow') : null;

            setButtons(selected.flatMap((edge) => {
                const path = container?.querySelector<SVGPathElement>(`.react-flow__edge[data-id="${CSS.escape(edge.id)}"] path.react-flow__edge-path`);
                const length = path?.getTotalLength?.();

                if (!path || !length) {
                    return [];
                }

                const point = path.getPointAtLength(length / 2);

                return [{ id: edge.id, left: x + point.x * zoom, top: y + point.y * zoom }];
            }));
        });

        return () => cancelAnimationFrame(frame);
    }, [selected.map((edge) => edge.id).join(' '), x, y, zoom, nodePositions]); // eslint-disable-line react-hooks/exhaustive-deps

    return (
        <div className="pointer-events-none absolute inset-0 z-20" data-test="edge-trash">
            {buttons.map((button) => (
                <button
                    key={button.id}
                    type="button"
                    className="wag-edge-trash"
                    style={{ left: button.left, top: button.top }}
                    onPointerDown={(event) => event.stopPropagation()}
                    onClick={(event) => {
                        event.stopPropagation();
                        onRemove(button.id);
                    }}
                    title={__('workflows.edit.delete_connection')}
                    aria-label={__('workflows.edit.delete_connection')}
                >
                    <Icon name="trash" variant="micro" />
                </button>
            ))}
        </div>
    );
}
