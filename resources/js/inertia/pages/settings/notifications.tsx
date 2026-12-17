import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Fieldset } from '@/components/ui/field';
import { SettingsLayout } from '@/layouts/settings-layout';
import { useTrans } from '@/lib/i18n';

type Channels = { database: boolean; mail: boolean };

type Props = {
    kinds: Array<{ value: string; label: string; description: string }>;
    preferences: Record<string, Channels>;
    updateUrl: string;
};

export default function NotificationSettings({ kinds, preferences, updateUrl }: Props) {
    const __ = useTrans();
    const form = useForm({ preferences });

    const toggle = (kind: string, channel: keyof Channels, on: boolean) =>
        form.setData('preferences', { ...form.data.preferences, [kind]: { ...form.data.preferences[kind], [channel]: on } });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put(updateUrl, { preserveScroll: true });
    };

    return (
        <SettingsLayout heading={__('common.notifications')} subheading={__('settings.notifications.choose_how_you_want_to')} srHeading={__('settings.notifications.title')}>
            <form onSubmit={save} className="space-y-6">
                {kinds.map((kind) => (
                    <Fieldset key={kind.value} legend={kind.label} description={kind.description}>
                        <div className="mt-3 flex gap-6">
                            <Checkbox
                                checked={form.data.preferences[kind.value]?.database ?? true}
                                onCheckedChange={(on) => toggle(kind.value, 'database', on)}
                                label={__('settings.notifications.in_app')}
                            />
                            <Checkbox
                                checked={form.data.preferences[kind.value]?.mail ?? true}
                                onCheckedChange={(on) => toggle(kind.value, 'mail', on)}
                                label={__('settings.notifications.email')}
                            />
                        </div>
                    </Fieldset>
                ))}

                <Button type="submit" variant="primary" loading={form.processing}>
                    {__('common.save')}
                </Button>
            </form>
        </SettingsLayout>
    );
}
