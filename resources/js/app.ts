import {createInertiaApp} from '@inertiajs/vue3';
import {createApp, h, type Component} from 'vue';
import './style.css';

const pages = import.meta.glob<{default: Component}>('./pages/*.vue', {eager: true});
createInertiaApp({
    resolve: name => pages[`./pages/${name}.vue`].default,
    setup({el, App, props, plugin}) {
        createApp({render: () => h(App, props)}).use(plugin).mount(el);
    },
});
