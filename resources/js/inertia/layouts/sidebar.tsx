import { Link, router, usePage } from '@inertiajs/react';
import {
    ArrowRightEndOnRectangleIcon,
    ArrowRightIcon,
    ArrowRightStartOnRectangleIcon,
    BuildingOfficeIcon,
    CheckIcon,
    CircleStackIcon,
    ClipboardDocumentListIcon,
    Cog6ToothIcon,
    CogIcon,
    HomeIcon,
    InboxIcon,
    KeyIcon,
    LockClosedIcon,
    PlayCircleIcon,
    ShareIcon,
    SquaresPlusIcon,
    UsersIcon,
} from '@heroicons/react/24/outline';
import { ChevronDownIcon } from '@heroicons/react/16/solid';
import { createContext, useCallback, useContext, useEffect, useRef, useState, type ComponentType, type ReactNode, type SVGProps } from 'react';
import { AppLogoMark, AppLogoWordmark } from '@/components/app-logo';
import { Badge } from '@/components/ui/badge';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { SharedProps, Sidebar as SidebarProps } from '@/types';

/*
 * The app's sidebar, as Flux's sidebar drew it (flux:sidebar sticky collapsible):
 *
 * - On desktop (lg and up) it sits beside the page. The handle on its edge
 *   resizes it (200–360px) and collapses it to a 56px rail of icons. Both are
 *   remembered: the width under wag.sidebar-width (applied before paint by
 *   resources/views/app.blade.php), the collapse under Flux's own key.
 * - Below lg it's a drawer, opened from the header's menu button.
 *
 * It keeps Flux's data attributes (data-flux-sidebar-collapsed-desktop and the
 * rest) so the in-data-flux-sidebar-* class variants below work as they did.
 */

const collapsedKey = 'flux-sidebar-collapsed-desktop';
const widthKey = 'wag.sidebar-width';
const breakpoint = 1024;
const defaultWidth = 256;
const minWidth = 200;
const maxWidth = 360;
const snapWidth = 180;
const keyStep = 16;

type SidebarState = {
    desktop: boolean;
    collapsedDesktop: boolean;
    collapsedMobile: boolean;
    setCollapsedDesktop: (collapsed: boolean) => void;
    setCollapsedMobile: (collapsed: boolean) => void;
};

const SidebarContext = createContext<SidebarState | null>(null);

function useSidebar(): SidebarState {
    const state = useContext(SidebarContext);

    if (!state) {
        throw new Error('useSidebar() must be used inside <SidebarProvider>.');
    }

    return state;
}

function readCollapsed(): boolean {
    try {
        return JSON.parse(window.localStorage.getItem(collapsedKey) ?? 'false') === true;
    } catch {
        return false;
    }
}

export function SidebarProvider({ children }: { children: ReactNode }) {
    const [desktop, setDesktop] = useState(() => window.innerWidth >= breakpoint);
    const [collapsedDesktop, setCollapsedDesktopState] = useState(readCollapsed);
    const [collapsedMobile, setCollapsedMobile] = useState(true);

    useEffect(() => {
        const media = window.matchMedia(`(min-width: ${breakpoint}px)`);
        const change = () => setDesktop(media.matches);

        media.addEventListener('change', change);

        return () => media.removeEventListener('change', change);
    }, []);

    // The drawer closes when the person goes to another page.
    useEffect(() => router.on('navigate', () => setCollapsedMobile(true)), []);

    const setCollapsedDesktop = useCallback((collapsed: boolean) => {
        setCollapsedDesktopState(collapsed);

        try {
            window.localStorage.setItem(collapsedKey, JSON.stringify(collapsed));
        } catch {
            // Storage can be refused; the sidebar then forgets on reload.
        }
    }, []);

    return (
        <SidebarContext.Provider value={{ desktop, collapsedDesktop, collapsedMobile, setCollapsedDesktop, setCollapsedMobile }}>{children}</SidebarContext.Provider>
    );
}

/** The sidebar's data attributes, as Flux's ui-sidebar set them. */
function stateAttributes(state: SidebarState, active: boolean): Record<string, string | undefined> {
    return {
        'data-flux-sidebar': '',
        'data-flux-sidebar-on-desktop': state.desktop ? '' : undefined,
        'data-flux-sidebar-on-mobile': state.desktop ? undefined : '',
        'data-flux-sidebar-collapsed-desktop': state.desktop && state.collapsedDesktop ? '' : undefined,
        'data-flux-sidebar-collapsed-mobile': !state.desktop && state.collapsedMobile ? '' : undefined,
        'data-flux-sidebar-active': active ? '' : undefined,
    };
}

const pageIcons: Record<string, ComponentType<SVGProps<SVGSVGElement>>> = {
    home: HomeIcon,
    share: ShareIcon,
    'play-circle': PlayCircleIcon,
    'circle-stack': CircleStackIcon,
    'lock-closed': LockClosedIcon,
    key: KeyIcon,
    users: UsersIcon,
    'cog-6-tooth': Cog6ToothIcon,
    'clipboard-document-list': ClipboardDocumentListIcon,
};

export function Sidebar() {
    const state = useSidebar();
    const { sidebar } = usePage<SharedProps>().props;
    const __ = useTrans();
    const ref = useRef<HTMLDivElement>(null);
    const [active, setActive] = useState(false);

    // Flux marks the sidebar active while it's hovered or has keyboard focus,
    // which shows the collapsed rail's brand and collapse button.
    const refreshActive = useCallback(() => {
        const element = ref.current;

        setActive(!!element && (element.matches(':hover') || !!element.querySelector(':focus-visible') || !!element.querySelector('[data-popup-open]')));
    }, []);

    const inert = !state.desktop && state.collapsedMobile;

    return (
        <>
            <div
                className={cn('fixed inset-0 z-20 hidden bg-black/10', !state.desktop && !state.collapsedMobile && 'block')}
                onClick={() => state.setCollapsedMobile(true)}
                data-flux-sidebar-backdrop=""
                aria-hidden="true"
            />
            <div
                ref={ref}
                {...stateAttributes(state, active)}
                inert={inert || undefined}
                onMouseEnter={refreshActive}
                onMouseLeave={refreshActive}
                onFocus={refreshActive}
                onBlur={() => queueMicrotask(refreshActive)}
                className={cn(
                    'z-1 flex flex-col gap-4 p-4 [grid-area:sidebar] [:where(&)]:w-64',
                    'data-flux-sidebar-collapsed-desktop:w-14 data-flux-sidebar-collapsed-desktop:px-2',
                    'sticky top-0 max-h-dvh overflow-y-auto overscroll-contain',
                    'transition-transform data-flux-sidebar-on-mobile:data-flux-sidebar-collapsed-mobile:-translate-x-full data-flux-sidebar-on-mobile:data-flux-sidebar-collapsed-mobile:rtl:translate-x-full',
                    'z-20! data-flux-sidebar-on-mobile:fixed! data-flux-sidebar-on-mobile:start-0! data-flux-sidebar-on-mobile:top-0! data-flux-sidebar-on-mobile:max-h-dvh! data-flux-sidebar-on-mobile:min-h-dvh!',
                    'wag-noise border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900',
                    'lg:not-data-flux-sidebar-collapsed-desktop:w-[var(--wag-sidebar-width,16rem)]',
                )}
                data-test="sidebar"
            >
                <div className="flex min-h-10 items-center justify-between gap-2" data-flux-sidebar-header="">
                    <Link
                        href={usePage<SharedProps>().props.urls.dashboard}
                        aria-label={usePage<SharedProps>().props.appName}
                        className={cn(
                            'flex h-10 min-w-0 items-center px-2 in-data-flux-sidebar-collapsed-desktop:w-10 in-data-flux-sidebar-collapsed-desktop:justify-center in-data-flux-sidebar-collapsed-desktop:px-0',
                            'not-in-data-flux-sidebar-collapsed-desktop:ps-3',
                        )}
                        data-flux-sidebar-brand=""
                    >
                        <div className="flex h-8 min-w-6 shrink-0 items-center justify-center overflow-hidden rounded-sm text-black dark:text-white">
                            <AppLogoWordmark className="h-8 w-auto in-data-flux-sidebar-collapsed-desktop:hidden" />
                            <AppLogoMark className="hidden size-6 in-data-flux-sidebar-collapsed-desktop:block" />
                        </div>
                    </Link>
                    <CollapseButton />
                </div>

                {sidebar?.switcher && <WorkspaceSwitcher sidebar={sidebar} />}

                <nav className="flex min-h-auto flex-col overflow-visible" data-flux-sidebar-nav="">
                    {sidebar?.workspace && (
                        <>
                            <div className="px-3 py-2 text-sm leading-none font-medium text-zinc-400 in-data-flux-sidebar-collapsed-desktop:hidden">{__('common.workspace')}</div>
                            {sidebar.pages.map((page) => (
                                <SidebarItem key={page.name} href={page.url} icon={pageIcons[page.icon]} current={page.current}>
                                    {page.label}
                                </SidebarItem>
                            ))}
                        </>
                    )}
                </nav>

                <div className="flex-1" data-flux-spacer="" />

                <div className="hidden lg:flex lg:flex-col">
                    <UserMenu />
                </div>
            </div>
            <ResizeHandle />
        </>
    );
}

/** The close button inside the drawer on small screens (flux:sidebar.collapse class="lg:hidden"). */
function CollapseButton() {
    const state = useSidebar();
    const __ = useTrans();

    return (
        <div className="flex h-8 w-10 shrink-0 items-center justify-center lg:hidden" data-flux-sidebar-collapse="">
            <button
                type="button"
                onClick={() => state.setCollapsedMobile(true)}
                aria-label={__('navigation.toggle_sidebar')}
                className="relative inline-flex size-10 items-center justify-center gap-2 rounded-lg bg-transparent text-sm font-medium whitespace-nowrap text-zinc-500 hover:bg-zinc-800/5 hover:text-zinc-800 rtl:rotate-180 dark:text-zinc-400 dark:hover:bg-white/15 dark:hover:text-white"
            >
                <svg className="text-zinc-500 dark:text-zinc-400" width="20" height="20" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                    <path
                        d="M7.5 3.75V16.25M3.4375 16.25H16.5625C17.08 16.25 17.5 15.83 17.5 15.3125V4.6875C17.5 4.17 17.08 3.75 16.5625 3.75H3.4375C2.92 3.75 2.5 4.17 2.5 4.6875V15.3125C2.5 15.83 2.92 16.25 3.4375 16.25Z"
                        stroke="currentColor"
                        strokeWidth="1.25"
                        strokeLinecap="round"
                        strokeLinejoin="round"
                    />
                </svg>
            </button>
        </div>
    );
}

/** flux:sidebar.item: a page link, with a tooltip on the collapsed rail. */
function SidebarItem({ href, icon: Icon, current, children }: { href: string; icon?: ComponentType<SVGProps<SVGSVGElement>>; current: boolean; children: string }) {
    const { desktop, collapsedDesktop } = useSidebar();

    const link = (
        <Link
            href={href}
            data-current={current ? '' : undefined}
            aria-current={current ? 'page' : undefined}
            data-flux-sidebar-item=""
            className={cn(
                'relative my-px flex h-8 w-full items-center gap-3 rounded-lg px-3 py-0 text-start in-data-flux-sidebar-on-mobile:h-10',
                'in-data-flux-sidebar-collapsed-desktop:w-10 in-data-flux-sidebar-collapsed-desktop:justify-center',
                'text-zinc-500 dark:text-white/80',
                'data-current:text-(--color-accent-content) hover:data-current:text-(--color-accent-content)',
                'data-current:border data-current:border-zinc-200 data-current:bg-white dark:data-current:border-transparent dark:data-current:bg-white/[7%]',
                'hover:bg-zinc-800/5 hover:text-zinc-800 dark:hover:bg-white/[7%] dark:hover:text-white',
                'border border-transparent',
            )}
        >
            {Icon && (
                <div className="relative">
                    <Icon className="size-4 [[data-flux-sidebar-item]:hover_&]:text-current!" aria-hidden="true" data-slot="icon" />
                </div>
            )}
            <div className="flex-1 truncate text-sm font-medium in-data-flux-sidebar-collapsed-desktop:hidden" data-content="">
                {children}
            </div>
        </Link>
    );

    if (!(desktop && collapsedDesktop)) {
        return link;
    }

    return (
        <Tooltip>
            <TooltipTrigger render={link} />
            <TooltipContent side="right">{children}</TooltipContent>
        </Tooltip>
    );
}

/** The workspace switcher at the top of the sidebar. */
function WorkspaceSwitcher({ sidebar }: { sidebar: SidebarProps }) {
    const __ = useTrans();
    const switcher = sidebar.switcher!;
    const workspace = sidebar.workspace;
    const label = workspace?.name ?? __('navigation.choose_a_workspace');

    const workspaceItem = (item: { id: string; name: string; url: string; current: boolean }) => (
        <DropdownMenuItem key={item.id} render={<Link href={item.url} />}>
            {item.current ? <CheckIcon aria-hidden="true" /> : <span className="size-5" aria-hidden="true" />}
            {item.name}
        </DropdownMenuItem>
    );

    const post = (url: string, data: Record<string, string> = {}) => router.post(url, data);

    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                aria-label={label}
                data-test="workspace-switcher"
                className={cn(
                    'relative inline-flex h-10 w-full items-center justify-between gap-2 truncate rounded-lg bg-transparent px-4 text-sm font-medium whitespace-nowrap text-zinc-500 hover:bg-zinc-800/5 hover:text-zinc-800 dark:text-zinc-400 dark:hover:bg-white/15 dark:hover:text-white',
                    'not-in-data-flux-sidebar-collapsed-desktop:ps-3 in-data-flux-sidebar-collapsed-desktop:w-10 in-data-flux-sidebar-collapsed-desktop:justify-center in-data-flux-sidebar-collapsed-desktop:px-0',
                )}
            >
                <span className="truncate in-data-flux-sidebar-collapsed-desktop:hidden">{label}</span>
                {workspace && (
                    <span
                        className="hidden size-6 items-center justify-center rounded-md bg-zinc-200 text-xs font-semibold text-zinc-800 in-data-flux-sidebar-collapsed-desktop:flex dark:bg-zinc-700 dark:text-white"
                        aria-hidden="true"
                        data-test="workspace-initials"
                    >
                        {workspace.initials}
                    </span>
                )}
                <ChevronUpDownMicro className={cn('size-4 shrink-0', workspace && 'in-data-flux-sidebar-collapsed-desktop:hidden')} />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" side="bottom">
                {switcher.grouped ? (
                    <>
                        {switcher.organizations.map((organization, index) => (
                            <DropdownMenuGroup key={organization.id}>
                                {index > 0 && <DropdownMenuSeparator />}
                                <DropdownMenuLabel data-test={`switcher-organization-${organization.id}`}>{organization.name}</DropdownMenuLabel>
                                {organization.workspaces.map(workspaceItem)}
                                {organization.workspaces.length === 0 &&
                                    (organization.current ? (
                                        <DropdownMenuItem disabled>
                                            <CheckIcon aria-hidden="true" />
                                            {__('navigation.no_workspaces_yet')}
                                        </DropdownMenuItem>
                                    ) : (
                                        <DropdownMenuItem onClick={() => post(organization.switchUrl)} data-test={`switch-organization-${organization.id}`}>
                                            <ArrowRightIcon aria-hidden="true" />
                                            {__('navigation.switch_to_name', { name: organization.name })}
                                        </DropdownMenuItem>
                                    ))}
                                {organization.isAdmin && (
                                    <DropdownMenuItem
                                        className="text-zinc-500 dark:text-zinc-400"
                                        data-test={`manage-workspaces-${organization.id}`}
                                        {...(organization.current
                                            ? { render: <Link href={organization.manageUrl} /> }
                                            : { onClick: () => post(organization.switchUrl, { to: 'workspaces' }) })}
                                    >
                                        <SquaresPlusIcon aria-hidden="true" />
                                        {__('navigation.manage_workspaces')}
                                    </DropdownMenuItem>
                                )}
                            </DropdownMenuGroup>
                        ))}
                        {switcher.otherAccounts.map((other) => (
                            <DropdownMenuGroup key={other.id}>
                                <DropdownMenuSeparator />
                                <DropdownMenuLabel data-test={`switcher-other-account-${other.id}`}>{other.name}</DropdownMenuLabel>
                                <DropdownMenuItem onClick={() => post(other.signInUrl)} data-test={`sign-in-to-${other.id}`}>
                                    <ArrowRightEndOnRectangleIcon aria-hidden="true" />
                                    {__('navigation.sign_in_to_name', { name: other.name })}
                                </DropdownMenuItem>
                            </DropdownMenuGroup>
                        ))}
                    </>
                ) : (
                    <>
                        <DropdownMenuGroup>
                            <DropdownMenuLabel>{__('common.workspaces')}</DropdownMenuLabel>
                            {switcher.workspaces.map(workspaceItem)}
                        </DropdownMenuGroup>
                        {switcher.manageUrl && (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem render={<Link href={switcher.manageUrl} />}>
                                    <SquaresPlusIcon aria-hidden="true" />
                                    {__('navigation.manage_workspaces')}
                                </DropdownMenuItem>
                            </>
                        )}
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** The app's own chevrons-up-down icon (resources/views/flux/icon/chevrons-up-down.blade.php), micro size. */
function ChevronUpDownMicro({ className }: { className?: string }) {
    return (
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className={className} aria-hidden="true" data-slot="icon">
            <path d="m7 15 5 5 5-5" />
            <path d="m7 9 5-5 5 5" />
        </svg>
    );
}

/** flux:avatar size="sm"/default with initials and the red unread dot. */
function ProfileAvatar({ initials, size = 'sm', badge = false }: { initials: string; size?: 'sm' | 'md'; badge?: boolean }) {
    return (
        <div
            className={cn(
                'relative isolate flex flex-none items-center justify-center rounded-[var(--avatar-radius)] font-medium',
                'bg-zinc-200 text-zinc-800 dark:bg-zinc-600 dark:text-white',
                'after:absolute after:inset-0 after:inset-ring-[1px] after:inset-ring-black/7 dark:after:inset-ring-white/10',
                size === 'sm' ? 'size-8 text-sm [--avatar-radius:var(--radius-md)] after:rounded-md' : 'size-10 text-sm [--avatar-radius:var(--radius-lg)] after:rounded-lg',
            )}
            data-flux-avatar=""
        >
            <span className="select-none">{initials}</span>
            {badge && (
                <div
                    className={cn(
                        'absolute top-0 right-0 z-10 flex items-center justify-center overflow-hidden rounded-full bg-red-500 text-[.625rem] font-medium text-zinc-800 tabular-nums ring-[2px] ring-white dark:bg-red-400 dark:text-white dark:ring-zinc-900',
                        size === 'sm' ? 'h-2 min-w-2' : 'h-3 min-w-3',
                    )}
                    aria-hidden="true"
                />
            )}
        </div>
    );
}

/** The account menu: in the sidebar on desktop, in the header on small screens (mobile). */
export function UserMenu({ mobile = false }: { mobile?: boolean }) {
    const { auth, inboxUnread, urls } = usePage<SharedProps>().props;
    const __ = useTrans();
    const user = auth.user!;
    const unread = inboxUnread;
    const label = unread ? __.choice('navigation.account_menu_unread', unread, { count: unread }) : undefined;

    return (
        <DropdownMenu>
            {mobile ? (
                <DropdownMenuTrigger aria-label={label} data-test="mobile-user-menu-button" className="group flex items-center rounded-lg p-1 hover:bg-zinc-800/5 dark:hover:bg-white/15" data-flux-profile="">
                    <div className="shrink-0">
                        <ProfileAvatar initials={user.initials} badge={unread > 0} />
                    </div>
                    <div className="ms-auto flex size-8 shrink-0 items-center justify-center">
                        <ChevronDownIcon className="size-4 text-zinc-400 group-hover:text-zinc-800 dark:text-white/80 dark:group-hover:text-white" aria-hidden="true" />
                    </div>
                </DropdownMenuTrigger>
            ) : (
                <DropdownMenuTrigger
                    aria-label={label}
                    data-test="sidebar-menu-button"
                    className="group flex w-full items-center rounded-lg p-1 not-in-data-flux-sidebar-collapsed-desktop:ps-3 hover:bg-zinc-800/5 data-popup-open:bg-zinc-800/5 dark:hover:bg-white/10 dark:data-popup-open:bg-white/10"
                    data-flux-sidebar-profile=""
                >
                    <div className="shrink-0">
                        <ProfileAvatar initials={user.initials} badge={unread > 0} />
                    </div>
                    <span className="mx-2 truncate text-sm font-medium text-zinc-500 group-hover:text-zinc-800 group-data-popup-open:text-zinc-800 in-data-flux-sidebar-collapsed-desktop:hidden dark:text-white/80 dark:group-hover:text-white dark:group-data-popup-open:text-white">
                        {user.name}
                    </span>
                    <div className="ms-auto flex size-8 shrink-0 items-center justify-center in-data-flux-sidebar-collapsed-desktop:hidden">
                        <ChevronUpDownMicro className="size-4 text-zinc-400 group-hover:text-zinc-800 group-data-popup-open:text-zinc-800 dark:text-white/80 dark:group-hover:text-white dark:group-data-popup-open:text-white" />
                    </div>
                </DropdownMenuTrigger>
            )}
            <DropdownMenuContent align={mobile ? 'end' : 'start'} side={mobile ? 'top' : 'bottom'}>
                <div className="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                    <ProfileAvatar initials={user.initials} size="md" />
                    <div className="grid flex-1 text-start text-sm leading-tight">
                        <div className="truncate text-sm font-medium text-zinc-800 dark:text-white">{user.name}</div>
                        <div className="truncate text-sm text-zinc-500 dark:text-white/70">{user.email}</div>
                    </div>
                </div>
                <DropdownMenuSeparator />
                <DropdownMenuGroup>
                    <DropdownMenuItem render={<Link href={urls.inbox!} />} data-test="inbox-link">
                        <InboxIcon aria-hidden="true" />
                        {__('common.inbox')}
                        {unread > 0 && (
                            <Badge size="sm" variant="red" className="ms-auto" data-test="inbox-count">
                                {unread > 99 ? '99+' : unread}
                            </Badge>
                        )}
                    </DropdownMenuItem>
                    <DropdownMenuItem render={<Link href={urls.preferences!} />}>
                        <CogIcon aria-hidden="true" />
                        {__('navigation.preferences')}
                    </DropdownMenuItem>
                    {user.isOrgAdmin && (
                        <DropdownMenuItem render={<Link href={urls.orgSettings!} />} data-test="org-settings-menu-item">
                            <BuildingOfficeIcon aria-hidden="true" />
                            {__('navigation.org_settings')}
                        </DropdownMenuItem>
                    )}
                    <DropdownMenuItem onClick={() => router.post(urls.logout!)} data-test="logout-button">
                        <ArrowRightStartOnRectangleIcon aria-hidden="true" />
                        {__('common.log_out')}
                    </DropdownMenuItem>
                </DropdownMenuGroup>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** The menu button in the header on small screens (flux:sidebar.toggle). */
export function SidebarToggle() {
    const state = useSidebar();
    const __ = useTrans();

    return (
        <button
            type="button"
            onClick={() => state.setCollapsedMobile(!state.collapsedMobile)}
            aria-label={__('navigation.toggle_sidebar')}
            className="relative -ms-2.5 inline-flex size-10 shrink-0 items-center justify-center rounded-lg bg-transparent text-zinc-500 hover:bg-zinc-800/5 hover:text-zinc-800 lg:hidden dark:text-zinc-400 dark:hover:bg-white/15 dark:hover:text-white"
            data-flux-sidebar-toggle=""
        >
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth="1.5" stroke="currentColor" className="size-5" aria-hidden="true" data-slot="icon">
                <path strokeLinecap="round" strokeLinejoin="round" d="M3.75 9h16.5m-16.5 6.75h16.5" />
            </svg>
        </button>
    );
}

/**
 * The handle on the desktop sidebar's edge: drag to resize (snapping shut
 * under 180px), double-click or Enter to collapse or expand, arrow keys to
 * resize. Ported from wagSidebarResize in resources/js/app.js.
 */
function ResizeHandle() {
    const state = useSidebar();
    const __ = useTrans();
    const [width, setWidth] = useState(() => {
        try {
            const saved = Number(window.localStorage.getItem(widthKey));

            return saved ? clamp(saved) : defaultWidth;
        } catch {
            return defaultWidth;
        }
    });
    const [dragging, setDragging] = useState(false);
    const drag = useRef<{ x: number; from: number; width: number; direction: number; moved: boolean } | null>(null);

    const apply = (value: number) => document.documentElement.style.setProperty('--wag-sidebar-width', `${value}px`);
    const save = (value: number) => {
        try {
            window.localStorage.setItem(widthKey, String(value));
        } catch {
            // Storage can be refused; the width then lasts for this page only.
        }
    };
    const sidebar = () => document.querySelector<HTMLElement>('[data-flux-sidebar][data-test="sidebar"]');
    const direction = () => (getComputedStyle(sidebar() ?? document.body).direction === 'rtl' ? -1 : 1);

    return (
        <div
            role="separator"
            aria-orientation="vertical"
            tabIndex={0}
            aria-label={__('navigation.resize_sidebar')}
            aria-valuenow={width}
            aria-valuemin={minWidth}
            aria-valuemax={maxWidth}
            data-dragging={dragging}
            data-test="sidebar-resize-handle"
            className={cn(
                'wag-sidebar-handle group/resize fixed inset-y-0 z-30 hidden w-3 cursor-col-resize touch-none focus:outline-hidden lg:block',
                state.collapsedDesktop && 'wag-sidebar-handle-collapsed',
            )}
            onPointerDown={(event) => {
                if (event.button !== 0) {
                    return;
                }

                event.preventDefault();
                event.currentTarget.setPointerCapture(event.pointerId);
                drag.current = { x: event.clientX, from: sidebar()?.getBoundingClientRect().width ?? width, width, direction: direction(), moved: false };
            }}
            onPointerMove={(event) => {
                const current = drag.current;

                if (!current) {
                    return;
                }

                const distance = (event.clientX - current.x) * current.direction;

                if (!current.moved && Math.abs(distance) < 3) {
                    return;
                }

                if (!current.moved) {
                    current.moved = true;
                    setDragging(true);
                    document.body.classList.add('wag-sidebar-resizing');
                }

                const next = current.from + distance;

                if (next < snapWidth) {
                    state.setCollapsedDesktop(true);

                    return;
                }

                state.setCollapsedDesktop(false);
                setWidth(clamp(next));
                apply(clamp(next));
            }}
            onPointerUp={end}
            onPointerCancel={end}
            onDoubleClick={() => state.setCollapsedDesktop(!state.collapsedDesktop)}
            onKeyDown={(event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    state.setCollapsedDesktop(!state.collapsedDesktop);

                    return;
                }

                const step = { ArrowLeft: -keyStep, ArrowRight: keyStep }[event.key];

                if (!step) {
                    return;
                }

                event.preventDefault();

                const grow = step * direction() > 0;

                if (state.collapsedDesktop) {
                    if (grow) {
                        state.setCollapsedDesktop(false);
                    }

                    return;
                }

                if (!grow && width <= minWidth) {
                    state.setCollapsedDesktop(true);

                    return;
                }

                const next = clamp(width + step * direction());

                setWidth(next);
                apply(next);
                save(next);
            }}
        >
            <div className="absolute inset-y-0 start-1/2 w-0.5 -translate-x-1/2 transition-colors group-hover/resize:bg-zinc-400 group-focus-visible/resize:bg-zinc-400 group-data-[dragging=true]/resize:bg-zinc-400 dark:group-hover/resize:bg-zinc-500 dark:group-focus-visible/resize:bg-zinc-500 dark:group-data-[dragging=true]/resize:bg-zinc-500" />
            <Tooltip>
                <TooltipTrigger
                    render={
                        <div className="absolute start-1/2 top-1/2 h-10 w-2 -translate-1/2 rounded-full border border-zinc-400 bg-white opacity-0 transition-opacity group-hover/resize:opacity-100 group-focus-visible/resize:opacity-100 group-data-[dragging=true]/resize:opacity-100 dark:border-zinc-500 dark:bg-zinc-800" />
                    }
                />
                {!dragging && <TooltipContent side="right">{__('navigation.double_click_to_toggle_sidebar')}</TooltipContent>}
            </Tooltip>
        </div>
    );

    function end() {
        const current = drag.current;

        if (current?.moved) {
            if (state.collapsedDesktop) {
                setWidth(current.width);
                apply(current.width);
            } else {
                save(width);
            }
        }

        drag.current = null;
        setDragging(false);
        document.body.classList.remove('wag-sidebar-resizing');
    }
}

function clamp(width: number): number {
    return Math.round(Math.min(maxWidth, Math.max(minWidth, width)));
}
