import { useEffect, useRef } from "react";

/**
 * Passes a search box's text on once typing pauses, not on its first value.
 */
export function useDebounced(
    value: string,
    onSettle: (value: string) => void,
    delay = 300,
) {
    const first = useRef(true);
    const settle = useRef(onSettle);
    settle.current = onSettle;

    useEffect(() => {
        if (first.current) {
            first.current = false;

            return;
        }

        const timer = setTimeout(() => settle.current(value), delay);

        return () => clearTimeout(timer);
    }, [value, delay]);
}
