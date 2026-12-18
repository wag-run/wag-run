/**
 * The props every page gets from App\Http\Middleware\HandleInertiaRequests.
 * A page's own props extend these: usePage<SharedProps & { workflow: … }>().
 */
export type SharedProps = {
    appName: string;
    locale: string;
    title?: string | null;
    auth: { user: AuthUser | null };
    sidebar: Sidebar | null;
    /** The app-wide links. Pages get the rest of their URLs as props from their controller. */
    /** The app's own links (sidebar, user menu, logos). Not "urls", which pages use for their own. */
    appUrls: { home: string; dashboard: string; inbox?: string; preferences?: string; orgSettings?: string; logout?: string };
    /** Account menu items a package adds, after Org settings. */
    userMenuItems: { key: string; label: string; url: string; icon: string }[];
    inboxUnread: number;
    translations: Record<string, unknown>;
    errors: Record<string, string>;
};

export type AuthUser = {
    id: string;
    name: string;
    email: string;
    initials: string;
    isOrgAdmin: boolean;
};

export type Sidebar = {
    workspace: { name: string; initials: string; url: string } | null;
    switcher: WorkspaceSwitcher | null;
    pages: { name: string; label: string; icon: string; url: string; current: boolean }[];
};

export type SwitcherWorkspace = { id: string; name: string; url: string; current: boolean };

export type WorkspaceSwitcher =
    | { grouped: false; workspaces: SwitcherWorkspace[]; manageUrl: string | null }
    | {
          grouped: true;
          organizations: {
              id: string;
              name: string;
              current: boolean;
              workspaces: SwitcherWorkspace[];
              switchUrl: string;
              isAdmin: boolean;
              manageUrl: string;
          }[];
          otherAccounts: { id: string; name: string; signInUrl: string }[];
      };

/** A toast sent as Inertia flash data, like Flux::toast(). */
export type FlashToast = { text: string; heading?: string; variant?: 'success' | 'warning' | 'danger' };
