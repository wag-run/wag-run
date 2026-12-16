import { router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectOption } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Text } from '@/components/ui/text';
import { AdminLayout } from '@/layouts/admin-layout';
import { useTrans } from '@/lib/i18n';

type Mail = {
    enabled: boolean;
    host: string;
    port: number | string;
    encryption: string;
    username: string;
    fromAddress: string;
    fromName: string;
};

type Props = {
    subheading: string;
    mail: Mail;
    hasPassword: boolean;
    encryptions: Array<{ value: string; label: string }>;
    updateUrl: string;
    testUrl: string;
};

export default function AdminEmail({ subheading, mail, hasPassword, encryptions, updateUrl, testUrl }: Props) {
    const __ = useTrans();
    const form = useForm({ ...mail, password: '' });
    const [testing, setTesting] = useState(false);

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put(updateUrl, { preserveScroll: true, onSuccess: () => form.setData('password', '') });
    };

    const sendTest = () => router.post(testUrl, {}, { preserveScroll: true, preserveState: true, onStart: () => setTesting(true), onFinish: () => setTesting(false) });

    const field = (name: 'host' | 'username' | 'fromAddress' | 'fromName' | 'password' | 'port') => ({
        value: form.data[name],
        onChange: (event: React.ChangeEvent<HTMLInputElement>) => form.setData(name, event.target.value),
        error: form.errors[name],
    });

    return (
        <AdminLayout heading={__('admin.email.title')} subheading={subheading}>
            <form onSubmit={save} className="max-w-2xl space-y-6">
                <Switch
                    checked={form.data.enabled}
                    onCheckedChange={(checked) => form.setData('enabled', checked)}
                    label={__('admin.email.send_through_my_smtp_server')}
                    description={__('admin.email.when_off_email_uses_the')}
                    data-test="mail-enabled"
                />

                {form.data.enabled && (
                    <>
                        <div className="grid gap-4 sm:grid-cols-3">
                            <Input {...field('host')} label={__('credentials.smtp.host')} placeholder="smtp.example.com" className="sm:col-span-2" required />
                            <Input {...field('port')} type="number" min={1} max={65535} label={__('credentials.smtp.port')} required />
                        </div>
                        <Select value={form.data.encryption} onChange={(event) => form.setData('encryption', event.target.value)} label={__('credentials.smtp.encryption')} error={form.errors.encryption}>
                            {encryptions.map((option) => (
                                <SelectOption key={option.value} value={option.value}>
                                    {option.label}
                                </SelectOption>
                            ))}
                        </Select>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Input {...field('username')} label={__('common.username')} autoComplete="off" />
                            <Input {...field('password')} type="password" label={__('common.password')} autoComplete="new-password" placeholder={hasPassword ? __('admin.email.leave_empty_to_keep') : ''} />
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Input {...field('fromAddress')} type="email" label={__('credentials.smtp.from_address')} required />
                            <Input {...field('fromName')} label={__('credentials.smtp.from_name')} />
                        </div>
                    </>
                )}

                <div className="flex gap-2">
                    <Button type="submit" variant="primary" loading={form.processing}>
                        {__('common.save_settings')}
                    </Button>
                    <Button type="button" variant="outline" icon="paper-airplane" onClick={sendTest} loading={testing} data-test="send-test-email">
                        {__('admin.email.send_test_email')}
                    </Button>
                </div>
                <Text className="text-xs">{__('admin.email.test_uses_saved_settings')}</Text>
            </form>
        </AdminLayout>
    );
}
