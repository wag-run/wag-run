import { useLayoutEffect } from 'react';

/**
 * Sets the body's classes for a layout, as resources/views/app.blade.php
 * does before the first paint, so its background follows the layout when
 * people move between, say, the app and a sign-in page.
 */
export function useBodyClass(className: string): void {
    useLayoutEffect(() => {
        document.body.className = className;
    }, [className]);
}
