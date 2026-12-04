import { createInertiaApp } from '@inertiajs/vue3'
import { createApp, h } from 'vue'
import type { DefineComponent } from 'vue'
import Login from './pages/Login.vue'
import Holdings from './pages/Holdings.vue'
import DraftReview from './pages/DraftReview.vue'
import LoanSettlement from './pages/LoanSettlement.vue'
import CountReview from './pages/CountReview.vue'
import PrintableRecord from './pages/PrintableRecord.vue'
import Report from './pages/Report.vue'
import { installNavigationGuards } from './privacy'
import './style.css'

const pages = { Login, Holdings, DraftReview, LoanSettlement, CountReview, PrintableRecord, Report }

installNavigationGuards()
void createInertiaApp({
  progress: false,
  resolve(name) {
    const page = Object.hasOwn(pages, name) ? pages[name as keyof typeof pages] : undefined
    if (!page) throw new Error(`Unknown Inertia page: ${name}`)
    return page as DefineComponent
  },
  setup({ el, App, props, plugin }) {
    // Use encrypted history for the initial page even when the server omits the opt-in flag.
    props.initialPage.encryptHistory = true
    el.removeAttribute('data-page')
    createApp({ render: () => h(App, props) }).use(plugin).mount(el)
  },
})
