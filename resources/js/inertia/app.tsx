import { createInertiaApp, router } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import '../../css/react-flow.css';
import { ConfirmProvider } from '@/components/confirm';
import { FlashToasts } from '@/components/flash-toasts';
import { TooltipProvider } from '@/components/ui/tooltip';

/*
 * Prototype: the Inertia app for the React pages under /w/{workspace}/react.
 * Pages live in ./pages, named as the controllers render them
 * ('workflows/index' is ./pages/workflows/index.tsx).
 */
const pages = import.meta.glob('./pages/**/*.tsx');

createInertiaApp({
    resolve: async (name) => ((await pages[`./pages/${name}.tsx`]()) as { default: never }).default,
    setup({ el, App, props }) {
        createRoot(el!).render(
            <App {...props}>
                {({ Component, key, props: pageProps }) => (
                    <TooltipProvider>
                        <ConfirmProvider>
                            <Component key={key} {...pageProps} />
                            <FlashToasts />
                        </ConfirmProvider>
                    </TooltipProvider>
                )}
            </App>,
        );
    },
});

// The tab title, as partials/head sets it for Blade pages.
router.on('navigate', (event) => {
    const { title, appName } = event.detail.page.props as unknown as { title?: string; appName: string };
    document.title = title ? `${title} - ${appName}` : appName;
});
