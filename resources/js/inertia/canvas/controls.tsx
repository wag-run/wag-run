import { Background, BackgroundVariant, useReactFlow, useViewport } from '@xyflow/react';
import { useEffect, useState } from 'react';
import { useTrans } from '@/lib/i18n';

/** How far the canvas zooms out to fit its nodes, as WireFlow fitted them. */
export const FIT_VIEW = { padding: '8.33%' as const };

/** The canvas's dots: 2px across at any zoom, as WireFlow drew them (React Flow scales them with the zoom). */
export function Dots() {
    const { zoom } = useViewport();

    return <Background variant={BackgroundVariant.Dots} gap={20} size={2 / zoom} />;
}

/**
 * The canvas controls as WireFlow drew them in the corner: zoom in and out,
 * fit the view, lock panning and zooming, and full screen.
 */
export function CanvasControls({ interactive, onToggleInteractive, target }: { interactive: boolean; onToggleInteractive: () => void; target: React.RefObject<HTMLDivElement | null> }) {
    const __ = useTrans();
    const flow = useReactFlow();
    const [fullscreen, setFullscreen] = useState(false);

    useEffect(() => {
        const onChange = () => setFullscreen(document.fullscreenElement === target.current);

        document.addEventListener('fullscreenchange', onChange);

        return () => document.removeEventListener('fullscreenchange', onChange);
    }, [target]);

    const toggleFullscreen = () => {
        if (document.fullscreenElement) {
            void document.exitFullscreen();
        } else {
            void target.current?.requestFullscreen();
        }
    };

    const button = 'flex size-7 cursor-pointer items-center justify-center first:rounded-t-md last:rounded-b-md border border-zinc-200 bg-white text-zinc-700 transition-colors hover:bg-zinc-100 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:bg-zinc-700';
    const svg = { 'aria-hidden': true, width: 16, height: 16, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round', strokeLinejoin: 'round' } as const;

    return (
        <div className="absolute bottom-3 left-3 z-10 flex flex-col gap-px" role="toolbar" aria-label={__('runs.show.canvas_controls')}>
            <button type="button" className={button} onClick={() => flow.zoomIn()} title={__('runs.show.zoom_in')} aria-label={__('runs.show.zoom_in')}>
                <svg {...svg}><line x1="12" y1="5" x2="12" y2="19" /><line x1="5" y1="12" x2="19" y2="12" /></svg>
            </button>
            <button type="button" className={button} onClick={() => flow.zoomOut()} title={__('runs.show.zoom_out')} aria-label={__('runs.show.zoom_out')}>
                <svg {...svg}><line x1="5" y1="12" x2="19" y2="12" /></svg>
            </button>
            <button type="button" className={button} onClick={() => flow.fitView(FIT_VIEW)} title={__('runs.show.fit_view')} aria-label={__('runs.show.fit_view')}>
                <svg {...svg}><polyline points="15 3 21 3 21 9" /><polyline points="9 21 3 21 3 15" /><line x1="21" y1="3" x2="14" y2="10" /><line x1="3" y1="21" x2="10" y2="14" /></svg>
            </button>
            <button type="button" className={button} onClick={onToggleInteractive} title={__('runs.show.toggle_interactivity')} aria-label={__('runs.show.toggle_interactivity')}>
                <svg {...svg}><rect x="3" y="11" width="18" height="11" rx="2" ry="2" /><path d={interactive ? 'M7 11V7a5 5 0 0 1 9.9-1' : 'M7 11V7a5 5 0 0 1 10 0v4'} /></svg>
            </button>
            <button type="button" className={button} onClick={toggleFullscreen} title={__('runs.show.full_screen')} aria-label={__('runs.show.full_screen')}>
                {fullscreen
                    ? <svg {...svg}><path d="M9 3v6H3" /><path d="M15 3v6h6" /><path d="M9 21v-6H3" /><path d="M15 21v-6h6" /></svg>
                    : <svg {...svg}><path d="M3 9V3h6" /><path d="M21 9V3h-6" /><path d="M3 15v6h6" /><path d="M21 15v6h-6" /></svg>}
            </button>
        </div>
    );
}

