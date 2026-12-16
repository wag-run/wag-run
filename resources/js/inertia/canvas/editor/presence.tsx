import type LaravelEcho from 'laravel-echo';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Icon } from '@/components/icon';
import { Avatar } from '@/components/ui/avatar';
import { useTrans } from '@/lib/i18n';

export type Person = { id: string; name: string; initials: string; view_only: boolean };

type Options = {
    workflowId: string;
    me: string | null;
    /** Whether the person has a node's settings open, so a newcomer hears which. */
    hasSelection: () => boolean;
    /** Tell the newcomer which node's settings are open. */
    announceFocus: () => void;
    /** The draft revision the editor shows. */
    revision: () => number;
    /** Catch up with a draft someone else saved. */
    sync: () => void;
};

/**
 * Joins the workflow's presence channel while the editor is open, as
 * wagPresence did: who else has it open, which node's settings each of
 * them has open, and, when someone else saves the draft, catching up once
 * the person stops dragging or typing.
 */
export function usePresence({ workflowId, me, hasSelection, announceFocus, revision, sync }: Options) {
    const [people, setPeople] = useState<Person[]>([]);
    const [focus, setFocus] = useState<Record<string, string | null>>({});
    const callbacks = useRef({ hasSelection, announceFocus, revision, sync });

    callbacks.current = { hasSelection, announceFocus, revision, sync };

    useEffect(() => {
        const echo = window.Echo as unknown as LaravelEcho<'reverb'> | undefined;

        if (!echo) {
            return;
        }

        const channel = `workflows.${workflowId}`;
        let members: Person[] = [];
        let pointerDown = false;
        let syncTimer: ReturnType<typeof setTimeout> | undefined;

        const show = (next: Person[]) => {
            members = next;
            const others = new Map(next.filter((person) => String(person.id) !== String(me)).map((person) => [String(person.id), person]));

            setPeople([...others.values()].sort((a, b) => Number(a.view_only) - Number(b.view_only) || a.name.localeCompare(b.name)));
            setFocus((current) => Object.fromEntries(Object.entries(current).filter(([id]) => others.has(id))));
        };

        const busy = () => pointerDown || document.activeElement?.closest?.('input, textarea, select, [contenteditable]:not([contenteditable="false"])') != null;

        const syncSoon = () => {
            clearTimeout(syncTimer);
            syncTimer = setTimeout(() => (busy() ? syncSoon() : callbacks.current.sync()), 400);
        };

        const onPointerDown = (event: PointerEvent) => {
            pointerDown = (event.target as Element | null)?.closest?.('.react-flow') != null;
        };
        const onPointerUp = () => {
            pointerDown = false;
        };
        const onConnected = () => syncSoon();

        window.addEventListener('pointerdown', onPointerDown, true);
        window.addEventListener('pointerup', onPointerUp, true);
        echo.connector.pusher.connection.bind('connected', onConnected);

        echo.join(channel)
            .here((here: Person[]) => show(here))
            .joining((member: Person) => {
                show([...members, member]);

                if (callbacks.current.hasSelection()) {
                    callbacks.current.announceFocus();
                }
            })
            .leaving((member: Person) => show(members.filter((other) => other.id !== member.id)))
            .listen('.draft.changed', (event: { revision: number }) => event.revision > callbacks.current.revision() && syncSoon())
            .listen('.focus.changed', (event: { user: string; node: string | null }) => {
                if (String(event.user) !== String(me)) {
                    setFocus((current) => ({ ...current, [String(event.user)]: event.node }));
                }
            });

        return () => {
            clearTimeout(syncTimer);
            window.removeEventListener('pointerdown', onPointerDown, true);
            window.removeEventListener('pointerup', onPointerUp, true);
            echo.connector.pusher.connection.unbind('connected', onConnected);
            echo.leave(channel);
            setPeople([]);
        };
    }, [workflowId, me]);

    const editorsOn = useCallback((nodeId: string) => people.filter((person) => focus[String(person.id)] === nodeId), [people, focus]);

    return { people, editorsOn };
}

/** The faces of the others who have the workflow open, four at most and a count of the rest. */
export function PresenceAvatars({ people }: { people: Person[] }) {
    const __ = useTrans();

    if (people.length === 0) {
        return null;
    }

    return (
        <div className="flex items-center -space-x-1.5" data-test="presence">
            {people.slice(0, 4).map((person) => (
                <Avatar
                    key={person.id}
                    size="xs"
                    circle
                    initials={person.initials}
                    className="ring-2 ring-white dark:ring-zinc-900"
                    title={person.view_only ? __('workflows.edit.name_view_only', { name: person.name }) : person.name}
                    data-view-only={person.view_only ? 'true' : 'false'}
                    badge={person.view_only ? <Icon name="eye" variant="micro" className="size-2.5 text-white" /> : undefined}
                    badgeCircle
                    badgeColor="zinc"
                    badgePosition="bottom right"
                    badgeVariant="outline"
                />
            ))}
            {people.length > 4 && (
                <Avatar size="xs" circle initials={`+${people.length - 4}`} className="ring-2 ring-white dark:ring-zinc-900" title={people.slice(4).map((person) => person.name).join(', ')} />
            )}
        </div>
    );
}
