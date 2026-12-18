import { defineAsyncComponent } from 'vue'
import App from '../../App.vue'
import ManagerialApp from '../../ManagerialApp.vue'
import ApplicationShell from '../../components/ApplicationShell.vue'
import { operationPageComponents } from '../../pages/operations/index.js'
import { facturacionPageComponents } from '../../pages/facturacion/index.js'
import { adminPagesByType } from '../../pages/admin/index.js'
import { managerialPagesByType } from '../../pages/gerencia/index.js'
import { ReportsPage, TelemetryReliabilityPage } from '../../pages/reports/index.js'
import { AutomationsPage } from '../../pages/automations/index.js'
import { NotificationCenterPage } from '../../pages/notifications/index.js'
import CommandCenterPage from '../../pages/platform/CommandCenterPage.vue'

const basePages = Object.freeze({
  ...operationPageComponents,
  chatbot: defineAsyncComponent(() => import('../../pages/operations/ChatbotPage.vue')),
  ...facturacionPageComponents,
  ...adminPagesByType,
  ...managerialPagesByType,
  reports: ReportsPage,
  'telemetry-reliability': TelemetryReliabilityPage,
  automations: AutomationsPage,
  notifications: NotificationCenterPage,
  'command-center': CommandCenterPage,
})

const dashboardComponents = Object.freeze({
  operational: App,
  managerial: ManagerialApp,
})

export default Object.freeze({
  key: 'base',
  shellComponent: ApplicationShell,
  resolvePage(pageKey, defaults = {}) {
    return basePages[pageKey] ?? defaults[pageKey] ?? null
  },
  dashboardComponents,
  styles: Object.freeze([]),
})
