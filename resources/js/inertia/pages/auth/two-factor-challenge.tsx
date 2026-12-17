import { useForm, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { AuthHeader } from '@/components/auth-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Otp } from '@/components/ui/otp';
import { Text } from '@/components/ui/text';
import { useTrans } from '@/lib/i18n';
import type { SharedProps } from '@/types';

type Props = {
    urls: { challenge: string };
};

/** The second step of a password sign-in: a code from the authenticator app, or a recovery code. */
export default function TwoFactorChallenge({ urls }: Props) {
    const __ = useTrans();
    const { errors } = usePage<SharedProps>().props;
    const [showRecoveryInput, setShowRecoveryInput] = useState(!!errors.recovery_code);
    const form = useForm({ code: '', recovery_code: '' });
    const otpRef = useRef<HTMLDivElement>(null);
    const recoveryRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (showRecoveryInput) {
            recoveryRef.current?.focus();
        } else {
            otpRef.current?.querySelector('input')?.focus();
        }
    }, [showRecoveryInput]);

    const toggleInput = () => {
        form.setData({ code: '', recovery_code: '' });
        setShowRecoveryInput((shown) => !shown);
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(urls.challenge);
    };

    return (
        <div className="flex flex-col gap-6">
            <div className="relative h-auto w-full">
                {showRecoveryInput ? (
                    <AuthHeader title={__('auth.two_factor_challenge.recovery_code')} description={__('auth.two_factor_challenge.please_confirm_access_to_your')} />
                ) : (
                    <AuthHeader title={__('auth.two_factor_challenge.authentication_code')} description={__('auth.two_factor_challenge.enter_the_authentication_code_provided')} />
                )}

                <form onSubmit={submit}>
                    <div className="space-y-5 text-center">
                        {showRecoveryInput ? (
                            <div>
                                <div className="my-5">
                                    <Input
                                        ref={recoveryRef}
                                        type="text"
                                        name="recovery_code"
                                        required
                                        autoComplete="one-time-code"
                                        value={form.data.recovery_code}
                                        onChange={(event) => form.setData('recovery_code', event.target.value)}
                                    />
                                </div>

                                {form.errors.recovery_code && <Text color="red">{form.errors.recovery_code}</Text>}
                            </div>
                        ) : (
                            <div>
                                <div className="my-5 flex items-center justify-center" ref={otpRef}>
                                    <Otp
                                        name="code"
                                        length={6}
                                        value={form.data.code}
                                        onValueChange={(code: string) => form.setData('code', code)}
                                        label={__('auth.otp_code')}
                                        labelSrOnly
                                        error={form.errors.code}
                                        className="mx-auto"
                                    />
                                </div>
                            </div>
                        )}

                        <Button variant="primary" type="submit" className="w-full" loading={form.processing}>
                            {__('common.continue')}
                        </Button>
                    </div>

                    <div className="mt-5 space-x-0.5 text-center text-sm leading-5">
                        <span className="opacity-50">{__('auth.two_factor_challenge.or_you_can')}</span>{' '}
                        <div className="inline cursor-pointer font-medium underline opacity-80">
                            <span onClick={toggleInput}>
                                {showRecoveryInput ? __('auth.two_factor_challenge.login_using_an_authentication_code') : __('auth.two_factor_challenge.login_using_a_recovery_code')}
                            </span>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    );
}
