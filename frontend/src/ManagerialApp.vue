<script setup>
import { computed } from 'vue'
import ApplicationShell from './components/ApplicationShell.vue'
import DashboardLoading from './components/DashboardLoading.vue'
import ManagerialDashboard from './components/ManagerialDashboard.vue'

const props = defineProps({
  dashboard: { type: Object, required: true },
  loading: { type: Boolean, default: false },
})

const firstName = computed(() => props.dashboard.user.name.split(/\s+/)[0] || 'Usuario')
const shell = computed(() => ({
  user: props.dashboard.user,
  company: props.dashboard.company,
  navigation: props.dashboard.navigation,
  notifications: props.dashboard.notifications,
  homeUrl: props.dashboard.homeUrl,
  workspaceUrl: props.dashboard.workspaceUrl,
  chatScreen: props.dashboard.chatScreen,
  equipmentSearchUrl: props.dashboard.equipmentSearchUrl ?? null,
  moduleNavigation: props.dashboard.moduleNavigation,
  logout: props.dashboard.logout,
}))

const scrollCta = computed(() => {
  const quickReadings = props.dashboard.links.quickReadings || '#'
  const correctiveOrder = props.dashboard.links.correctiveOrder || '#'
  const href = quickReadings !== '#' ? quickReadings : correctiveOrder
  return href && href !== '#'
    ? {
        href,
        label: quickReadings !== '#' ? 'Registrar lectura' : 'Nueva OT',
        description: quickReadings !== '#' ? 'Actualizar km u horas' : 'Registrar un trabajo',
      }
    : null
})
</script>

<template>
  <ApplicationShell :shell="shell" :scroll-cta="scrollCta">
    <DashboardLoading v-if="loading" />
    <template v-else>
      <div
        v-if="!dashboard.available"
        role="status"
        class="mb-6 rounded-lg border border-warning/30 bg-warning-subtle px-4 py-3 text-sm font-medium text-warning-foreground"
      >
        El panel todavía no recibió información del servidor. Podés navegar por las secciones disponibles.
      </div>
      <ManagerialDashboard :dashboard="dashboard" :first-name="firstName" />
    </template>
  </ApplicationShell>
</template>
