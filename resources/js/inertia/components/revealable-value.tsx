import { useHttp } from '@inertiajs/react';
import { useState } from 'react';
import { Icon } from '@/components/icon';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';

/**
 * x-revealable-value: a masked value. Those who may reveal it get an eye
 * button that fetches the value from revealUrl (which audits the reveal)
 * and shows it until it's hidden again. The value never comes in the
 * page's props.
 */
export function RevealableValue({ revealUrl, canReveal = false }: { revealUrl: string; canReveal?: boolean }) {
    const __ = useTrans();
    const http = useHttp<Record<string, never>, { value: string | null }>({});
    const [value, setValue] = useState<string | null>(null);
    const [shown, setShown] = useState(false);

    const toggle = async () => {
        if (shown) {
            setShown(false);
            setValue(null);

            return;
        }

        try {
            const data = await http.post(revealUrl);
            setValue(data.value);
            setShown(true);
        } catch {
            setShown(false);
        }
    };

    return (
        <div className="flex items-center gap-1">
            {shown ? <span className="font-mono text-sm break-all">{value}</span> : <span className="font-mono text-sm whitespace-nowrap">••••••••••••</span>}

            {canReveal && (
                <Button size="xs" variant="ghost" onClick={toggle} disabled={http.processing} aria-label={__('ui.reveal_value')} data-test="reveal-button">
                    <Icon name={shown ? 'eye-slash' : 'eye'} variant="micro" />
                </Button>
            )}
        </div>
    );
}
