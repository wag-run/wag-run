import { useNodes, useReactFlow, useViewport, type Edge } from '@xyflow/react';
import { useLayoutEffect, useState } from 'react';
import { Icon } from '@/components/icon';
import { useTrans } from '@/lib/i18n';

/** What a right-click on the canvas landed on, which picks the menu's items. */
export type CanvasMenuTarget =
    | { scope: 'node'; node: string }
    | { scope: 'selection' }
    | { scope: 'pane'; position: { x: number; y: number } }
    | { scope: 'edge'; edge: string };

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
