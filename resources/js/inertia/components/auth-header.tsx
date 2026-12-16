import { Heading, Subheading } from '@/components/ui/heading';

/** The title and description at the top of the auth card (components/auth-header.blade.php). */
export function AuthHeader({ title, description }: { title: string; description: string }) {
    return (
        <div className="flex w-full flex-col text-center">
            <Heading size="xl" level={1}>
                {title}
            </Heading>
            <Subheading>{description}</Subheading>
        </div>
    );
}

/** A status message from the server, such as "We've emailed a reset link" (components/auth-session-status.blade.php). */
export function AuthSessionStatus({ status, className }: { status?: string | null; className?: string }) {
    if (!status) {
        return null;
    }

    return <div className={`text-sm font-medium text-green-600 ${className ?? ''}`}>{status}</div>;
}
