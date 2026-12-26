<?php

namespace Config;

use App\Application\Audit\GetAuditTrail;
use App\Application\Audit\Port\AuditTrail;
use App\Application\Audit\Port\AuditTrailReadModel;
use App\Application\Identity\Port\LoginAttemptLimiter;
use App\Application\AppShell\GetAppShellContext;
use App\Application\Platform\GetPlatformModuleCatalog;
use App\Application\Dashboard\GetMaintenanceDashboard;
use App\Application\Dashboard\GetGlobalDashboard;
use App\Application\Importations\CancelImportHandler;
use App\Application\Importations\ConfirmImportHandler;
use App\Application\Importations\CreateImportDraftHandler;
use App\Application\Importations\GenerateImportTemplateHandler;
use App\Application\Importations\GetImportPreviewHandler;
use App\Application\Importations\ImportRowValidator;
use App\Application\Importations\ListImportsHandler;
use App\Application\Importations\UpdateLibraryTask;
use App\Application\Assets\CreateEquipmentHandler;
use App\Application\Assets\AssetCatalogService;
use App\Application\Assets\CreateEquipmentRelationHandler;
use App\Application\Assets\FinishEquipmentRelationHandler;
use App\Application\Assets\GetEquipmentQrPayload;
use App\Application\Assets\ListEquipment;
use App\Application\Assets\ListAvailableAssetBranches;
use App\Application\Assets\RenderEquipmentQr;
use App\Application\Assets\Attachment\DownloadEquipmentAttachmentHandler;
use App\Application\Assets\Attachment\DownloadPrimaryEquipmentPhotoHandler;
use App\Application\Assets\Attachment\GetPrimaryEquipmentPhotoHandler;
use App\Application\Assets\Attachment\ListEquipmentAttachmentsHandler;
use App\Application\Assets\Attachment\ListPrimaryEquipmentPhotos;
use App\Application\Assets\Attachment\RetirePrimaryEquipmentPhotoHandler;
use App\Application\Assets\Attachment\RetireEquipmentAttachmentHandler;
use App\Application\Assets\Attachment\UploadPrimaryEquipmentPhotoHandler;
use App\Application\Assets\Attachment\UploadEquipmentAttachmentHandler;
use App\Application\Assets\DecommissionEquipmentHandler;
use App\Application\Assets\GetEquipmentDetails;
use App\Application\Assets\TransferEquipmentHandler;
use App\Application\Assets\UpdateEquipmentHandler;
use App\Application\Measurement\CorrectReadingHandler;
use App\Application\Measurement\ListReadingHistoryHandler;
use App\Application\Measurement\Port\ReadingReceiptNotifier;
use App\Application\Measurement\RegisterReadingHandler;
use App\Application\Measurement\RegisterReadingBatchHandler;
use App\Application\Measurement\SendReadingReceipt;
use App\Application\MaintenanceCircuit\CreateEquipmentWithInitialReading;
use App\Application\MaintenanceCircuit\DetectOverduePlans;
use App\Application\MaintenanceCircuit\GetCircuitOverview;
use App\Application\MaintenanceCircuit\RegisterReadingAndReevaluate;
use App\Application\MaintenanceCircuit\GeneratePreventiveOrderFromNotice;
use App\Application\MaintenanceCircuit\ClosePreventiveOrder;
use App\Application\PreventiveMaintenance\AsignarPlan;
use App\Application\PreventiveMaintenance\ActualizarPlan;
use App\Application\PreventiveMaintenance\DetectOverduePlansAutomatically;
use App\Application\PreventiveMaintenance\ConsultarVencimientos;
use App\Application\PreventiveMaintenance\ListPreventivePlansHandler;
use App\Application\PreventiveMaintenance\MaterializeSuggestedPlans;
use App\Application\PreventiveMaintenance\MaterializarAvisoVencido;
use App\Application\PreventiveMaintenance\RecalcularPlanTrasCierre;
use App\Application\PreventiveMaintenance\ReevaluateEquipmentAfterReading;
use App\Application\WorkOrders\StartWorkOrder;
use App\Application\Reports\GetMaintenanceReport;
use App\Application\Reports\GetReportCatalog;
use App\Application\Reports\GetTelemetryReliabilityReport;
use App\Application\Reports\ReportScopeFactory;
use App\Domain\Reports\TelemetryReadingReliability;
use App\Application\Organization\AssignUserCompanyHandler;
use App\Application\Organization\AssignUserRolesHandler;
use App\Application\Organization\CreateCompanyHandler;
use App\Application\Organization\CreateCompanyAdministratorHandler;
use App\Application\Organization\GetOrganizationOverview;
use App\Application\Organization\Port\OrganizationAdministrationPort;
use App\Application\Organization\Port\TenantAdministrationPort;
use App\Application\Organization\TenantAdministrationService;
use App\Application\Organization\UpdateCompanyHandler;
use App\Application\Notifications\CollectOperationalNotifications;
use App\Application\Notifications\CompositeOperationalNotificationEventSource;
use App\Application\Notifications\GetAutomationOverview;
use App\Application\Notifications\GetNotificationCenter;
use App\Application\Notifications\GetGlobalNotificationSettings;
use App\Application\Notifications\ManageNotificationPreferences;
use App\Application\Notifications\ManageWebPushSubscriptions;
use App\Application\Notifications\MarkNotificationRead;
use App\Application\Notifications\NotificationChannelPolicy;
use App\Application\Notifications\Port\GlobalNotificationSettingsStore;
use App\Application\Notifications\Port\DriverNotificationEligibilityReader;
use App\Application\Notifications\Port\DriverPhoneAuditReadModel;
use App\Application\Notifications\Port\NotificationChannelAvailability;
use App\Application\Notifications\Port\NotificationCronRateLimiter;
use App\Application\Notifications\NotificationDeliverySchedule;
use App\Application\Notifications\NotificationPreferenceResolution;
use App\Application\Notifications\NotificationRecipientScopePolicy;
use App\Application\Notifications\UserNotificationEmailPolicy;
use App\Application\Notifications\PublishNotifiableEvent;
use App\Application\Notifications\RunNotificationDispatch;
use App\Application\Notifications\RunNotificationCycle;
use App\Application\Notifications\SendWebPushTest;
use App\Application\Facturacion\ReconciliarComprobantesPendientes;
use App\Application\Notifications\UpdateGlobalNotificationSettings;
use App\Infrastructure\Audit\CodeIgniterAuditTrail;
use App\Infrastructure\Audit\CodeIgniterAuditTrailReadModel;
use App\Infrastructure\Organization\CodeIgniterOrganizationAdministration;
use App\Infrastructure\Organization\CodeIgniterTenantAdministration;
use App\Infrastructure\Notifications\CodeIgniterEmailNotificationGateway;
use App\Infrastructure\Notifications\CodeIgniterGlobalNotificationChannelAvailability;
use App\Infrastructure\Notifications\CodeIgniterGlobalNotificationSettingsStore;
use App\Infrastructure\Notifications\CodeIgniterNotificationCronRateLimiter;
use App\Infrastructure\Notifications\CodeIgniterNotificationDeliveryQueue;
use App\Infrastructure\Notifications\CodeIgniterWhatsAppNotificationDeliveryQueue;
use App\Infrastructure\Notifications\CodeIgniterDriverNotificationEligibilityReader;
use App\Infrastructure\Notifications\CodeIgniterNotificationPreferenceStore;
use App\Infrastructure\Notifications\CodeIgniterReadingReceiptNotifier;
use App\Infrastructure\Notifications\VogelWhatsAppApiGateway;
use App\Infrastructure\Notifications\CodeIgniterNotificationProcessControl;
use App\Infrastructure\Notifications\CodeIgniterNotificationRecipientResolver;
use App\Infrastructure\Notifications\CodeIgniterNotificationRepository;
use App\Infrastructure\Notifications\CodeIgniterAutomationOverviewReader;
use App\Infrastructure\Notifications\CodeIgniterDriverPhoneAuditReadModel;
use App\Infrastructure\Notifications\CodeIgniterNotificationUnitOfWork;
use App\Infrastructure\Notifications\CodeIgniterOperationalNotificationEventSource;
use App\Infrastructure\Telematic\WialonRemoteApiGateway;
use App\Application\Telematic\TestAutotracConnection;
use App\Application\Telematic\ConfigureAutotracIntegration;
use App\Infrastructure\Telematic\AutotracApiClient;
use App\Infrastructure\Telematic\AutotracFleetTelemetryGateway;
use App\Infrastructure\Telematic\AutotracSnapshotMapper;
use App\Infrastructure\Telematic\CodeIgniterAutotracIntegrationConfigurator;
use App\Application\Telematic\DiagnoseSilentUnits;
use App\Application\Telematic\GetAdminTelemetrySamples;
use App\Infrastructure\Telematic\CodeIgniterAdminTelemetrySamplesReader;
use App\Application\Telematic\ConfigureTelemetryIntegration;
use App\Application\Telematic\ManageTelemetryEquipmentLinks;
use App\Infrastructure\Telematic\CodeIgniterTelemetryIntegrationConfigurator;
use App\Infrastructure\Telematic\CodeIgniterTelemetryEquipmentUnitLinkManager;
use App\Application\Telematic\RecordTelemetrySnapshots;
use App\Application\Telematic\RegistrarMuestras;
use App\Application\Telematic\SincronizarBucketsTelemetria;
use App\Application\Telematic\Port\LectorHistoricoTelemetria;
use App\Application\Telematic\Port\SerieMuestrasReader;
use App\Application\Telematic\Port\FleetTelemetryGateway;
use App\Application\Telematic\Port\FleetTelemetryGatewayRegistry;
use App\Domain\Telematic\AgregadorBucketsTelemetria;
use App\Infrastructure\Telematic\CodeIgniterTelemetryIntegrationStore;
use App\Infrastructure\Telematic\CodeIgniterTelemetryIntegrationCatalog;
use App\Infrastructure\Telematic\CodeIgniterTelemetryBucketStore;
use App\Infrastructure\Telematic\CodeIgniterEquipmentTelemetryCatalog;
use App\Infrastructure\Telematic\CodeIgniterTelemetrySnapshotStore;
use App\Infrastructure\Telematic\CodeIgniterMuestraStore;
use App\Infrastructure\Telematic\CodeIgniterHistoricoMuestras;
use App\Infrastructure\Telematic\CodeIgniterHistoricoBuckets;
use App\Infrastructure\Telematic\ArchivoRespaldoBuckets;
use App\Infrastructure\Telematic\CodeIgniterBucketSerieMuestrasReader;
use App\Infrastructure\Telematic\CodeIgniterTelematicSerieMuestrasReader;
use App\Infrastructure\Telematic\ArchivoRespaldoMuestras;
use App\Infrastructure\Telematic\CodeIgniterFleetTelemetryGatewayRegistry;
use App\Infrastructure\Notifications\CodeIgniterWebPushSubscriptionStore;
use App\Infrastructure\Notifications\MinishlinkWebPushGateway;
use App\Infrastructure\Notifications\SystemNotificationClock;
use App\Infrastructure\Identity\CodeIgniterLoginAttemptLimiter;
use App\Infrastructure\AppShell\CodeIgniterAppShellReadModel;
use App\Infrastructure\Dashboard\CodeIgniterDashboardFinancialSummary;
use App\Infrastructure\Dashboard\CodeIgniterDashboardLatestReadings;
use App\Infrastructure\Dashboard\CodeIgniterDashboardOpenOrderStates;
use App\Infrastructure\Dashboard\CodeIgniterGlobalDashboardReadModel;
use App\Infrastructure\Dashboard\MaintenanceCircuitDashboardOverview;
use App\Infrastructure\Dashboard\PreventiveDashboardDuePlans;
use App\Infrastructure\Dashboard\SystemDashboardClock;
use App\Infrastructure\Importations\CodeIgniterAssetImportGateway;
use App\Infrastructure\Importations\CodeIgniterImportReferenceGateway;
use App\Infrastructure\Importations\CodeIgniterImportRepository;
use App\Infrastructure\Importations\CodeIgniterImportUnitOfWork;
use App\Infrastructure\Importations\CodeIgniterMeasurementImportGateway;
use App\Infrastructure\Expirations\CodeIgniterExpirationImportGateway;
use App\Infrastructure\Importations\CodeIgniterPreventiveLibraryTaskGateway;
use App\Infrastructure\Importations\CsvImportTemplateExporter;
use App\Infrastructure\Importations\LocalPrivateImportFileStorage;
use App\Infrastructure\Importations\NativeCsvSpreadsheetReader;
use App\Infrastructure\Importations\PhpSpreadsheetReader;
use App\Infrastructure\Importations\TsaExpirationWorkbookReader;
use App\Infrastructure\Importations\TsaUnitsWorkbookReader;
use App\Infrastructure\Assets\CodeIgniterBranchScope;
use App\Infrastructure\Assets\CodeIgniterAssetUnitOfWork;
use App\Infrastructure\Assets\CodeIgniterAssetCatalogReadModel;
use App\Infrastructure\Assets\CodeIgniterBrandRepository;
use App\Infrastructure\Assets\CodeIgniterEquipmentLifecycleRepository;
use App\Infrastructure\Assets\CodeIgniterEquipmentModelRepository;
use App\Infrastructure\Assets\CodeIgniterEquipmentReadModel;
use App\Infrastructure\Assets\CodeIgniterEquipmentRelationRepository;
use App\Infrastructure\Assets\CodeIgniterEquipmentRelationStatus;
use App\Infrastructure\Assets\CodeIgniterEquipmentRepository;
use App\Infrastructure\Assets\CodeIgniterEquipmentSearch;
use App\Infrastructure\Assets\CodeIgniterEquipmentTypeCatalog;
use App\Infrastructure\Assets\CodeIgniterEquipmentTypeChangeGuard;
use App\Infrastructure\Assets\CodeIgniterEquipmentWorkStatus;
use App\Infrastructure\Assets\EndroidEquipmentQrRenderer;
use App\Infrastructure\Assets\Attachment\CodeIgniterEquipmentAttachmentEquipmentScope;
use App\Infrastructure\Assets\Attachment\CodeIgniterEquipmentAttachmentReadModel;
use App\Infrastructure\Assets\Attachment\CodeIgniterEquipmentAttachmentRepository;
use App\Infrastructure\Assets\Attachment\CodeIgniterPrimaryEquipmentPhotoRepository;
use App\Infrastructure\Assets\Attachment\FileinfoEquipmentAttachmentInspector;
use App\Infrastructure\Assets\Attachment\LocalPrivateAttachmentStorage;
use App\Infrastructure\Assets\Attachment\GdPrimaryPhotoProcessor;
use App\Infrastructure\Assets\Attachment\SystemEquipmentAttachmentClock;
use App\Infrastructure\Measurement\CodeIgniterReadingCorrectionRepository;
use App\Infrastructure\Measurement\CodeIgniterReadingHistory;
use App\Infrastructure\Measurement\CodeIgniterReadingRepository;
use App\Infrastructure\Measurement\CodeIgniterUnitOfWork;
use App\Infrastructure\Measurement\SystemClock as MeasurementClock;
use App\Infrastructure\MaintenanceCircuit\CodeIgniterReadingPreventiveUnitOfWork;
use App\Infrastructure\MaintenanceCircuit\CodeIgniterCircuitOverview;
use App\Infrastructure\MaintenanceCircuit\CodeIgniterPreventiveOrderClosure;
use App\Infrastructure\MaintenanceCircuit\CodeIgniterPreventiveOrderFromNotice;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterMaintenanceNoticeRepository;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterPlanMantenimientoRepository;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterPreventiveAssetGateway;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterActiveCompanyCatalog;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterPreventivePlanReadModel;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterPreventiveTemplateGateway;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterPreventiveUnitOfWork;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterServiceTypeGateway;
use App\Infrastructure\PreventiveMaintenance\SystemClock;
use App\Infrastructure\WorkOrders\CodeIgniterWorkOrderRepository;
use App\Infrastructure\WorkOrders\CodeIgniterWorkOrderTransaction;
use App\Infrastructure\WorkOrders\SystemClock as WorkOrderClock;
use App\Infrastructure\Reports\CodeIgniterMaintenanceReportReadModel;
use App\Infrastructure\Reports\CodeIgniterTelemetryReliabilityDataReader;
use App\Infrastructure\Reports\SystemReportClock;
use App\Domain\PreventiveMaintenance\EvaluadorVencimiento;
use App\Domain\PreventiveMaintenance\ResolverPlantillasCompatibles;
use App\Presentation\AppShellPayload;
use App\Presentation\AdministrationPayload;
use App\Presentation\OperationsPayload;
use App\Presentation\PreventivePlansPayload;
use App\Application\ReadingControl\AcceptTelemetryReading;
use App\Application\ReadingControl\ClaimReadingReminder;
use App\Application\ReadingControl\ListReadingControl;
use App\Application\ReadingControl\Port\TelemetryReadingLookup;
use App\Infrastructure\ReadingControl\CodeIgniterTelemetryReadingLookup;
use App\Application\Measurement\ReviewReadingEvidence;
use App\Application\Measurement\Port\AiDiscrepancyMetrics;
use App\Application\Measurement\Port\AiOdometerQualityReadModel;
use App\Infrastructure\Measurement\CodeIgniterReadingEvidenceReviewRepository;
use App\Infrastructure\Measurement\CodeIgniterAiDiscrepancyMetrics;
use App\Infrastructure\Measurement\CodeIgniterAiOdometerQualityReadModel;
use App\Application\ReadingControl\Port\Clock as ReadingControlClock;
use App\Presentation\QuickReadingsPayload;
use App\Presentation\ReadingControl\ReadingControlPayload;
use App\Infrastructure\ReadingControl\SystemClock as ReadingControlSystemClock;
use CodeIgniter\Config\BaseService;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * This file holds any application-specific services, or service overrides
 * that you might need. An example has been included with the general
 * method format you should use for your service methods. For more examples,
 * see the core Services file at system/Config/Services.php.
 */
class Services extends BaseService
{
    public static function customerImports(bool $getShared = true): \App\Application\Customers\CustomerImports
    {
        if ($getShared) {
            return static::getSharedInstance('customerImports');
        }
        $db = db_connect();
        return new \App\Application\Customers\CustomerImports(
            new \App\Infrastructure\Customers\CodeIgniterCustomerImportStore($db),
            new \App\Infrastructure\Customers\CustomerCsvReader(),
            new \App\Infrastructure\Importations\CodeIgniterImportUnitOfWork($db),
        );
    }

    public static function previewLocalities(bool $getShared = true): \App\Application\Geography\PreviewLocalities
    {
        if ($getShared) {
            return static::getSharedInstance('previewLocalities');
        }

        return new \App\Application\Geography\PreviewLocalities();
    }

    public static function normalizedLocalityCsvReader(bool $getShared = true): \App\Infrastructure\Geography\NormalizedLocalityCsvReader
    {
        if ($getShared) {
            return static::getSharedInstance('normalizedLocalityCsvReader');
        }

        return new \App\Infrastructure\Geography\NormalizedLocalityCsvReader();
    }

    public static function importLocalities(bool $getShared = true): \App\Application\Geography\ImportLocalities
    {
        if ($getShared) {
            return static::getSharedInstance('importLocalities');
        }

        return new \App\Application\Geography\ImportLocalities(
            new \App\Infrastructure\Geography\CodeIgniterLocalityCatalogImportStore(
                db_connect(),
                new \App\Domain\Geography\PrincipalLocalityPolicy(
                    config('LocalityCatalog')->brazilPrincipalMunicipalityCodes,
                ),
            ),
        );
    }

    public static function tripImports(bool $getShared = true): \App\Application\TripImports\TripImports
    {
        if ($getShared) {
            return static::getSharedInstance('tripImports');
        }
        $db = db_connect();

        return new \App\Application\TripImports\TripImports(
            new \App\Infrastructure\TripImports\LegacyTripPackageReader(),
            new \App\Infrastructure\TripImports\LegacyTripRowMapper(),
            new \App\Infrastructure\TripImports\LegacyTripInvoiceMapper(),
            new \App\Application\TripImports\InvoiceTripMatcher(),
            new \App\Infrastructure\TripImports\CodeIgniterTripImportStore($db),
            static::privateImportStorage(),
            new \App\Infrastructure\Importations\CodeIgniterImportUnitOfWork($db),
            new \App\Domain\TripImports\TripBranchClassifier(),
        );
    }

    public static function invoiceReviewReadModel(bool $getShared = true): \App\Infrastructure\TripImports\CodeIgniterInvoiceReviewReadModel
    {
        if ($getShared) {
            return static::getSharedInstance('invoiceReviewReadModel');
        }

        return new \App\Infrastructure\TripImports\CodeIgniterInvoiceReviewReadModel(
            db_connect(),
            new \App\Application\TripImports\InvoiceTripMatcher(),
        );
    }

    public static function reviewTripInvoices(bool $getShared = true): \App\Application\TripImports\ReviewTripInvoices
    {
        if ($getShared) {
            return static::getSharedInstance('reviewTripInvoices');
        }

        $db = db_connect();

        return new \App\Application\TripImports\ReviewTripInvoices(
            static::invoiceReviewReadModel(false),
            new \App\Infrastructure\TripImports\CodeIgniterTripImportStore($db),
        );
    }

    public static function preventivePlansPayload(bool $getShared = true): PreventivePlansPayload
    {
        if ($getShared) {
            return static::getSharedInstance('preventivePlansPayload');
        }

        return new PreventivePlansPayload();
    }

    public static function listPreventivePlans(bool $getShared = true): ListPreventivePlansHandler
    {
        if ($getShared) {
            return static::getSharedInstance('listPreventivePlans');
        }

        return new ListPreventivePlansHandler(
            new CodeIgniterPreventivePlanReadModel(db_connect()),
            new EvaluadorVencimiento(),
            new SystemClock(),
        );
    }

    public static function operationsPayload(bool $getShared = true): OperationsPayload
    {
        if ($getShared) {
            return static::getSharedInstance('operationsPayload');
        }

        return new OperationsPayload();
    }

    public static function administrationPayload(bool $getShared = true): AdministrationPayload
    {
        if ($getShared) {
            return static::getSharedInstance('administrationPayload');
        }

        return new AdministrationPayload();
    }

    public static function maintenanceReport(bool $getShared = true): GetMaintenanceReport
    {
        if ($getShared) {
            return static::getSharedInstance('maintenanceReport');
        }

        return new GetMaintenanceReport(
            new CodeIgniterMaintenanceReportReadModel(db_connect()),
            new SystemReportClock(),
        );
    }

    public static function reportCatalog(bool $getShared = true): GetReportCatalog
    {
        if ($getShared) {
            return static::getSharedInstance('reportCatalog');
        }

        return new GetReportCatalog();
    }

    public static function telemetryReliabilityReport(bool $getShared = true): GetTelemetryReliabilityReport
    {
        if ($getShared) {
            return static::getSharedInstance('telemetryReliabilityReport');
        }

        return new GetTelemetryReliabilityReport(
            new CodeIgniterTelemetryReliabilityDataReader(db_connect()),
            new ReportScopeFactory(new SystemReportClock()),
            new TelemetryReadingReliability(),
        );
    }

    public static function globalNotificationSettingsStore(bool $getShared = true): GlobalNotificationSettingsStore
    {
        if ($getShared) {
            return static::getSharedInstance('globalNotificationSettingsStore');
        }

        return new CodeIgniterGlobalNotificationSettingsStore(db_connect());
    }

    public static function globalNotificationSettings(bool $getShared = true): GetGlobalNotificationSettings
    {
        if ($getShared) {
            return static::getSharedInstance('globalNotificationSettings');
        }

        return new GetGlobalNotificationSettings(static::globalNotificationSettingsStore(false));
    }

    public static function updateGlobalNotificationSettings(bool $getShared = true): UpdateGlobalNotificationSettings
    {
        if ($getShared) {
            return static::getSharedInstance('updateGlobalNotificationSettings');
        }

        return new UpdateGlobalNotificationSettings(static::globalNotificationSettingsStore(false));
    }

    public static function globalNotificationEmailGateway(bool $getShared = true): CodeIgniterEmailNotificationGateway
    {
        if ($getShared) {
            return static::getSharedInstance('globalNotificationEmailGateway');
        }

        return new CodeIgniterEmailNotificationGateway(
            static::notificationClock(false),
            static::globalNotificationSettingsStore(false),
        );
    }

    public static function notificationClock(bool $getShared = true): SystemNotificationClock
    {
        if ($getShared) {
            return static::getSharedInstance('notificationClock');
        }

        return new SystemNotificationClock();
    }

    public static function notificationCycle(bool $getShared = true): RunNotificationCycle
    {
        if ($getShared) {
            return static::getSharedInstance('notificationCycle');
        }

        return new RunNotificationCycle(
            static::detectOverduePlansAutomatically(),
            static::operationalNotificationCollector(),
            static::notificationDispatch(),
            static::notificationClock(),
            static::managementReports(false),
            static::managementReadingReport(false),
            static::notifyAdminsMissingDriverPhones(false),
            static::telematicRefreshesForAllCompanies(),
            static::notificationProcessControl(false),
            static::automationExecutionRecorder(false),
            static::reconciliarComprobantesPendientes(false),
        );
    }

    public static function notificationProcessControl(bool $getShared = true): \App\Infrastructure\Notifications\CodeIgniterNotificationProcessControl
    {
        if ($getShared) {
            return static::getSharedInstance('notificationProcessControl');
        }

        return new \App\Infrastructure\Notifications\CodeIgniterNotificationProcessControl(static::notificationClock(false), db_connect());
    }

    public static function automationExecutionRecorder(bool $getShared = true): \App\Infrastructure\Notifications\CodeIgniterAutomationExecutionRecorder
    {
        if ($getShared) {
            return static::getSharedInstance('automationExecutionRecorder');
        }

        return new \App\Infrastructure\Notifications\CodeIgniterAutomationExecutionRecorder(static::notificationClock(false), db_connect());
    }

    public static function automationOverview(bool $getShared = true): GetAutomationOverview
    {
        if ($getShared) {
            return static::getSharedInstance('automationOverview');
        }

        return new GetAutomationOverview(static::automationOverviewReader(false));
    }

    public static function automationOverviewReader(bool $getShared = true): \App\Infrastructure\Notifications\CodeIgniterAutomationOverviewReader
    {
        if ($getShared) {
            return static::getSharedInstance('automationOverviewReader');
        }

        return new CodeIgniterAutomationOverviewReader(db_connect());
    }

    public static function notifyAdminsMissingDriverPhones(bool $getShared = true): \App\Application\Notifications\NotifyAdminsMissingDriverPhones
    {
        if ($getShared) {
            return static::getSharedInstance('notifyAdminsMissingDriverPhones');
        }

        return new \App\Application\Notifications\NotifyAdminsMissingDriverPhones(
            static::notificationRepository(false),
            static::notificationClock(false),
            static::whatsAppGateway(false),
            static::driverPhoneAuditReadModel(false),
        );
    }

    public static function driverPhoneAuditReadModel(bool $getShared = true): DriverPhoneAuditReadModel
    {
        if ($getShared) {
            return static::getSharedInstance('driverPhoneAuditReadModel');
        }

        return new CodeIgniterDriverPhoneAuditReadModel(db_connect());
    }

    public static function managementReports(bool $getShared = true): \App\Application\Notifications\ScheduleManagementReports
    {
        if ($getShared) {
            return static::getSharedInstance('managementReports');
        }

        $db = db_connect();

        return new \App\Application\Notifications\ScheduleManagementReports(
            static::notificationClock(false),
            $db,
            (int) env('alerts.lecturasVencidasDias', 30),
            new \App\Infrastructure\Notifications\CodeIgniterTelemetrySensorIssueSummaryReader($db),
        );
    }

    public static function managementReadingReport(bool $getShared = true): \App\Application\Notifications\ScheduleManagementReadingReport
    {
        if ($getShared) {
            return static::getSharedInstance('managementReadingReport');
        }

        $db = db_connect();

        return new \App\Application\Notifications\ScheduleManagementReadingReport(
            static::notificationClock(false),
            new \App\Infrastructure\Notifications\CodeIgniterManagementReadingReportSettingsReadModel($db),
            new \App\Infrastructure\Notifications\CodeIgniterReadingComplianceReadModel($db),
            new \App\Application\Notifications\ReadingComplianceReportMessageBuilder(),
            static::whatsAppNotificationDeliveryQueue(false),
            static::whatsAppGateway(false),
            static::globalNotificationSettingsStore(false),
            // El umbral por defecto es el mismo que usa el tablero (7 dias). El
            // valor global queda como respaldo para empresas que todavia no
            // configuren su propio campo.
            (int) env('alerts.lecturasVencidasDias', 7),
            base_url('mantenimiento/lecturas/control'),
        );
    }

    public static function notificationCronRateLimiter(bool $getShared = true): NotificationCronRateLimiter
    {
        if ($getShared) {
            return static::getSharedInstance('notificationCronRateLimiter');
        }

        return new CodeIgniterNotificationCronRateLimiter(
            service('throttler'),
            (int) env('alerts.webCronRateLimit', 6),
            (int) env('alerts.webCronRateWindowSeconds', 60),
        );
    }

    public static function notificationRepository(bool $getShared = true): CodeIgniterNotificationRepository
    {
        if ($getShared) {
            return static::getSharedInstance('notificationRepository');
        }

        return new CodeIgniterNotificationRepository(db_connect());
    }

    public static function notificationPreferenceStore(bool $getShared = true): CodeIgniterNotificationPreferenceStore
    {
        if ($getShared) {
            return static::getSharedInstance('notificationPreferenceStore');
        }

        return new CodeIgniterNotificationPreferenceStore(
            static::notificationClock(false),
            new NotificationPreferenceResolution(),
            db_connect(),
        );
    }

    public static function notificationDeliveryQueue(bool $getShared = true): CodeIgniterNotificationDeliveryQueue
    {
        if ($getShared) {
            return static::getSharedInstance('notificationDeliveryQueue');
        }

        return new CodeIgniterNotificationDeliveryQueue(
            static::notificationClock(false),
            new NotificationDeliverySchedule(),
            new NotificationChannelPolicy(),
            static::notificationChannelAvailability(false),
            (string) env('alerts.dailyRunTime', '07:00'),
            db_connect(),
            new UserNotificationEmailPolicy(),
        );
    }

    public static function notificationChannelAvailability(bool $getShared = true): NotificationChannelAvailability
    {
        if ($getShared) {
            return static::getSharedInstance('notificationChannelAvailability');
        }

        return new CodeIgniterGlobalNotificationChannelAvailability(static::globalNotificationSettingsStore(false));
    }

    public static function webPushSubscriptionStore(bool $getShared = true): CodeIgniterWebPushSubscriptionStore
    {
        if ($getShared) {
            return static::getSharedInstance('webPushSubscriptionStore');
        }

        return new CodeIgniterWebPushSubscriptionStore(static::notificationClock(false), db_connect());
    }

    public static function webPushGateway(bool $getShared = true): MinishlinkWebPushGateway
    {
        if ($getShared) {
            return static::getSharedInstance('webPushGateway');
        }

        $settings = static::globalNotificationSettingsStore(false)->get();

        return new MinishlinkWebPushGateway(
            static::webPushSubscriptionStore(),
            (bool) ($settings['webpush_enabled'] ?? false),
            trim((string) ($settings['webpush_subject'] ?? '')),
            trim((string) ($settings['webpush_public_key'] ?? '')),
            trim((string) ($settings['webpush_private_key'] ?? '')),
        );
    }

    public static function whatsAppGateway(bool $getShared = true): VogelWhatsAppApiGateway
    {
        if ($getShared) {
            return static::getSharedInstance('whatsAppGateway');
        }

        $settings = static::globalNotificationSettingsStore(false)->get();

        return new VogelWhatsAppApiGateway(
            (bool) ($settings['whatsapp_enabled'] ?? false),
            trim((string) ($settings['whatsapp_api_url'] ?? '')),
            trim((string) ($settings['whatsapp_api_key'] ?? '')),
            trim((string) ($settings['whatsapp_instance_id'] ?? 'default')),
            max(1, (int) env('whatsapp.timeoutSeconds', 15)),
        );
    }

    public static function driverNotificationEligibilityReader(bool $getShared = true): DriverNotificationEligibilityReader
    {
        if ($getShared) {
            return static::getSharedInstance('driverNotificationEligibilityReader');
        }

        return new CodeIgniterDriverNotificationEligibilityReader(db_connect());
    }

    public static function whatsAppNotificationDeliveryQueue(bool $getShared = true): CodeIgniterWhatsAppNotificationDeliveryQueue
    {
        if ($getShared) {
            return static::getSharedInstance('whatsAppNotificationDeliveryQueue');
        }

        return new CodeIgniterWhatsAppNotificationDeliveryQueue(
            static::notificationClock(false),
            static::whatsAppGateway(false),
            static::globalNotificationSettingsStore(false),
            db_connect(),
            static::driverNotificationEligibilityReader(false),
            static::auditTrail(false),
            eventSource: new CodeIgniterOperationalNotificationEventSource(
                static::notificationClock(false),
                (int) env('alerts.lecturasVencidasDias', 30),
                (int) env('alerts.ordenDemoradaDias', 5),
                2,
                db_connect(),
            ),
        );
    }

    public static function notificationRecipients(bool $getShared = true): CodeIgniterNotificationRecipientResolver
    {
        if ($getShared) {
            return static::getSharedInstance('notificationRecipients');
        }

        return new CodeIgniterNotificationRecipientResolver(new NotificationRecipientScopePolicy(), new UserNotificationEmailPolicy(), db_connect());
    }

    public static function notificationUnitOfWork(bool $getShared = true): CodeIgniterNotificationUnitOfWork
    {
        if ($getShared) {
            return static::getSharedInstance('notificationUnitOfWork');
        }

        return new CodeIgniterNotificationUnitOfWork(db_connect());
    }

    public static function publishNotifiableEvent(bool $getShared = true): PublishNotifiableEvent
    {
        if ($getShared) {
            return static::getSharedInstance('publishNotifiableEvent');
        }

        return new PublishNotifiableEvent(
            static::notificationRecipients(false),
            static::notificationRepository(false),
            static::notificationPreferenceStore(false),
            static::notificationDeliveryQueue(false),
            static::notificationUnitOfWork(false),
            static::whatsAppNotificationDeliveryQueue(false),
        );
    }

    /**
     * Diagnóstico de cobertura de telemetría.
     *
     * Sin candado de entorno: el interruptor por cliente es
     * `integraciones_telemetria.activo`, que se cambia en la base. Un flag en
     * `.env` obligaría a desplegar para prenderlo, y en producción el `.env`
     * viaja con un deploy por FTPS. Si no hay integraciones, el diagnóstico
     * simplemente no encuentra nada que evaluar.
     *
     * El token ya no vive en el entorno: se resuelve y descifra por
     * integración desde `integraciones_telemetria`. Eso permite que cada
     * empresa tenga su propia cuenta y su propio ciclo de renovación.
     */
    public static function telematicAlertDiagnostics(int $companyId, bool $getShared = true): DiagnoseSilentUnits
    {
        if ($getShared) {
            return static::getSharedInstance('telematicAlertDiagnostics.' . $companyId);
        }

        $integrations = new CodeIgniterTelemetryIntegrationCatalog(db_connect());

        return new DiagnoseSilentUnits(
            new CodeIgniterEquipmentTelemetryCatalog($integrations, db_connect()),
            $integrations,
            self::telematicGatewayRegistry(),
            static::notificationClock(false),
            $companyId,
            (int) env('WIALON_SILENCE_HOURS', 24),
        );
    }

    /**
     * Ingesta de instantáneas de telemetría. Corre antes de evaluar las
     * alertas para que la ficha y el mapa tengan contra qué leer, sin llamar
     * al proveedor en cada visita de pantalla.
     */
    public static function telematicSnapshotRecorder(int $companyId, bool $getShared = true): RecordTelemetrySnapshots
    {
        if ($getShared) {
            return static::getSharedInstance('telematicSnapshotRecorder.' . $companyId);
        }

        $integrations = new CodeIgniterTelemetryIntegrationCatalog(db_connect());
        $registry = self::telematicGatewayRegistry();

        return new RecordTelemetrySnapshots(
            new CodeIgniterEquipmentTelemetryCatalog($integrations, db_connect()),
            $integrations,
            $registry,
            new CodeIgniterTelemetrySnapshotStore(db_connect()),
            new RegistrarMuestras(new CodeIgniterMuestraStore(db_connect())),
            static::notificationClock(false),
            $companyId,
            self::telemetryBucketSynchronizer(db_connect(), $registry),
        );
    }

    public static function muestrasHistorico(): CodeIgniterHistoricoMuestras
    {
        return new CodeIgniterHistoricoMuestras(db_connect());
    }

    public static function muestrasRespaldo(): ArchivoRespaldoMuestras
    {
        return new ArchivoRespaldoMuestras();
    }

    public static function muestrasBucketsHistorico(): CodeIgniterHistoricoBuckets
    {
        return new CodeIgniterHistoricoBuckets(db_connect());
    }

    public static function muestrasBucketsRespaldo(): ArchivoRespaldoBuckets
    {
        return new ArchivoRespaldoBuckets();
    }

    public static function serieMuestras(bool $getShared = true): SerieMuestrasReader
    {
        if ($getShared) {
            return static::getSharedInstance('serieMuestras');
        }

        $db = db_connect();

        return new CodeIgniterTelematicSerieMuestrasReader(
            new CodeIgniterHistoricoMuestras($db),
            new CodeIgniterBucketSerieMuestrasReader($db),
        );
    }

    public static function adminTelemetrySamples(): GetAdminTelemetrySamples
    {
        return new GetAdminTelemetrySamples(new CodeIgniterAdminTelemetrySamplesReader(db_connect()));
    }

    private static function telematicGatewayRegistry(): CodeIgniterFleetTelemetryGatewayRegistry
    {
        $store = new CodeIgniterTelemetryIntegrationStore(db_connect());

        return new CodeIgniterFleetTelemetryGatewayRegistry([
            FleetTelemetryGatewayRegistry::PROVIDER_WIALON => static fn (): FleetTelemetryGateway => new WialonRemoteApiGateway(
                $store,
                (int) env('WIALON_TIMEOUT_SECONDS', 30),
            ),
            FleetTelemetryGatewayRegistry::PROVIDER_AUTOTRAC => static fn (): FleetTelemetryGateway => new AutotracFleetTelemetryGateway(
                $store,
                new AutotracApiClient((int) env('AUTOTRAC_TIMEOUT_SECONDS', 30)),
                new AutotracSnapshotMapper(),
            ),
        ]);
    }

    private static function telemetryBucketSynchronizer(
        \CodeIgniter\Database\BaseConnection $db,
        FleetTelemetryGatewayRegistry $registry,
    ): ?SincronizarBucketsTelemetria {
        if (! $registry->supports(FleetTelemetryGatewayRegistry::PROVIDER_WIALON)) {
            return null;
        }

        $gateway = $registry->forProvider(FleetTelemetryGatewayRegistry::PROVIDER_WIALON);
        if (! $gateway instanceof LectorHistoricoTelemetria) {
            return null;
        }

        return new SincronizarBucketsTelemetria(
            $gateway,
            new CodeIgniterTelemetryBucketStore($db),
            new AgregadorBucketsTelemetria(),
        );
    }

    /**
     * Refresco manual de la telemetría, el mismo que dispara el botón.
     *
     * Sin candado de entorno, a propósito: el botón tiene que funcionar
     * igual en staging y en Ferozo, y en producción un flag en `.env`
     * obligaría a un deploy por FTPS para prenderlo. El interruptor real es
     * `integraciones_telemetria.activo`. Sin integraciones, el caso de uso
     * responde con un mensaje claro en vez de romperse.
     */
    public static function telemetryRefresh(?int $companyId, bool $getShared = true): \App\Application\Telematic\RefreshTelemetryNow
    {
        if ($companyId === null) {
            $companyId = 0;
        }

        if ($getShared) {
            return static::getSharedInstance('telemetryRefresh.' . $companyId);
        }

        $db = db_connect();
        $integrations = new CodeIgniterTelemetryIntegrationCatalog($db);
        $registry = self::telematicGatewayRegistry();
        $clock = static::notificationClock(false);

        return new \App\Application\Telematic\RefreshTelemetryNow(
            $integrations,
            new RecordTelemetrySnapshots(
                new CodeIgniterEquipmentTelemetryCatalog($integrations, $db),
                $integrations,
                $registry,
                new CodeIgniterTelemetrySnapshotStore($db),
                new RegistrarMuestras(new CodeIgniterMuestraStore($db)),
                $clock,
                $companyId,
                self::telemetryBucketSynchronizer($db, $registry),
            ),
            new DiagnoseSilentUnits(
                new CodeIgniterEquipmentTelemetryCatalog($integrations, $db),
                $integrations,
                $registry,
                $clock,
                $companyId,
                (int) env('WIALON_SILENCE_HOURS', 24),
            ),
            static::publishNotifiableEvent(false),
            new \App\Infrastructure\Telematic\CodeIgniterTelemetryRefreshGuard($db),
            $clock,
            $companyId,
        );
    }

    public static function configureTelemetryIntegration(bool $getShared = true): ConfigureTelemetryIntegration
    {
        if ($getShared) {
            return static::getSharedInstance('configureTelemetryIntegration');
        }

        return new ConfigureTelemetryIntegration(new CodeIgniterTelemetryIntegrationConfigurator(db_connect()));
    }

    public static function testAutotracConnection(bool $getShared = true): TestAutotracConnection
    {
        if ($getShared) {
            return static::getSharedInstance('testAutotracConnection');
        }

        return new TestAutotracConnection(new AutotracApiClient((int) env('AUTOTRAC_TIMEOUT_SECONDS', 30)));
    }

    public static function configureAutotracIntegration(bool $getShared = true): ConfigureAutotracIntegration
    {
        if ($getShared) {
            return static::getSharedInstance('configureAutotracIntegration');
        }

        $api = new AutotracApiClient((int) env('AUTOTRAC_TIMEOUT_SECONDS', 30));

        return new ConfigureAutotracIntegration(new CodeIgniterAutotracIntegrationConfigurator($api, db_connect()));
    }

    public static function manageTelemetryEquipmentLinks(bool $getShared = true): ManageTelemetryEquipmentLinks
    {
        if ($getShared) {
            return static::getSharedInstance('manageTelemetryEquipmentLinks');
        }

        return new ManageTelemetryEquipmentLinks(new CodeIgniterTelemetryEquipmentUnitLinkManager(db_connect()));
    }

    /**
 * Lectura de la última instantánea de un equipo, para la ficha.
 */
public static function getEquipmentTelemetry(bool $getShared = true): \App\Application\Telematic\GetEquipmentTelemetry
    {
        if ($getShared) {
            return static::getSharedInstance('getEquipmentTelemetry');
        }

        return new \App\Application\Telematic\GetEquipmentTelemetry(
            new \App\Infrastructure\Telematic\CodeIgniterTelemetrySnapshotReader(db_connect()),
        );
    }

    /**
     * Conciliación de combustible: litros declarados por el chofer contra
     * cargas vistas por el sensor del tanque. Los viajes llegan por el
     * contrato `ViajesDeclaradosReader`, cuyo adaptador es del contexto Viajes.
     */
    public static function conciliacionCombustible(bool $getShared = true): \App\Application\Telematic\GetConciliacionCombustible
    {
        if ($getShared) {
            return static::getSharedInstance('conciliacionCombustible');
        }

        return new \App\Application\Telematic\GetConciliacionCombustible(
            new \App\Infrastructure\Trips\CodeIgniterViajesDeclaradosReader(db_connect()),
            static::serieMuestras(false),
            static::notificationClock(false),
        );
    }

    /** Uso de la flota, excesos de velocidad y cortes de la telemetría. */
    public static function usoFlota(bool $getShared = true): \App\Application\Telematic\GetUsoFlota
    {
        if ($getShared) {
            return static::getSharedInstance('usoFlota');
        }

        return new \App\Application\Telematic\GetUsoFlota(
            new \App\Infrastructure\Telematic\CodeIgniterFleetTelemetryBoardReader(db_connect()),
            static::serieMuestras(false),
            static::notificationClock(false),
        );
    }

    /**
     * Services estimados por GPS: el próximo service de cada plan por km con
     * los km que sumó el GPS desde la última lectura. La lectura vigente la
     * responde Medición y el odómetro del GPS, Telemetría.
     */
    public static function servicesEstimadosPorGps(bool $getShared = true): \App\Application\PreventiveMaintenance\GetServicesEstimadosPorGps
    {
        if ($getShared) {
            return static::getSharedInstance('servicesEstimadosPorGps');
        }

        $db = db_connect();

        return new \App\Application\PreventiveMaintenance\GetServicesEstimadosPorGps(
            new CodeIgniterPreventivePlanReadModel($db),
            new \App\Infrastructure\Measurement\CodeIgniterLecturaKmVigenteReader($db),
            new \App\Infrastructure\Telematic\SerieOdometroGpsReader(static::serieMuestras(false)),
            new SystemClock(),
        );
    }

    /**
     * Tablero de flota de Gerencial: coordina uso de la flota, conciliación de
     * combustible y services estimados, y calcula solo la pestaña activa.
     */
    public static function tableroFlota(bool $getShared = true): \App\Application\Gerencial\GetTableroFlota
    {
        if ($getShared) {
            return static::getSharedInstance('tableroFlota');
        }

        return new \App\Application\Gerencial\GetTableroFlota(
            static::usoFlota(false),
            static::conciliacionCombustible(false),
            static::servicesEstimadosPorGps(false),
            new \App\Infrastructure\Telematic\CodeIgniterFleetTelemetryBoardReader(db_connect()),
        );
    }

    /**
     * Resultado de los viajes operativos cerrados en un período, para Gerencial.
     */
    public static function getClosedTripResults(bool $getShared = true): \App\Application\Trips\GetClosedTripResults
    {
        if ($getShared) {
            return static::getSharedInstance('getClosedTripResults');
        }

        return new \App\Application\Trips\GetClosedTripResults(
            new \App\Infrastructure\Trips\CodeIgniterClosedTripResultReadModel(db_connect()),
        );
    }

    /**
     * Resultado de viajes cerrados + costos de mantenimiento de OT finalizadas.
     * El read model de OT es de Gerencial; la regla de costo vive en WorkOrders.
     */
    public static function getTripsResultWithMaintenance(bool $getShared = true): \App\Application\Gerencial\GetTripsResultWithMaintenance
    {
        if ($getShared) {
            return static::getSharedInstance('getTripsResultWithMaintenance');
        }

        return new \App\Application\Gerencial\GetTripsResultWithMaintenance(
            static::getClosedTripResults(false),
            new \App\Infrastructure\Gerencial\CodeIgniterMaintenanceCostReadModel(db_connect()),
        );
    }

    public static function listMaintenanceObservations(bool $getShared = true): \App\Application\Gerencial\ListMaintenanceObservations
    {
        if ($getShared) {
            return static::getSharedInstance('listMaintenanceObservations');
        }

        return new \App\Application\Gerencial\ListMaintenanceObservations(
            new \App\Infrastructure\Gerencial\CodeIgniterMaintenanceCostReadModel(db_connect()),
        );
    }

    public static function reporteConsumoFlota(bool $getShared = true): \App\Application\Telematic\GetReporteConsumoFlota
    {
        if ($getShared) {
            return static::getSharedInstance('reporteConsumoFlota');
        }

        $db = db_connect();

        // La política **no** se resuelve acá: depende de la empresa, y quien
        // conoce la empresa es el caso de uso, con su actor. Si se inyectara
        // un default fijo, los umbrales configurados de una empresa nunca se
        // aplicarían.
        return new \App\Application\Telematic\GetReporteConsumoFlota(
            new \App\Infrastructure\Telematic\CodeIgniterFleetTelemetryBoardReader($db),
            new \App\Application\Telematic\CalcularConsumoPorEquipo(static::serieMuestras(false)),
            new \App\Infrastructure\Telematic\CodeIgniterConsumoConfigStore($db),
            static::notificationClock(false),
        );
    }

    public static function consumoConfig(): \App\Application\Telematic\Port\ConsumoConfigStore
    {
        return new \App\Infrastructure\Telematic\CodeIgniterConsumoConfigStore(db_connect());
    }

    public static function fleetTelemetryBoard(bool $getShared = true): \App\Application\Telematic\GetFleetTelemetryBoard
    {
        if ($getShared) {
            return static::getSharedInstance('fleetTelemetryBoard');
        }

        $db = db_connect();

        return new \App\Application\Telematic\GetFleetTelemetryBoard(
            new \App\Infrastructure\Telematic\CodeIgniterFleetTelemetryBoardReader($db),
            static::notificationClock(false),
        );
    }

    public static function fleetTelemetryDiagnostic(bool $getShared = true): \App\Application\Telematic\GetFleetTelemetryDiagnostic
    {
        if ($getShared) {
            return static::getSharedInstance('fleetTelemetryDiagnostic');
        }

        $db = db_connect();
        $series = static::serieMuestras(false);

        return new \App\Application\Telematic\GetFleetTelemetryDiagnostic(
            new \App\Infrastructure\Telematic\CodeIgniterFleetTelemetryBoardReader($db),
            $series,
            new \App\Application\Telematic\CalcularConsumoPorEquipo($series),
            new \App\Infrastructure\Telematic\CodeIgniterConsumoConfigStore($db),
            static::notificationClock(false),
        );
    }

    public static function operationalNotificationCollector(bool $getShared = true): CollectOperationalNotifications
    {
        if ($getShared) {
            return static::getSharedInstance('operationalNotificationCollector');
        }

        $sources = [
            new CodeIgniterOperationalNotificationEventSource(
                static::notificationClock(false),
                (int) env('alerts.lecturasVencidasDias', 30),
                (int) env('alerts.ordenDemoradaDias', 5),
                2,
                db_connect(),
            ),
        ];

        return new CollectOperationalNotifications(
            new CompositeOperationalNotificationEventSource($sources),
            static::publishNotifiableEvent(false),
        );
    }

    /** @return list<\App\Application\Telematic\RefreshTelemetryNow> */
    private static function telematicRefreshesForAllCompanies(): array
    {
        $db = db_connect();

        if (! $db->tableExists('integraciones_telemetria')) {
            return [];
        }

        $empresas = $db->table('integraciones_telemetria')
            ->select('empresa_id')
            ->where('activo', 1)
            ->groupBy('empresa_id')
            ->get()
            ->getResultArray();

        $refreshes = [];
        foreach ($empresas as $fila) {
            $refreshes[] = static::telemetryRefresh((int) $fila['empresa_id'], false);
        }

        return $refreshes;
    }

    public static function proactiveAssistantBriefing(bool $getShared = true): \App\Application\Chatbot\GetProactiveAssistantBriefing
    {
        if ($getShared) {
            return static::getSharedInstance('proactiveAssistantBriefing');
        }

        return new \App\Application\Chatbot\GetProactiveAssistantBriefing(
            new CodeIgniterOperationalNotificationEventSource(
                static::notificationClock(false),
                (int) env('alerts.lecturasVencidasDias', 30),
                (int) env('alerts.ordenDemoradaDias', 5),
                2,
                db_connect(),
            ),
        );
    }

    public static function notificationCenter(bool $getShared = true): GetNotificationCenter
    {
        if ($getShared) {
            return static::getSharedInstance('notificationCenter');
        }

        return new GetNotificationCenter(static::notificationRepository(false));
    }

    public static function markNotificationRead(bool $getShared = true): MarkNotificationRead
    {
        if ($getShared) {
            return static::getSharedInstance('markNotificationRead');
        }

        return new MarkNotificationRead(static::notificationRepository(false), static::notificationClock(false));
    }

    public static function notificationPreferences(bool $getShared = true): ManageNotificationPreferences
    {
        if ($getShared) {
            return static::getSharedInstance('notificationPreferences');
        }

        return new ManageNotificationPreferences(static::notificationPreferenceStore(false));
    }

    public static function webPushSubscriptions(bool $getShared = true): ManageWebPushSubscriptions
    {
        if ($getShared) {
            return static::getSharedInstance('webPushSubscriptions');
        }

        return new ManageWebPushSubscriptions(static::webPushSubscriptionStore(false));
    }

    public static function notificationDispatch(bool $getShared = true): RunNotificationDispatch
    {
        if ($getShared) {
            return static::getSharedInstance('notificationDispatch');
        }

          return new RunNotificationDispatch(
            static::notificationDeliveryQueue(false),
            static::globalNotificationEmailGateway(false),
            static::webPushGateway(false),
            static::notificationProcessControl(false),
            static::whatsAppNotificationDeliveryQueue(false),
            static::whatsAppGateway(false),
        );
    }

    public static function webPushTest(bool $getShared = true): SendWebPushTest
    {
        if ($getShared) {
            return static::getSharedInstance('webPushTest');
        }

        return new SendWebPushTest(static::webPushGateway(false));
    }

    public static function appShellPayload(bool $getShared = true): AppShellPayload
    {
        if ($getShared) {
            return static::getSharedInstance('appShellPayload');
        }

        return new AppShellPayload(
            new GetAppShellContext(new CodeIgniterAppShellReadModel(db_connect()), static::frontendProfileCatalog(false)),
            static::platformModuleCatalog(),
        );
    }

    public static function platformModuleCatalog(bool $getShared = true): GetPlatformModuleCatalog
    {
        if ($getShared) {
            return static::getSharedInstance('platformModuleCatalog');
        }

        return new GetPlatformModuleCatalog(static fn (int $company): bool =>
            filter_var(env('ai.workspaceEnabled', false), FILTER_VALIDATE_BOOL)
            && (new \App\Application\AI\CompanyAiAccess(db_connect()))->isEnabledForCompany($company)
        );
    }

    public static function portalHome(bool $getShared = true): \App\Application\Platform\GetPortalHome
    {
        if ($getShared) {
            return static::getSharedInstance('portalHome');
        }

        return new \App\Application\Platform\GetPortalHome(
            static::platformModuleCatalog(),
            new \App\Infrastructure\Platform\MaintenanceDashboardPortalSummary(static::maintenanceDashboard()),
            static::fleetAvailability(),
        );
    }

    public static function fleetAvailability(bool $getShared = true): \App\Application\Platform\GetFleetAvailability
    {
        if ($getShared) {
            return static::getSharedInstance('fleetAvailability');
        }

        return new \App\Application\Platform\GetFleetAvailability(
            new \App\Infrastructure\Platform\CodeIgniterFleetAvailabilityReadModel(db_connect()),
        );
    }

    public static function tripMasterCatalog(bool $getShared = true): \App\Application\TripMasters\TripMasterCatalog
    {
        if ($getShared) {
            return static::getSharedInstance('tripMasterCatalog');
        }

        return new \App\Application\TripMasters\TripMasterCatalog(
            new \App\Infrastructure\TripMasters\CodeIgniterTripMasterRepository(db_connect()),
        );
    }

    /**
     * Alta de un concepto del catálogo desde el propio viaje.
     */
    public static function createTripConcept(bool $getShared = true): \App\Application\Trips\CreateTripConcept
    {
        if ($getShared) {
            return static::getSharedInstance('createTripConcept');
        }

        return new \App\Application\Trips\CreateTripConcept(
            new \App\Infrastructure\Trips\CodeIgniterTripConceptCatalog(db_connect()),
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripReadModel(db_connect()),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup(db_connect()),
        );
    }

    /**
     * Alta de una categoría de gasto desde el propio viaje.
     */
    public static function createTripExpenseCategory(bool $getShared = true): \App\Application\Trips\CreateTripExpenseCategory
    {
        if ($getShared) {
            return static::getSharedInstance('createTripExpenseCategory');
        }

        return new \App\Application\Trips\CreateTripExpenseCategory(
            new \App\Infrastructure\Trips\CodeIgniterTripExpenseCategoryCatalog(db_connect()),
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripReadModel(db_connect()),
        );
    }

    public static function getTripsDashboard(bool $getShared = true): \App\Application\Trips\GetTripsDashboard
    {
        if ($getShared) {
            return static::getSharedInstance('getTripsDashboard');
        }

        return new \App\Application\Trips\GetTripsDashboard(
            new \App\Infrastructure\Trips\CodeIgniterTripDashboardReadModel(db_connect()),
        );
    }

    public static function getTripProfitability(bool $getShared = true): \App\Application\Trips\GetTripProfitability
    {
        if ($getShared) {
            return static::getSharedInstance('getTripProfitability');
        }

        return new \App\Application\Trips\GetTripProfitability(
            new \App\Infrastructure\Trips\CodeIgniterTripProfitabilityReadModel(db_connect()),
        );
    }

    public static function getTripDetail(bool $getShared = true): \App\Application\Trips\GetTripDetail
    {
        if ($getShared) {
            return static::getSharedInstance('getTripDetail');
        }

        return new \App\Application\Trips\GetTripDetail(
            new \App\Infrastructure\Trips\CodeIgniterTripDetailReadModel(db_connect()),
        );
    }

    public static function createTrip(bool $getShared = true): \App\Application\Trips\CreateTrip
    {
        if ($getShared) {
            return static::getSharedInstance('createTrip');
        }

        $db = db_connect();

        return new \App\Application\Trips\CreateTrip(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripFleetLookup(
                new \App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup($db),
                new \App\Infrastructure\Employees\CodeIgniterEmployeeDirectoryLookup($db),
            ),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLocalityLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
            new \App\Infrastructure\Trips\CustomerAccountsTripCommercialForecast(static::legForecastReconciler()),
        );
    }

    public static function addTripLeg(bool $getShared = true): \App\Application\Trips\AddTripLeg
    {
        if ($getShared) {
            return static::getSharedInstance('addTripLeg');
        }

        $db = db_connect();

        return new \App\Application\Trips\AddTripLeg(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLocalityLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
            new \App\Infrastructure\Trips\CustomerAccountsTripCommercialForecast(static::legForecastReconciler()),
        );
    }

    public static function searchTripLocalities(bool $getShared = true): \App\Application\Trips\SearchTripLocalities
    {
        if ($getShared) {
            return static::getSharedInstance('searchTripLocalities');
        }

        return new \App\Application\Trips\SearchTripLocalities(
            new \App\Infrastructure\Trips\CodeIgniterTripLocalityLookup(db_connect()),
        );
    }

    public static function listTripLocalityProvinces(bool $getShared = true): \App\Application\Trips\ListTripLocalityProvinces
    {
        if ($getShared) {
            return static::getSharedInstance('listTripLocalityProvinces');
        }

        return new \App\Application\Trips\ListTripLocalityProvinces(
            new \App\Infrastructure\Trips\CodeIgniterTripLocalityLookup(db_connect()),
        );
    }

    public static function createTripLocality(bool $getShared = true): \App\Application\Trips\CreateTripLocality
    {
        if ($getShared) {
            return static::getSharedInstance('createTripLocality');
        }

        $db = db_connect();

        return new \App\Application\Trips\CreateTripLocality(
            new \App\Infrastructure\Trips\CodeIgniterTripLocalityCreator($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLocalityLookup($db),
        );
    }

    public static function updateTrip(bool $getShared = true): \App\Application\Trips\UpdateTrip
    {
        if ($getShared) {
            return static::getSharedInstance('updateTrip');
        }

        $db = db_connect();

        return new \App\Application\Trips\UpdateTrip(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripFleetLookup(
                new \App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup($db),
                new \App\Infrastructure\Employees\CodeIgniterEmployeeDirectoryLookup($db),
            ),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function updateTripLeg(bool $getShared = true): \App\Application\Trips\UpdateTripLeg
    {
        if ($getShared) {
            return static::getSharedInstance('updateTripLeg');
        }

        $db = db_connect();

        return new \App\Application\Trips\UpdateTripLeg(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLocalityLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
            new \App\Application\Trips\TramoComprometido(static::estadoFacturacionDeViaje(false)),
            new \App\Infrastructure\Trips\CodeIgniterTripLegCommercialLookup($db),
            new \App\Infrastructure\Trips\CustomerAccountsTripCommercialForecast(static::legForecastReconciler()),
        );
    }

    public static function correctTripLeg(bool $getShared = true): \App\Application\Trips\CorrectTripLeg
    {
        if ($getShared) {
            return static::getSharedInstance('correctTripLeg');
        }

        $db = db_connect();

        return new \App\Application\Trips\CorrectTripLeg(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLocalityLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
            static::estadoFacturacionDeViaje(false),
            static::tripSettlementPayments(false),
            new \App\Infrastructure\Trips\CustomerAccountsTripLegFormalizedChargeLookup(
                new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountRepository($db),
            ),
            new \App\Infrastructure\Trips\CustomerAccountsTripCommercialForecast(static::legForecastReconciler()),
            new \App\Infrastructure\Trips\CodeIgniterTripLegCommercialLookup($db),
        );
    }

    public static function setTripLegInvoice(bool $getShared = true): \App\Application\Trips\SetTripLegInvoice
    {
        if ($getShared) {
            return static::getSharedInstance('setTripLegInvoice');
        }

        $db = db_connect();
        $legs = new \App\Infrastructure\Trips\CodeIgniterTripLegRepository($db);

        return new \App\Application\Trips\SetTripLegInvoice(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            $legs,
            $legs,
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
            static::estadoFacturacionDeViaje(false),
            new \App\Infrastructure\Trips\CustomerAccountsTripLegFormalizedChargeLookup(
                new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountRepository($db),
            ),
            new \App\Infrastructure\Trips\CustomerAccountsTripCommercialForecast(static::legForecastReconciler()),
        );
    }

    public static function completeTripLegEndDate(bool $getShared = true): \App\Application\Trips\CompleteTripLegEndDate
    {
        if ($getShared) {
            return static::getSharedInstance('completeTripLegEndDate');
        }

        $db = db_connect();

        return new \App\Application\Trips\CompleteTripLegEndDate(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegCommercialLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
            static::estadoFacturacionDeViaje(false),
        );
    }

    public static function cancelTripLeg(bool $getShared = true): \App\Application\Trips\CancelTripLeg
    {
        if ($getShared) {
            return static::getSharedInstance('cancelTripLeg');
        }

        $db = db_connect();

        return new \App\Application\Trips\CancelTripLeg(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegCancellationStore($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
            new \App\Application\Trips\TramoComprometido(static::estadoFacturacionDeViaje(false)),
            new \App\Infrastructure\Trips\CustomerAccountsTripCommercialForecast(static::legForecastReconciler()),
        );
    }

    public static function finishTrip(bool $getShared = true): \App\Application\Trips\FinishTrip
    {
        if ($getShared) {
            return static::getSharedInstance('finishTrip');
        }

        $db = db_connect();

        return new \App\Application\Trips\FinishTrip(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripReadingRecorder(static::registerReading(false)),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
            new \App\Infrastructure\Trips\SystemTripClock(),
        );
    }

    public static function listPendingFuelPrices(bool $getShared = true): \App\Application\Trips\ListPendingFuelPrices
    {
        if ($getShared) {
            return static::getSharedInstance('listPendingFuelPrices');
        }

        return new \App\Application\Trips\ListPendingFuelPrices(
            new \App\Infrastructure\Trips\CodeIgniterPendingFuelPriceRepository(db_connect()),
        );
    }

    /** Monedas y cotizaciones para cargar combustible en los viajes. */
    public static function tripCurrencies(bool $getShared = true): \App\Application\Trips\ListTripCurrencies
    {
        if ($getShared) {
            return static::getSharedInstance('tripCurrencies');
        }

        return new \App\Application\Trips\ListTripCurrencies(
            new \App\Infrastructure\Trips\CodeIgniterPendingFuelPriceRepository(db_connect()),
        );
    }

    public static function panelCombustible(bool $getShared = true): \App\Application\Trips\GetPanelCombustible
    {
        if ($getShared) {
            return static::getSharedInstance('panelCombustible');
        }

        return new \App\Application\Trips\GetPanelCombustible(
            new \App\Infrastructure\Trips\CodeIgniterFuelPanelReader(db_connect()),
            new \App\Infrastructure\Trips\SystemTripClock(),
        );
    }

    public static function completeFuelPrices(bool $getShared = true): \App\Application\Trips\CompleteFuelPrices
    {
        if ($getShared) {
            return static::getSharedInstance('completeFuelPrices');
        }

        $db = db_connect();

        return new \App\Application\Trips\CompleteFuelPrices(
            new \App\Infrastructure\Trips\CodeIgniterPendingFuelPriceRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function registerTripFuel(bool $getShared = true): \App\Application\Trips\RegisterTripFuel
    {
        if ($getShared) {
            return static::getSharedInstance('registerTripFuel');
        }

        $db = db_connect();

        return new \App\Application\Trips\RegisterTripFuel(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function tripFleetLookup(bool $getShared = true): \App\Application\Trips\Port\TripFleetLookup
    {
        if ($getShared) {
            return static::getSharedInstance('tripFleetLookup');
        }

        $db = db_connect();

        return new \App\Infrastructure\Trips\CodeIgniterTripFleetLookup(
            new \App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup($db),
            new \App\Infrastructure\Employees\CodeIgniterEmployeeDirectoryLookup($db),
        );
    }

    public static function fuelConsumptionReportReader(bool $getShared = true): \App\Application\Trips\Port\FuelConsumptionReportReader
    {
        if ($getShared) {
            return static::getSharedInstance('fuelConsumptionReportReader');
        }

        return new \App\Infrastructure\Trips\PhpSpreadsheetFuelConsumptionReportReader();
    }

    public static function fuelConsumptionImportFileStore(bool $getShared = true): \App\Application\Trips\Port\FuelConsumptionImportFileStore
    {
        if ($getShared) {
            return static::getSharedInstance('fuelConsumptionImportFileStore');
        }

        return new \App\Infrastructure\Trips\PrivateFuelConsumptionImportFileStore();
    }

    public static function previewTripFuelConsumption(bool $getShared = true): \App\Application\Trips\PreviewTripFuelConsumption
    {
        if ($getShared) {
            return static::getSharedInstance('previewTripFuelConsumption');
        }

        $db = db_connect();

        return new \App\Application\Trips\PreviewTripFuelConsumption(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            static::tripFleetLookup(false),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            static::fuelConsumptionReportReader(false),
            new \App\Infrastructure\Trips\SystemTripClock(),
            new \App\Application\Trips\TripFuelConsumptionImportPlanner(),
        );
    }

    public static function confirmTripFuelConsumption(bool $getShared = true): \App\Application\Trips\ConfirmTripFuelConsumption
    {
        if ($getShared) {
            return static::getSharedInstance('confirmTripFuelConsumption');
        }

        $db = db_connect();

        return new \App\Application\Trips\ConfirmTripFuelConsumption(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            static::tripFleetLookup(false),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            static::fuelConsumptionReportReader(false),
            new \App\Infrastructure\Trips\SystemTripClock(),
            new \App\Application\Trips\TripFuelConsumptionImportPlanner(),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function registerTripExpense(bool $getShared = true): \App\Application\Trips\RegisterTripExpense
    {
        if ($getShared) {
            return static::getSharedInstance('registerTripExpense');
        }

        $db = db_connect();

        return new \App\Application\Trips\RegisterTripExpense(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function registerTripCashMovement(bool $getShared = true): \App\Application\Trips\RegisterTripCashMovement
    {
        if ($getShared) {
            return static::getSharedInstance('registerTripCashMovement');
        }

        $db = db_connect();

        return new \App\Application\Trips\RegisterTripCashMovement(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function updateTripFuelLoad(bool $getShared = true): \App\Application\Trips\UpdateTripFuelLoad
    {
        if ($getShared) {
            return static::getSharedInstance('updateTripFuelLoad');
        }

        $db = db_connect();

        return new \App\Application\Trips\UpdateTripFuelLoad(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function updateTripExpense(bool $getShared = true): \App\Application\Trips\UpdateTripExpense
    {
        if ($getShared) {
            return static::getSharedInstance('updateTripExpense');
        }

        $db = db_connect();

        return new \App\Application\Trips\UpdateTripExpense(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function updateTripCashMovement(bool $getShared = true): \App\Application\Trips\UpdateTripCashMovement
    {
        if ($getShared) {
            return static::getSharedInstance('updateTripCashMovement');
        }

        $db = db_connect();

        return new \App\Application\Trips\UpdateTripCashMovement(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function deleteOperationalTripCost(bool $getShared = true): \App\Application\Trips\DeleteOperationalTripCost
    {
        if ($getShared) {
            return static::getSharedInstance('deleteOperationalTripCost');
        }

        $db = db_connect();

        return new \App\Application\Trips\DeleteOperationalTripCost(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function reattributeTripExpensesToCash(bool $getShared = true): \App\Application\Trips\ReattributeTripExpensesToCash
    {
        if ($getShared) {
            return static::getSharedInstance('reattributeTripExpensesToCash');
        }

        $db = db_connect();

        return new \App\Application\Trips\ReattributeTripExpensesToCash(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function registerTripOtherEarning(bool $getShared = true): \App\Application\Trips\RegisterTripOtherEarning
    {
        if ($getShared) {
            return static::getSharedInstance('registerTripOtherEarning');
        }

        $db = db_connect();

        return new \App\Application\Trips\RegisterTripOtherEarning(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripFleetLookup(
                new \App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup($db),
                new \App\Infrastructure\Employees\CodeIgniterEmployeeDirectoryLookup($db),
            ),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function updateTripOtherEarning(bool $getShared = true): \App\Application\Trips\UpdateTripOtherEarning
    {
        if ($getShared) {
            return static::getSharedInstance('updateTripOtherEarning');
        }

        $db = db_connect();

        return new \App\Application\Trips\UpdateTripOtherEarning(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripFleetLookup(
                new \App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup($db),
                new \App\Infrastructure\Employees\CodeIgniterEmployeeDirectoryLookup($db),
            ),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function saveTripLogbookEntry(bool $getShared = true): \App\Application\Trips\SaveTripLogbookEntry
    {
        if ($getShared) {
            return static::getSharedInstance('saveTripLogbookEntry');
        }

        $db = db_connect();

        return new \App\Application\Trips\SaveTripLogbookEntry(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLogbookRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripFleetLookup(
                new \App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup($db),
                new \App\Infrastructure\Employees\CodeIgniterEmployeeDirectoryLookup($db),
            ),
            new \App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function deleteTripLogbookEntry(bool $getShared = true): \App\Application\Trips\DeleteTripLogbookEntry
    {
        if ($getShared) {
            return static::getSharedInstance('deleteTripLogbookEntry');
        }

        $db = db_connect();

        return new \App\Application\Trips\DeleteTripLogbookEntry(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLogbookRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripCostRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function updateTripDriverPercentage(bool $getShared = true): \App\Application\Trips\UpdateTripDriverPercentage
    {
        if ($getShared) {
            return static::getSharedInstance('updateTripDriverPercentage');
        }

        $db = db_connect();

        return new \App\Application\Trips\UpdateTripDriverPercentage(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function startTrip(bool $getShared = true): \App\Application\Trips\StartTrip
    {
        if ($getShared) {
            return static::getSharedInstance('startTrip');
        }

        $db = db_connect();

        return new \App\Application\Trips\StartTrip(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
            new \App\Infrastructure\Trips\SystemTripClock(),
        );
    }

    public static function cancelTrip(bool $getShared = true): \App\Application\Trips\CancelTrip
    {
        if ($getShared) {
            return static::getSharedInstance('cancelTrip');
        }

        $db = db_connect();

        return new \App\Application\Trips\CancelTrip(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
            new \App\Application\Trips\TramoComprometido(static::estadoFacturacionDeViaje(false)),
            new \App\Infrastructure\Trips\CodeIgniterTripLegCommercialLookup($db),
            new \App\Infrastructure\Trips\CustomerAccountsTripCommercialForecast(static::legForecastReconciler()),
        );
    }

    public static function listOperationalTrips(bool $getShared = true): \App\Application\Trips\ListOperationalTrips
    {
        if ($getShared) {
            return static::getSharedInstance('listOperationalTrips');
        }

        return new \App\Application\Trips\ListOperationalTrips(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripReadModel(db_connect()),
        );
    }

    public static function getOperationalTripsDashboard(bool $getShared = true): \App\Application\Trips\GetOperationalTripsDashboard
    {
        if ($getShared) {
            return static::getSharedInstance('getOperationalTripsDashboard');
        }

        return new \App\Application\Trips\GetOperationalTripsDashboard(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripDashboardReadModel(db_connect()),
        );
    }

    public static function getOperationalTrip(bool $getShared = true): \App\Application\Trips\GetOperationalTrip
    {
        if ($getShared) {
            return static::getSharedInstance('getOperationalTrip');
        }

        return new \App\Application\Trips\GetOperationalTrip(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripReadModel(db_connect()),
            new \App\Infrastructure\Trips\CodeIgniterTripOdometerTelemetry(db_connect()),
            config('App')->appTimezone,
            static::tramoFacturableReader(false),
            static::estadoFacturacionDeViaje(false),
        );
    }

    public static function getTripClosingSummary(bool $getShared = true): \App\Application\Trips\GetTripClosingSummary
    {
        if ($getShared) {
            return static::getSharedInstance('getTripClosingSummary');
        }

        $db = db_connect();

        return new \App\Application\Trips\GetTripClosingSummary(
            static::getOperationalTrip(),
            new \App\Infrastructure\Trips\CustomerAccountsTripClosingAccountState(
                new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountReadModel($db),
            ),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterExchangeRateCatalog($db),
        );
    }

    public static function generateOperationalTripSummaryPdf(bool $getShared = true): \App\Application\Trips\GenerateOperationalTripSummaryPdf
    {
        if ($getShared) {
            return static::getSharedInstance('generateOperationalTripSummaryPdf');
        }

        return new \App\Application\Trips\GenerateOperationalTripSummaryPdf(
            static::getOperationalTrip(),
            new \App\Infrastructure\Trips\OperationalTripSummaryPdfGenerator(),
        );
    }

    public static function generateDriverSettlementPdf(bool $getShared = true): \App\Application\Trips\GenerateDriverSettlementPdf
    {
        if ($getShared) {
            return static::getSharedInstance('generateDriverSettlementPdf');
        }

        return new \App\Application\Trips\GenerateDriverSettlementPdf(
            static::getDriverSettlement(),
            new \App\Infrastructure\Trips\DriverSettlementPdfGenerator(),
        );
    }

    public static function getTripCompanyResult(bool $getShared = true): \App\Application\Trips\GetTripCompanyResult
    {
        if ($getShared) {
            return static::getSharedInstance('getTripCompanyResult');
        }

        return new \App\Application\Trips\GetTripCompanyResult(static::getOperationalTrip());
    }

    public static function getDriverSettlement(bool $getShared = true): \App\Application\Trips\GetDriverSettlement
    {
        if ($getShared) {
            return static::getSharedInstance('getDriverSettlement');
        }

        return new \App\Application\Trips\GetDriverSettlement(static::getOperationalTrip());
    }

    public static function listDriverAccounts(bool $getShared = true): \App\Application\Trips\ListDriverAccounts
    {
        if ($getShared) {
            return static::getSharedInstance('listDriverAccounts');
        }

        return new \App\Application\Trips\ListDriverAccounts(
            new \App\Infrastructure\Trips\CodeIgniterDriverAccountReadModel(db_connect()),
        );
    }

    public static function getDriverAccount(bool $getShared = true): \App\Application\Trips\GetDriverAccount
    {
        if ($getShared) {
            return static::getSharedInstance('getDriverAccount');
        }

        return new \App\Application\Trips\GetDriverAccount(
            new \App\Infrastructure\Trips\CodeIgniterDriverAccountReadModel(db_connect()),
        );
    }

    public static function listDriverAccountEmployeeIds(bool $getShared = true): \App\Application\Trips\ListDriverAccountEmployeeIds
    {
        if ($getShared) {
            return static::getSharedInstance('listDriverAccountEmployeeIds');
        }

        return new \App\Application\Trips\ListDriverAccountEmployeeIds(
            new \App\Infrastructure\Trips\CodeIgniterDriverAccountReadModel(db_connect()),
        );
    }

    public static function tripSettlementPayments(bool $getShared = true): \App\Application\Trips\Port\TripSettlementPaymentRepository
    {
        if ($getShared) {
            return static::getSharedInstance('tripSettlementPayments');
        }

        return new \App\Infrastructure\Trips\CodeIgniterTripSettlementPaymentRepository(db_connect());
    }

    public static function markTripSettlementPaid(bool $getShared = true): \App\Application\Trips\MarkTripSettlementPaid
    {
        if ($getShared) {
            return static::getSharedInstance('markTripSettlementPaid');
        }

        $db = db_connect();

        return new \App\Application\Trips\MarkTripSettlementPaid(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            static::getOperationalTrip(),
            new \App\Infrastructure\Trips\CodeIgniterTripSettlementPaymentRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function voidTripSettlementPayment(bool $getShared = true): \App\Application\Trips\VoidTripSettlementPayment
    {
        if ($getShared) {
            return static::getSharedInstance('voidTripSettlementPayment');
        }

        $db = db_connect();

        return new \App\Application\Trips\VoidTripSettlementPayment(
            new \App\Infrastructure\Trips\CodeIgniterOperationalTripRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripSettlementPaymentRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork($db),
        );
    }

    public static function tripFormOptions(bool $getShared = true): \App\Application\Trips\GetTripFormOptions
    {
        if ($getShared) {
            return static::getSharedInstance('tripFormOptions');
        }

        return new \App\Application\Trips\GetTripFormOptions(
            new \App\Infrastructure\Trips\CodeIgniterTripFormReadModel(
                db_connect(),
                new \App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup(db_connect()),
            ),
        );
    }

    public static function seedTsaTripMasterCatalogs(bool $getShared = true): \App\Application\TripMasters\SeedTsaTripMasterCatalogs
    {
        if ($getShared) {
            return static::getSharedInstance('seedTsaTripMasterCatalogs');
        }

        return new \App\Application\TripMasters\SeedTsaTripMasterCatalogs(
            new \App\Infrastructure\TripMasters\CodeIgniterTsaTripMasterCatalogSeeder(db_connect()),
        );
    }

    public static function maintenanceDashboard(bool $getShared = true): GetMaintenanceDashboard
    {
        if ($getShared) {
            return static::getSharedInstance('maintenanceDashboard');
        }

        return new GetMaintenanceDashboard(
            new MaintenanceCircuitDashboardOverview(static::circuitOverview(false)),
            new PreventiveDashboardDuePlans(static::consultMaintenanceDue(false)),
            new CodeIgniterDashboardFinancialSummary(db_connect()),
            new SystemDashboardClock(),
            new CodeIgniterDashboardOpenOrderStates(db_connect()),
            new CodeIgniterDashboardLatestReadings(db_connect()),
        );
    }

    public static function theoreticalCostScenarioStore(bool $getShared = true): \App\Infrastructure\TheoreticalCost\CodeIgniterTheoreticalCostScenarioStore
    {
        if ($getShared) {
            return static::getSharedInstance('theoreticalCostScenarioStore');
        }
        return new \App\Infrastructure\TheoreticalCost\CodeIgniterTheoreticalCostScenarioStore(db_connect());
    }

    public static function theoreticalCostManager(bool $getShared = true): \App\Application\TheoreticalCost\TheoreticalCostManager
    {
        if ($getShared) {
            return static::getSharedInstance('theoreticalCostManager');
        }
        return new \App\Application\TheoreticalCost\TheoreticalCostManager(
            static::theoreticalCostScenarioStore(false),
            new \App\Domain\TheoreticalCost\TheoreticalCostCalculator(),
        );
    }

    public static function theoreticalCostXlsxExporter(bool $getShared = true): \App\Infrastructure\TheoreticalCost\XlsxTheoreticalCostExporter
    {
        if ($getShared) {
            return static::getSharedInstance('theoreticalCostXlsxExporter');
        }
        return new \App\Infrastructure\TheoreticalCost\XlsxTheoreticalCostExporter();
    }

    public static function globalDashboard(bool $getShared = true): GetGlobalDashboard
    {
        if ($getShared) {
            return static::getSharedInstance('globalDashboard');
        }

        return new GetGlobalDashboard(
            new CodeIgniterGlobalDashboardReadModel(db_connect()),
        );
    }

    public static function createImportDraft(bool $getShared = true): CreateImportDraftHandler
    {
        if ($getShared) {
            return static::getSharedInstance('createImportDraft');
        }

        $database = db_connect();

        return new CreateImportDraftHandler(
            new PhpSpreadsheetReader(new NativeCsvSpreadsheetReader()),
            self::privateImportStorage(),
            new CodeIgniterImportRepository($database),
            new ImportRowValidator(new CodeIgniterImportReferenceGateway($database)),
            5000,
            [
                'UNIDADES_TRANSPORTE' => new TsaUnitsWorkbookReader(),
                'VENCIMIENTOS' => new TsaExpirationWorkbookReader(),
            ],
        );
    }

    public static function confirmImport(bool $getShared = true): ConfirmImportHandler
    {
        if ($getShared) {
            return static::getSharedInstance('confirmImport');
        }

        $database = db_connect();

        return new ConfirmImportHandler(
            new CodeIgniterImportRepository($database),
            new CodeIgniterAssetImportGateway($database),
            new CodeIgniterMeasurementImportGateway($database),
            new CodeIgniterImportUnitOfWork($database),
            self::privateImportStorage(),
            200,
            new CodeIgniterExpirationImportGateway($database),
        );
    }

    public static function cancelImport(bool $getShared = true): CancelImportHandler
    {
        if ($getShared) {
            return static::getSharedInstance('cancelImport');
        }

        $database = db_connect();

        return new CancelImportHandler(
            new CodeIgniterImportRepository($database),
            new CodeIgniterImportUnitOfWork($database),
            self::privateImportStorage(),
        );
    }

    public static function listImports(bool $getShared = true): ListImportsHandler
    {
        if ($getShared) {
            return static::getSharedInstance('listImports');
        }

        return new ListImportsHandler(new CodeIgniterImportRepository(db_connect()));
    }

    public static function importPreview(bool $getShared = true): GetImportPreviewHandler
    {
        if ($getShared) {
            return static::getSharedInstance('importPreview');
        }

        return new GetImportPreviewHandler(new CodeIgniterImportRepository(db_connect()));
    }

    public static function importTemplate(bool $getShared = true): GenerateImportTemplateHandler
    {
        if ($getShared) {
            return static::getSharedInstance('importTemplate');
        }

        return new GenerateImportTemplateHandler(new CsvImportTemplateExporter());
    }

    public static function assetCatalog(bool $getShared = true): AssetCatalogService
    {
        if ($getShared) {
            return static::getSharedInstance('assetCatalog');
        }

        $database = db_connect();

        return new AssetCatalogService(
            new CodeIgniterBrandRepository($database),
            new CodeIgniterEquipmentModelRepository($database),
            new CodeIgniterEquipmentTypeCatalog($database),
            new CodeIgniterAssetCatalogReadModel($database),
            new CodeIgniterAssetUnitOfWork($database),
        );
    }

    public static function equipmentList(bool $getShared = true): ListEquipment
    {
        if ($getShared) {
            return static::getSharedInstance('equipmentList');
        }

        return new ListEquipment(new CodeIgniterEquipmentSearch(db_connect()));
    }

    public static function createEquipmentRelation(bool $getShared = true): CreateEquipmentRelationHandler
    {
        if ($getShared) {
            return static::getSharedInstance('createEquipmentRelation');
        }

        $database = db_connect();

        return new CreateEquipmentRelationHandler(
            new CodeIgniterEquipmentRelationRepository($database),
            new CodeIgniterAssetUnitOfWork($database),
        );
    }

    public static function finishEquipmentRelation(bool $getShared = true): FinishEquipmentRelationHandler
    {
        if ($getShared) {
            return static::getSharedInstance('finishEquipmentRelation');
        }

        $database = db_connect();

        return new FinishEquipmentRelationHandler(
            new CodeIgniterEquipmentRelationRepository($database),
            new CodeIgniterAssetUnitOfWork($database),
        );
    }

    public static function equipmentQr(bool $getShared = true): RenderEquipmentQr
    {
        if ($getShared) {
            return static::getSharedInstance('equipmentQr');
        }

        return new RenderEquipmentQr(
            new GetEquipmentQrPayload(new CodeIgniterEquipmentSearch(db_connect())),
            new EndroidEquipmentQrRenderer(),
        );
    }

    public static function uploadEquipmentAttachment(bool $getShared = true): UploadEquipmentAttachmentHandler
    {
        if ($getShared) {
            return static::getSharedInstance('uploadEquipmentAttachment');
        }

        $configuredRoot = trim((string) env('uploads.privatePath', ''));
        $maximumSizeMb = max(1, (int) env('uploads.maxSizeMB', 10));

        return new UploadEquipmentAttachmentHandler(
            new FileinfoEquipmentAttachmentInspector(),
            new LocalPrivateAttachmentStorage($configuredRoot === '' ? null : $configuredRoot),
            new CodeIgniterEquipmentAttachmentRepository(db_connect()),
            new CodeIgniterEquipmentAttachmentEquipmentScope(db_connect()),
            new SystemEquipmentAttachmentClock(),
            $maximumSizeMb * 1024 * 1024,
        );
    }

    public static function listEquipmentAttachments(bool $getShared = true): ListEquipmentAttachmentsHandler
    {
        if ($getShared) {
            return static::getSharedInstance('listEquipmentAttachments');
        }

        return new ListEquipmentAttachmentsHandler(new CodeIgniterEquipmentAttachmentReadModel(db_connect()));
    }

    public static function downloadEquipmentAttachment(bool $getShared = true): DownloadEquipmentAttachmentHandler
    {
        if ($getShared) {
            return static::getSharedInstance('downloadEquipmentAttachment');
        }

        $configuredRoot = trim((string) env('uploads.privatePath', ''));

        return new DownloadEquipmentAttachmentHandler(
            new CodeIgniterEquipmentAttachmentRepository(db_connect()),
            new LocalPrivateAttachmentStorage($configuredRoot === '' ? null : $configuredRoot),
        );
    }

    public static function retireEquipmentAttachment(bool $getShared = true): RetireEquipmentAttachmentHandler
    {
        if ($getShared) {
            return static::getSharedInstance('retireEquipmentAttachment');
        }

        return new RetireEquipmentAttachmentHandler(
            new CodeIgniterEquipmentAttachmentRepository(db_connect()),
            new SystemEquipmentAttachmentClock(),
        );
    }

    public static function primaryEquipmentPhotoRepository(bool $getShared = true): CodeIgniterPrimaryEquipmentPhotoRepository
    {
        if ($getShared) {
            return static::getSharedInstance('primaryEquipmentPhotoRepository');
        }

        return new CodeIgniterPrimaryEquipmentPhotoRepository(db_connect());
    }

    public static function listPrimaryEquipmentPhotos(bool $getShared = true): ListPrimaryEquipmentPhotos
    {
        if ($getShared) {
            return static::getSharedInstance('listPrimaryEquipmentPhotos');
        }

        return new ListPrimaryEquipmentPhotos(static::primaryEquipmentPhotoRepository());
    }

    public static function getPrimaryEquipmentPhoto(bool $getShared = true): GetPrimaryEquipmentPhotoHandler
    {
        if ($getShared) {
            return static::getSharedInstance('getPrimaryEquipmentPhoto');
        }

        return new GetPrimaryEquipmentPhotoHandler(static::primaryEquipmentPhotoRepository());
    }

    public static function uploadPrimaryEquipmentPhoto(bool $getShared = true): UploadPrimaryEquipmentPhotoHandler
    {
        if ($getShared) {
            return static::getSharedInstance('uploadPrimaryEquipmentPhoto');
        }

        $configuredRoot = trim((string) env('uploads.privatePath', ''));
        $maximumSizeMb = max(1, (int) env('uploads.primaryPhotoMaxSizeMB', 5));

        return new UploadPrimaryEquipmentPhotoHandler(
            new FileinfoEquipmentAttachmentInspector(),
            new LocalPrivateAttachmentStorage($configuredRoot === '' ? null : $configuredRoot),
            new CodeIgniterEquipmentAttachmentEquipmentScope(db_connect()),
            new SystemEquipmentAttachmentClock(),
            static::primaryEquipmentPhotoRepository(),
            new GdPrimaryPhotoProcessor(),
            $maximumSizeMb * 1024 * 1024,
        );
    }

    public static function downloadPrimaryEquipmentPhoto(bool $getShared = true): DownloadPrimaryEquipmentPhotoHandler
    {
        if ($getShared) {
            return static::getSharedInstance('downloadPrimaryEquipmentPhoto');
        }

        $configuredRoot = trim((string) env('uploads.privatePath', ''));

        return new DownloadPrimaryEquipmentPhotoHandler(
            static::primaryEquipmentPhotoRepository(),
            new LocalPrivateAttachmentStorage($configuredRoot === '' ? null : $configuredRoot),
        );
    }

    public static function retirePrimaryEquipmentPhoto(bool $getShared = true): RetirePrimaryEquipmentPhotoHandler
    {
        if ($getShared) {
            return static::getSharedInstance('retirePrimaryEquipmentPhoto');
        }

        return new RetirePrimaryEquipmentPhotoHandler(
            static::primaryEquipmentPhotoRepository(),
            new SystemEquipmentAttachmentClock(),
        );
    }

    public static function equipmentDetails(bool $getShared = true): GetEquipmentDetails
    {
        if ($getShared) {
            return static::getSharedInstance('equipmentDetails');
        }

        return new GetEquipmentDetails(new CodeIgniterEquipmentReadModel(db_connect()));
    }

    public static function availableAssetBranches(bool $getShared = true): ListAvailableAssetBranches
    {
        if ($getShared) {
            return static::getSharedInstance('availableAssetBranches');
        }

        return new ListAvailableAssetBranches(new CodeIgniterEquipmentReadModel(db_connect()));
    }

    public static function updateEquipment(bool $getShared = true): UpdateEquipmentHandler
    {
        if ($getShared) {
            return static::getSharedInstance('updateEquipment');
        }

        $database = db_connect();

        return new UpdateEquipmentHandler(
            new CodeIgniterEquipmentLifecycleRepository($database),
            new CodeIgniterAssetUnitOfWork($database),
            new CodeIgniterBrandRepository($database),
            new CodeIgniterEquipmentModelRepository($database),
            new CodeIgniterEquipmentTypeCatalog($database),
            new \App\Infrastructure\Assets\SystemAssetClock(),
            new CodeIgniterEquipmentTypeChangeGuard($database),
        );
    }

    public static function transferEquipment(bool $getShared = true): TransferEquipmentHandler
    {
        if ($getShared) {
            return static::getSharedInstance('transferEquipment');
        }

        $database = db_connect();

        return new TransferEquipmentHandler(
            new CodeIgniterEquipmentLifecycleRepository($database),
            new CodeIgniterBranchScope($database),
            new CodeIgniterAssetUnitOfWork($database),
        );
    }

    public static function decommissionEquipment(bool $getShared = true): DecommissionEquipmentHandler
    {
        if ($getShared) {
            return static::getSharedInstance('decommissionEquipment');
        }

        $database = db_connect();

        return new DecommissionEquipmentHandler(
            new CodeIgniterEquipmentLifecycleRepository($database),
            new CodeIgniterEquipmentWorkStatus($database),
            new CodeIgniterAssetUnitOfWork($database),
            new CodeIgniterEquipmentRelationStatus($database),
        );
    }

    public static function readingHistory(bool $getShared = true): ListReadingHistoryHandler
    {
        if ($getShared) {
            return static::getSharedInstance('readingHistory');
        }

        return new ListReadingHistoryHandler(new CodeIgniterReadingHistory(db_connect()));
    }

    public static function correctReading(bool $getShared = true): CorrectReadingHandler
    {
        if ($getShared) {
            return static::getSharedInstance('correctReading');
        }

        $database = db_connect();

        return new CorrectReadingHandler(
            new CodeIgniterEquipmentRepository($database),
            new CodeIgniterReadingRepository($database),
            new CodeIgniterReadingCorrectionRepository($database),
            new CodeIgniterUnitOfWork($database),
            null,
            static::publishNotifiableEvent(false),
            static::reevaluateEquipmentAfterReading(false),
        );
    }

    public static function createEquipment(bool $getShared = true): CreateEquipmentHandler
    {
        if ($getShared) {
            return static::getSharedInstance('createEquipment');
        }

        $database = db_connect();

        return new CreateEquipmentHandler(
            new CodeIgniterEquipmentRepository($database),
            new CodeIgniterEquipmentTypeCatalog($database),
            new CodeIgniterBranchScope($database),
            new CodeIgniterBrandRepository($database),
            new CodeIgniterEquipmentModelRepository($database),
        );
    }

    public static function registerReading(bool $getShared = true): RegisterReadingHandler
    {
        if ($getShared) {
            return static::getSharedInstance('registerReading');
        }

        $database = db_connect();

        return new RegisterReadingHandler(
            new CodeIgniterEquipmentRepository($database),
            new CodeIgniterReadingRepository($database),
            new CodeIgniterUnitOfWork($database),
            new \App\Infrastructure\Measurement\CodeIgniterLaterReadingLookup($database),
        );
    }

    public static function measurementClock(bool $getShared = true): MeasurementClock
    {
        if ($getShared) {
            return static::getSharedInstance('measurementClock');
        }

        return new MeasurementClock();
    }

    public static function readingPreventiveUnitOfWork(bool $getShared = true): CodeIgniterReadingPreventiveUnitOfWork
    {
        if ($getShared) {
            return static::getSharedInstance('readingPreventiveUnitOfWork');
        }

        return new CodeIgniterReadingPreventiveUnitOfWork(db_connect());
    }

    public static function reevaluateEquipmentAfterReading(bool $getShared = true): ReevaluateEquipmentAfterReading
    {
        if ($getShared) {
            return static::getSharedInstance('reevaluateEquipmentAfterReading');
        }

        $database = db_connect();
        $notices = new CodeIgniterMaintenanceNoticeRepository($database);

        return new ReevaluateEquipmentAfterReading(
            new CodeIgniterPlanMantenimientoRepository($database),
            new CodeIgniterPreventiveAssetGateway($database),
            new SystemClock(),
            new EvaluadorVencimiento(),
            new MaterializarAvisoVencido($notices),
            $notices,
        );
    }

    public static function registerReadingAndReevaluate(bool $getShared = true): RegisterReadingAndReevaluate
    {
        if ($getShared) {
            return static::getSharedInstance('registerReadingAndReevaluate');
        }

        return new RegisterReadingAndReevaluate(
            static::registerReading(false),
            static::reevaluateEquipmentAfterReading(false),
            static::readingPreventiveUnitOfWork(false),
            static::measurementClock(false),
        );
    }

    public static function registerReadingCapability(bool $getShared = true): \App\Application\Chatbot\Confirmation\RegisterReadingCapability
    {
        if ($getShared) {
            return static::getSharedInstance('registerReadingCapability');
        }

        return new \App\Application\Chatbot\Confirmation\RegisterReadingCapability(
            new CodeIgniterEquipmentRepository(db_connect()),
            static::registerReadingAndReevaluate(false),
            static::measurementClock(false),
        );
    }

    public static function registerReadingBatch(bool $getShared = true): RegisterReadingBatchHandler
    {
        if ($getShared) {
            return static::getSharedInstance('registerReadingBatch');
        }

        return new RegisterReadingBatchHandler(static::registerReadingAndReevaluate(false));
    }

    public static function quickReadingsPayload(bool $getShared = true): QuickReadingsPayload
    {
        if ($getShared) {
            return static::getSharedInstance('quickReadingsPayload');
        }

        return new QuickReadingsPayload();
    }

    public static function readingControlPayload(bool $getShared = true): ReadingControlPayload
    {
        if ($getShared) {
            return static::getSharedInstance('readingControlPayload');
        }

        return new ReadingControlPayload();
    }

    public static function listReadingControl(bool $getShared = true): ListReadingControl
    {
        if ($getShared) {
            return static::getSharedInstance('listReadingControl');
        }

        return new ListReadingControl(
            db_connect(),
            static::readingControlClock(),
            static::telemetryReadingLookup(),
        );
    }

    public static function telemetryReadingLookup(bool $getShared = true): TelemetryReadingLookup
    {
        if ($getShared) {
            return static::getSharedInstance('telemetryReadingLookup');
        }

        return new CodeIgniterTelemetryReadingLookup(db_connect());
    }

    public static function acceptTelemetryReading(bool $getShared = true): AcceptTelemetryReading
    {
        if ($getShared) {
            return static::getSharedInstance('acceptTelemetryReading');
        }

        return new AcceptTelemetryReading(
            static::telemetryReadingLookup(false),
            static::registerReadingAndReevaluate(false),
        );
    }

    public static function readingControlClock(bool $getShared = true): ReadingControlClock
    {
        if ($getShared) {
            return static::getSharedInstance('readingControlClock');
        }

        return new ReadingControlSystemClock();
    }

    public static function reviewReadingEvidence(bool $getShared = true): ReviewReadingEvidence
    {
        if ($getShared) {
            return static::getSharedInstance('reviewReadingEvidence');
        }

        return new ReviewReadingEvidence(new CodeIgniterReadingEvidenceReviewRepository(db_connect()));
    }

    public static function aiDiscrepancyMetrics(bool $getShared = true): AiDiscrepancyMetrics
    {
        if ($getShared) {
            return static::getSharedInstance('aiDiscrepancyMetrics');
        }

        return new CodeIgniterAiDiscrepancyMetrics(db_connect());
    }

    public static function aiOdometerQuality(bool $getShared = true): AiOdometerQualityReadModel
    {
        if ($getShared) {
            return static::getSharedInstance('aiOdometerQuality');
        }

        return new CodeIgniterAiOdometerQualityReadModel(db_connect());
    }

    public static function claimReadingReminder(bool $getShared = true): ClaimReadingReminder
    {
        if ($getShared) {
            return static::getSharedInstance('claimReadingReminder');
        }

        return new ClaimReadingReminder(
            db_connect(),
            static::whatsAppGateway(false),
            static::whatsAppNotificationDeliveryQueue(false),
            static::globalNotificationSettingsStore(false),
            static::notificationClock(),
            static::driverNotificationEligibilityReader(false),
        );
    }

    public static function readingReceiptNotifier(bool $getShared = true): ReadingReceiptNotifier
    {
        if ($getShared) {
            return static::getSharedInstance('readingReceiptNotifier');
        }

        return new CodeIgniterReadingReceiptNotifier(
            db_connect(),
            static::whatsAppGateway(false),
            static::globalNotificationSettingsStore(false),
            static::notificationClock(false),
            static::driverNotificationEligibilityReader(false),
        );
    }

    public static function sendReadingReceipt(bool $getShared = true): SendReadingReceipt
    {
        if ($getShared) {
            return static::getSharedInstance('sendReadingReceipt');
        }

        return new SendReadingReceipt(static::readingReceiptNotifier(false));
    }

    public static function createEquipmentWithInitialReading(bool $getShared = true): CreateEquipmentWithInitialReading
    {
        if ($getShared) {
            return static::getSharedInstance('createEquipmentWithInitialReading');
        }

        return new CreateEquipmentWithInitialReading(
            static::createEquipment(false),
            static::registerReading(false),
            static::readingPreventiveUnitOfWork(false),
            static::measurementClock(false),
        );
    }

    public static function assignMaintenancePlan(bool $getShared = true): AsignarPlan
    {
        if ($getShared) {
            return static::getSharedInstance('assignMaintenancePlan');
        }

        $database = db_connect();

return new AsignarPlan(
            new CodeIgniterPlanMantenimientoRepository($database),
            new CodeIgniterPreventiveAssetGateway($database),
            new CodeIgniterServiceTypeGateway($database),
            new SystemClock(),
        );
    }

    public static function updateMaintenancePlan(bool $getShared = true): ActualizarPlan
    {
        if ($getShared) {
            return static::getSharedInstance('updateMaintenancePlan');
        }

        $database = db_connect();

        return new ActualizarPlan(
            new CodeIgniterPlanMantenimientoRepository($database),
            new CodeIgniterPreventiveAssetGateway($database),
        );
    }

    public static function updateLibraryTask(bool $getShared = true): UpdateLibraryTask
    {
        if ($getShared) {
            return static::getSharedInstance('updateLibraryTask');
        }

        return new UpdateLibraryTask(new CodeIgniterPreventiveLibraryTaskGateway(db_connect()));
    }

    public static function materializeSuggestedPreventivePlans(bool $getShared = true): MaterializeSuggestedPlans
    {
        if ($getShared) {
            return static::getSharedInstance('materializeSuggestedPreventivePlans');
        }

        $database = db_connect();

        return new MaterializeSuggestedPlans(
            new CodeIgniterPreventiveTemplateGateway($database),
            new CodeIgniterPreventiveAssetGateway($database),
            new CodeIgniterPlanMantenimientoRepository($database),
            new ResolverPlantillasCompatibles(),
            new EvaluadorVencimiento(),
            new MaterializarAvisoVencido(new CodeIgniterMaintenanceNoticeRepository($database)),
            new CodeIgniterPreventiveUnitOfWork($database),
            new SystemClock(),
        );
    }

    public static function consultMaintenanceDue(bool $getShared = true): ConsultarVencimientos
    {
        if ($getShared) {
            return static::getSharedInstance('consultMaintenanceDue');
        }

        $database = db_connect();

        return new ConsultarVencimientos(
            new CodeIgniterPlanMantenimientoRepository($database),
            new CodeIgniterPreventiveAssetGateway($database),
            new SystemClock(),
            new EvaluadorVencimiento(),
        );
    }

    public static function materializeOverdueNotice(bool $getShared = true): MaterializarAvisoVencido
    {
        if ($getShared) {
            return static::getSharedInstance('materializeOverdueNotice');
        }

        return new MaterializarAvisoVencido(new CodeIgniterMaintenanceNoticeRepository(db_connect()));
    }

    public static function recalculatePlanAfterClosure(bool $getShared = true): RecalcularPlanTrasCierre
    {
        if ($getShared) {
            return static::getSharedInstance('recalculatePlanAfterClosure');
        }

        return new RecalcularPlanTrasCierre(
            new CodeIgniterPlanMantenimientoRepository(db_connect()),
            new CodeIgniterServiceTypeGateway(db_connect()),
            new CodeIgniterMaintenanceNoticeRepository(db_connect()),
        );
    }

    public static function detectOverduePlans(bool $getShared = true): DetectOverduePlans
    {
        if ($getShared) {
            return static::getSharedInstance('detectOverduePlans');
        }

        return new DetectOverduePlans(
            static::consultMaintenanceDue(false),
            static::materializeOverdueNotice(false),
            new SystemClock(),
        );
    }

    public static function detectOverduePlansAutomatically(bool $getShared = true): DetectOverduePlansAutomatically
    {
        if ($getShared) {
            return static::getSharedInstance('detectOverduePlansAutomatically');
        }

        return new DetectOverduePlansAutomatically(
            new CodeIgniterActiveCompanyCatalog(db_connect()),
            static::consultMaintenanceDue(false),
            static::materializeOverdueNotice(false),
            new SystemClock(),
        );
    }

    public static function circuitOverview(bool $getShared = true): GetCircuitOverview
    {
        if ($getShared) {
            return static::getSharedInstance('circuitOverview');
        }

        return new GetCircuitOverview(new CodeIgniterCircuitOverview(db_connect()));
    }

    public static function generatePreventiveOrderFromNotice(bool $getShared = true): GeneratePreventiveOrderFromNotice
    {
        if ($getShared) {
            return static::getSharedInstance('generatePreventiveOrderFromNotice');
        }

        return new GeneratePreventiveOrderFromNotice(new CodeIgniterPreventiveOrderFromNotice(db_connect()));
    }

    public static function startWorkOrder(bool $getShared = true): StartWorkOrder
    {
        if ($getShared) {
            return static::getSharedInstance('startWorkOrder');
        }

        $database = db_connect();

        return new StartWorkOrder(
            new CodeIgniterWorkOrderRepository($database),
            new CodeIgniterWorkOrderTransaction($database),
            new WorkOrderClock(),
        );
    }

    public static function closePreventiveOrder(bool $getShared = true): ClosePreventiveOrder
    {
        if ($getShared) {
            return static::getSharedInstance('closePreventiveOrder');
        }

        return new ClosePreventiveOrder(new CodeIgniterPreventiveOrderClosure(db_connect()));
    }

    public static function loginAttemptLimiter(bool $getShared = true): LoginAttemptLimiter
    {
        if ($getShared) {
            return static::getSharedInstance('loginAttemptLimiter');
        }

        return new CodeIgniterLoginAttemptLimiter(
            service('throttler'),
            (int) env('auth.maxLoginAttempts', 5),
            (int) env('auth.lockoutMinutes', 15) * 60,
        );
    }

    public static function auditTrail(bool $getShared = true): AuditTrail
    {
        if ($getShared) {
            return static::getSharedInstance('auditTrail');
        }

        return new CodeIgniterAuditTrail(db_connect());
    }

    public static function auditTrailReadModel(bool $getShared = true): AuditTrailReadModel
    {
        if ($getShared) {
            return static::getSharedInstance('auditTrailReadModel');
        }

        return new CodeIgniterAuditTrailReadModel(db_connect());
    }

    public static function getAuditTrail(bool $getShared = true): GetAuditTrail
    {
        if ($getShared) {
            return static::getSharedInstance('getAuditTrail');
        }

        return new GetAuditTrail(static::auditTrailReadModel());
    }

    public static function organizationAdministration(bool $getShared = true): OrganizationAdministrationPort
    {
        if ($getShared) {
            return static::getSharedInstance('organizationAdministration');
        }

        return new CodeIgniterOrganizationAdministration(db_connect(), static::auditTrail());
    }

    public static function tenantAdministrationPort(bool $getShared = true): TenantAdministrationPort
    {
        if ($getShared) {
            return static::getSharedInstance('tenantAdministrationPort');
        }

        return new CodeIgniterTenantAdministration(db_connect(), static::auditTrail());
    }

    public static function tenantAdministration(bool $getShared = true): TenantAdministrationService
    {
        if ($getShared) {
            return static::getSharedInstance('tenantAdministration');
        }

        return new TenantAdministrationService(static::tenantAdministrationPort());
    }

    public static function organizationOverview(bool $getShared = true): GetOrganizationOverview
    {
        if ($getShared) {
            return static::getSharedInstance('organizationOverview');
        }

        return new GetOrganizationOverview(static::organizationAdministration());
    }

    public static function createCompany(bool $getShared = true): CreateCompanyHandler
    {
        if ($getShared) {
            return static::getSharedInstance('createCompany');
        }

        return new CreateCompanyHandler(static::organizationAdministration());
    }

    public static function createCompanyAdministrator(bool $getShared = true): CreateCompanyAdministratorHandler
    {
        if ($getShared) {
            return static::getSharedInstance('createCompanyAdministrator');
        }

        return new CreateCompanyAdministratorHandler(static::organizationAdministration());
    }

    public static function updateCompany(bool $getShared = true): UpdateCompanyHandler
    {
        if ($getShared) {
            return static::getSharedInstance('updateCompany');
        }

        return new UpdateCompanyHandler(static::organizationAdministration());
    }

    public static function assignUserCompany(bool $getShared = true): AssignUserCompanyHandler
    {
        if ($getShared) {
            return static::getSharedInstance('assignUserCompany');
        }

        return new AssignUserCompanyHandler(static::organizationAdministration());
    }

    public static function frontendProfileCatalog(bool $getShared = true): \App\Application\Platform\PresentationProfiles\FrontendProfileCatalog
    {
        if ($getShared) {
            return static::getSharedInstance('frontendProfileCatalog');
        }

        return new \App\Application\Platform\PresentationProfiles\FrontendProfileCatalog();
    }

    public static function companyPresentationProfileStore(bool $getShared = true): \App\Application\Platform\PresentationProfiles\Port\CompanyPresentationProfileStore
    {
        if ($getShared) {
            return static::getSharedInstance('companyPresentationProfileStore');
        }

        return new \App\Infrastructure\Platform\PresentationProfiles\CodeIgniterCompanyPresentationProfileStore(db_connect());
    }

    public static function assignCompanyPresentationProfile(bool $getShared = true): \App\Application\Platform\PresentationProfiles\AssignCompanyPresentationProfile
    {
        if ($getShared) {
            return static::getSharedInstance('assignCompanyPresentationProfile');
        }

        return new \App\Application\Platform\PresentationProfiles\AssignCompanyPresentationProfile(
            static::frontendProfileCatalog(false),
            static::companyPresentationProfileStore(false),
        );
    }

    public static function listCompanyPresentationProfiles(bool $getShared = true): \App\Application\Platform\PresentationProfiles\ListCompanyPresentationProfiles
    {
        if ($getShared) {
            return static::getSharedInstance('listCompanyPresentationProfiles');
        }

        return new \App\Application\Platform\PresentationProfiles\ListCompanyPresentationProfiles(
            static::companyPresentationProfileStore(false),
        );
    }

    public static function assignUserRoles(bool $getShared = true): AssignUserRolesHandler
    {
        if ($getShared) {
            return static::getSharedInstance('assignUserRoles');
        }

        return new AssignUserRolesHandler(static::organizationAdministration());
    }

    private static function privateImportStorage(): LocalPrivateImportFileStorage
    {
        $configuredRoot = trim((string) env('imports.privatePath', ''));
        if ($configuredRoot === '') {
            $projectRoot = rtrim((string) ROOTPATH, '\\/');
            $configuredRoot = dirname($projectRoot)
                . DIRECTORY_SEPARATOR . basename($projectRoot) . '-private'
                . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'importaciones';
        }
        $maximumSizeMb = max(1, (int) env('imports.maxSizeMB', 10));

        return new LocalPrivateImportFileStorage($configuredRoot, $maximumSizeMb * 1024 * 1024);
    }

    // --- Chatbot ---

    public static function startConversation(bool $getShared = true): \App\Application\Chatbot\Handler\StartConversationHandler
    {
        if ($getShared) {
            return static::getSharedInstance('startConversation');
        }

        $database = db_connect();

        return new \App\Application\Chatbot\Handler\StartConversationHandler(
            new \App\Infrastructure\Chatbot\Persistence\CodeIgniterConversationRepository($database),
        );
    }

    public static function chatRequestLimiter(bool $getShared = true): \App\Infrastructure\Chatbot\ChatRequestLimiter
    {
        if ($getShared) {
            return static::getSharedInstance('chatRequestLimiter');
        }

        return new \App\Infrastructure\Chatbot\ChatRequestLimiter(
            db_connect(),
            new \App\Infrastructure\Chatbot\Persistence\SystemChatClock(),
            \App\Infrastructure\Chatbot\AI\AIProviderConfig::fromEnv()->rateLimitPerMinute,
            (int) env('ai.companyRateLimitPerMinute', 300),
        );
    }

    public static function chatConfirmation(bool $getShared = true): \App\Application\Chatbot\Confirmation\ConfirmationService
    {
        if ($getShared) {
            return static::getSharedInstance('chatConfirmation');
        }

        $database = db_connect();
        $writesEnabled = filter_var(env('ai.agentWritesEnabled', false), FILTER_VALIDATE_BOOL);
        $capabilities = $writesEnabled
            ? [
                \App\Application\Chatbot\Confirmation\RegisterReadingCapability::NAME
                    => static::registerReadingCapability(false),
            ]
            : [];
        return new \App\Application\Chatbot\Confirmation\ConfirmationService(
            new \App\Infrastructure\Chatbot\Confirmation\CodeIgniterConfirmationStore($database),
            new \App\Infrastructure\Chatbot\Persistence\CodeIgniterConversationRepository($database),
            new CodeIgniterAuditTrail($database),
            capabilities: $capabilities, // Apagado por defecto: ninguna escritura operativa autorizada.
            ttlSeconds: (int) env('ai.confirmationTtlSeconds', 600),
            clock: new \App\Infrastructure\Chatbot\Persistence\SystemChatClock(),
            messages: new \App\Infrastructure\Chatbot\Persistence\CodeIgniterMessageRepository($database),
        );
    }

    public static function chatWorkspace(bool $getShared = true): \App\Application\Chatbot\ChatWorkspace
    {
        return $getShared ? static::getSharedInstance('chatWorkspace') : new \App\Application\Chatbot\ChatWorkspace(
            new \App\Infrastructure\Chatbot\Persistence\CodeIgniterConversationRepository(db_connect()),
            new \App\Infrastructure\Chatbot\Persistence\CodeIgniterDraftStore(db_connect()),
        );
    }

    public static function chatEntityResolver(bool $getShared = true): \App\Application\Chatbot\ResolveEntity
    {
        return $getShared ? static::getSharedInstance('chatEntityResolver') : new \App\Application\Chatbot\ResolveEntity(
            new \App\Infrastructure\Chatbot\CodeIgniterEntityLookup(db_connect()),
        );
    }

    public static function chatUsage(bool $getShared = true): \App\Application\Chatbot\Usage\ChatUsage
    {
        return $getShared ? static::getSharedInstance('chatUsage') : new \App\Application\Chatbot\Usage\ChatUsage(
            new \App\Infrastructure\Chatbot\Persistence\CodeIgniterUsageStore(db_connect()),
            new \App\Infrastructure\Chatbot\AI\CompanyProviderFactory(),
        );
    }

    public static function processMessage(bool $getShared = true): \App\Application\Chatbot\Handler\ProcessMessageHandler
    {
        if ($getShared) {
            return static::getSharedInstance('processMessage');
        }

        $database = db_connect();

        $registry = new \App\Infrastructure\Chatbot\Tools\StaticToolRegistry();
        $writesEnabled = filter_var(env('ai.agentWritesEnabled', false), FILTER_VALIDATE_BOOL);
        $writeProposer = null;
        $registerReadingCapability = null;
        if ($writesEnabled) {
            $registerReadingCapability = static::registerReadingCapability(false);
            $writeProposer = new \App\Infrastructure\Chatbot\Confirmation\CodeIgniterAgentWriteProposer(
                $database,
                static::chatConfirmation(false),
            );
        }
        return new \App\Application\Chatbot\Handler\ProcessMessageHandler(
            new \App\Infrastructure\Chatbot\Persistence\CodeIgniterMessageRepository($database),
            $registry,
            new \App\Infrastructure\Chatbot\AI\MiniMaxProvider(
                \App\Infrastructure\Chatbot\AI\AIProviderConfig::fromEnv(),
            ),
            new \App\Infrastructure\Chatbot\Tools\ToolExecutor(
                new \App\Infrastructure\Assets\CodeIgniterEquipmentSearch($database),
                $registry,
            ),
            new \App\Infrastructure\Chatbot\Persistence\SystemChatClock(),
            new \App\Infrastructure\Chatbot\Persistence\CodeIgniterConversationRepository($database),
            usage: static::chatUsage(),
            guideCatalog: new \App\Infrastructure\Chatbot\Guides\StaticUsageGuideCatalog(),
            registerReadingCapability: $registerReadingCapability,
            writeProposer: $writeProposer,
        );
    }

    /*
     * public static function example($getShared = true)
     * {
     *     if ($getShared) {
     *         return static::getSharedInstance('example');
     *     }
     *
     *     return new \CodeIgniter\Example();
     * }
     */

    // Cuenta corriente de clientes (#530): composition root del contexto.

    /**
     * Deuda prevista por tramo (#589). Lo usan Viajes (por su puerto
     * `TripCommercialForecast`) y los casos de uso de la cuenta corriente.
     */
    public static function legForecastReconciler(bool $getShared = true): \App\Application\CustomerAccounts\LegForecastReconciler
    {
        if ($getShared) {
            return static::getSharedInstance('legForecastReconciler');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\LegForecastReconciler(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterBillableLegLookup($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountRepository($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterLegForecastRepository($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountsUnitOfWork($db),
            new \App\Infrastructure\CustomerAccounts\SystemCustomerAccountsClock(),
            static::auditTrail(),
        );
    }

    public static function exceptTripFromForecast(bool $getShared = true): \App\Application\CustomerAccounts\ExceptTripFromForecast
    {
        if ($getShared) {
            return static::getSharedInstance('exceptTripFromForecast');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\ExceptTripFromForecast(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterLegForecastRepository($db),
            static::legForecastReconciler(),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountsUnitOfWork($db),
            new \App\Infrastructure\CustomerAccounts\SystemCustomerAccountsClock(),
            static::auditTrail(),
        );
    }

    public static function formalizeLegCharge(bool $getShared = true): \App\Application\CustomerAccounts\FormalizeLegCharge
    {
        if ($getShared) {
            return static::getSharedInstance('formalizeLegCharge');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\FormalizeLegCharge(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterBillableLegLookup($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountRepository($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterExchangeRateCatalog($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountsUnitOfWork($db),
            new \App\Infrastructure\CustomerAccounts\SystemCustomerAccountsClock(),
            static::auditTrail(),
            static::legForecastReconciler(),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterLegAuthorizedInvoiceLookup($db),
        );
    }

    public static function annulCustomerCharge(bool $getShared = true): \App\Application\CustomerAccounts\AnnulCustomerCharge
    {
        if ($getShared) {
            return static::getSharedInstance('annulCustomerCharge');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\AnnulCustomerCharge(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountRepository($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountsUnitOfWork($db),
            new \App\Infrastructure\CustomerAccounts\SystemCustomerAccountsClock(),
            static::auditTrail(),
            static::legForecastReconciler(),
        );
    }

    public static function markLegNonCollectible(bool $getShared = true): \App\Application\CustomerAccounts\MarkLegNonCollectible
    {
        if ($getShared) {
            return static::getSharedInstance('markLegNonCollectible');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\MarkLegNonCollectible(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterBillableLegLookup($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountRepository($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountsUnitOfWork($db),
            new \App\Infrastructure\CustomerAccounts\SystemCustomerAccountsClock(),
            static::auditTrail(),
            static::legForecastReconciler(),
        );
    }

    public static function reopenNonCollectibleLeg(bool $getShared = true): \App\Application\CustomerAccounts\ReopenNonCollectibleLeg
    {
        if ($getShared) {
            return static::getSharedInstance('reopenNonCollectibleLeg');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\ReopenNonCollectibleLeg(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterBillableLegLookup($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountRepository($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountsUnitOfWork($db),
            new \App\Infrastructure\CustomerAccounts\SystemCustomerAccountsClock(),
            static::auditTrail(),
            static::legForecastReconciler(),
        );
    }

    public static function registerOpeningBalance(bool $getShared = true): \App\Application\CustomerAccounts\RegisterOpeningBalance
    {
        if ($getShared) {
            return static::getSharedInstance('registerOpeningBalance');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\RegisterOpeningBalance(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountRepository($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterExchangeRateCatalog($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountsUnitOfWork($db),
            new \App\Infrastructure\CustomerAccounts\SystemCustomerAccountsClock(),
            static::auditTrail(),
        );
    }

    public static function getCommercialClosingQueue(bool $getShared = true): \App\Application\CustomerAccounts\GetCommercialClosingQueue
    {
        if ($getShared) {
            return static::getSharedInstance('getCommercialClosingQueue');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\GetCommercialClosingQueue(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountReadModel($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterExchangeRateCatalog($db),
        );
    }

    public static function listCustomerAccounts(bool $getShared = true): \App\Application\CustomerAccounts\ListCustomerAccounts
    {
        if ($getShared) {
            return static::getSharedInstance('listCustomerAccounts');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\ListCustomerAccounts(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountReadModel($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterExchangeRateCatalog($db),
        );
    }

    public static function getCustomerStatement(bool $getShared = true): \App\Application\CustomerAccounts\GetCustomerStatement
    {
        if ($getShared) {
            return static::getSharedInstance('getCustomerStatement');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\GetCustomerStatement(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountReadModel($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerPaymentReadModel($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterExchangeRateCatalog($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerReceiptReadModel($db),
        );
    }

    // Recibos y cobranzas de clientes (#536): composition root del contexto.

    public static function createCustomerReceipt(bool $getShared = true): \App\Application\CustomerAccounts\CreateCustomerReceipt
    {
        if ($getShared) {
            return static::getSharedInstance('createCustomerReceipt');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\CreateCustomerReceipt(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerReceiptRepository($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterExchangeRateCatalog($db),
            static::receiptSettlement(),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountsUnitOfWork($db),
            new \App\Infrastructure\CustomerAccounts\SystemCustomerAccountsClock(),
            static::auditTrail(),
        );
    }

    /** Lleva el recibo al libro de cobranzas: cada medio es un cobro de #588 (#536). */
    public static function receiptSettlement(bool $getShared = true): \App\Application\CustomerAccounts\ReceiptSettlement
    {
        if ($getShared) {
            return static::getSharedInstance('receiptSettlement');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\ReceiptSettlement(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerReceiptRepository($db),
            static::customerPaymentLedger(),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountsUnitOfWork($db),
            new \App\Infrastructure\CustomerAccounts\SystemCustomerAccountsClock(),
            static::auditTrail(),
        );
    }

    public static function confirmCustomerReceipt(bool $getShared = true): \App\Application\CustomerAccounts\ConfirmCustomerReceipt
    {
        if ($getShared) {
            return static::getSharedInstance('confirmCustomerReceipt');
        }

        return new \App\Application\CustomerAccounts\ConfirmCustomerReceipt(static::receiptSettlement());
    }

    public static function annulCustomerReceipt(bool $getShared = true): \App\Application\CustomerAccounts\AnnullCustomerReceipt
    {
        if ($getShared) {
            return static::getSharedInstance('annulCustomerReceipt');
        }

        return new \App\Application\CustomerAccounts\AnnullCustomerReceipt(static::receiptSettlement());
    }

    public static function accreditReceiptInstrument(bool $getShared = true): \App\Application\CustomerAccounts\AccreditReceiptInstrument
    {
        if ($getShared) {
            return static::getSharedInstance('accreditReceiptInstrument');
        }

        return new \App\Application\CustomerAccounts\AccreditReceiptInstrument(static::receiptSettlement());
    }

    public static function imputeCustomerPayment(bool $getShared = true): \App\Application\CustomerAccounts\ImputeCustomerPayment
    {
        if ($getShared) {
            return static::getSharedInstance('imputeCustomerPayment');
        }

        return new \App\Application\CustomerAccounts\ImputeCustomerPayment(static::receiptSettlement());
    }

    public static function discardCustomerReceiptDraft(bool $getShared = true): \App\Application\CustomerAccounts\DiscardCustomerReceiptDraft
    {
        if ($getShared) {
            return static::getSharedInstance('discardCustomerReceiptDraft');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\DiscardCustomerReceiptDraft(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerReceiptRepository($db),
            new \App\Infrastructure\CustomerAccounts\LocalPrivateReceiptAttachmentStorage(),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountsUnitOfWork($db),
            new \App\Infrastructure\CustomerAccounts\SystemCustomerAccountsClock(),
            static::auditTrail(),
        );
    }

    public static function listCustomerReceipts(bool $getShared = true): \App\Application\CustomerAccounts\ListCustomerReceipts
    {
        if ($getShared) {
            return static::getSharedInstance('listCustomerReceipts');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\ListCustomerReceipts(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerReceiptReadModel($db),
        );
    }

    public static function getCustomerReceiptForm(bool $getShared = true): \App\Application\CustomerAccounts\GetCustomerReceiptForm
    {
        if ($getShared) {
            return static::getSharedInstance('getCustomerReceiptForm');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\GetCustomerReceiptForm(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerReceiptReadModel($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterExchangeRateCatalog($db),
        );
    }

    public static function getCustomerReceipt(bool $getShared = true): \App\Application\CustomerAccounts\GetCustomerReceipt
    {
        if ($getShared) {
            return static::getSharedInstance('getCustomerReceipt');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\GetCustomerReceipt(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerReceiptReadModel($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterExchangeRateCatalog($db),
        );
    }

    public static function generateCustomerReceiptPdf(bool $getShared = true): \App\Application\CustomerAccounts\GenerateCustomerReceiptPdf
    {
        if ($getShared) {
            return static::getSharedInstance('generateCustomerReceiptPdf');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\GenerateCustomerReceiptPdf(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerReceiptReadModel($db),
            new \App\Infrastructure\CustomerAccounts\FpdfCustomerReceiptPdfGenerator(),
        );
    }

    public static function uploadReceiptAttachment(bool $getShared = true): \App\Application\CustomerAccounts\UploadReceiptAttachment
    {
        if ($getShared) {
            return static::getSharedInstance('uploadReceiptAttachment');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\UploadReceiptAttachment(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerReceiptRepository($db),
            new \App\Infrastructure\CustomerAccounts\FileinfoReceiptFileInspector(),
            new \App\Infrastructure\CustomerAccounts\LocalPrivateReceiptAttachmentStorage(),
            new \App\Infrastructure\CustomerAccounts\SystemCustomerAccountsClock(),
            static::auditTrail(),
        );
    }

    public static function downloadReceiptAttachment(bool $getShared = true): \App\Application\CustomerAccounts\DownloadReceiptAttachment
    {
        if ($getShared) {
            return static::getSharedInstance('downloadReceiptAttachment');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\DownloadReceiptAttachment(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerReceiptRepository($db),
            new \App\Infrastructure\CustomerAccounts\LocalPrivateReceiptAttachmentStorage(),
        );
    }

    /** Cobranzas de clientes: alta, acreditación y anulación (#588). */
    public static function registerCustomerPayment(bool $getShared = true): \App\Application\CustomerAccounts\RegisterCustomerPayment
    {
        if ($getShared) {
            return static::getSharedInstance('registerCustomerPayment');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\RegisterCustomerPayment(static::customerPaymentLedger());
    }

    /**
     * Libro de cobranzas (#588, #536): el único camino por el que un cobro
     * entra, se acredita, se imputa o sale del libro. Lo usan el cobro suelto y
     * el recibo; cada uno autoriza con su propio permiso.
     */
    public static function customerPaymentLedger(bool $getShared = true): \App\Application\CustomerAccounts\CustomerPaymentLedger
    {
        if ($getShared) {
            return static::getSharedInstance('customerPaymentLedger');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\CustomerPaymentLedger(
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerPaymentRepository($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterExchangeRateCatalog($db),
            new \App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountsUnitOfWork($db),
            new \App\Infrastructure\CustomerAccounts\SystemCustomerAccountsClock(),
            static::auditTrail(),
        );
    }

    public static function creditCustomerPayment(bool $getShared = true): \App\Application\CustomerAccounts\CreditCustomerPayment
    {
        if ($getShared) {
            return static::getSharedInstance('creditCustomerPayment');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\CreditCustomerPayment(static::customerPaymentLedger());
    }

    public static function annulCustomerPayment(bool $getShared = true): \App\Application\CustomerAccounts\AnnulCustomerPayment
    {
        if ($getShared) {
            return static::getSharedInstance('annulCustomerPayment');
        }

        $db = db_connect();

        return new \App\Application\CustomerAccounts\AnnulCustomerPayment(static::customerPaymentLedger());
    }

    public static function registerNeumatic(bool $getShared = true): \App\Application\Neumaticos\RegisterNeumatic
    {
        if ($getShared) {
            return static::getSharedInstance('registerNeumatic');
        }

        $db = db_connect();

        return new \App\Application\Neumaticos\RegisterNeumatic(
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticRepository($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticCatalog($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticBranchScope($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticsUnitOfWork($db),
            new \App\Infrastructure\Neumaticos\SystemNeumaticClock(),
        );
    }

    public static function updateNeumatic(bool $getShared = true): \App\Application\Neumaticos\UpdateNeumatic
    {
        if ($getShared) {
            return static::getSharedInstance('updateNeumatic');
        }

        $db = db_connect();

        return new \App\Application\Neumaticos\UpdateNeumatic(
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticRepository($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticCatalog($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticsUnitOfWork($db),
            new \App\Infrastructure\Neumaticos\SystemNeumaticClock(),
        );
    }

    public static function changeNeumaticStatus(bool $getShared = true): \App\Application\Neumaticos\ChangeNeumaticStatus
    {
        if ($getShared) {
            return static::getSharedInstance('changeNeumaticStatus');
        }

        $db = db_connect();

        return new \App\Application\Neumaticos\ChangeNeumaticStatus(
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticRepository($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticsUnitOfWork($db),
            new \App\Infrastructure\Neumaticos\SystemNeumaticClock(),
        );
    }

    public static function registerNeumaticDepositMovement(bool $getShared = true): \App\Application\Neumaticos\RegisterDepositMovement
    {
        if ($getShared) {
            return static::getSharedInstance('registerNeumaticDepositMovement');
        }

        $db = db_connect();

        return new \App\Application\Neumaticos\RegisterDepositMovement(
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticRepository($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticDepositRepository($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticsUnitOfWork($db),
            new \App\Infrastructure\Neumaticos\SystemNeumaticClock(),
        );
    }

    public static function getNeumaticPerformance(bool $getShared = true): \App\Application\Neumaticos\GetNeumaticPerformance
    {
        if ($getShared) {
            return static::getSharedInstance('getNeumaticPerformance');
        }

        return new \App\Application\Neumaticos\GetNeumaticPerformance(
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticRepository(db_connect()),
        );
    }

    public static function neumaticMasterCatalog(bool $getShared = true): \App\Application\Neumaticos\NeumaticMasterCatalog
    {
        if ($getShared) {
            return static::getSharedInstance('neumaticMasterCatalog');
        }

        $db = db_connect();

        return new \App\Application\Neumaticos\NeumaticMasterCatalog(
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticMasterRepository($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticCatalog($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticBranchScope($db),
        );
    }

    public static function neumaticRegistry(bool $getShared = true): \App\Application\Neumaticos\GetNeumaticRegistry
    {
        if ($getShared) {
            return static::getSharedInstance('neumaticRegistry');
        }

        $db = db_connect();

        return new \App\Application\Neumaticos\GetNeumaticRegistry(
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticRegistryReadModel($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticBranchScope($db),
        );
    }

    public static function neumaticDetail(bool $getShared = true): \App\Application\Neumaticos\GetNeumaticDetail
    {
        if ($getShared) {
            return static::getSharedInstance('neumaticDetail');
        }

        $db = db_connect();
        $fleet = new \App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup($db);

        return new \App\Application\Neumaticos\GetNeumaticDetail(
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticRegistryReadModel($db),
            static::getNeumaticPerformance(false),
            $fleet,
            $fleet,
            new \App\Infrastructure\WorkOrders\CodeIgniterNeumaticGomeriaOrderHistory($db),
        );
    }

    public static function neumaticDeposit(bool $getShared = true): \App\Application\Neumaticos\GetNeumaticDeposit
    {
        if ($getShared) {
            return static::getSharedInstance('neumaticDeposit');
        }

        return new \App\Application\Neumaticos\GetNeumaticDeposit(
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticDepositReadModel(db_connect()),
        );
    }

    public static function getNeumaticAssembly(bool $getShared = true): \App\Application\Neumaticos\GetNeumaticAssembly
    {
        if ($getShared) {
            return static::getSharedInstance('getNeumaticAssembly');
        }

        $db = db_connect();

        return new \App\Application\Neumaticos\GetNeumaticAssembly(
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticAssemblyReadModel($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticAxleConfigurationRepository($db),
            new \App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticBranchScope($db),
        );
    }

    public static function saveNeumaticAxleConfiguration(bool $getShared = true): \App\Application\Neumaticos\SaveNeumaticAxleConfiguration
    {
        if ($getShared) {
            return static::getSharedInstance('saveNeumaticAxleConfiguration');
        }

        $db = db_connect();

        return new \App\Application\Neumaticos\SaveNeumaticAxleConfiguration(
            new \App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticAssemblyReadModel($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticAxleConfigurationRepository($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticsUnitOfWork($db),
        );
    }

    public static function assignNeumaticOnTruck(bool $getShared = true): \App\Application\Neumaticos\AssignNeumaticOnTruck
    {
        if ($getShared) {
            return static::getSharedInstance('assignNeumaticOnTruck');
        }

        $db = db_connect();

        return new \App\Application\Neumaticos\AssignNeumaticOnTruck(
            new \App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticAxleConfigurationRepository($db),
            static::mountNeumatic(false),
        );
    }

    /**
     * Colocar y extraer comparten la conexión con Medición: la lectura del
     * equipo queda en la misma transacción que la colocación.
     */
    public static function mountNeumatic(bool $getShared = true): \App\Application\Neumaticos\MountNeumatic
    {
        if ($getShared) {
            return static::getSharedInstance('mountNeumatic');
        }

        $db = db_connect();

        return new \App\Application\Neumaticos\MountNeumatic(
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticRepository($db),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticDepositRepository($db),
            new \App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup($db),
            new \App\Infrastructure\Neumaticos\MeasurementNeumaticReadingRecorder(static::registerReading(false)),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticsUnitOfWork($db),
            new \App\Infrastructure\Neumaticos\SystemNeumaticClock(),
        );
    }

    public static function removeNeumatic(bool $getShared = true): \App\Application\Neumaticos\RemoveNeumatic
    {
        if ($getShared) {
            return static::getSharedInstance('removeNeumatic');
        }

        $db = db_connect();

        return new \App\Application\Neumaticos\RemoveNeumatic(
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticRepository($db),
            new \App\Application\Neumaticos\NeumaticDetachment(
                new \App\Infrastructure\Neumaticos\MeasurementNeumaticReadingRecorder(static::registerReading(false)),
            ),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticsUnitOfWork($db),
            new \App\Infrastructure\Neumaticos\SystemNeumaticClock(),
        );
    }

    /**
     * Envío a gomería: extracción, cambio de estado y apertura de la OT en la
     * misma conexión y transacción.
     */
    public static function sendNeumaticToGomeria(bool $getShared = true): \App\Application\Neumaticos\SendNeumaticToGomeria
    {
        if ($getShared) {
            return static::getSharedInstance('sendNeumaticToGomeria');
        }

        $db = db_connect();

        return new \App\Application\Neumaticos\SendNeumaticToGomeria(
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticRepository($db),
            new \App\Application\Neumaticos\NeumaticDetachment(
                new \App\Infrastructure\Neumaticos\MeasurementNeumaticReadingRecorder(static::registerReading(false)),
            ),
            new \App\Infrastructure\Neumaticos\CodeIgniterNeumaticsUnitOfWork($db),
            new \App\Infrastructure\Neumaticos\SystemNeumaticClock(),
            static::gomeriaOrderLauncher(false),
        );
    }

    public static function openGomeriaWorkOrder(bool $getShared = true): \App\Application\WorkOrders\OpenGomeriaWorkOrder
    {
        if ($getShared) {
            return static::getSharedInstance('openGomeriaWorkOrder');
        }

        $db = db_connect();

        return new \App\Application\WorkOrders\OpenGomeriaWorkOrder(
            new \App\Infrastructure\WorkOrders\CodeIgniterWorkOrderRepository($db),
            new \App\Infrastructure\WorkOrders\CodeIgniterWorkOrderNumberGenerator($db),
            new \App\Infrastructure\WorkOrders\CodeIgniterWorkOrderTransaction($db),
            new \App\Infrastructure\WorkOrders\SystemClock(),
            new \App\Infrastructure\WorkOrders\CodeIgniterWorkOrderNeumaticLinks($db),
            new \App\Infrastructure\WorkOrders\CodeIgniterWorkOrderServiceTypes($db),
            new \App\Infrastructure\WorkOrders\CodeIgniterWorkOrderEquipmentDirectory($db),
        );
    }

    public static function gomeriaOrderLauncher(bool $getShared = true): \App\Application\Neumaticos\Port\GomeriaOrderLauncher
    {
        if ($getShared) {
            return static::getSharedInstance('gomeriaOrderLauncher');
        }

        return new \App\Infrastructure\Neumaticos\CodeIgniterGomeriaOrderLauncher(static::openGomeriaWorkOrder(false));
    }

    public static function facturacionConnectionStore(bool $getShared = true): \App\Application\Facturacion\Port\FacturacionConnectionStore
    {
        if ($getShared) {
            return static::getSharedInstance('facturacionConnectionStore');
        }

        return new \App\Infrastructure\Facturacion\CodeIgniterFacturacionConnectionStore(db_connect());
    }

    public static function arcaGateway(bool $getShared = true): \App\Application\Facturacion\Port\ArcaGateway
    {
        if ($getShared) {
            return static::getSharedInstance('arcaGateway');
        }

        return new \App\Infrastructure\Facturacion\VogelPortalArcaGateway(static::facturacionConnectionStore(false));
    }

    public static function exportacionParametrosReader(bool $getShared = true): \App\Application\Facturacion\Port\ExportacionParametrosReader
    {
        if ($getShared) {
            return static::getSharedInstance('exportacionParametrosReader');
        }

        return new \App\Infrastructure\Facturacion\VogelPortalArcaGateway(static::facturacionConnectionStore(false));
    }

    public static function diagnosticoPortalFacturacion(bool $getShared = true): \App\Application\Facturacion\Port\DiagnosticoPortalFacturacion
    {
        if ($getShared) {
            return static::getSharedInstance('diagnosticoPortalFacturacion');
        }

        return new \App\Infrastructure\Facturacion\VogelPortalArcaGateway(static::facturacionConnectionStore(false));
    }

    public static function probarConexionFacturacion(bool $getShared = true): \App\Application\Facturacion\ProbarConexionFacturacion
    {
        if ($getShared) {
            return static::getSharedInstance('probarConexionFacturacion');
        }

        return new \App\Application\Facturacion\ProbarConexionFacturacion(
            static::facturacionConnectionStore(false),
            static::facturacionConnectionSettings(false),
            static::diagnosticoPortalFacturacion(false),
            static::emisorFiscalReader(false),
            static::facturacionComprobanteReadModel(false),
        );
    }

    public static function obtenerParametrosExportacion(bool $getShared = true): \App\Application\Facturacion\ObtenerParametrosExportacion
    {
        if ($getShared) {
            return static::getSharedInstance('obtenerParametrosExportacion');
        }

        return new \App\Application\Facturacion\ObtenerParametrosExportacion(
            static::exportacionParametrosReader(false),
        );
    }

    public static function facturacionUnitOfWork(bool $getShared = true): \App\Application\Facturacion\Port\FacturacionUnitOfWork
    {
        if ($getShared) {
            return static::getSharedInstance('facturacionUnitOfWork');
        }

        return new \App\Infrastructure\Facturacion\CodeIgniterFacturacionUnitOfWork(db_connect());
    }

    public static function facturacionClock(bool $getShared = true): \App\Application\Facturacion\Port\FacturacionClock
    {
        if ($getShared) {
            return static::getSharedInstance('facturacionClock');
        }

        return new \App\Infrastructure\Facturacion\SystemFacturacionClock();
    }

    public static function comprobanteRepository(bool $getShared = true): \App\Application\Facturacion\Port\ComprobanteRepository
    {
        if ($getShared) {
            return static::getSharedInstance('comprobanteRepository');
        }

        return new \App\Infrastructure\Facturacion\CodeIgniterComprobanteRepository(db_connect());
    }

    public static function clienteFiscalReader(bool $getShared = true): \App\Application\Facturacion\Port\ClienteFiscalReader
    {
        if ($getShared) {
            return static::getSharedInstance('clienteFiscalReader');
        }

        return new \App\Infrastructure\Facturacion\CodeIgniterClienteFiscalReader(db_connect());
    }

    public static function aplicadorResultadoArca(bool $getShared = true): \App\Application\Facturacion\AplicadorResultadoArca
    {
        if ($getShared) {
            return static::getSharedInstance('aplicadorResultadoArca');
        }

        return new \App\Application\Facturacion\AplicadorResultadoArca();
    }

    public static function emitirComprobante(bool $getShared = true): \App\Application\Facturacion\EmitirComprobante
    {
        if ($getShared) {
            return static::getSharedInstance('emitirComprobante');
        }

        return new \App\Application\Facturacion\EmitirComprobante(
            static::comprobanteRepository(false),
            static::clienteFiscalReader(false),
            static::facturacionUnitOfWork(false),
            static::facturacionClock(false),
            static::arcaGateway(false),
            static::aplicadorResultadoArca(false),
            static::emisorFiscalReader(false),
            static::facturacionConnectionStore(false),
        );
    }

    public static function emisorFiscalReader(bool $getShared = true): \App\Application\Facturacion\Port\EmisorFiscalReader
    {
        if ($getShared) {
            return static::getSharedInstance('emisorFiscalReader');
        }

        return new \App\Infrastructure\Facturacion\CodeIgniterEmisorFiscalReader(db_connect());
    }

    public static function comprobantePdfRenderer(bool $getShared = true): \App\Application\Facturacion\Port\ComprobantePdfRenderer
    {
        if ($getShared) {
            return static::getSharedInstance('comprobantePdfRenderer');
        }

        return new \App\Infrastructure\Facturacion\FpdfComprobantePdfGenerator();
    }

    public static function generateComprobantePdf(bool $getShared = true): \App\Application\Facturacion\GenerateComprobantePdf
    {
        if ($getShared) {
            return static::getSharedInstance('generateComprobantePdf');
        }

        return new \App\Application\Facturacion\GenerateComprobantePdf(
            static::facturacionComprobanteReadModel(false),
            static::comprobantePdfRenderer(),
            static::emisorFiscalReader(false),
            static::facturacionConnectionStore(false),
        );
    }

    public static function consultarEstadoComprobante(bool $getShared = true): \App\Application\Facturacion\ConsultarEstadoComprobante
    {
        if ($getShared) {
            return static::getSharedInstance('consultarEstadoComprobante');
        }

        return new \App\Application\Facturacion\ConsultarEstadoComprobante(
            static::comprobanteRepository(false),
            static::facturacionUnitOfWork(false),
            static::facturacionClock(false),
            static::arcaGateway(false),
            static::aplicadorResultadoArca(false),
            static::comprobanteViajeRepository(false),
        );
    }

    /**
     * Reintento manual de una emisión pendiente con la misma referencia.
     * La auditoría se inyecta: el reintento se audita antes de reenviar.
     */
    public static function reintentarEmisionComprobante(bool $getShared = true): \App\Application\Facturacion\ReintentarEmisionComprobante
    {
        if ($getShared) {
            return static::getSharedInstance('reintentarEmisionComprobante');
        }

        return new \App\Application\Facturacion\ReintentarEmisionComprobante(
            static::comprobanteRepository(false),
            static::clienteFiscalReader(false),
            static::facturacionUnitOfWork(false),
            static::facturacionClock(false),
            static::arcaGateway(false),
            static::aplicadorResultadoArca(false),
            static::auditTrail(false),
            static::comprobanteViajeRepository(false),
        );
    }

    /**
     * Descarte operativo de un comprobante pendiente que ARCA no recibió.
     * Solo lo habilita el portal con NO_RECIBIDA y queda auditado.
     */
    public static function descartarComprobantePendiente(bool $getShared = true): \App\Application\Facturacion\DescartarComprobantePendiente
    {
        if ($getShared) {
            return static::getSharedInstance('descartarComprobantePendiente');
        }

        return new \App\Application\Facturacion\DescartarComprobantePendiente(
            static::comprobanteRepository(false),
            static::facturacionUnitOfWork(false),
            static::facturacionClock(false),
            static::arcaGateway(false),
            static::aplicadorResultadoArca(false),
            static::auditTrail(false),
            static::comprobanteViajeRepository(false),
        );
    }

    public static function reconciliarComprobantesPendientes(bool $getShared = true): ReconciliarComprobantesPendientes
    {
        if ($getShared) {
            return static::getSharedInstance('reconciliarComprobantesPendientes');
        }

        return new ReconciliarComprobantesPendientes(
            static::comprobanteRepository(false),
            static::consultarEstadoComprobante(false),
            static::facturacionClock(false),
        );
    }

    public static function facturacionComprobanteReadModel(bool $getShared = true): \App\Application\Facturacion\Port\ComprobanteReadModel
    {
        if ($getShared) {
            return static::getSharedInstance('facturacionComprobanteReadModel');
        }

        return new \App\Infrastructure\Facturacion\CodeIgniterComprobanteReadModel(db_connect());
    }

    public static function listFacturacionComprobantes(bool $getShared = true): \App\Application\Facturacion\ListComprobantes
    {
        if ($getShared) {
            return static::getSharedInstance('listFacturacionComprobantes');
        }

        return new \App\Application\Facturacion\ListComprobantes(static::facturacionComprobanteReadModel(false));
    }

    public static function getFacturacionComprobanteFicha(bool $getShared = true): \App\Application\Facturacion\GetComprobanteFicha
    {
        if ($getShared) {
            return static::getSharedInstance('getFacturacionComprobanteFicha');
        }

        return new \App\Application\Facturacion\GetComprobanteFicha(
            static::facturacionComprobanteReadModel(false),
            static::comprobanteViajeRepository(false),
            static::tramoFacturableReader(false),
            static::facturacionConnectionStore(false),
        );
    }

    public static function getFacturacionComprobanteForm(bool $getShared = true): \App\Application\Facturacion\GetComprobanteForm
    {
        if ($getShared) {
            return static::getSharedInstance('getFacturacionComprobanteForm');
        }

        return new \App\Application\Facturacion\GetComprobanteForm(static::facturacionComprobanteReadModel(false));
    }

    public static function buscarClientesFacturacion(bool $getShared = true): \App\Application\Facturacion\BuscarClientesFacturacion
    {
        if ($getShared) {
            return static::getSharedInstance('buscarClientesFacturacion');
        }

        return new \App\Application\Facturacion\BuscarClientesFacturacion(static::facturacionComprobanteReadModel(false));
    }

    public static function prepararEmisionComprobante(bool $getShared = true): \App\Application\Facturacion\PrepararEmisionComprobante
    {
        if ($getShared) {
            return static::getSharedInstance('prepararEmisionComprobante');
        }

        return new \App\Application\Facturacion\PrepararEmisionComprobante(static::facturacionComprobanteReadModel(false));
    }

    /**
     * Lectura de tramos facturables de Viajes, para Facturación (H3c).
     * Responde Viajes: el adaptador conoce sus tablas y filtra por empresa.
     */
    public static function tramoFacturableReader(bool $getShared = true): \App\Application\Facturacion\Port\TramoFacturableReader
    {
        if ($getShared) {
            return static::getSharedInstance('tramoFacturableReader');
        }

        return new \App\Infrastructure\Trips\CodeIgniterTramoFacturableReader(db_connect());
    }

    /** Vínculo comprobante ↔ tramo de viaje (H3c). Persistencia propia de Facturación. */
    public static function comprobanteViajeRepository(bool $getShared = true): \App\Application\Facturacion\Port\ComprobanteViajeRepository
    {
        if ($getShared) {
            return static::getSharedInstance('comprobanteViajeRepository');
        }

        return new \App\Infrastructure\Facturacion\CodeIgniterComprobanteViajeRepository(db_connect());
    }

    /** Estado de facturación por tramo y por viaje, que responde Facturación a Viajes. */
    public static function estadoFacturacionDeViaje(bool $getShared = true): \App\Application\Facturacion\Port\EstadoFacturacionDeViaje
    {
        if ($getShared) {
            return static::getSharedInstance('estadoFacturacionDeViaje');
        }

        return new \App\Infrastructure\Facturacion\CodeIgniterEstadoFacturacionDeViaje(
            db_connect(),
            static::comprobanteViajeRepository(false),
        );
    }

    public static function prepararFacturaDeViajeForm(bool $getShared = true): \App\Application\Facturacion\PrepararFacturaDeViajeForm
    {
        if ($getShared) {
            return static::getSharedInstance('prepararFacturaDeViajeForm');
        }

        return new \App\Application\Facturacion\PrepararFacturaDeViajeForm(
            static::tramoFacturableReader(false),
            static::facturacionComprobanteReadModel(false),
        );
    }

    public static function emitirFacturaDeViaje(bool $getShared = true): \App\Application\Facturacion\EmitirFacturaDeViaje
    {
        if ($getShared) {
            return static::getSharedInstance('emitirFacturaDeViaje');
        }

        return new \App\Application\Facturacion\EmitirFacturaDeViaje(
            static::prepararEmisionComprobante(false),
            static::emitirComprobante(false),
            static::tramoFacturableReader(false),
            static::comprobanteViajeRepository(false),
            static::auditTrail(false),
        );
    }

    /** Vista enmascarada y guardado cifrado de la conexión (pantalla de configuración). */
    public static function facturacionConnectionSettings(bool $getShared = true): \App\Application\Facturacion\Port\FacturacionConnectionSettings
    {
        if ($getShared) {
            return static::getSharedInstance('facturacionConnectionSettings');
        }

        return new \App\Infrastructure\Facturacion\CodeIgniterFacturacionConnectionSettings(db_connect());
    }

    /** El mismo adaptador que lee el emisor también lo guarda: una sola consulta de mapeo. */
    public static function emisorFiscalStore(bool $getShared = true): \App\Application\Facturacion\Port\EmisorFiscalStore
    {
        if ($getShared) {
            return static::getSharedInstance('emisorFiscalStore');
        }

        return new \App\Infrastructure\Facturacion\CodeIgniterEmisorFiscalReader(db_connect());
    }

    public static function alicuotaIvaAdmin(bool $getShared = true): \App\Application\Facturacion\Port\AlicuotaIvaAdmin
    {
        if ($getShared) {
            return static::getSharedInstance('alicuotaIvaAdmin');
        }

        return new \App\Infrastructure\Facturacion\CodeIgniterAlicuotaIvaAdmin(db_connect());
    }

    public static function getConfiguracionFacturacion(bool $getShared = true): \App\Application\Facturacion\GetConfiguracionFacturacion
    {
        if ($getShared) {
            return static::getSharedInstance('getConfiguracionFacturacion');
        }

        return new \App\Application\Facturacion\GetConfiguracionFacturacion(
            static::facturacionConnectionSettings(false),
            static::emisorFiscalStore(false),
            static::facturacionComprobanteReadModel(false),
        );
    }

    public static function guardarConexionFacturacion(bool $getShared = true): \App\Application\Facturacion\GuardarConexionFacturacion
    {
        if ($getShared) {
            return static::getSharedInstance('guardarConexionFacturacion');
        }

        return new \App\Application\Facturacion\GuardarConexionFacturacion(
            static::facturacionConnectionSettings(false),
            static::facturacionUnitOfWork(false),
            static::auditTrail(false),
        );
    }

    public static function guardarEmisorFiscal(bool $getShared = true): \App\Application\Facturacion\GuardarEmisorFiscal
    {
        if ($getShared) {
            return static::getSharedInstance('guardarEmisorFiscal');
        }

        return new \App\Application\Facturacion\GuardarEmisorFiscal(
            static::emisorFiscalStore(false),
            static::facturacionUnitOfWork(false),
            static::auditTrail(false),
        );
    }

    public static function cargarAlicuotasIvaEstandar(bool $getShared = true): \App\Application\Facturacion\CargarAlicuotasIvaEstandar
    {
        if ($getShared) {
            return static::getSharedInstance('cargarAlicuotasIvaEstandar');
        }

        return new \App\Application\Facturacion\CargarAlicuotasIvaEstandar(
            static::alicuotaIvaAdmin(false),
            static::facturacionUnitOfWork(false),
            static::auditTrail(false),
        );
    }
}
