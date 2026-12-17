import { router, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Icon } from '@/components/icon';
import { Badge, BadgeClose } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { FieldError } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Text } from '@/components/ui/text';
import { AdminLayout } from '@/layouts/admin-layout';
import { useTrans } from '@/lib/i18n';

type Props = {
    builtIn: { names: string[]; value_patterns: string[] };
    sensitiveKeys: Array<{ name: string; removeUrl: string }>;
    storeUrl: string;
};

export default function AdminMasking({ builtIn, sensitiveKeys, storeUrl }: Props) {
    const __ = useTrans();
    const form = useForm({ newSensitiveKey: '' });

    const add = (event: FormEvent) => {
        event.preventDefault();
        form.post(storeUrl, { preserveScroll: true, onSuccess: () => form.reset() });
    };

    return (
        <AdminLayout heading={__('admin.masking.title')} subheading={__('admin.masking.subheading')}>
            <div className="max-w-2xl space-y-8" data-test="masked-values">
                <Collapsible className="rounded-lg border border-zinc-200 dark:border-zinc-700" data-test="built-in-rules">
                    <CollapsibleTrigger className="group flex w-full cursor-pointer items-center gap-2 px-4 py-3 text-start">
                        <Icon name="lock-closed" variant="micro" className="shrink-0 text-zinc-500 dark:text-zinc-400" />
                        <span className="min-w-0 flex-1">
                            <Heading className="inline">{__('admin.masking.built_in')}</Heading>
                            <Text inline className="block text-xs">{__('admin.masking.built_in_summary')}</Text>
                        </span>
                        <Icon name="chevron-down" variant="micro" className="shrink-0 text-zinc-500 transition-transform group-data-panel-open:rotate-180 dark:text-zinc-400" />
                    </CollapsibleTrigger>

                    <CollapsibleContent className="space-y-3 border-t border-zinc-200 p-4 dark:border-zinc-700">
                        {(['names', 'value_patterns'] as const).map((group) => (
                            <div key={group} className="flex flex-col gap-3 rounded-md bg-zinc-50 p-3 dark:bg-zinc-900" data-test={`built-in-${group}`}>
                                <div>
                                    <Heading>{__(`admin.masking.${group}`)}</Heading>
                                    <Text className="text-xs">{__(`admin.masking.${group}_help`)}</Text>
                                </div>
                                <div className="flex flex-wrap gap-1.5">
                                    {builtIn[group].map((chip) => (
                                        <Badge key={chip} size="sm" className="font-mono">
                                            {chip}
                                        </Badge>
                                    ))}
                                </div>
                            </div>
                        ))}
                    </CollapsibleContent>
                </Collapsible>

                <div className="space-y-3">
                    <div>
                        <Heading>{__('admin.masking.your_organizations_names')}</Heading>
                        <Text className="text-xs">{__('admin.masking.your_organizations_names_help')}</Text>
                    </div>
                    <div className="flex flex-wrap gap-1.5" data-test="organization-names">
                        {sensitiveKeys.length ? (
                            sensitiveKeys.map((key, index) => (
                                <Badge key={`sensitive-key-${index}-${key.name}`} size="sm" className="h-auto max-w-full font-mono">
                                    <span className="min-w-0 text-start break-all whitespace-normal">{key.name}</span>
                                    <BadgeClose onClick={() => router.delete(key.removeUrl, { preserveScroll: true })} aria-label={__('admin.masking.remove_name', { name: key.name })} />
                                </Badge>
                            ))
                        ) : (
                            <Text className="text-xs">{__('admin.masking.no_names_added')}</Text>
                        )}
                    </div>
                    <form onSubmit={add} className="flex max-w-md items-start gap-2">
                        <Input
                            value={form.data.newSensitiveKey}
                            onChange={(event) => form.setData('newSensitiveKey', event.target.value)}
                            className="font-mono"
                            placeholder="X-Tenant-Key"
                            aria-label={__('admin.masking.name_to_mask')}
                            invalid={!! form.errors.newSensitiveKey}
                            data-test="new-sensitive-key"
                        />
                        <Button type="submit" variant="outline" loading={form.processing} data-test="add-sensitive-key">
                            {__('admin.masking.add_name')}
                        </Button>
                    </form>
                    <FieldError message={form.errors.newSensitiveKey} />
                    <Text className="text-xs">{__('admin.masking.matching_ignores_case')}</Text>
                </div>
            </div>
        </AdminLayout>
    );
}
