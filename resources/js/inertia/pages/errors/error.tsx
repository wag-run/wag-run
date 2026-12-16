import { Link } from '@inertiajs/react';
import { AppLogoMark } from '@/components/app-logo';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { Text } from '@/components/ui/text';

type Props = {
    code: number;
    title: string;
    message: string;
    label: string;
    retry: string | null;
    dashboard: string | null;
    back: string | null;
    dashboardUrl: string;
};

/**
 * An Inertia visit that failed, as layouts/error.blade.php shows a failed page
 * load. Its text comes in its props (App\Support\ErrorPage), not from the
 * shared translations, which an early error never gets to.
 */
export default function ErrorPage({ title, message, label, retry, dashboard, back, dashboardUrl }: Props) {
    return (
        <>
            <AppLogoMark aria-hidden="true" className="size-32 text-zinc-300 dark:text-zinc-700" />

            <div className="flex max-w-md flex-col items-center gap-2">
                <Text className="font-medium">{label}</Text>
                <Heading size="xl" level={1}>
                    {title}
                </Heading>
                <Text>{message}</Text>
            </div>

            <div className="flex flex-wrap justify-center gap-2">
                {retry && (
                    <Button variant="primary" onClick={() => window.location.reload()}>
                        {retry}
                    </Button>
                )}
                {dashboard && (
                    <Button variant={retry ? 'ghost' : 'primary'} render={<Link href={dashboardUrl} />}>
                        {dashboard}
                    </Button>
                )}
                {back && (
                    <Button variant="ghost" onClick={() => window.history.back()}>
                        {back}
                    </Button>
                )}
            </div>
        </>
    );
}
