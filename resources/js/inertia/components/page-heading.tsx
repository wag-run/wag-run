import type { ReactNode } from 'react';
import { Heading, Subheading } from '@/components/ui/heading';
import { Text } from '@/components/ui/text';

export { Heading, Subheading, Text };

/** x-page-heading: the page title, its subheading, and the page's actions. */
export function PageHeading({ heading, subheading, actions }: { heading: string; subheading?: string; actions?: ReactNode }) {
    return (
        <div className="mb-6 flex flex-wrap items-start justify-between gap-4">
            <div>
                <Heading size="xl" level={1}>{heading}</Heading>
                {subheading && <Subheading size="lg">{subheading}</Subheading>}
            </div>
            {actions && <div className="flex items-center gap-2">{actions}</div>}
        </div>
    );
}
