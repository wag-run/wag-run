import { createEchoTransport } from '@inertiajs/core/echo';
import { createInertiaApp, router } from '@inertiajs/react';
import '../echo';
import '../../css/react-flow.css';
import '../../css/shell.css';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import ErrorLayout from '@/layouts/error-layout';

/*
 * The React app. Pages live in ./pages, named as controllers render them
 * (Inertia::render('workflows/index') is ./pages/workflows/index.tsx).
 *
 * A page gets its layout from its folder: auth/* and public/* the auth
 * card, errors/* the error frame, everything else the app with its sidebar.
 * A page can set its own with Page.layout.
 */
const pages = import.meta.glob('./pages/**/*.tsx');

declare global {
    interface Window {
        Echo?: Parameters<typeof createEchoTransport>[0] extends { echo: () => infer E } ? E : never;
    }
}

createInertiaApp({
    resolve: async (name) => {
        const page = pages[`./pages/${name}.tsx`];

        if (!page) {
            throw new Error(`No React page at resources/js/inertia/pages/${name}.tsx`);
        }

        return ((await page()) as { default: never }).default;
    },
    layout: (name) => {
        if (name.startsWith('auth/') || name.startsWith('public/')) {
            return AuthLayout;
        }

        if (name.startsWith('errors/')) {
            return ErrorLayout;
        }

        return AppLayout;
    },
    // Live props (Inertia::live) refresh over the same WebSocket connection as before, when the install has one.
    live: window.Echo ? { transport: createEchoTransport({ echo: () => window.Echo!, echoIsConfigured: () => true }) } : undefined,
    progress: { color: '#a1a1aa', delay: 250 },
});

// The tab title: the page's title prop, then the app's name, as Blade's partials/head set it.
router.on('navigate', (event) => {
    const { title, appName } = event.detail.page.props as unknown as { title?: string; appName: string };

    document.title = title ? `${title} - ${appName}` : appName;
});

/*
 * Back and Forward show what's in the database now, as Livewire pages did,
 * not the page as it was when the person left it: Inertia restores the page
 * from history, then this reloads its props in place.
 */
let restoringFromHistory = false;

window.addEventListener('popstate', () => {
    restoringFromHistory = true;
});

router.on('navigate', () => {
    if (restoringFromHistory) {
        restoringFromHistory = false;
        router.reload();
    }
});

// The same when the browser brings the whole page back from its back-forward cache.
window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
        router.reload();
    }
});
