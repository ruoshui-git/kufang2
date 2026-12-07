import { createInertiaApp } from '@inertiajs/vue3'
import ui from '@nuxt/ui/vue-plugin'
import { useDark } from '@vueuse/core'
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers'
import { createApp, h, type DefineComponent } from 'vue'
import AppFrame from './App.vue'
import { installNavigationGuards, takeInitialPage } from './privacy'
import { installPwa } from './pwa'
import '../css/app.css'

installNavigationGuards()
installPwa()
// Preserve Nuxt UI's color preference without VueUse's temporary style element.
useDark({ disableTransition: false })

void createInertiaApp({
  progress: { includeCSS: false, showSpinner: false },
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
