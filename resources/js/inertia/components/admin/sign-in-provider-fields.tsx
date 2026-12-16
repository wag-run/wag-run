import type { InertiaFormProps } from '@inertiajs/react';
import { Description, Field, Label } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { Text } from '@/components/ui/text';
import { useTrans } from '@/lib/i18n';

export type ProviderForm = {
    name: string;
    issuer: string;
    clientId: string;
    clientSecret: string;
    scopes: string;
    enabled: boolean;
    allowRegistration: boolean;
    trustEmail: boolean;
};

type Props = {
    form: InertiaFormProps<ProviderForm>;
    callbackUrl: string;
    /** Whether a saved provider is being edited, which keeps its secret when left blank. */
    editing: boolean;
    canCreateAccounts: boolean;
    createAccountsHint: string;
    /** False where a switch elsewhere turns the provider on and off. */
    withEnabled?: boolean;
};

/**
 * The sign-in provider form's fields (partials/sign-in-provider-fields), for
 * the Add provider dialog and a provider's Edit dialog.
 */
export function SignInProviderFields({ form, callbackUrl, editing, canCreateAccounts, createAccountsHint, withEnabled = true }: Props) {
    const __ = useTrans();
    const errors = form.errors as Partial<Record<keyof ProviderForm, string>>;

    const text = (name: 'name' | 'issuer' | 'clientId' | 'clientSecret' | 'scopes') => ({
        value: form.data[name],
        onChange: (event: React.ChangeEvent<HTMLInputElement>) => form.setData(name, event.target.value),
        error: errors[name],
    });

    return (
        <>
            <Input {...text('name')} label={__('common.name')} description={__('admin.sign_in_providers.shown_on_the_sign_in')} required />
            <Input {...text('issuer')} label={__('admin.sign_in_providers.issuer_url')} placeholder="https://id.example.com/realms/main" description={__('admin.sign_in_providers.base_url_that_serves_well')} required />

            <Field>
                <Label>{__('admin.sign_in_providers.redirect_uri')}</Label>
                <Description>{__('admin.sign_in_providers.register_this_with_the_provider')}</Description>
                <Input value={callbackUrl} readOnly copyable />
            </Field>

            <Input {...text('clientId')} label={__('common.client_id')} required />
            <Input
                {...text('clientSecret')}
                type="password"
                label={__('common.client_secret')}
                viewable
                placeholder={editing ? __('admin.sign_in_providers.leave_blank_to_keep_the') : ''}
                required={! editing}
            />
            <Input {...text('scopes')} label={__('common.scopes')} />

            {withEnabled && <Switch checked={form.data.enabled} onCheckedChange={(checked) => form.setData('enabled', checked)} label={__('admin.sign_in_providers.show_on_the_sign_in')} error={errors.enabled} />}
            <div>
                <Switch
                    checked={form.data.allowRegistration}
                    onCheckedChange={(checked) => form.setData('allowRegistration', checked)}
                    label={__('admin.sign_in_providers.create_accounts_for_new_people')}
                    description={__('admin.sign_in_providers.also_called_just_in_time_jit')}
                    error={errors.allowRegistration}
                    disabled={! form.data.allowRegistration && ! canCreateAccounts}
                    data-test="allow-registration"
                />
                {! (form.data.allowRegistration || canCreateAccounts || errors.allowRegistration) && (
                    <Text size="sm" className="mt-2" data-test="allow-registration-hint">
                        {createAccountsHint}
                    </Text>
                )}
            </div>
            <Switch
                checked={form.data.trustEmail}
                onCheckedChange={(checked) => form.setData('trustEmail', checked)}
                label={__('admin.sign_in_providers.trust_email_addresses_from_this')}
                description={__('admin.sign_in_providers.link_sign_ins_to_existing')}
            />
        </>
    );
}
