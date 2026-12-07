import {createInertiaApp} from '@inertiajs/vue3';
import {createApp, h, type DefineComponent} from 'vue';
import './style.css';

const pages = import.meta.glob<{default: DefineComponent}>('./pages/*.vue', {eager: true});
createInertiaApp({
    resolve: name => pages[`./pages/${name}.vue`].default,
    setup({el, App, props, plugin}) {
        createApp({render: () => h(App, props)}).use(plugin).mount(el);
    },
});
