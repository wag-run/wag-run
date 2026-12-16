import { AuthHeader } from '@/components/auth-header';
import { Button } from '@/components/ui/button';
import { Text } from '@/components/ui/text';
import { useTrans } from '@/lib/i18n';

type Props = {
    clientName: string;
    email: string;
    scopes: string[];
    redirectUri: string | null;
    clientId: string;
    authToken: string;
    csrfToken: string;
    urls: { approve: string; deny: string };
};

/**
 * Passport's consent screen, shown when an app such as an MCP client asks to
 * act for the signed-in person. Its forms post the usual way, not as Inertia
 * visits, because Passport answers with a redirect to the app, on another site.
 */
export default function Authorize({ clientName, email, scopes, redirectUri, clientId, authToken, csrfToken, urls }: Props) {
    const __ = useTrans();

    const hiddenFields = (
        <>
            <input type="hidden" name="_token" value={csrfToken} />
            <input type="hidden" name="state" value="" />
            <input type="hidden" name="client_id" value={clientId} />
            <input type="hidden" name="auth_token" value={authToken} />
        </>
    );

    return (
        <div className="flex flex-col gap-6">
            <AuthHeader title={__('api.authorize.title', { app: clientName })} description={__('api.authorize.signed_in_as', { email })} />

            <div className="space-y-2">
                <Text>{__('api.authorize.it_will_be_able_to')}</Text>
                <ul className="list-disc space-y-1 ps-5 text-sm text-zinc-600 dark:text-zinc-300">
                    {scopes.length > 0 ? scopes.map((scope) => <li key={scope}>{scope}</li>) : <li>{__('api.scopes.mcp_use')}</li>}
                </ul>
            </div>

            {redirectUri && <Text className="text-xs break-all">{__('api.authorize.you_will_be_sent_to', { uri: redirectUri })}</Text>}

            <div className="flex gap-3">
                <form method="POST" action={urls.deny} className="flex-1">
                    <input type="hidden" name="_method" value="DELETE" />
                    {hiddenFields}
                    <Button type="submit" variant="outline" className="w-full">
                        {__('common.cancel')}
                    </Button>
                </form>

                <form method="POST" action={urls.approve} className="flex-1">
                    {hiddenFields}
                    <Button type="submit" variant="primary" className="w-full" data-test="authorize-app">
                        {__('api.authorize.authorize')}
                    </Button>
                </form>
            </div>
        </div>
    );
}
