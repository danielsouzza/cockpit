import '../css/app.css';
import './bootstrap';
import './pwa';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import AssistantDock from './assistant/AssistantDock';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.jsx`,
            import.meta.glob('./Pages/**/*.jsx'),
        ),
    setup({ el, App, props }) {
        const root = createRoot(el);

        // O dock fica fora da página (montado uma vez): navegar não o
        // remonta. Ele aparece no encaixe do topo de cada página (dockSlot).
        root.render(
            <App {...props}>
                {({ Component, props: pageProps, key }) => (
                    <>
                        <Component key={key} {...pageProps} />
                        <AssistantDock />
                    </>
                )}
            </App>,
        );
    },
    progress: {
        color: '#5b9df5',
    },
});
