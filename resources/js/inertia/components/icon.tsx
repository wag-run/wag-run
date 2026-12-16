import { useSyncExternalStore, type ComponentProps, type ComponentType, type ReactNode } from 'react';
import { cn } from '@/lib/utils';

/*
 * flux:icon for the React pages: <Icon name="pencil-square" variant="micro" />.
 *
 * Names are Flux's (Heroicons' kebab-case names), resolved at runtime so node
 * definitions and server data can pass them as strings. The variants are
 * Flux's too: outline (24px outline), solid (24px solid), mini (20px solid)
 * and micro (16px solid), at Flux's default sizes (size-6, size-6, size-5,
 * size-4) with zero specificity, so a size class on the icon wins.
 *
 * Besides Heroicons, it knows the app's own icons from
 * resources/views/flux/icon (drawn like Lucide's) and Flux's loading spinner.
 *
 * Each Heroicons set is a separate chunk, loaded once when this module is
 * first imported; until it arrives the icon renders as an empty box of the
 * same size, so nothing moves when it does.
 */

export type IconVariant = 'outline' | 'solid' | 'mini' | 'micro';

type IconProps = Omit<ComponentProps<'svg'>, 'ref'> & {
    /** The Flux / Heroicons name, in kebab-case: "arrow-path", "cog-6-tooth". */
    name: string;
    variant?: IconVariant;
};

type IconSet = Record<string, ComponentType<ComponentProps<'svg'>>>;

const sizes: Record<IconVariant, string> = {
    outline: '[:where(&)]:size-6',
    solid: '[:where(&)]:size-6',
    mini: '[:where(&)]:size-5',
    micro: '[:where(&)]:size-4',
};

const loaders: Record<IconVariant, () => Promise<unknown>> = {
    outline: () => import('@heroicons/react/24/outline'),
    solid: () => import('@heroicons/react/24/solid'),
    mini: () => import('@heroicons/react/20/solid'),
    micro: () => import('@heroicons/react/16/solid'),
};

const sets: Partial<Record<IconVariant, IconSet>> = {};
const listeners = new Set<() => void>();

for (const variant of Object.keys(loaders) as IconVariant[]) {
    loaders[variant]().then((module) => {
        sets[variant] = module as IconSet;
        listeners.forEach((listener) => listener());
    });
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

/** "cog-6-tooth" → "Cog6ToothIcon", the export name in @heroicons/react ("squares-2x2" → "Squares2X2Icon"). */
function componentName(name: string): string {
    return name.split('-').map((part) => part.charAt(0).toUpperCase() + part.slice(1)).join('').replace(/(\d)x(\d)/g, '$1X$2') + 'Icon';
}

/** The app's own icons, drawn to match Lucide (resources/views/flux/icon). */
const lucide: Record<string, ReactNode> = {
    'book-open-text': (
        <>
            <path d="M12 7v14" />
            <path d="M16 12h2" />
            <path d="M16 8h2" />
            <path d="M3 18a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h5a4 4 0 0 1 4 4 4 4 0 0 1 4-4h5a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1h-6a3 3 0 0 0-3 3 3 3 0 0 0-3-3z" />
            <path d="M6 12h2" />
            <path d="M6 8h2" />
        </>
    ),
    'chevrons-up-down': (
        <>
            <path d="m7 15 5 5 5-5" />
            <path d="m7 9 5-5 5 5" />
        </>
    ),
    'folder-git-2': (
        <>
            <path d="M9 20H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h3.9a2 2 0 0 1 1.69.9l.81 1.2a2 2 0 0 0 1.67.9H20a2 2 0 0 1 2 2v5" />
            <circle cx="13" cy="12" r="2" />
            <path d="M18 19c-2.8 0-5-2.2-5-5v8" />
            <circle cx="20" cy="19" r="2" />
        </>
    ),
    'layout-grid': (
        <>
            <rect width="7" height="7" x="3" y="3" rx="1" />
            <rect width="7" height="7" x="14" y="3" rx="1" />
            <rect width="7" height="7" x="14" y="14" rx="1" />
            <rect width="7" height="7" x="3" y="14" rx="1" />
        </>
    ),
    'panel-right': (
        <>
            <rect width="18" height="16" x="3" y="4" rx="3" />
            <path d="M15.5 8.5v7" />
        </>
    ),
};

const lucideStrokeWidths: Record<IconVariant, number> = { outline: 2, solid: 2, mini: 2.25, micro: 2.5 };

function Icon({ name, variant = 'outline', className, ...props }: IconProps) {
    const set = useSyncExternalStore(subscribe, () => sets[variant], () => sets[variant]);
    const classes = cn('shrink-0', sizes[variant], className);

    if (name === 'loading') {
        return <LoadingIcon variant={variant} className={className} {...props} />;
    }

    if (name in lucide) {
        return (
            <svg
                className={classes}
                xmlns="http://www.w3.org/2000/svg"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                strokeWidth={lucideStrokeWidths[variant]}
                strokeLinecap="round"
                strokeLinejoin="round"
                aria-hidden="true"
                data-slot="icon"
                {...props}
            >
                {lucide[name]}
            </svg>
        );
    }

    const Component = set?.[componentName(name)];

    if (! Component) {
        // Still loading, or not a Heroicon: keep the space so nothing shifts.
        return <svg className={classes} aria-hidden="true" data-slot="icon" {...props} />;
    }

    return <Component className={classes} {...props} />;
}

/** flux:icon.loading: Flux's spinner, at the size of the variant it stands in for. */
function LoadingIcon({ variant = 'outline', className, ...props }: Omit<IconProps, 'name'>) {
    return (
        <svg
            className={cn('shrink-0', sizes[variant], 'animate-spin', className)}
            xmlns="http://www.w3.org/2000/svg"
            fill="none"
            viewBox="0 0 24 24"
            aria-hidden="true"
            data-slot="icon"
            {...props}
        >
            <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
            <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
        </svg>
    );
}

export { Icon, LoadingIcon };
