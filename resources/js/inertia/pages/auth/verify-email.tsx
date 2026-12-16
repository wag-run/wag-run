import { router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Text } from '@/components/ui/text';
import { useTrans } from '@/lib/i18n';

type Props = {
    linkSent: boolean;
    urls: { send: string; logout: string };
};

/** Asks a new account to verify its email, with a button to send the link again. */
export default function VerifyEmail({ linkSent, urls }: Props) {
    const __ = useTrans();
    const [sending, setSending] = useState(false);

    const resend = (event: FormEvent) => {
        event.preventDefault();
        router.post(urls.send, {}, { onStart: () => setSending(true), onFinish: () => setSending(false) });
    };

    const logout = (event: FormEvent) => {
        event.preventDefault();
        router.post(urls.logout);
    };

    return (
        <div className="mt-4 flex flex-col gap-6">
            <Text className="text-center">{__('auth.verify_email.please_verify_your_email_address')}</Text>

            {linkSent && <Text className="text-center font-medium !text-green-600">{__('auth.verify_email.new_verification_link_has_been')}</Text>}

            <div className="flex flex-col items-center justify-between space-y-3">
                <form onSubmit={resend}>
                    <Button type="submit" variant="primary" className="w-full" loading={sending}>
                        {__('auth.verify_email.resend_verification_email')}
                    </Button>
                </form>

                <form onSubmit={logout}>
                    <Button variant="ghost" type="submit" className="cursor-pointer text-sm" data-test="logout-button">
                        {__('common.log_out')}
                    </Button>
                </form>
            </div>
        </div>
    );
}
