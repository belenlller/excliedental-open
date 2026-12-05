import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { ZiggyVue } from '../../vendor/tightenco/ziggy'; // standard relative path or from ziggy-js package

// Marca blanca: el nombre de la clínica llega en la carga inicial de la página (script[data-page],
// prop `branding` de config/branding.php). No cambia dentro de una sesión.
function brandName() {
    try {
        const el = document.querySelector('script[data-page="app"]');
        return JSON.parse(el?.textContent ?? '{}')?.props?.branding?.name || '';
    } catch {
        return '';
    }
}

// UI: Tailwind v4 + shadcn-vue (Reka UI) + Lucide. Sin Vuetify/Material (reskin completo).
createInertiaApp({
    title: (title) => {
        const brand = brandName();
        if (!title) return brand;
        return brand ? `${title} - ${brand}` : title;
    },
    resolve: (name) => resolvePageComponent(`./Pages/${name}.vue`, import.meta.glob('./Pages/**/*.vue')),
    setup({ el, App, props, plugin }) {
        return createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#2d9389', // Verde profundo de la paleta (token --primary)
    },
});
