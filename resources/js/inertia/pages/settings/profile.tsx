import { router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { FieldError } from '@/components/ui/field';
import { Heading, Subheading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { TextLink } from '@/components/ui/link';
import { Text } from '@/components/ui/text';
import { SettingsLayout } from '@/layouts/settings-layout';
import { useTrans } from '@/lib/i18n';

type Props = {
    name: string;
    email: string;
    pendingEmail: string | null;
    managedBy: string | null;
    hasUnverifiedEmail: boolean;
    verificationLinkSent: boolean;
    canDeleteAccount: boolean;
    urls: { update: string; destroy: string; cancelEmailChange: string; sendVerification: string };
};

export default function ProfileSettings({ name, email, pendingEmail, managedBy, hasUnverifiedEmail, verificationLinkSent, canDeleteAccount, urls }: Props) {
    const __ = useTrans();
    const form = useForm({ name, email });

    const save = (event: FormEvent) => {
        event.preventDefault();
        // The account keeps its email until the new one is confirmed, so the field shows it again.
        form.patch(urls.update, { preserveScroll: true, onSuccess: (page) => form.setData('email', String(page.props.email)) });
    };

    return (
        <SettingsLayout heading={__('common.profile')} subheading={__('settings.profile.update_your_name_and_email')} srHeading={__('settings.profile.profile_settings')}>
            {managedBy && (
                <Callout variant="secondary" icon="information-circle" className="mt-6" data-test="managed-account-note" text={__('settings.profile.this_account_is_managed_by', { name: managedBy })} />
            )}

            <form onSubmit={save} className="my-6 w-full space-y-6">
                <Input
                    value={form.data.name}
                    onChange={(event) => form.setData('name', event.target.value)}
                    label={__('common.name')}
                    error={form.errors.name}
                    type="text"
                    required
                    autoFocus
                    autoComplete="name"
                />

                <div>
                    <Input
                        value={form.data.email}
                        onChange={(event) => form.setData('email', event.target.value)}
                        label={__('common.email')}
                        error={form.errors.email}
                        type="email"
                        required
                        autoComplete="email"
                    />

                    {pendingEmail && (
                        <Text className="mt-4" data-test="pending-email">
                            {__('settings.profile.your_email_changes_to_once', { email: pendingEmail })}{' '}
                            <TextLink
                                className="cursor-pointer text-sm"
                                href={urls.cancelEmailChange}
                                onClick={(event) => {
                                    event.preventDefault();
                                    router.delete(urls.cancelEmailChange, { preserveScroll: true });
                                }}
                            >
                                {__('settings.profile.cancel_change')}
                            </TextLink>
                        </Text>
                    )}

                    {hasUnverifiedEmail && (
                        <div>
                            <Text className="mt-4">
                                {__('settings.profile.your_email_address_is_unverified')}{' '}
                                <TextLink
                                    className="cursor-pointer text-sm"
                                    href={urls.sendVerification}
                                    onClick={(event) => {
                                        event.preventDefault();
                                        router.post(urls.sendVerification, {}, { preserveScroll: true });
                                    }}
                                >
                                    {__('settings.profile.click_here_to_re_send')}
                                </TextLink>
                            </Text>

                            {verificationLinkSent && <Text className="mt-2 font-medium !text-green-600 dark:!text-green-400">{__('settings.profile.new_verification_link_has_been')}</Text>}
                        </div>
                    )}
                </div>

                <div className="flex items-center gap-4">
                    <div className="flex items-center justify-end">
                        <Button variant="primary" type="submit" className="w-full" loading={form.processing} data-test="update-profile-button">
                            {__('common.save')}
                        </Button>
                    </div>
                </div>
            </form>

            {canDeleteAccount && <DeleteAccount url={urls.destroy} />}
        </SettingsLayout>
    );
}

/** The Delete account section and its confirming dialog (delete-user-form and delete-user-modal). */
function DeleteAccount({ url }: { url: string }) {
    const __ = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({});

    const destroy = (event: FormEvent) => {
        event.preventDefault();
        form.delete(url, { preserveScroll: true, onError: () => setOpen(true) });
    };

    return (
        <section className="mt-10 space-y-6">
            <div className="relative mb-5">
                <Heading>{__('common.delete_account')}</Heading>
                <Subheading>{__('settings.delete_user_form.delete_your_account_and_all')}</Subheading>
            </div>

            <Button variant="danger" onClick={() => setOpen(true)} data-test="delete-user-button">
                {__('common.delete_account')}
            </Button>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-w-lg">
                    <form onSubmit={destroy} className="space-y-6">
                        <div>
                            <DialogTitle render={<Heading size="lg" />}>{__('settings.delete_user_modal.are_you_sure_you_want')}</DialogTitle>
                            <DialogDescription render={<Subheading />}>{__('settings.delete_user_modal.once_your_account_is_deleted')}</DialogDescription>
                        </div>

                        {form.errors && 'user' in form.errors && <FieldError message={(form.errors as Record<string, string>).user} />}

                        <div className="flex justify-end space-x-2 rtl:space-x-reverse">
                            <DialogClose render={<Button variant="filled" />}>{__('common.cancel')}</DialogClose>

                            <Button variant="danger" type="submit" loading={form.processing} data-test="confirm-delete-user-button">
                                {__('common.delete_account')}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </section>
    );
}
