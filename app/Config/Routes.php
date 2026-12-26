<?php

namespace Config;

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */
$routes->get('/', 'Home::index');

// Login publico (sin filtro)
$routes->get('login', 'Login::index');
$routes->post('login/authenticate', 'Login::authenticate');

// Acceso público por QR: sólo lectura de uso, sin sesión ni navegación interna.
$routes->get('mantenimiento/publico/equipo/(:segment)/lectura', 'PublicEquipmentReadings::show/$1');
$routes->post('mantenimiento/publico/equipo/(:segment)/lectura', 'PublicEquipmentReadings::store/$1');
$routes->post('mantenimiento/publico/equipo/(:segment)/lectura/analizar', 'PublicEquipmentReadings::analyze/$1');

// Enlace efímero (72 h) del WhatsApp de vencimientos: el chofer sube la foto
// del comprobante sin sesión; el token es la credencial y se revalida en servidor.
$routes->get('mantenimiento/publico/vencimientos/(:segment)', 'PublicExpirationDocuments::show/$1');
$routes->post('mantenimiento/publico/vencimientos/(:segment)', 'PublicExpirationDocuments::store/$1');
$routes->post('mantenimiento/publico/vencimientos/(:segment)/analizar', 'PublicExpirationDocuments::analyze/$1');

// Logout mutante y protegido por CSRF.
$routes->post('logout', 'Login::logout', ['filter' => 'auth']);

// Dashboard (protegido)
$routes->get('dashboard', 'Dashboard::index', ['filter' => 'auth']);
$routes->get('inicio', 'CommandCenter::index', ['filter' => 'auth']);

// Dashboard de viajes: lectura del historico importado, con scope de empresa y sucursal.
$routes->get('viajes', 'TripsDashboard::index', ['filter' => ['auth', 'permission:viajes.ver']]);
$routes->get('viajes/(:num)', 'TripsDashboard::detail/$1', ['filter' => ['auth', 'permission:viajes.ver']]);
$routes->get('viajes/rentabilidad', 'TripProfitability::index', ['filter' => ['auth', 'permission:viajes.economico.ver']]);

// Viajes operativos: tablero, planificación, inicio y cancelación con scope de empresa y sucursal.
$routes->get('viajes/operativos/dashboard', 'OperationalTripsDashboard::index', ['filter' => ['auth', 'permission:viajes.ver']]);
$routes->get('viajes/operativos/combustible-sin-precio', 'OperationalTripFuelPrices::index', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/combustible-sin-precio', 'OperationalTripFuelPrices::save', ['filter' => ['auth', 'permission:viajes.operar']]);
// Modulo de Combustible: el combustible cargado por cada viaje, con sus filtros
// y la carga de lo que falta. La conciliacion con el sensor va en su pestana.
$routes->get('viajes/combustible', 'FuelModule::index', ['filter' => ['auth', 'permission:viajes.ver']]);
$routes->post('viajes/combustible/(:num)/carga', 'FuelModule::cargar/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/combustible/precios', 'FuelModule::completarPrecios', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->get('viajes/operativos', 'OperationalTrips::index', ['filter' => ['auth', 'permission:viajes.ver']]);
$routes->get('viajes/operativos/nuevo', 'OperationalTrips::create', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->get('viajes/operativos/localidades', 'OperationalTrips::localities', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->get('viajes/operativos/localidades/provincias', 'OperationalTrips::provinces', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/localidades', 'OperationalTrips::storeLocality', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos', 'OperationalTrips::store', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->get('viajes/operativos/(:num)/resumen.pdf', 'OperationalTrips::summaryPdf/$1', ['filter' => ['auth', 'permission:viajes.economico.ver']]);
$routes->get('viajes/operativos/(:num)/resultado-empresa', 'OperationalTrips::companyResult/$1', ['filter' => ['auth', 'permission:viajes.economico.ver']]);
$routes->get('viajes/operativos/(:num)/liquidacion-chofer.pdf', 'OperationalTrips::driverSettlementPdf/$1', ['filter' => ['auth', 'permission:viajes.liquidacion_chofer.ver']]);
$routes->get('viajes/operativos/(:num)/liquidacion-chofer', 'OperationalTrips::driverSettlement/$1', ['filter' => ['auth', 'permission:viajes.liquidacion_chofer.ver']]);
// Cuenta corriente de choferes, etapa 1: solo consulta con el permiso de liquidación.
$routes->get('viajes/cuentas-choferes', 'DriverAccounts::index', ['filter' => ['auth', 'permission:viajes.liquidacion_chofer.ver']]);
$routes->get('viajes/cuentas-choferes/(:num)', 'DriverAccounts::show/$1', ['filter' => ['auth', 'permission:viajes.liquidacion_chofer.ver']]);
$routes->post('viajes/operativos/(:num)/liquidacion/pagar', 'OperationalTrips::markSettlementPaid/$1', ['filter' => ['auth', 'permission:viajes.liquidar']]);
$routes->post('viajes/operativos/(:num)/liquidacion/revertir', 'OperationalTrips::voidSettlementPayment/$1', ['filter' => ['auth', 'permission:viajes.liquidar']]);
$routes->get('viajes/operativos/(:num)/cierre', 'OperationalTrips::closingSummary/$1', ['filter' => ['auth', 'permission:viajes.ver']]);
$routes->get('viajes/operativos/(:num)', 'OperationalTrips::show/$1', ['filter' => ['auth', 'permission:viajes.ver']]);
$routes->post('viajes/operativos/(:num)/iniciar', 'OperationalTrips::start/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/cerrar', 'OperationalTrips::finish/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/tramos', 'OperationalTrips::addLeg/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/tramos/(:num)', 'OperationalTrips::updateLeg/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/tramos/(:num)/corregir', 'OperationalTrips::correctLeg/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/tramos/(:num)/fecha-fin', 'OperationalTrips::completeLegEndDate/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/tramos/(:num)/flete-facturacion', 'OperationalTrips::setLegInvoice/$1/$2', ['filter' => ['auth', 'permission:viajes.economico.ver']]);
$routes->post('viajes/operativos/(:num)/tramos/(:num)/anular', 'OperationalTrips::cancelLeg/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)', 'OperationalTrips::update/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/cancelar', 'OperationalTrips::cancel/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/combustible', 'OperationalTrips::addFuel/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
// Importacion del reporte de consumos de la tarjeta: la vista previa se abre
// en su propia URL y la confirmacion es un POST separado.
$routes->post('viajes/operativos/(:num)/combustible/importar', 'OperationalTrips::previewFuelImport/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->get('viajes/operativos/(:num)/combustible/importar', 'OperationalTrips::showFuelImport/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/combustible/importar/confirmar', 'OperationalTrips::confirmFuelImport/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/combustible/importar/descartar', 'OperationalTrips::discardFuelImport/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/combustible/(:num)', 'OperationalTrips::updateFuel/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/combustible/(:num)/eliminar', 'OperationalTrips::deleteFuel/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/gastos', 'OperationalTrips::addExpense/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/gastos/reatribuir-caja', 'OperationalTrips::reattributeExpensesToCash/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/gastos/(:num)', 'OperationalTrips::updateExpense/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/gastos/(:num)/eliminar', 'OperationalTrips::deleteExpense/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/caja', 'OperationalTrips::addCashMovement/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/caja/(:num)', 'OperationalTrips::updateCashMovement/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/caja/(:num)/eliminar', 'OperationalTrips::deleteCashMovement/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/haberes', 'OperationalTrips::addOtherEarning/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/haberes/(:num)', 'OperationalTrips::updateOtherEarning/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/haberes/(:num)/eliminar',
    'OperationalTrips::deleteOtherEarning/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/diario-bordo', 'OperationalTrips::addLogbookEntry/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/diario-bordo/(:num)', 'OperationalTrips::updateLogbookEntry/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/diario-bordo/(:num)/eliminar', 'OperationalTrips::deleteLogbookEntry/$1/$2', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/porcentaje', 'OperationalTrips::updateDriverPercentage/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
// Alta rapida de un concepto del catalogo desde el propio viaje: el operador
// no deja la pantalla para ir a Maestros de Viajes.
$routes->post('viajes/operativos/(:num)/conceptos', 'OperationalTrips::addConcept/$1', ['filter' => ['auth', 'permission:viajes.operar']]);
$routes->post('viajes/operativos/(:num)/categorias-gasto', 'OperationalTrips::addExpenseCategory/$1', ['filter' => ['auth', 'permission:viajes.operar']]);

// Cuenta corriente de clientes: cierre comercial por tramo y estado de cuenta
// multimoneda (#530, #588).
$routes->get('viajes/cierre-comercial', 'CustomerAccounts::closingQueue', ['filter' => ['auth', 'permission:clientes.cc.ver']]);
$routes->post('viajes/cierre-comercial/tramos/(:num)/formalizar', 'CustomerAccounts::formalize/$1', ['filter' => ['auth', 'permission:clientes.cc.formalizar']]);
$routes->post('viajes/cierre-comercial/tramos/(:num)/no-cobrable', 'CustomerAccounts::markNonCollectible/$1', ['filter' => ['auth', 'permission:clientes.cc.formalizar']]);
$routes->post('viajes/cierre-comercial/tramos/(:num)/reabrir', 'CustomerAccounts::reopenNonCollectible/$1', ['filter' => ['auth', 'permission:clientes.cc.formalizar']]);
$routes->post('clientes/cuenta-corriente/cargos/(:num)/anular', 'CustomerAccounts::annul/$1', ['filter' => ['auth', 'permission:clientes.cc.formalizar']]);
$routes->post('clientes/cuenta-corriente/cobranzas/(:num)/acreditar', 'CustomerAccounts::creditPayment/$1', ['filter' => ['auth', 'permission:clientes.cc.cobrar']]);
$routes->post('clientes/cuenta-corriente/cobranzas/(:num)/anular', 'CustomerAccounts::annulPayment/$1', ['filter' => ['auth', 'permission:clientes.cc.cobrar']]);
$routes->post('clientes/cuenta-corriente/(:num)/cobranzas', 'CustomerAccounts::registerPayment/$1', ['filter' => ['auth', 'permission:clientes.cc.cobrar']]);
$routes->get('clientes/cuenta-corriente', 'CustomerAccounts::accounts', ['filter' => ['auth', 'permission:clientes.cc.ver']]);
$routes->get('clientes/cuenta-corriente/(:num)', 'CustomerAccounts::statement/$1', ['filter' => ['auth', 'permission:clientes.cc.ver']]);
$routes->post('clientes/cuenta-corriente/(:num)/saldo-inicial', 'CustomerAccounts::openingBalance/$1', ['filter' => ['auth', 'permission:clientes.cc.formalizar']]);
// Deuda prevista (#589): excepción por viaje, con motivo.
$routes->post('clientes/cuenta-corriente/viajes/(:num)/exceptuar-previsto', 'CustomerAccounts::exceptForecast/$1', ['filter' => ['auth', 'permission:clientes.cc.formalizar']]);
$routes->post('clientes/cuenta-corriente/viajes/(:num)/levantar-excepcion', 'CustomerAccounts::liftForecastException/$1', ['filter' => ['auth', 'permission:clientes.cc.formalizar']]);

// Recibos y cobranzas de clientes (#536).
$routes->get('clientes/recibos', 'CustomerReceipts::index', ['filter' => ['auth', 'permission:clientes.recibos.ver']]);
$routes->get('clientes/recibos/nuevo/(:num)', 'CustomerReceipts::create/$1', ['filter' => ['auth', 'permission:clientes.recibos.registrar']]);
$routes->post('clientes/recibos', 'CustomerReceipts::store', ['filter' => ['auth', 'permission:clientes.recibos.registrar']]);
$routes->get('clientes/recibos/(:num)', 'CustomerReceipts::show/$1', ['filter' => ['auth', 'permission:clientes.recibos.ver']]);
$routes->post('clientes/recibos/(:num)/confirmar', 'CustomerReceipts::confirm/$1', ['filter' => ['auth', 'permission:clientes.recibos.confirmar']]);
$routes->post('clientes/recibos/(:num)/anular', 'CustomerReceipts::annul/$1', ['filter' => ['auth', 'permission:clientes.recibos.anular']]);
$routes->post('clientes/recibos/(:num)/descartar', 'CustomerReceipts::discard/$1', ['filter' => ['auth', 'permission:clientes.recibos.registrar']]);
$routes->post('clientes/recibos/(:num)/medios/(:num)/acreditar', 'CustomerReceipts::accredit/$1/$2', ['filter' => ['auth', 'permission:clientes.recibos.confirmar']]);
$routes->post('clientes/recibos/(:num)/imputar', 'CustomerReceipts::impute/$1', ['filter' => ['auth', 'permission:clientes.recibos.imputar']]);
$routes->get('clientes/recibos/(:num)/imprimir', 'CustomerReceipts::print/$1', ['filter' => ['auth', 'permission:clientes.recibos.imprimir']]);
$routes->post('clientes/recibos/(:num)/adjuntos', 'CustomerReceipts::uploadAttachment/$1', ['filter' => ['auth', 'permission:clientes.recibos.registrar']]);
$routes->get('clientes/recibos/(:num)/adjuntos/(:num)', 'CustomerReceipts::downloadAttachment/$1/$2', ['filter' => ['auth', 'permission:clientes.recibos.ver']]);

// Maestros independientes del módulo operativo de viajes y de la telemetría.
$routes->group('viajes/maestros', ['filter' => ['auth']], static function ($routes): void {
    $routes->get('', 'TripMasters::index', ['filter' => 'permission:viajes.maestros.ver']);
    $routes->post('', 'TripMasters::create', ['filter' => 'permission:viajes.maestros.editar']);
    $routes->post('cotizaciones', 'TripMasters::exchangeRates', ['filter' => 'permission:viajes.maestros.editar']);
    $routes->post('liquidaciones/default', 'TripMasters::liquidationDefault', ['filter' => 'permission:viajes.maestros.editar']);
    $routes->post('(:segment)/(:num)', 'TripMasters::update/$1/$2', ['filter' => 'permission:viajes.maestros.editar']);
    $routes->post('(:segment)/(:num)/estado', 'TripMasters::status/$1/$2', ['filter' => 'permission:viajes.maestros.editar']);
});

// Maestros de Neumáticos: marcas, modelos, tipos de cubierta y depósitos.
$routes->group('neumaticos/maestros', ['filter' => ['auth']], static function ($routes): void {
    $routes->get('', 'NeumaticMasters::index', ['filter' => 'permission:neumaticos.ver']);
    $routes->post('rapido', 'NeumaticMasters::quickCreate', ['filter' => 'permission:neumaticos.operar']);
    $routes->post('', 'NeumaticMasters::create', ['filter' => 'permission:neumaticos.operar']);
    $routes->post('(:segment)/(:num)', 'NeumaticMasters::update/$1/$2', ['filter' => 'permission:neumaticos.operar']);
    $routes->post('(:segment)/(:num)/estado', 'NeumaticMasters::status/$1/$2', ['filter' => 'permission:neumaticos.operar']);
});

// Armado del camión y sus semis: configuración de ejes y asignación en
// posiciones libres. Las rutas literales van antes del grupo `neumaticos`.
$routes->group('neumaticos/armado', ['filter' => ['auth']], static function ($routes): void {
    $routes->get('', 'NeumaticAssembly::index', ['filter' => 'permission:neumaticos.ver']);
    $routes->post('asignar', 'NeumaticAssembly::assign', ['filter' => 'permission:neumaticos.operar']);
    $routes->post('configuracion', 'NeumaticAssembly::configure', ['filter' => 'permission:neumaticos.operar']);
});

// Padrón y ficha de neumáticos.
$routes->group('neumaticos', ['filter' => ['auth']], static function ($routes): void {
    $routes->get('', 'Neumatics::index', ['filter' => 'permission:neumaticos.ver']);
    $routes->post('', 'Neumatics::store', ['filter' => 'permission:neumaticos.operar']);
    $routes->get('(:num)', 'Neumatics::show/$1', ['filter' => 'permission:neumaticos.ver']);
    $routes->post('(:num)', 'Neumatics::update/$1', ['filter' => 'permission:neumaticos.operar']);
    $routes->post('(:num)/estado', 'Neumatics::status/$1', ['filter' => 'permission:neumaticos.operar']);
    $routes->post('(:num)/colocar', 'Neumatics::mount/$1', ['filter' => 'permission:neumaticos.operar']);
    $routes->post('(:num)/extraer', 'Neumatics::remove/$1', ['filter' => 'permission:neumaticos.operar']);
    $routes->post('(:num)/gomeria', 'Neumatics::gomeria/$1', ['filter' => 'permission:neumaticos.operar']);
});

// Depósito de neumáticos: existencias y movimientos.
$routes->group('neumaticos/deposito', ['filter' => ['auth']], static function ($routes): void {
    $routes->get('', 'NeumaticDeposits::index', ['filter' => 'permission:neumaticos.ver']);
    $routes->post('movimientos', 'NeumaticDeposits::movement', ['filter' => 'permission:neumaticos.operar']);
});

// Refresco manual de la telemetría. POST + CSRF + permiso: escribir datos
// aunque sean de telemetría no es una operación de sólo ver. El mismo camino
// sirve en staging y en producción, donde no hay cron de sistema ni CLI.
$routes->post('mantenimiento/telemetria/actualizar', 'Telemetria::actualizar', ['filter' => 'auth']);

// Cron web seguro para hosting sin PHP CLI. Usa POST + X-Cron-Token y no CSRF.
$routes->post('internal/cron/notifications/dispatch', 'NotificationCron::dispatch');
$routes->post('internal/deploy/migrate', 'NotificationCron::migrate');
$routes->get('internal/deploy/migrate', 'NotificationCron::methodNotAllowed');
$routes->get('internal/cron/notifications/dispatch', 'NotificationCron::methodNotAllowed');
$routes->match(['put', 'patch', 'delete', 'options'], 'internal/cron/notifications/dispatch', 'NotificationCron::methodNotAllowed');

// Legacy: conservar hasta verificar que ninguna tarea Ferozo dependa de esta URL.
$routes->get('cron/notificaciones/(:segment)', 'NotificationCron::legacyDispatch/$1');

// Compatibilidad con enlaces antiguos emitidos antes de conocer el prefijo
// interno del grupo `mantenimiento` en el deploy plano.
$routes->get('planes', static function () {
    $query = service('request')->getUri()->getQuery();
    $target = base_url('mantenimiento/planes');
    return redirect()->to($query === '' ? $target : $target . '?' . $query);
}, ['filter' => ['auth', 'permission:planes.ver']]);

$routes->get('equipos/(:num)', static function (string $equipmentId) {
    $query = service('request')->getUri()->getQuery();
    $target = base_url('mantenimiento/equipos/' . (int) $equipmentId);
    return redirect()->to($query === '' ? $target : $target . '?' . $query);
}, ['filter' => ['auth', 'permission:equipos.ver']]);

$routes->get('empleados', static function () {
    $query = service('request')->getUri()->getQuery();
    $target = base_url('mantenimiento/empleados');
    return redirect()->to($query === '' ? $target : $target . '?' . $query);
}, ['filter' => ['auth', 'permission:empleados.ver']]);

// Administración global. El filtro también rechaza cuentas autenticadas no globales.
$routes->group('superadmin', ['filter' => 'superadmin'], static function ($routes): void {
    $routes->get('geografia/localidades/importar', 'GeographicCatalogImports::index');
    $routes->post('geografia/localidades/importar', 'GeographicCatalogImports::preview');
    $routes->post('geografia/localidades/confirmar', 'GeographicCatalogImports::confirm');
    $routes->get('clientes/importar', 'CustomerImports::index');
    $routes->get('clientes/importar/plantilla', 'CustomerImports::template');
    $routes->post('clientes/importar', 'CustomerImports::preview');
    $routes->get('clientes/importaciones/(:num)', 'CustomerImports::show/$1');
    $routes->get('clientes/importaciones/(:num)/revision.csv', 'CustomerImports::issues/$1');
    $routes->post('clientes/importaciones/(:num)/confirmar', 'CustomerImports::confirm/$1');
    $routes->post('clientes/importaciones/(:num)/cancelar', 'CustomerImports::cancel/$1');
    $routes->get('viajes/importar', 'TripImports::index');
    $routes->post('viajes/importar', 'TripImports::preview');
    $routes->get('viajes/importaciones/(:num)', 'TripImports::show/$1');
    $routes->post('viajes/importaciones/(:num)/sucursales', 'TripImports::assignBranches/$1');
    $routes->post('viajes/importaciones/(:num)/confirmar', 'TripImports::confirm/$1');
    $routes->post('viajes/importaciones/(:num)/cancelar', 'TripImports::cancel/$1');
    $routes->get('viajes/importaciones/(:num)/facturas', 'TripInvoiceReview::index/$1');
    $routes->get('viajes/importaciones/(:num)/facturas/buscar', 'TripInvoiceReview::searchTrips/$1');
    $routes->post('viajes/importaciones/(:num)/facturas/(:num)/viaje', 'TripInvoiceReview::assign/$1/$2');
    $routes->post('viajes/importaciones/(:num)/facturas/(:num)/desvincular', 'TripInvoiceReview::unassign/$1/$2');
    $routes->get('', 'SuperAdmin::index');
    $routes->get('auditoria', 'AuditChanges::index');
    $routes->get('telemetria/muestras/exportar', 'AdminTelemetrySamples::export');
    $routes->get('telemetria/muestras', 'AdminTelemetrySamples::index');
    $routes->get('telemetria/muestras/exportar', 'AdminTelemetrySamples::export');
    $routes->post('empresas', 'SuperAdmin::createCompany');
    $routes->post('empresas/(:num)', 'SuperAdmin::updateCompany/$1');
    $routes->post('empresas/(:num)/presentacion', 'SuperAdmin::assignCompanyPresentationProfile/$1');
    $routes->post('empresas/(:num)/notificaciones/prueba', 'SuperAdmin::testCompanyNotificationEmail/$1');
    $routes->post('empresas/(:num)/informes/prueba', 'SuperAdmin::testCompanyManagementReport/$1');
    $routes->post('empresas/(:num)/informes/lecturas/prueba', 'SuperAdmin::testCompanyReadingReport/$1');
    $routes->post('notificaciones/despachar', 'NotificationCron::manual');
    $routes->post('migraciones/aplicar', 'SuperAdmin::applyPendingMigrations');
    $routes->post('viajes/maestros/cargar-tsa', 'SuperAdmin::seedTsaTripMasterCatalogs');
    $routes->get('diagnosticos/vencimientos-regularizaciones', 'ExpirationRegularizationDiagnostics::run');
    $routes->post('whatsapp/prueba', 'SuperAdmin::testWhatsApp');
    $routes->get('whatsapp/resumen-diario', 'SuperAdmin::previewUserDailyWhatsAppDigest');
    $routes->post('whatsapp/probar-recordatorio-km', 'SuperAdmin::testWeeklyReadingReminderWhatsApp');
    $routes->post('whatsapp/probar-mantenimiento-preventivo', 'SuperAdmin::testPreventiveMaintenanceWhatsApp');
    $routes->post('whatsapp/probar-resumen-usuario', 'SuperAdmin::testUserDailyDigestWhatsApp');
    $routes->post('whatsapp/probar-por-patente', 'SuperAdmin::testWeeklyReadingReminderByPlate');
    $routes->post('whatsapp/preparar-piloto', 'SuperAdmin::prepareWhatsAppPilotScenario');
    $routes->post('whatsapp/auditar-celulares', 'SuperAdmin::auditDriverPhones');
    $routes->get('configuracion/notificaciones', 'NotificationSettings::index');
    $routes->post('configuracion/notificaciones', 'NotificationSettings::update');
    $routes->post('configuracion/notificaciones/probar-email', 'NotificationSettings::testEmail');
    $routes->post('configuracion/notificaciones/migrar', 'NotificationSettings::migrate');
    $routes->post('administradores', 'SuperAdmin::createCompanyAdministrator');
    $routes->post('usuarios/(:num)/empresa', 'SuperAdmin::assignCompany/$1');
    $routes->post('usuarios/(:num)/roles', 'SuperAdmin::assignRoles/$1');
    $routes->post('demo', 'DemoAdmin::provision');
});

$routes->group('administracion', ['filter' => ['auth']], static function ($routes): void {
    $routes->get('integraciones/telemetria', 'Telemetria::integraciones', ['filter' => 'permission:equipos.editar']);
    $routes->post('integraciones/telemetria', 'Telemetria::guardarIntegracion', ['filter' => 'permission:equipos.editar']);
    $routes->post('integraciones/telemetria/autotrac/probar', 'Telemetria::probarAutotrac', ['filter' => 'permission:equipos.editar']);
    $routes->get('integraciones/telemetria/(:num)/unidades', 'Telemetria::unidades/$1', ['filter' => 'permission:equipos.editar']);
    $routes->post('integraciones/telemetria/(:num)/vinculos', 'Telemetria::guardarVinculos/$1', ['filter' => 'permission:equipos.editar']);
    $routes->get('sucursales', 'TenantAdmin::branches', ['filter' => 'permission:sucursales.ver']);
    $routes->post('sucursales', 'TenantAdmin::createBranch', ['filter' => 'permission:sucursales.editar']);
    $routes->post('sucursales/(:num)', 'TenantAdmin::updateBranch/$1', ['filter' => 'permission:sucursales.editar']);
    $routes->get('usuarios', 'TenantAdmin::users', ['filter' => 'permission:usuarios.ver']);
    $routes->post('usuarios', 'TenantAdmin::createUser', ['filter' => ['permission:usuarios.editar', 'permission:roles.editar']]);
    $routes->post('usuarios/(:num)', 'TenantAdmin::updateUser/$1', ['filter' => 'permission:usuarios.editar']);
    $routes->post('usuarios/(:num)/acceso', 'TenantAdmin::assignUserAccess/$1', ['filter' => ['permission:usuarios.editar', 'permission:roles.editar']]);
    $routes->post('usuarios/(:num)/password', 'TenantAdmin::resetUserPassword/$1', ['filter' => 'permission:usuarios.editar']);
});

$routes->group('mantenimiento', ['filter' => ['auth']], static function ($routes): void {
    $routes->get('telemetria/integraciones', static function () {
        return redirect()->to(base_url('administracion/integraciones/telemetria'));
    }, ['filter' => 'permission:equipos.editar']);
    $routes->get('telemetria/consumo', 'Telemetria::consumo', ['filter' => 'permission:equipos.ver']);
    $routes->get('telemetria/diagnostico', 'Telemetria::diagnostico', ['filter' => 'permission:equipos.ver']);
$routes->get('telemetria', 'Telemetria::flota', ['filter' => 'permission:equipos.ver']);
    $routes->post('telemetria/integraciones', 'Telemetria::guardarIntegracion', ['filter' => 'permission:equipos.editar']);
    $routes->get('', 'MaintenanceCircuit::index', ['filter' => 'permission:equipos.ver']);

    // Facturación electrónica: comprobantes de venta (H3a). El permiso de
    // lectura y el de emisión son distintos. Las rutas literales van antes de
    // `(:num)` para que `clientes` y `emitir` no se interpreten como un id.
    $routes->get('facturacion', 'FacturacionComprobantes::index', ['filter' => ['auth', 'permission:facturacion.ver']]);
    $routes->get('facturacion/emitir', 'FacturacionComprobantes::create', ['filter' => ['auth', 'permission:facturacion.emitir']]);
    $routes->get('facturacion/clientes', 'FacturacionComprobantes::clients', ['filter' => ['auth', 'permission:facturacion.emitir']]);
    $routes->get('facturacion/exportacion/parametros', 'FacturacionComprobantes::exportParameters', ['filter' => ['auth', 'permission:facturacion.emitir']]);
    $routes->post('facturacion', 'FacturacionComprobantes::store', ['filter' => ['auth', 'permission:facturacion.emitir']]);
    $routes->post('facturacion/(:num)/consultar', 'FacturacionComprobantes::refresh/$1', ['filter' => ['auth', 'permission:facturacion.emitir']]);
    $routes->post('facturacion/(:num)/reintentar', 'FacturacionComprobantes::retry/$1', ['filter' => ['auth', 'permission:facturacion.emitir']]);
    $routes->post('facturacion/(:num)/descartar', 'FacturacionComprobantes::discard/$1', ['filter' => ['auth', 'permission:facturacion.emitir']]);
    $routes->get('facturacion/(:num)/imprimir', 'FacturacionComprobantes::printPdf/$1', ['filter' => ['auth', 'permission:facturacion.imprimir']]);
    // Configuración (H4): conexión con el Portal Vogel, emisor fiscal y
    // alícuotas estándar. Son rutas literales y van antes de `(:num)`.
    $routes->get('facturacion/configuracion', 'FacturacionConfiguracion::index', ['filter' => ['auth', 'permission:facturacion.configurar']]);
    $routes->get('facturacion/configuracion/probar', 'FacturacionConfiguracion::testConnection', ['filter' => ['auth', 'permission:facturacion.configurar']]);
    $routes->post('facturacion/configuracion/conexion', 'FacturacionConfiguracion::saveConnection', ['filter' => ['auth', 'permission:facturacion.configurar']]);
    $routes->post('facturacion/configuracion/emisor', 'FacturacionConfiguracion::saveIssuer', ['filter' => ['auth', 'permission:facturacion.configurar']]);
    $routes->post('facturacion/configuracion/alicuotas', 'FacturacionConfiguracion::seedRates', ['filter' => ['auth', 'permission:facturacion.configurar']]);
    $routes->get('facturacion/(:num)', 'FacturacionComprobantes::show/$1', ['filter' => ['auth', 'permission:facturacion.ver']]);

    $routes->get('equipos', 'AssetManagement::index', ['filter' => 'permission:equipos.ver']);
    $routes->get('equipos/buscar', 'AssetManagement::quickSearch', ['filter' => 'permission:equipos.ver']);
    $routes->post('equipos', 'AssetManagement::createEquipment', ['filter' => 'permission:equipos.editar']);

    $routes->get('servicios', 'MaintenanceServices::index', ['filter' => 'permission:planes.ver']);
    $routes->get('proveedores', 'Providers::index', ['filter' => 'permission:proveedores.ver']);
    $routes->post('proveedores', 'Providers::create', ['filter' => 'permission:proveedores.editar']);
    $routes->post('proveedores/(:num)', 'Providers::update/$1', ['filter' => 'permission:proveedores.editar']);
    $routes->post('proveedores/(:num)/estado', 'Providers::status/$1', ['filter' => 'permission:proveedores.editar']);
    $routes->post('servicios', 'MaintenanceServices::create', ['filter' => 'permission:planes.editar']);
    $routes->post('servicios/(:num)', 'MaintenanceServices::update/$1', ['filter' => 'permission:planes.editar']);
    $routes->post('servicios/(:num)/estado', 'MaintenanceServices::status/$1', ['filter' => 'permission:planes.editar']);
    $routes->get('servicios/tareas/buscar', 'LibraryTaskCatalog::search', ['filter' => 'permission:planes.editar']);
    $routes->post('servicios/(:num)/tareas', 'LibraryTaskCatalog::link/$1', ['filter' => 'permission:planes.editar']);
    $routes->post('servicios/(:num)/tareas/nueva', 'LibraryTaskCatalog::createAndLink/$1', ['filter' => 'permission:planes.editar']);
    $routes->post('servicios/(:num)/tareas/(:num)/estado', 'LibraryTaskCatalog::status/$2', ['filter' => 'permission:planes.editar']);
    $routes->post('servicios/(:num)/materiales', 'MaintenanceServices::createMaterial/$1', ['filter' => 'permission:planes.editar']);
    $routes->post('servicios/(:num)/materiales/(:num)', 'MaintenanceServices::updateMaterial/$1/$2', ['filter' => 'permission:planes.editar']);
    $routes->post('servicios/(:num)/materiales/(:num)/estado', 'MaintenanceServices::materialStatus/$1/$2', ['filter' => 'permission:planes.editar']);

    // Catálogo de conceptos de costo. Los permisos se crean sin asignar a ningún rol:
    // hasta que el administrador los habilite, estas rutas responden 403 y el cierre de
    // órdenes se comporta como siempre.
    $routes->get('conceptos-costo', 'CostConcepts::index', ['filter' => 'permission:costos_conceptos.ver']);
    $routes->post('conceptos-costo', 'CostConcepts::create', ['filter' => 'permission:costos_conceptos.editar']);
    $routes->post('conceptos-costo/plantilla', 'CostConcepts::template', ['filter' => 'permission:costos_conceptos.editar']);
    $routes->post('conceptos-costo/(:num)', 'CostConcepts::update/$1', ['filter' => 'permission:costos_conceptos.editar']);
    $routes->post('conceptos-costo/(:num)/estado', 'CostConcepts::status/$1', ['filter' => 'permission:costos_conceptos.editar']);

    $routes->get('planes', 'PreventivePlans::index', ['filter' => 'permission:planes.ver']);
    $routes->post('planes', 'PreventivePlans::create', ['filter' => 'permission:planes.editar']);
    $routes->post('planes/desde-plantilla', 'PreventivePlans::createFromTemplates', ['filter' => 'permission:planes.editar']);
    $routes->post('planes/(:num)/editar', 'PreventivePlans::update/$1', ['filter' => 'permission:planes.editar']);
    $routes->post('planes/(:num)/orden', 'PreventivePlans::generateOrder/$1', ['filter' => 'permission:ordenes.editar']);
    $routes->get('lecturas/rapidas', 'QuickReadings::index', ['filter' => 'permission:equipos.ver']);
    $routes->post('lecturas/rapidas', 'QuickReadings::store', ['filter' => 'permission:lecturas.cargar']);
    $routes->post('lecturas/rapidas/fila', 'QuickReadings::storeRow', ['filter' => 'permission:lecturas.cargar']);
    $routes->post('lecturas/rapidas/avisos/(:num)/orden', 'QuickReadings::generateOrder/$1', ['filter' => 'permission:ordenes.editar']);

    $routes->get('lecturas/control', 'ReadingControl::index', ['filter' => ['auth', 'permission:equipos.ver']]);
    // Reclamo manual de lectura por WhatsApp. POST solamente. El destinatario
    // lo resuelve el servidor a partir del equipo; el cliente solo manda
    // equipmentId. CSRF se aplica globalmente en Config\Filters.
    $routes->post('lecturas/control/reclamar', 'ReadingControl::claim', ['filter' => ['auth', 'permission:lecturas.cargar']]);
    // Aceptación manual de kilometraje desde telemetría. POST, permiso de carga
    // de lecturas y confirmación explícita; el servidor resuelve el dato.
    $routes->post('lecturas/control/telemetria', 'ReadingControl::acceptTelemetry', ['filter' => ['auth', 'permission:lecturas.cargar']]);
    $routes->get('lecturas/(:num)/evidencia', 'PublicEquipmentReadings::evidence/$1', ['filter' => ['auth', 'permission:equipos.ver']]);
    $routes->post('lecturas/(:num)/evidencia/revisar', 'PublicEquipmentReadings::reviewEvidence/$1', ['filter' => ['auth', 'permission:lecturas.cargar']]);
    $routes->get('equipos/(:num)/operar', 'EquipmentOperations::show/$1', ['filter' => 'permission:equipos.ver']);
    $routes->post('equipos/(:num)/incidencias', 'EquipmentOperations::reportIncident/$1', ['filter' => 'permission:solicitudes.crear']);
    $routes->get('equipos/(:num)', 'EquipmentManagement::show/$1', ['filter' => 'permission:equipos.ver']);
    $routes->get('equipos/(:num)/qr.svg', 'AssetManagement::qr/$1', ['filter' => 'permission:equipos.ver']);
    $routes->post('equipos/(:num)/qr/regenerar', 'AssetManagement::regenerateQr/$1', ['filter' => 'permission:equipos.editar']);
    $routes->post('equipos/(:num)/editar', 'EquipmentManagement::update/$1', ['filter' => 'permission:equipos.editar']);
    $routes->post('equipos/(:num)/chofer', 'EquipmentManagement::assignDriver/$1', ['filter' => 'permission:empleados.editar']);
    $routes->post('equipos/(:num)/chofer/desvincular', 'EquipmentManagement::unassignDriver/$1', ['filter' => 'permission:empleados.editar']);
    $routes->post('equipos/(:num)/trasladar', 'EquipmentManagement::transfer/$1', ['filter' => 'permission:equipos.editar']);
    $routes->post('equipos/(:num)/baja', 'EquipmentManagement::decommission/$1', ['filter' => 'permission:equipos.editar']);
    $routes->post('equipos/(:num)/adjuntos', 'EquipmentManagement::uploadAttachment/$1', ['filter' => 'permission:equipos.editar']);
    $routes->post('equipos/(:num)/foto-principal', 'EquipmentManagement::uploadPrimaryPhoto/$1', ['filter' => 'permission:equipos.editar']);
    $routes->get('equipos/(:num)/foto-principal', 'EquipmentManagement::primaryPhoto/$1', ['filter' => 'permission:equipos.ver']);
    $routes->post('equipos/(:num)/foto-principal/retirar', 'EquipmentManagement::retirePrimaryPhoto/$1', ['filter' => 'permission:equipos.editar']);
    $routes->get('equipos/(:num)/adjuntos/(:num)/descargar', 'EquipmentManagement::downloadAttachment/$1/$2', ['filter' => 'permission:equipos.ver']);
    $routes->get('equipos/(:num)/ordenes/(:num)/importaciones/(:num)/documento', 'EquipmentManagement::downloadWorkOrderImport/$1/$2/$3', ['filter' => 'permission:equipos.ver']);
    $routes->post('equipos/(:num)/adjuntos/(:num)/retirar', 'EquipmentManagement::retireAttachment/$1/$2', ['filter' => 'permission:equipos.editar']);
    $routes->post('equipos/(:num)/relaciones', 'EquipmentManagement::createRelation/$1', ['filter' => 'permission:equipos.editar']);
    $routes->post('equipos/(:num)/relaciones/(:num)/finalizar', 'EquipmentManagement::finishRelation/$1/$2', ['filter' => 'permission:equipos.editar']);
    $routes->post('catalogos/tipos/(:num)', 'AssetManagement::updateEquipmentType/$1', ['filter' => 'permission:equipos.editar']);
    $routes->post('catalogos/marcas', 'AssetManagement::createBrand', ['filter' => 'permission:equipos.editar']);
    $routes->post('catalogos/marcas/(:num)', 'AssetManagement::renameBrand/$1', ['filter' => 'permission:equipos.editar']);
    $routes->post('catalogos/marcas/(:num)/inactivar', 'AssetManagement::inactivateBrand/$1', ['filter' => 'permission:equipos.editar']);
    $routes->post('catalogos/modelos', 'AssetManagement::createModel', ['filter' => 'permission:equipos.editar']);
    $routes->post('catalogos/modelos/(:num)', 'AssetManagement::renameModel/$1', ['filter' => 'permission:equipos.editar']);
    $routes->post('catalogos/modelos/(:num)/inactivar', 'AssetManagement::inactivateModel/$1', ['filter' => 'permission:equipos.editar']);

    $routes->get('empleados', 'Employees::index', ['filter' => 'permission:empleados.ver']);
    $routes->post('empleados', 'Employees::create', ['filter' => 'permission:empleados.editar']);
    $routes->post('empleados/(:num)', 'Employees::update/$1', ['filter' => 'permission:empleados.editar']);
    $routes->get('empleados/(:num)/foto', 'Employees::photo/$1', ['filter' => 'permission:empleados.ver']);
    $routes->post('empleados/(:num)/baja', 'Employees::terminate/$1', ['filter' => 'permission:empleados.editar']);

    $routes->get('vencimientos', 'Expirations::index');
    $routes->get('maestros/equipos', 'AssetManagement::catalogs', ['filter' => 'permission:equipos.editar']);
    $routes->get('maestros/vencimientos', 'Expirations::typesIndex');
    $routes->post('vencimientos/tipos', 'Expirations::createType');
    $routes->post('vencimientos/tipos/(:num)', 'Expirations::updateType/$1');
    $routes->post('vencimientos/tipos/(:num)/estado', 'Expirations::toggleType/$1');
    $routes->post('vencimientos', 'Expirations::create');
    $routes->post('vencimientos/(:num)', 'Expirations::update/$1');
    $routes->post('vencimientos/(:num)/renovar', 'Expirations::renew/$1');
    $routes->post('vencimientos/(:num)/retirar', 'Expirations::deactivate/$1');
    // Revisión de regularizaciones propuestas por choferes (permiso equipos.editar
    // validado además en el controlador, con alcance de empresa/sucursal).
    $routes->post('vencimientos/regularizaciones/(:num)/aprobar', 'Expirations::approveRegularization/$1');
    $routes->post('vencimientos/regularizaciones/(:num)/rechazar', 'Expirations::rejectRegularization/$1');
    $routes->get('vencimientos/regularizaciones/(:num)/adjunto', 'Expirations::downloadRegularizationAttachment/$1');

    $routes->get('importaciones', 'ImportManagement::index', ['filter' => 'permission:importaciones.ver']);
    $routes->get('importaciones/biblioteca', 'ImportManagement::library', ['filter' => 'permission:importaciones.ver']);
    $routes->post('importaciones/biblioteca/items/(:num)', 'ImportManagement::updateLibraryItem/$1', ['filter' => 'permission:importaciones.cargar']);
    $routes->get('importaciones/biblioteca/tareas/buscar', 'LibraryTaskCatalog::search', ['filter' => 'permission:importaciones.cargar']);
    $routes->post('importaciones/biblioteca/tareas/(:num)', 'ImportManagement::updateLibraryTask/$1', ['filter' => 'permission:importaciones.cargar']);
    $routes->post('importaciones/biblioteca/tareas/(:num)/estado', 'LibraryTaskCatalog::status/$1', ['filter' => 'permission:importaciones.cargar']);
    $routes->post('importaciones/biblioteca/tareas/(:num)/desvincular', 'LibraryTaskLinks::detach/$1', ['filter' => 'permission:importaciones.cargar']);
    $routes->post('importaciones/biblioteca/servicios/(:num)/tareas', 'LibraryTaskCatalog::link/$1', ['filter' => 'permission:importaciones.cargar']);
    $routes->post('importaciones/biblioteca/servicios/(:num)/tareas/nueva', 'LibraryTaskCatalog::createAndLink/$1', ['filter' => 'permission:importaciones.cargar']);
    $routes->get('importaciones/plantilla/(:segment)', 'ImportManagement::template/$1', ['filter' => 'permission:importaciones.cargar']);
    $routes->post('importaciones', 'ImportManagement::upload', ['filter' => 'permission:importaciones.cargar']);
    $routes->post('importaciones/choferes/preview', 'ImportManagement::driverAssignmentsPreview', ['filter' => ['permission:importaciones.cargar', 'permission:empleados.editar']]);
    $routes->post('importaciones/choferes/confirmar', 'ImportManagement::confirmDriverAssignments', ['filter' => ['permission:importaciones.cargar', 'permission:empleados.editar']]);
    $routes->get('importaciones/(:num)', 'ImportManagement::show/$1', ['filter' => 'permission:importaciones.ver']);
    $routes->post('importaciones/(:num)/confirmar', 'ImportManagement::confirm/$1', ['filter' => 'permission:importaciones.cargar']);
    $routes->post('importaciones/(:num)/cancelar', 'ImportManagement::cancel/$1', ['filter' => 'permission:importaciones.cargar']);

    $routes->post('equipos/(:num)/lecturas', 'MaintenanceCircuit::registerReading/$1', ['filter' => 'permission:lecturas.cargar']);
    $routes->post('equipos/(:num)/lecturas/(:num)/corregir', 'EquipmentManagement::correctReading/$1/$2', ['filter' => 'permission:lecturas.corregir']);
    $routes->post('equipos/(:num)/planes', 'MaintenanceCircuit::assignPlan/$1', ['filter' => 'permission:planes.editar']);
    $routes->post('vencimientos/detectar', 'MaintenanceCircuit::detectOverdue', ['filter' => 'permission:planes.editar']);
    $routes->post('avisos/(:num)/orden', 'MaintenanceCircuit::generateOrder/$1', ['filter' => 'permission:ordenes.editar']);
    // Con solo `ordenes.mi_trabajo` entra a "Mi trabajo": la consulta le muestra solo sus órdenes.
    $routes->get('ordenes', 'WorkOrders::index', ['filter' => 'permission:ordenes.ver,ordenes.mi_trabajo']);
    // El acceso de lectura es OR (creador o revisor); el caso de uso vuelve a
    // validarlo para no depender de la composición de filtros de rutas.
    $routes->get('solicitudes', 'WorkRequests::index');
    $routes->post('solicitudes/(:num)/revisar', 'WorkRequests::review/$1', ['filter' => 'permission:solicitudes.revisar']);
    $routes->get('ordenes/importar', 'WorkOrderDocumentImports::index', ['filter' => 'permission:ordenes.editar']);
    $routes->post('ordenes/importar', 'WorkOrderDocumentImports::upload', ['filter' => 'permission:ordenes.editar']);
    $routes->get('ordenes/importar/(:num)', 'WorkOrderDocumentImports::show/$1', ['filter' => 'permission:ordenes.editar']);
    $routes->post('ordenes/importar/(:num)/analizar', 'WorkOrderDocumentImports::analyze/$1', ['filter' => 'permission:ordenes.editar']);
    $routes->post('ordenes/importar/(:num)/confirmar', 'WorkOrderDocumentImports::confirm/$1', ['filter' => 'permission:ordenes.editar']);
    $routes->get('ordenes/importar/(:num)/documento', 'WorkOrderDocumentImports::document/$1', ['filter' => 'permission:ordenes.editar']);
    $routes->post('ordenes/correctivas', 'CorrectiveWorkOrders::create', ['filter' => 'permission:ordenes.editar']);
    $routes->get('ordenes/(:num)/imprimir', 'MaintenanceCircuit::printOrder/$1');
    $routes->post('ordenes/(:num)/iniciar', 'MaintenanceCircuit::startOrder/$1', ['filter' => 'permission:ordenes.editar']);
    $routes->post('ordenes/(:num)/esperar-repuestos', 'WorkOrderLifecycle::waitForParts/$1', ['filter' => 'permission:ordenes.editar']);
    $routes->post('ordenes/(:num)/reanudar', 'WorkOrderLifecycle::resume/$1', ['filter' => 'permission:ordenes.editar']);
    $routes->post('ordenes/(:num)/cancelar', 'MaintenanceCircuit::cancelOrder/$1', ['filter' => 'permission:ordenes.editar']);
    $routes->post('ordenes/(:num)/cerrar', 'MaintenanceCircuit::closeOrder/$1', ['filter' => 'permission:ordenes.cerrar']);
    $routes->post('ordenes/(:num)/cerrar-correctiva', 'CorrectiveWorkOrders::close/$1', ['filter' => 'permission:ordenes.cerrar']);
});

$routes->match(['get', 'post'], 'superadmin/diagnosticos/vencimientos-whatsapp', 'ExpirationWhatsAppDiagnostics::run', ['filter' => 'auth']);

$routes->group('mantenimiento/chatbot', ['filter' => ['auth', 'permission:chatbot.usar']], function ($routes) {
    $routes->get('/',               'Chatbot::index');
    $routes->post('conversaciones', 'Chatbot::startConversation');
    $routes->get('briefing',          'Chatbot::briefing');
    $routes->post('mensajes',       'Chatbot::sendMessage');
    $routes->post('mensajes/stream','Chatbot::sendMessageStream');
    $routes->post('confirmar',      'Chatbot::confirmTool');
    $routes->get('espacio', 'Chatbot::workspace');
    $routes->post('conversaciones/nombre', 'Chatbot::renameConversation');
    $routes->post('borradores', 'Chatbot::saveDraft');
    $routes->post('resolver', 'Chatbot::resolveEntity');
    $routes->get('consumo', 'Chatbot::usage');
    $routes->get('historial',       'Chatbot::history');
});

// Auditoría administrativa: el controlador resuelve el alcance real desde el
// ActorContext. No se usa permission filter acá porque el superadmin global no
// hereda permisos de tenant; el permiso de empresa se valida dentro del caso de uso.
$routes->group('mantenimiento/chatbot/auditoria', ['filter' => ['auth']], static function ($routes): void {
    $routes->get('', 'ChatbotAudit::index');
    $routes->get('(:num)', 'ChatbotAudit::show/$1');
});

$routes->group('reportes', ['filter' => ['auth', 'permission:reportes.ver']], static function ($routes): void {
    $routes->get('', 'Reports::index');
    $routes->get('exportar', 'Reports::export');
    $routes->get('telemetria', 'Reports::telemetryReliability');
    $routes->get('telemetria/exportar', 'Reports::exportTelemetryReliability');
});

// Seguimiento de automatizaciones: sólo lectura. No ejecuta, envía ni reintenta
// procesos; esas acciones siguen fuera del alcance de esta pantalla.
$routes->get('automatizaciones', 'Automations::index', ['filter' => ['auth', 'permission:automatizaciones.ver']]);

$routes->group('gerencial/costo-teorico-km', ['filter' => ['auth', 'permission:gerencial.costo_km.ver']], static function ($routes): void {
    $routes->get('', 'TheoreticalCosts::index');
    $routes->get('activos', 'TheoreticalCosts::assets');
    $routes->get('cotizacion-bcra', 'TheoreticalCosts::exchangeRate');
    $routes->post('calcular', 'TheoreticalCosts::calculate', ['filter' => 'permission:gerencial.costo_km.editar']);
    $routes->get('escenarios', 'TheoreticalCosts::scenarios');
    $routes->post('escenarios', 'TheoreticalCosts::save', ['filter' => 'permission:gerencial.costo_km.editar']);
    $routes->get('escenarios/(:num)/versiones/(:num)', 'TheoreticalCosts::version/$1/$2');
    $routes->get('escenarios/(:num)/versiones/(:num)/excel', 'TheoreticalCosts::export/$1/$2');
});

// Tablero de flota: solo lectura. Cada pestaña es un GET con sus filtros.
$routes->get('gerencial/flota', 'FleetBoard::index', ['filter' => ['auth', 'permission:gerencial.flota.ver']]);
$routes->get('gerencial/viajes', 'GerencialTrips::index', ['filter' => ['auth', 'permission:viajes.ver']]);
$routes->get('gerencial/viajes/ordenes-sin-monto', 'GerencialTrips::withoutAmount', ['filter' => ['auth', 'permission:viajes.ver']]);

$routes->group('', ['filter' => ['auth', 'permission:notificaciones.ver']], static function ($routes): void {
    $routes->get('notificaciones', 'Notifications::index');
    $routes->get('notificaciones/resumen', 'Notifications::summary');
    $routes->post('notificaciones/leer/(:num)', 'Notifications::read/$1');
    $routes->post('notificaciones/leer-todas', 'Notifications::readAll');
    $routes->post('perfil/notificaciones', 'Notifications::updatePreferences');
    $routes->post('perfil/notificaciones/webpush', 'Notifications::subscribe');
    $routes->post('perfil/notificaciones/webpush/eliminar', 'Notifications::unsubscribe');
    $routes->post('perfil/notificaciones/webpush/prueba', 'Notifications::testPush');
});
