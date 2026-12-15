import './bootstrap';
import 'bootstrap/dist/css/bootstrap.min.css';
import '@vueform/multiselect/themes/default.css';
import '../css/app.css';
import 'bootstrap';

import { createInertiaApp, Head, Link, router } from '@inertiajs/vue3';
import { createApp, h } from 'vue';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { installAuthHistorySync } from './navigation/authHistory';

installAuthHistorySync();

function syncDocumentLanguage(event) {
    const language = event.detail.page.props.app?.language;
    if (language === 'vi' || language === 'en') {
        document.documentElement.lang = language;
    }
}

router.on('navigate', syncDocumentLanguage);
router.on('success', syncDocumentLanguage);

createInertiaApp({
    title: (title) => (title ? `${title} - FinManage` : 'FinManage'),
    resolve: (name) => resolvePageComponent(
        `./Pages/${name}.vue`,
        import.meta.glob('./Pages/**/*.vue'),
    ),
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .component('Head', Head)
            .component('Link', Link)
            .mount(el);
    },
});
