const allowedStatuses = new Set(['AL_DIA', 'PROXIMO', 'VENCIDO', 'SIN_DATOS'])
const allowedPresentationProfiles = new Set(['base', 'platform', 'vogel', 'cliente_piloto'])

const asText = (value, fallback = '') =>
  typeof value === 'string' && value.trim() ? value.trim() : fallback

const asUrl = (value, fallback = '#') => {
  const url = asText(value)

  if (!url || /^javascript:/i.test(url)) {
    return fallback
  }

  return url
}

/**
 * Par nombre + hash del token CSRF. Si no viene completo se devuelve vacío,
 * y el botón que lo consume se oculta: es preferible que el operador no vea
 * un control que va a fallar con 403.
 */
const telemetryRefreshCsrf = (value) => {
  const source = value && typeof value === 'object' ? value : {}

  return {
    name: asText(source.name),
    hash: asText(source.hash),
  }
}

const asCount = (value) => {
  const count = Number(value)
  return Number.isFinite(count) && count >= 0 ? Math.trunc(count) : 0
}

const asMoney = (value) => {
  const amount = Number(value)
  return Number.isFinite(amount) && amount >= 0 ? amount : 0
}

const asSignedPercentage = (value) => {
  if (value === null || value === undefined || value === '') return null
  const percentage = Number(value)
  return Number.isFinite(percentage) ? percentage : null
}

const asPercentage = (value) => {
  if (value === null || value === undefined || value === '') return null

  const percentage = Number(value)
  return Number.isFinite(percentage) && percentage >= 0 ? Math.min(100, Math.trunc(percentage)) : null
}

const isAvailableMetric = (value, { percentage = false } = {}) => {
  if (value === null || value === undefined || value === '') return false
  const metric = Number(value)
  return Number.isFinite(metric) && metric >= 0 && (!percentage || metric <= 100)
}

const initialsFor = (name) =>
  name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0])
    .join('')
    .toUpperCase() || 'US'

const statusTones = {
  AL_DIA: 'ok',
  PROXIMO: 'due',
  VENCIDO: 'overdue',
  SIN_DATOS: 'inactive',
}

const normalizeNavigation = (navigation) => {
  if (!Array.isArray(navigation)) return []

  return navigation
    .filter((item) => item && typeof item === 'object')
    .map((item, index) => ({
      key: asText(item.key, `item-${index}`),
      label: asText(item.label, 'Sección'),
      description: asText(item.description),
      href: asUrl(item.href),
      icon: asText(item.icon, 'dashboard'),
      active: Boolean(item.active),
      disabled: Boolean(item.disabled),
      status: asText(item.status),
      badge: item.badge === null || item.badge === undefined ? '' : asText(String(item.badge)),
    }))
}

const normalizeUpcoming = (items) => {
  if (!Array.isArray(items)) return []

  return items
    .filter((item) => item && typeof item === 'object')
    .map((item, index) => ({
      id: asText(String(item.planId ?? ''), `maintenance-${index}`),
      planId: asCount(item.planId),
      equipmentId: asCount(item.equipmentId),
      equipment: asText(item.equipmentCode, 'Equipo sin identificar'),
      service: asText(item.serviceName, 'Mantenimiento'),
      branch: asText(item.branchName, 'Sin sucursal'),
      remaining: asText(item.remaining, 'Sin datos'),
      status: allowedStatuses.has(item.status) ? item.status : 'SIN_DATOS',
      tone: statusTones[item.status] ?? 'inactive',
      statusLabel: asText(item.statusLabel, 'Sin datos'),
      priority: asCount(item.priority),
      detailUrl: item.detailUrl ? asUrl(item.detailUrl, '#') : null,
      actionUrl: item.actionUrl ? asUrl(item.actionUrl, '#') : null,
      actionLabel: item.actionLabel ? asText(item.actionLabel) : null,
    }))
}

const normalizeReadingAttention = (items) => {
  if (!Array.isArray(items)) return []

  return items
    .filter((item) => item && typeof item === 'object')
    .map((item, index) => ({
      equipmentId: asCount(item.equipmentId),
      equipment: asText(item.equipment, `Equipo ${index + 1}`),
      branchName: asText(item.branchName),
      status: item.status === 'DESACTUALIZADA' ? 'DESACTUALIZADA' : 'SIN_LECTURA',
      statusLabel: asText(item.statusLabel, item.status === 'DESACTUALIZADA' ? 'Lectura antigua' : 'Sin lectura'),
      lastReadingDate: item.lastReadingDate ? asText(item.lastReadingDate) : null,
      daysSinceReading: item.daysSinceReading === null || item.daysSinceReading === undefined
        ? null
        : asCount(item.daysSinceReading),
      detail: asText(item.detail, 'Revisar información del equipo'),
      detailUrl: item.detailUrl ? asUrl(item.detailUrl, '#') : null,
    }))
}

const chartStatuses = new Set([
  'AL_DIA', 'PROXIMO', 'VENCIDO', 'SIN_DATOS', 'BORRADOR', 'EMITIDA',
  'EN_PROCESO', 'EN_ESPERA_REPUESTOS', 'ESPERA_REPUESTOS',
])

const normalizeChartRows = (items) => {
  if (!Array.isArray(items)) return []

  return items
    .filter((item) => item && typeof item === 'object' && chartStatuses.has(item.status))
    .map((item) => ({
      status: item.status,
      label: asText(item.label, item.status),
      count: asCount(item.count),
    }))
}

const findNavigationUrl = (navigation, matchers) => {
  const item = navigation.find((entry) => {
    if (entry.disabled) return false
    const search = `${entry.key} ${entry.icon} ${entry.label}`.toLowerCase()
    return matchers.some((matcher) => search.includes(matcher))
  })

  return item ? item.href : '#'
}

export function normalizeAppShellPayload(payload) {
  const source = payload && typeof payload === 'object' ? payload : {}
  const user = source.user && typeof source.user === 'object' ? source.user : {}
  const company = source.company && typeof source.company === 'object' ? source.company : {}
  const logout = source.logout && typeof source.logout === 'object' ? source.logout : null
  const notifications = source.notifications && typeof source.notifications === 'object'
    ? source.notifications
    : null
  const navigation = normalizeNavigation(source.navigation)
  const branches = Array.isArray(company.branches)
    ? company.branches
        .filter((branch) => branch && typeof branch === 'object')
        .map((branch) => ({ id: asCount(branch.id), name: asText(branch.name, 'Sucursal') }))
    : []
  const mode = source.mode === 'global' ? 'global' : 'tenant'
  const presentation = source.presentation && typeof source.presentation === 'object' ? source.presentation : {}
  const requestedProfile = asText(presentation.profile, 'base')
  const userName = asText(user.name, asText(user.email, 'Usuario'))
  const roles = Array.isArray(user.roles) ? user.roles.map((role) => asText(role)).filter(Boolean) : []

  return {
    available: Object.keys(source).length > 0,
    mode,
    presentation: {
      profile: allowedPresentationProfiles.has(requestedProfile) ? requestedProfile : 'base',
    },
    user: {
      id: asCount(user.id) || null,
      name: userName,
      email: asText(user.email),
      roles,
      roleLabel: roles.join(', ') || (Boolean(user.isSuperAdmin) ? 'Superadministrador' : 'Acceso autorizado'),
      initials: initialsFor(userName),
      isSuperAdmin: Boolean(user.isSuperAdmin),
    },
    company: {
      name: mode === 'global' ? 'Administración global' : asText(company.name, 'Empresa'),
      branches,
      scopeLabel:
        mode === 'global'
          ? 'Todas las empresas'
          : branches.length === 0
            ? 'Sin sucursales asignadas'
            : branches.length === 1
              ? branches[0].name
              : `${branches.length} sucursales`,
    },
    navigation,
    moduleNavigation: normalizeNavigation(source.moduleNavigation).map((item) => ({
      ...item,
      href: item.disabled ? null : item.href,
    })),
    homeUrl: source.homeUrl ? asUrl(source.homeUrl, '#') : null,
    chatScreen: asText(source.chatScreen, ''),
    workspaceUrl: source.workspaceUrl ? asUrl(source.workspaceUrl, '#') : null,
    equipmentSearchUrl: source.equipmentSearchUrl ? asUrl(source.equipmentSearchUrl, '#') : null,
    notifications: notifications
      ? {
          enabled: Boolean(notifications.enabled),
          summaryUrl: asUrl(notifications.summaryUrl),
          centerUrl: asUrl(notifications.centerUrl),
        }
      : { enabled: false, summaryUrl: '#', centerUrl: '#' },
    logout: logout
      ? {
          href: asUrl(logout.url),
          method: 'post',
          csrfName: asText(logout.csrfName),
          csrfValue: asText(logout.csrfHash),
        }
      : null,
  }
}

const normalizeGlobalDashboard = (value) => {
  const source = value && typeof value === 'object' ? value : {}
  const metrics = source.metrics && typeof source.metrics === 'object' ? source.metrics : {}
  const activity = source.activity && typeof source.activity === 'object' ? source.activity : {}
  const drivers = source.drivers && typeof source.drivers === 'object' ? source.drivers : {}
  const chatbot = source.chatbot && typeof source.chatbot === 'object' ? source.chatbot : {}
  const communications = source.communications && typeof source.communications === 'object' ? source.communications : {}
  const links = source.links && typeof source.links === 'object' ? source.links : {}
  const filters = source.filters && typeof source.filters === 'object' ? source.filters : {}

  const communication = (item) => {
    const sourceItem = item && typeof item === 'object' ? item : {}
    return {
      status: asText(sourceItem.status, 'Sin datos'),
      tone: ['success', 'warning', 'danger', 'muted'].includes(sourceItem.tone) ? sourceItem.tone : 'muted',
      lastRun: sourceItem.lastRun ? asText(String(sourceItem.lastRun)) : null,
    }
  }

  return {
    filters: {
      selectedCompanyId: asCount(filters.selectedCompanyId) || null,
      selectedCompanyName: asText(filters.selectedCompanyName, 'Todas las empresas'),
      companies: Array.isArray(filters.companies)
        ? filters.companies
            .filter((item) => item && typeof item === 'object')
            .map((item) => ({
              id: asCount(item.id),
              name: asText(item.name, 'Empresa'),
            }))
            .filter((item) => item.id > 0)
        : [],
    },
    metrics: {
      companiesActive: asCount(metrics.companiesActive),
      companiesTotal: asCount(metrics.companiesTotal),
      equipmentActive: asCount(metrics.equipmentActive),
      equipmentTotal: asCount(metrics.equipmentTotal),
      expirationOverdue: asCount(metrics.expirationOverdue),
      expirationUpcoming30: asCount(metrics.expirationUpcoming30),
      pendingReadings: asCount(metrics.pendingReadings),
      notificationAlerts: asCount(metrics.notificationAlerts),
    },
    attention: Array.isArray(source.attention)
      ? source.attention.filter(Boolean).map((item, index) => ({
          id: `${asCount(item.companyId)}-${asText(item.actionKey, 'attention')}-${index}`,
          companyId: asCount(item.companyId),
          company: asText(item.company, 'Empresa'),
          label: asText(item.label, 'Requiere revisión'),
          count: asCount(item.count),
          tone: item.tone === 'danger' ? 'danger' : 'warning',
          actionUrl: asUrl(item.actionUrl),
          actionLabel: asText(item.actionLabel, 'Ver detalle'),
        }))
      : [],
    activity: {
      readingsToday: asCount(activity.readingsToday),
      renewalsToday: asCount(activity.renewalsToday),
      evidenceToday: asCount(activity.evidenceToday),
      whatsappSentToday: asCount(activity.whatsappSentToday),
      emailSentToday: asCount(activity.emailSentToday),
      chatQueriesToday: asCount(activity.chatQueriesToday),
      chatResponsesToday: asCount(activity.chatResponsesToday),
    },
    companies: Array.isArray(source.companies)
      ? source.companies.filter(Boolean).map((item) => ({
          id: asCount(item.id),
          name: asText(item.name, 'Empresa'),
          equipment: asCount(item.equipment),
          overdue: asCount(item.overdue),
          upcoming: asCount(item.upcoming),
          pendingReadings: asCount(item.pendingReadings),
          notificationAlerts: asCount(item.notificationAlerts),
          tone: ['success', 'warning', 'danger'].includes(item.tone) ? item.tone : 'success',
          actionUrl: asUrl(item.actionUrl),
        }))
      : [],
    communications: {
      whatsapp: communication(communications.whatsapp),
      email: communication(communications.email),
      cron: communication(communications.cron),
    },
    drivers: {
      active: asCount(drivers.active),
      pendingReadings: asCount(drivers.pendingReadings),
      readingsToday: asCount(drivers.readingsToday),
    },
    chatbot: {
      queriesToday: asCount(chatbot.queriesToday),
      responsesToday: asCount(chatbot.responsesToday),
    },
    links: {
      companies: asUrl(links.companies),
      notifications: asUrl(links.notifications),
      chatAudit: asUrl(links.chatAudit),
    },
  }
}

export function normalizeDashboardPayload(payload) {
  const source = payload && typeof payload === 'object' ? payload : {}
  const metrics = source.metrics && typeof source.metrics === 'object' ? source.metrics : {}
  const shell = normalizeAppShellPayload(source)
  const equipmentUrl = findNavigationUrl(shell.navigation, ['camion', 'equipo', 'truck'])
  const maintenanceUrl = findNavigationUrl(shell.navigation, ['plan', 'preventiv', 'mantenimiento', 'servicio', 'maintenance'])
  const sourceLinks = source.links && typeof source.links === 'object' ? source.links : {}
  const financial = source.financial && typeof source.financial === 'object' ? source.financial : {}
  const charts = source.charts && typeof source.charts === 'object' ? source.charts : {}
  const metricAvailability = {
    preventiveCompliance: isAvailableMetric(metrics.preventiveCompliance, { percentage: true }),
    maintenanceOverdue: isAvailableMetric(metrics.maintenanceOverdue),
    maintenanceDueSoon: isAvailableMetric(metrics.maintenanceDueSoon),
    openOrders: isAvailableMetric(metrics.openOrders),
    maintenanceMissingData: isAvailableMetric(metrics.maintenanceMissingData),
    equipmentWithoutReading: isAvailableMetric(metrics.equipmentWithoutReading),
    equipmentWithStaleReading: isAvailableMetric(metrics.equipmentWithStaleReading),
    equipmentWithReadingControl: isAvailableMetric(metrics.equipmentWithReadingControl),
  }

  return {
    ...shell,
    metricAvailability,
    view: source.view === 'managerial' ? 'managerial' : 'operational',
    metrics: {
      equipmentTotal: asCount(metrics.equipmentTotal),
      equipmentActive: asCount(metrics.equipmentActive),
      equipmentWithoutPlans: asCount(metrics.equipmentWithoutPlans),
      plansConfigured: asCount(metrics.plansConfigured),
      maintenanceDueSoon: asCount(metrics.maintenanceDueSoon),
      maintenanceOverdue: asCount(metrics.maintenanceOverdue),
      maintenanceMissingData: asCount(metrics.maintenanceMissingData),
      maintenanceScheduled: asCount(metrics.maintenanceScheduled),
      preventiveCompliance: asPercentage(metrics.preventiveCompliance),
      openOrders: asCount(metrics.openOrders),
      openCorrectiveOrders: asCount(metrics.openCorrectiveOrders),
      equipmentWithReadingControl: isAvailableMetric(metrics.equipmentWithReadingControl)
        ? asCount(metrics.equipmentWithReadingControl)
        : null,
      equipmentWithoutReading: asCount(metrics.equipmentWithoutReading),
      equipmentWithStaleReading: asCount(metrics.equipmentWithStaleReading),
      staleReadingDays: asCount(metrics.staleReadingDays) || 7,
    },
    financial: {
      period: asText(financial.period),
      periodLabel: asText(financial.periodLabel),
      currentMonthArs: asMoney(financial.currentMonthArs),
      previousMonthArs: asMoney(financial.previousMonthArs),
      variationPercentage: asSignedPercentage(financial.variationPercentage),
      preventiveArs: asMoney(financial.preventiveArs),
      correctiveArs: asMoney(financial.correctiveArs),
      averagePerEquipmentArs: asMoney(financial.averagePerEquipmentArs),
      equipmentWithCost: asCount(financial.equipmentWithCost),
      missingExchangeRateCount: asCount(financial.missingExchangeRateCount),
      history: Array.isArray(financial.history)
        ? financial.history.map((item) => ({
            month: asText(item?.month),
            label: asText(item?.label),
            totalArs: asMoney(item?.totalArs),
          }))
        : [],
      topEquipment: Array.isArray(financial.topEquipment)
        ? financial.topEquipment.map((item) => ({
            equipmentId: asCount(item?.equipmentId),
            equipmentCode: asText(item?.equipmentCode, 'Equipo'),
            totalArs: asMoney(item?.totalArs),
          }))
        : [],
    },
    charts: {
      preventiveByState: normalizeChartRows(charts.preventiveByState),
      openOrdersByState: normalizeChartRows(charts.openOrdersByState),
    },
    global: normalizeGlobalDashboard(source.global),
    readingAttention: normalizeReadingAttention(source.readingAttention),
    upcomingMaintenance: normalizeUpcoming(source.upcomingMaintenance),
    links: {
      equipment: asUrl(sourceLinks.equipment, equipmentUrl),
      equipmentCreate: asUrl(sourceLinks.equipmentCreate),
      maintenance: asUrl(sourceLinks.maintenance, maintenanceUrl),
      services: asUrl(sourceLinks.services),
      assignPlan: asUrl(sourceLinks.assignPlan),
      registerMaintenance: asUrl(sourceLinks.registerMaintenance),
      quickReadings: asUrl(sourceLinks.quickReadings),
        telemetryRefresh: asUrl(sourceLinks.telemetryRefresh),
        telemetryRefreshCsrf: telemetryRefreshCsrf(sourceLinks.telemetryRefreshCsrf),
      library: asUrl(sourceLinks.library),
      maintenanceDueSoon: asUrl(sourceLinks.maintenanceDueSoon, maintenanceUrl),
      maintenanceOverdue: asUrl(sourceLinks.maintenanceOverdue, maintenanceUrl),
      maintenanceMissingData: asUrl(sourceLinks.maintenanceMissingData, maintenanceUrl),
      orders: asUrl(sourceLinks.orders),
      financialDetail: asUrl(sourceLinks.financialDetail),
      theoreticalCostKm: asUrl(sourceLinks.theoreticalCostKm),
      correctiveOrder: asUrl(sourceLinks.correctiveOrder),
    },
  }
}
