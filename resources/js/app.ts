import '../css/app.css';

import { createInertiaApp, router } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import type { DefineComponent } from 'vue';
import { createApp, h } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import { initializeTheme } from './composables/useAppearance';
import CookieConsent from './components/CookieConsent.vue';

declare global {
    interface ImportMetaEnv {
        readonly VITE_APP_NAME: string;
        [key: string]: string | boolean | undefined;
    }

    interface ImportMeta {
        readonly env: ImportMetaEnv;
    }
}

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

function applyWorkspaceTheme(theme: unknown) {
    if (typeof document !== 'undefined') {
        document.documentElement.dataset.workspaceTheme = typeof theme === 'string' ? theme : 'default';
    }
}

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) => resolvePageComponent(`./pages/${name}.vue`, import.meta.glob<DefineComponent>('./pages/**/*.vue')),
    setup({ el, App, props, plugin }) {
        applyWorkspaceTheme(props.initialPage.props.workspaceTheme);
        router.on('success', (event) => {
            applyWorkspaceTheme(event.detail.page.props.workspaceTheme);
        });
        router.on('navigate', (event) => {
            applyWorkspaceTheme(event.detail.page.props.workspaceTheme);
        });

        createApp({ render: () => h('div', { class: 'contents' }, [h(App, props), h(CookieConsent)]) })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on page load...
initializeTheme();
