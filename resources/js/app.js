import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { ZiggyVue } from '../../vendor/tightenco/ziggy'; // standard relative path or from ziggy-js package

// Marca para el título de la pestaña: lee las props embebidas en la carga inicial de la página
// (script[data-page]). No cambian dentro de una sesión, solo entre despliegues.
function initialProps() {
    try {
        const el = document.querySelector('script[data-page="app"]');
        return JSON.parse(el?.textContent ?? '{}')?.props ?? {};
    } catch {
        return {};
    }
}

// Modo demo (DEMO_HIDE_BRANDING): oculta el nombre de la clínica.
function demoHidesBranding() {
    return initialProps()?.settings?.demo_hide_branding === true;
}

function clinicName() {
    return initialProps()?.settings?.clinic_name || '';
}

function productName() {
    return initialProps()?.brand?.product || 'Exclie HIS';
}

// La rueda del mouse sobre un campo numérico CON FOCO le suma o resta su `step` al valor
// (comportamiento de Chrome). Al bajar por un formulario justo después de escribir un precio, el
// precio cambiaba sin que nadie lo viera: $45,000 se guardó como $44,999.52 (27-oct-2026, grabando
// el video de entrenamiento). Se le quita el foco antes de que la rueda lo toque y la rueda
// desplaza la página, que es lo que la persona quería.
document.addEventListener('wheel', (event) => {
    const campo = event.target;
    if (campo instanceof HTMLInputElement && campo.type === 'number' && document.activeElement === campo) {
        campo.blur();
    }
}, { passive: true, capture: true });

// UI: Tailwind v4 + shadcn-vue (Reka UI) + Lucide. Sin Vuetify/Material (reskin completo).
createInertiaApp({
    // Sin título, la pestaña del navegador decía «- <clínica>», con el guion suelto.
    // Nombre: el de la clínica (Configuración → Datos de la empresa) o, sin él o en modo demo,
    // el del producto (config/brand.php).
    title: (title) => {
        const clinica = demoHidesBranding() ? productName() : (clinicName() || productName());
        return title ? `${title} - ${clinica}` : clinica;
    },
    resolve: (name) => resolvePageComponent(`./Pages/${name}.vue`, import.meta.glob('./Pages/**/*.vue')),
    setup({ el, App, props, plugin }) {
        return createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#2d9389', // Verde profundo (token --primary)
    },
});
