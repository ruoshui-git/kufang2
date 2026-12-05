import { createInertiaApp } from '@inertiajs/vue3'
import ui from '@nuxt/ui/vue-plugin'
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers'
import { createApp, h, type DefineComponent } from 'vue'
import AppFrame from './App.vue'
import { installNavigationGuards, takeInitialPage } from './privacy'
import { installPwa } from './pwa'
import '../css/app.css'

installNavigationGuards()
installPwa()

void createInertiaApp({
  progress: { color: '#126154', showSpinner: false },
  title: title => `${title} · 库房`,
  resolve: (name) => resolvePageComponent(
    `./pages/${name}.vue`,
    import.meta.glob<DefineComponent>('./pages/*.vue'),
  ),
  setup({ el, App, props, plugin }) {
    takeInitialPage(props.initialPage)
    createApp({ render: () => h(AppFrame, null, { default: () => h(App, props) }) })
      .use(plugin)
      .use(ui)
      .mount(el)
  },
})
