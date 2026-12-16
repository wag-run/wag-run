import { useCallback, useSyncExternalStore } from 'react';

export type Appearance = 'light' | 'dark' | 'system';

// The key Flux used, so people keep the choice they made before the move to React.
const storageKey = 'flux.appearance';
const listeners = new Set<() => void>();
const media = () => window.matchMedia('(prefers-color-scheme: dark)');

function read(): Appearance {
    try {
        const stored = window.localStorage.getItem(storageKey);

        return stored === 'light' || stored === 'dark' ? stored : 'system';
    } catch {
        return 'system';
    }
}

/** Puts the dark class on <html> for the given choice, as the root view does before paint. */
export function applyAppearance(appearance: Appearance): void {
    const dark = appearance === 'dark' || (appearance === 'system' && media().matches);

    document.documentElement.classList.toggle('dark', dark);
}

export function setAppearance(appearance: Appearance): void {
    try {
        if (appearance === 'system') {
            window.localStorage.removeItem(storageKey);
        } else {
            window.localStorage.setItem(storageKey, appearance);
        }
    } catch {
        // Storage can be refused; the choice then lasts for this page only.
    }

    applyAppearance(appearance);
    listeners.forEach((listener) => listener());
}

if (typeof window !== 'undefined') {
    media().addEventListener('change', () => applyAppearance(read()));
}

/** The person's Light, Dark or System choice, under Preferences › Appearance. */
export function useAppearance(): [Appearance, (appearance: Appearance) => void] {
    const appearance = useSyncExternalStore(
        (listener) => {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
        read,
        () => 'system' as Appearance,
    );

    return [appearance, useCallback(setAppearance, [])];
}
