import type { ReactNode } from 'react';
import { cn as cx } from '@/lib/utils';

/** flux:heading */
export function Heading({ size = 'base', level, className, children }: { size?: 'base' | 'lg' | 'xl'; level?: 1 | 2 | 3; className?: string; children: ReactNode }) {
    const Tag = level ? (`h${level}` as const) : 'div';
    const sizes = { base: 'text-sm', lg: 'text-base', xl: 'text-2xl' };

    return <Tag className={cx('font-medium text-zinc-800 dark:text-white', sizes[size], className)}>{children}</Tag>;
}

/** flux:subheading */
export function Subheading({ size = 'base', className, children }: { size?: 'base' | 'lg'; className?: string; children: ReactNode }) {
    return <div className={cx(size === 'lg' ? 'text-base' : 'text-sm', 'text-zinc-500 dark:text-white/70', className)}>{children}</div>;
}

/** flux:text */
export function Text({ className, children }: { className?: string; children: ReactNode }) {
    return <div className={cx('text-sm font-normal text-zinc-500 dark:text-white/70', className)}>{children}</div>;
}

/** x-page-heading: the page title, its subheading, and the page's actions. */
export function PageHeading({ heading, subheading, actions }: { heading: string; subheading?: string; actions?: ReactNode }) {
    return (
        <div className="mb-6 flex flex-wrap items-start justify-between gap-4">
            <div>
                <Heading size="xl" level={1} className={subheading ? 'mb-2' : undefined}>{heading}</Heading>
                {subheading && <Subheading size="lg">{subheading}</Subheading>}
            </div>
            {actions && <div className="flex items-center gap-2">{actions}</div>}
        </div>
    );
}
