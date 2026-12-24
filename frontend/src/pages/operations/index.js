import AssetsIndexPage from './AssetsIndexPage.vue'
import EquipmentDetailPage from './EquipmentDetailPage.vue'
import EquipmentDetailHistoryEvidencePage from './EquipmentDetailHistoryEvidencePage.vue'
import TelemetryIntegrationSettingsPage from './TelemetryIntegrationSettingsPage.vue'
import FleetTelemetryPage from './FleetTelemetryPage.vue'
import FleetConsumptionPage from './FleetConsumptionPage.vue'
import EquipmentOperatePage from './EquipmentOperatePage.vue'
import EquipmentCatalogsMasterPage from './EquipmentCatalogsMasterPage.vue'
import DriverAssignmentsPreviewPage from './DriverAssignmentsPreviewPage.vue'
import EmployeesIndexPage from './EmployeesIndexPage.vue'
import ExpirationTypesMasterPage from './ExpirationTypesMasterPage.vue'
import ExpirationsIndexPage from './ExpirationsIndexPage.vue'
import ImportsIndexPage from './ImportsIndexPage.vue'
import ImportsShowPage from './ImportsShowPage.vue'
import MaintenanceOverviewPage from './MaintenanceOverviewPage.vue'
import CostConceptsPage from './CostConceptsPage.vue'
import MaintenanceServicesPage from './MaintenanceServicesPage.vue'
import PreventiveLibraryPage from './PreventiveLibraryPage.vue'
import PreventivePlansPage from './PreventivePlansPage.vue'
import ProvidersIndexPage from './ProvidersIndexPage.vue'
import QuickReadingsPage from './QuickReadingsPage.vue'
import ReadingControlPage from './ReadingControlPage.vue'
import RegisterReadingPage from './RegisterReadingPage.vue'
import WorkOrderDocumentImportPage from './WorkOrderDocumentImportPage.vue'
import WorkOrdersIndexPage from './WorkOrdersIndexPage.vue'
import WorkRequestsIndexPage from './WorkRequestsIndexPage.vue'
import TripMastersPage from './TripMastersPage.vue'
import TripsDashboardPage from './TripsDashboardPage.vue'
import TripDetailPage from './TripDetailPage.vue'
import TripOperationsDashboardPage from './TripOperationsDashboardPage.vue'
import TripFuelPendingPage from './TripFuelPendingPage.vue'
import FuelModulePage from './FuelModulePage.vue'
import TireMastersPage from './TireMastersPage.vue'
import TireRegistryPage from './TireRegistryPage.vue'
import TireDetailPage from './TireDetailPage.vue'
import TireDepositPage from './TireDepositPage.vue'
import TireAssemblyPage from './TireAssemblyPage.vue'
import TripOperationsIndexPage from './TripOperationsIndexPage.vue'
import TripOperationsCreatePage from './TripOperationsCreatePage.vue'
import TripOperationsDetailPage from './TripOperationsDetailPage.vue'
import TripDriverSettlementPage from './TripDriverSettlementPage.vue'
import TripCompanyResultPage from './TripCompanyResultPage.vue'
import TripProfitabilityPage from './TripProfitabilityPage.vue'
import TripCommercialClosingPage from './TripCommercialClosingPage.vue'
import CustomerAccountsPage from './CustomerAccountsPage.vue'
import CustomerAccountDetailPage from './CustomerAccountDetailPage.vue'
import DriverAccountsPage from './DriverAccountsPage.vue'
import DriverAccountDetailPage from './DriverAccountDetailPage.vue'
import CustomerReceiptsPage from './CustomerReceiptsPage.vue'
import CustomerReceiptFormPage from './CustomerReceiptFormPage.vue'
import CustomerReceiptDetailPage from './CustomerReceiptDetailPage.vue'

export {
  AssetsIndexPage,
  EquipmentDetailPage,
  EquipmentDetailHistoryEvidencePage,
  TelemetryIntegrationSettingsPage,
  FleetTelemetryPage,
  FleetConsumptionPage,
  EquipmentOperatePage,
  EquipmentCatalogsMasterPage,
  DriverAssignmentsPreviewPage,
  EmployeesIndexPage,
  ExpirationTypesMasterPage,
  ExpirationsIndexPage,
  ImportsIndexPage,
  ImportsShowPage,
  MaintenanceOverviewPage,
  CostConceptsPage,
  MaintenanceServicesPage,
  PreventiveLibraryPage,
  PreventivePlansPage,
  ProvidersIndexPage,
  QuickReadingsPage,
  ReadingControlPage,
  RegisterReadingPage,
  WorkOrderDocumentImportPage,
  WorkOrdersIndexPage,
  WorkRequestsIndexPage,
  TripMastersPage,
  TripsDashboardPage,
  TripDetailPage,
  TripOperationsDashboardPage,
  TripFuelPendingPage,
  FuelModulePage,
  TireMastersPage,
  TireRegistryPage,
  TireDetailPage,
  TireDepositPage,
  TireAssemblyPage,
  TripOperationsIndexPage,
  TripOperationsCreatePage,
  TripOperationsDetailPage,
  TripDriverSettlementPage,
  TripCompanyResultPage,
  TripProfitabilityPage,
  TripCommercialClosingPage,
  CustomerAccountsPage,
  CustomerAccountDetailPage,
  DriverAccountsPage,
  DriverAccountDetailPage,
  CustomerReceiptsPage,
  CustomerReceiptFormPage,
  CustomerReceiptDetailPage,
}

export const operationPageComponents = Object.freeze({
  'maintenance-overview': MaintenanceOverviewPage,
  'cost-concepts': CostConceptsPage,
  'maintenance-services': MaintenanceServicesPage,
  'preventive-plans': PreventivePlansPage,
  'equipment-detail': EquipmentDetailPage,
  'telemetry-integrations': TelemetryIntegrationSettingsPage,
  'fleet-telemetry': FleetTelemetryPage,
  'fleet-consumption': FleetConsumptionPage,
  'equipment-operate': EquipmentOperatePage,
  'equipment-catalogs-master': EquipmentCatalogsMasterPage,
  'driver-assignments-preview': DriverAssignmentsPreviewPage,
  'employees-index': EmployeesIndexPage,
  'expiration-types-master': ExpirationTypesMasterPage,
  'expirations-index': ExpirationsIndexPage,
  'assets-index': AssetsIndexPage,
  'imports-index': ImportsIndexPage,
  'imports-show': ImportsShowPage,
  'preventive-library': PreventiveLibraryPage,
  'quick-readings': QuickReadingsPage,
  'reading-control': ReadingControlPage,
  'work-order-document-import': WorkOrderDocumentImportPage,
  'work-orders-index': WorkOrdersIndexPage,
  'work-requests-index': WorkRequestsIndexPage,
  'providers-index': ProvidersIndexPage,
  'trip-masters': TripMastersPage,
  'trips-dashboard': TripsDashboardPage,
  'trip-detail': TripDetailPage,
  'trips-operations-dashboard': TripOperationsDashboardPage,
  'trips-fuel-pending': TripFuelPendingPage,
  'fuel-module': FuelModulePage,
  'tire-masters': TireMastersPage,
  'tire-registry': TireRegistryPage,
  'tire-detail': TireDetailPage,
  'tire-deposit': TireDepositPage,
  'tire-assembly': TireAssemblyPage,
  'trips-operations': TripOperationsIndexPage,
  'trip-operations-create': TripOperationsCreatePage,
  'trip-operations-detail': TripOperationsDetailPage,
  'trips-commercial-closing': TripCommercialClosingPage,
  'customer-accounts': CustomerAccountsPage,
  'customer-account-detail': CustomerAccountDetailPage,
  'driver-accounts': DriverAccountsPage,
  'driver-account-detail': DriverAccountDetailPage,
  'customer-receipts': CustomerReceiptsPage,
  'customer-receipt-form': CustomerReceiptFormPage,
  'customer-receipt-detail': CustomerReceiptDetailPage,
  'trip-driver-settlement': TripDriverSettlementPage,
  'trip-company-result': TripCompanyResultPage,
  'trips-profitability': TripProfitabilityPage,
})

export function resolveOperationPage(pageType) {
  return operationPageComponents[pageType] ?? null
}
