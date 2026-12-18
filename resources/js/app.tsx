import { createInertiaApp, router } from '@inertiajs/react';
import { registerServiceWorker } from '@/components/install-app';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme, themeForPage } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import EditorLayout from '@/layouts/editor-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { watchBrowserErrors } from '@/lib/watchtower';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// PW1: the installable app (only built app files and the offline page are cached; never pages or data).
registerServiceWorker();

// OB1: crashes in the browser reach Watchtower with the other problems.
watchBrowserErrors();

// Public pages stay light when reached from inside the app, and the app's theme returns after them.
router.on('navigate', (event) => themeForPage(event.detail.page.component));

const ACCOUNT_PAGES = [
    'settings/profile',
    'settings/security',
    'settings/appearance',
    'settings/data-export',
    // QA 17 Dec (Dinakar BUG-017): API and partner apps is in the same menu, so it keeps it.
    'api/developer',
];

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name.startsWith('dev/'):
            case name.startsWith('public/'):
                return null;
            case name.startsWith('auth/'):
                return AuthLayout;
            // Your own account (profile, sign-in, look, your data) keeps the settings side menu; every other
            // settings page is a full page of its own with its own heading.
            case name === 'settings/website-editor':
                return EditorLayout;
            case ACCOUNT_PAGES.includes(name):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            <TooltipProvider delayDuration={0}>
                {app}
                <Toaster />
            </TooltipProvider>
        );
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on load...
initializeTheme();
