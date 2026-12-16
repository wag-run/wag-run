import { Radio, RadioGroup } from '@/components/ui/radio-group';
import { SettingsLayout } from '@/layouts/settings-layout';
import { useAppearance, type Appearance } from '@/lib/appearance';
import { useTrans } from '@/lib/i18n';

export default function AppearanceSettings() {
    const __ = useTrans();
    const [appearance, setAppearance] = useAppearance();

    return (
        <SettingsLayout heading={__('common.appearance')} subheading={__('settings.appearance.update_the_appearance_settings_for')} srHeading={__('settings.appearance.appearance_settings')}>
            <RadioGroup variant="segmented" value={appearance} onValueChange={(value) => setAppearance(value as Appearance)}>
                <Radio value="light" icon="sun" label={__('settings.appearance.light')} />
                <Radio value="dark" icon="moon" label={__('settings.appearance.dark')} />
                <Radio value="system" icon="computer-desktop" label={__('common.system')} />
            </RadioGroup>
        </SettingsLayout>
    );
}
