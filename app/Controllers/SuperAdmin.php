<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Application\Organization\AssignUserCompanyHandler;
use App\Application\Organization\AssignUserRolesHandler;
use App\Application\Organization\CreateCompanyHandler;
use App\Application\Organization\CreateCompanyAdministratorCommand;
use App\Application\Organization\CreateCompanyAdministratorHandler;
use App\Application\Organization\GetOrganizationOverview;
use App\Application\Organization\UpdateCompanyHandler;
use App\Domain\Notifications\NotificationSeverity;
use App\Domain\Notifications\WhatsAppPhone;
use App\Infrastructure\Identity\SessionActorContext;
use App\Infrastructure\Notifications\CodeIgniterCompanyNotificationRecipientResolver;
use App\Presentation\PageSize;
use CodeIgniter\HTTP\RedirectResponse;
use DomainException;
use Throwable;

final class SuperAdmin extends BaseController
{
    public function index(): string
    {
        /** @var GetOrganizationOverview $overview */
        $overview = service('organizationOverview');
        $actor = $this->actor();
        $companiesPage = max(1, (int) $this->request->getGet('companies_page'));
        $usersPage = max(1, (int) $this->request->getGet('users_page'));
        $companiesPerPage = PageSize::normalize($this->request->getGet('companies_per_page'));
        $usersPerPage = PageSize::normalize($this->request->getGet('users_per_page'));
        $data = $overview->execute($actor, $companiesPage, $companiesPerPage, $usersPage, $usersPerPage);
        $data['frontendProfiles'] = service('frontendProfileCatalog')->all();
        $data['companyPresentationProfiles'] = service('listCompanyPresentationProfiles')->execute(
            $actor,
            array_map('intval', array_column($data['companies'] ?? [], 'id')),
        );

        if (isset($data['companies']) && is_array($data['companies']) && $data['companies'] !== []) {
            $ids = array_map('intval', array_column($data['companies'], 'id'));
            $rows = db_connect()->table('empresas')->select('id, ia_habilitada')->whereIn('id', $ids)->get()->getResultArray();
            $aiByCompany = [];
            foreach ($rows as $row) {
                $aiByCompany[(int) $row['id']] = (int) ($row['ia_habilitada'] ?? 0);
            }
            foreach ($data['companies'] as &$company) {
                $company['ia_habilitada'] = $aiByCompany[(int) $company['id']] ?? 0;
            }
            unset($company);
        }

        $payload = service('administrationPayload')->superadmin($data);
        $payload['migrations'] = $this->migrationDiagnostics();
        $whatsAppSettings = service('globalNotificationSettingsStore')->get();
        $whatsAppGateway = service('whatsAppGateway');
        $expirationTestEquipment = db_connect()->table('equipos e')
            ->select('e.id, e.empresa_id, e.codigo, e.patente')
            ->join('empresas emp', 'emp.id = e.empresa_id', 'inner')
            ->where('e.estado', 'ACTIVO')
            ->where('e.deleted_at', null)
            ->where('emp.estado', 1)
            ->where('emp.deleted_at', null)
            ->orderBy('e.codigo', 'ASC')
            ->get()->getResultArray();

        $payload['expirationTestCompanies'] = array_map(static fn (array $company): array => [
            'id' => (int) $company['id'],
            'displayName' => (string) ($company['displayName'] ?? $company['nombre_fantasia'] ?? $company['razon_social'] ?? ('Empresa #' . $company['id'])),
        ], $data['companies']);
        $payload['expirationTestEquipment'] = array_map(static fn (array $equipment): array => [
            'id' => (int) $equipment['id'],
            'companyId' => (int) $equipment['empresa_id'],
            'label' => trim((string) ($equipment['codigo'] ?? '')) . (trim((string) ($equipment['patente'] ?? '')) !== '' ? ' · ' . trim((string) $equipment['patente']) : ''),
        ], $expirationTestEquipment);

        $userDigestTestUsers = db_connect()->table('usuarios u')
            ->select('u.id, u.empresa_id, u.nombre, u.email, u.telefono')
            ->join('empresas emp', 'emp.id = u.empresa_id', 'inner')
            ->where('u.activo', 1)
            ->where('u.deleted_at', null)
            ->where('u.telefono IS NOT NULL', null, false)
            ->where("TRIM(u.telefono) <> ''", null, false)
            ->where('emp.estado', 1)
            ->where('emp.deleted_at', null)
            ->orderBy('u.nombre', 'ASC')
            ->get()->getResultArray();
        $payload['userDigestTestUsers'] = array_map(static fn (array $user): array => [
            'id' => (int) $user['id'],
            'companyId' => (int) $user['empresa_id'],
            'label' => trim((string) ($user['nombre'] ?? 'Usuario'))
                . ' · ' . trim((string) ($user['email'] ?? ''))
                . ' · ' . trim((string) ($user['telefono'] ?? '')),
        ], $userDigestTestUsers);

        $preventiveTestPlans = db_connect()->table('planes_mantenimiento p')
            ->select('p.id, p.empresa_id, p.equipo_id, e.codigo, e.patente, ts.nombre servicio_nombre')
            ->join('equipos e', 'e.id = p.equipo_id AND e.empresa_id = p.empresa_id', 'inner')
            ->join('tipos_servicio ts', 'ts.id = p.tipo_servicio_id', 'inner')
            ->where('p.activo', 1)->where('p.deleted_at', null)
            ->where('e.estado', 'ACTIVO')->where('e.deleted_at', null)
            ->orderBy('e.codigo', 'ASC')->orderBy('ts.nombre', 'ASC')
            ->get()->getResultArray();
        $payload['preventiveTestPlans'] = array_map(static fn (array $plan): array => [
            'id' => (int) $plan['id'],
            'companyId' => (int) $plan['empresa_id'],
            'equipmentId' => (int) $plan['equipo_id'],
            'label' => trim((string) ($plan['codigo'] ?? ''))
                . (trim((string) ($plan['patente'] ?? '')) !== '' ? ' · ' . trim((string) $plan['patente']) : '')
                . ' — ' . trim((string) ($plan['servicio_nombre'] ?? 'Servicio preventivo')),
        ], $preventiveTestPlans);

        $payload['whatsapp'] = [
            'enabled' => (bool) ($whatsAppSettings['whatsapp_enabled'] ?? false),
            'available' => $whatsAppGateway->available(),
            'apiUrl' => trim((string) ($whatsAppSettings['whatsapp_api_url'] ?? '')),
            'apiKeyConfigured' => (bool) ($whatsAppSettings['whatsapp_api_key_present'] ?? false),
            'instanceId' => trim((string) ($whatsAppSettings['whatsapp_instance_id'] ?? 'default')),
            'pilotEnabled' => (bool) ($whatsAppSettings['whatsapp_pilot_enabled'] ?? false),
            'pilotPhoneConfigured' => service('whatsAppGateway')->normalizePhone((string) ($whatsAppSettings['whatsapp_pilot_phone'] ?? '')) !== null,
            'weeklyReminderDay' => max(1, min(7, (int) env('alerts.weeklyReadingReminderDay', 1))),
            'weeklyReminderTime' => trim((string) env('alerts.weeklyReadingReminderTime', '08:00')),
            'testAction' => base_url('superadmin/whatsapp/prueba'),
            'testWeeklyReminderAction' => base_url('superadmin/whatsapp/probar-recordatorio-km'),
            'testPreventiveAction' => base_url('superadmin/whatsapp/probar-mantenimiento-preventivo'),
            'testUserDigestAction' => base_url('superadmin/whatsapp/probar-resumen-usuario'),
            'testByPlateAction' => base_url('superadmin/whatsapp/probar-por-patente'),
            'preparePilotAction' => base_url('superadmin/whatsapp/preparar-piloto'),
            'testExpirationDigestAction' => base_url('superadmin/diagnosticos/vencimientos-whatsapp'),
            'auditDriverPhonesAction' => base_url('superadmin/whatsapp/auditar-celulares'),
        ];
        $payload['aiCompanyControls'] = array_map(static fn (array $company): array => [
            'id' => (int) $company['id'],
            'displayName' => $company['nombre_fantasia'] ?: $company['razon_social'],
            'enabled' => (int) ($company['ia_habilitada'] ?? 0) === 1,
            'action' => base_url('superadmin/empresas/' . $company['id']),
            'fields' => [
                'razon_social' => (string) $company['razon_social'],
                'nombre_fantasia' => (string) ($company['nombre_fantasia'] ?? ''),
                'cuit' => (string) ($company['cuit'] ?? ''),
                'email' => (string) ($company['email'] ?? ''),
                'email_notificaciones' => (string) ($company['email_notificaciones'] ?? ''),
                'notificaciones_email_habilitadas' => (string) ((int) ($company['notificaciones_email_habilitadas'] ?? 1)),
                'notificaciones_whatsapp_habilitadas' => (string) ((int) ($company['notificaciones_whatsapp_habilitadas'] ?? 0)),
                'whatsapp_instance_id' => (string) ($company['whatsapp_instance_id'] ?? ''),
                'idioma_notificaciones' => (string) ($company['idioma_notificaciones'] ?? 'ES'),
                'telefono' => (string) ($company['telefono'] ?? ''),
                'estado' => (string) ((int) $company['estado']),
            ],
        ], $data['companies'] ?? []);

        return $this->renderApp($actor, 'superadmin', 'superadmin', 'Administración global', $payload);
    }

    public function previewUserDailyWhatsAppDigest(): string
    {
        $actor = $this->actor();
        $database = db_connect();
        $companies = $database->table('empresas')
            ->select('id, razon_social, nombre_fantasia, notificaciones_whatsapp_habilitadas')
            ->where('estado', 1)
            ->where('deleted_at', null)
            ->orderBy('nombre_fantasia', 'ASC')
            ->orderBy('razon_social', 'ASC')
            ->get()->getResultArray();

        $companyId = max(0, (int) $this->request->getGet('empresa_id'));
        $selected = null;
        foreach ($companies as $company) {
            if ((int) $company['id'] === $companyId) {
                $selected = $company;
                break;
            }
        }

        $settings = service('globalNotificationSettingsStore')->get();
        $gateway = service('whatsAppGateway');
        $previews = $selected === null
            ? []
            : service('whatsAppNotificationDeliveryQueue')->previewUserDailyDigests($companyId);

        return $this->renderApp($actor, 'whatsapp-digest-preview', 'whatsapp-digest-preview', 'Previsualizar resumen diario de WhatsApp', [
            'companies' => array_map(static fn (array $company): array => [
                'id' => (int) $company['id'],
                'name' => trim((string) ($company['nombre_fantasia'] ?? '')) !== ''
                    ? (string) $company['nombre_fantasia']
                    : (string) $company['razon_social'],
                'whatsappEnabled' => (int) ($company['notificaciones_whatsapp_habilitadas'] ?? 0) === 1,
            ], $companies),
            'selectedCompanyId' => $selected === null ? null : $companyId,
            'selectedCompanyName' => $selected === null
                ? null
                : (trim((string) ($selected['nombre_fantasia'] ?? '')) !== '' ? $selected['nombre_fantasia'] : $selected['razon_social']),
            'companyWhatsAppEnabled' => $selected !== null && (int) ($selected['notificaciones_whatsapp_habilitadas'] ?? 0) === 1,
            'globalWhatsAppEnabled' => (bool) ($settings['whatsapp_enabled'] ?? false),
            'whatsAppAvailable' => $gateway->available(),
            'pilotEnabled' => (bool) ($settings['whatsapp_pilot_enabled'] ?? false),
            'previews' => $previews,
            'actions' => ['preview' => base_url('superadmin/whatsapp/resumen-diario')],
        ]);
    }

    public function applyPendingMigrations(): RedirectResponse
    {
        try {
            $before = $this->migrationDiagnostics();
            if (($before['pendingCount'] ?? 0) === 0) {
                return redirect()->to('/superadmin')->with('success', 'No hay migraciones pendientes.');
            }

            $runner = service('migrations');
            $result = $runner->latest();
            if ($result === false) {
                throw new \RuntimeException('CodeIgniter informó fallo al ejecutar las migraciones.');
            }

            $after = $this->migrationDiagnostics();
            if (($after['pendingCount'] ?? 0) > 0) {
                throw new \RuntimeException('El runner terminó pero todavía quedan migraciones pendientes: ' . implode(', ', $after['pending'] ?? []));
            }

            $applied = array_values(array_diff($before['pending'] ?? [], $after['pending'] ?? []));

            log_message('notice', 'Superadministrador {actor} aplicó migraciones desde la interfaz: {migrations}', [
                'actor' => $this->actor()->userId(),
                'migrations' => implode(', ', $applied),
            ]);

            $message = $applied === []
                ? 'No había migraciones nuevas para aplicar.'
                : 'Migraciones aplicadas: ' . implode(', ', $applied) . '.';

            return redirect()->to('/superadmin')->with('success', $message);
        } catch (Throwable $exception) {
            log_message('error', 'Falló aplicación manual de migraciones desde Superadmin: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return redirect()->to('/superadmin')->with('error', 'No se pudieron aplicar las migraciones pendientes: ' . $exception->getMessage());
        }
    }

    public function createCompany(): RedirectResponse
    {
        if (! $this->validate([
            'razon_social' => 'required|max_length[255]',
            'nombre_fantasia' => 'permit_empty|max_length[255]',
            'cuit' => 'permit_empty|max_length[20]',
            'email' => 'permit_empty|valid_email|max_length[255]',
            'email_notificaciones' => 'permit_empty|valid_email|max_length[255]',
            'notificaciones_email_habilitadas' => 'required|in_list[0,1]',
            'notificaciones_whatsapp_habilitadas' => 'required|in_list[0,1]',
            'whatsapp_instance_id' => 'permit_empty|max_length[100]',
            'idioma_notificaciones' => 'required|in_list[ES,PT]',
            'telefono' => 'permit_empty|max_length[50]',
        ])) {
            return $this->validationFailure();
        }

        try {
            /** @var CreateCompanyHandler $handler */
            $handler = service('createCompany');
            $handler->execute($this->actor(), [
                'razon_social' => trim((string) $this->request->getPost('razon_social')),
                'nombre_fantasia' => $this->nullablePost('nombre_fantasia'),
                'cuit' => $this->nullablePost('cuit'),
                'email' => $this->nullablePost('email'),
                'email_notificaciones' => $this->nullablePost('email_notificaciones'),
                'notificaciones_email_habilitadas' => (int) $this->request->getPost('notificaciones_email_habilitadas'),
                'notificaciones_whatsapp_habilitadas' => (int) $this->request->getPost('notificaciones_whatsapp_habilitadas'),
                'whatsapp_instance_id' => $this->nullablePost('whatsapp_instance_id'),
                'idioma_notificaciones' => strtoupper((string) $this->request->getPost('idioma_notificaciones')),
                'ia_habilitada' => 0,
                'telefono' => $this->nullablePost('telefono'),
            ]);
            return redirect()->to('/superadmin')->with('success', 'Empresa creada correctamente.');
        } catch (Throwable $exception) {
            return $this->operationFailure($exception);
        }
    }

    public function updateCompany(int $companyId): RedirectResponse
    {
        if (! $this->validate([
            'razon_social' => 'required|max_length[255]',
            'nombre_fantasia' => 'permit_empty|max_length[255]',
            'cuit' => 'permit_empty|max_length[20]',
            'email' => 'permit_empty|valid_email|max_length[255]',
            'email_notificaciones' => 'permit_empty|valid_email|max_length[255]',
            'notificaciones_email_habilitadas' => 'required|in_list[0,1]',
            'notificaciones_whatsapp_habilitadas' => 'required|in_list[0,1]',
            'whatsapp_instance_id' => 'permit_empty|max_length[100]',
            'idioma_notificaciones' => 'required|in_list[ES,PT]',
            'ia_habilitada' => 'permit_empty|in_list[0,1]',
            'telefono' => 'permit_empty|max_length[50]',
            'estado' => 'required|in_list[0,1]',
            'emails_informes' => 'permit_empty|max_length[1000]',
            'informe_diario_habilitado' => 'permit_empty|in_list[0,1]',
            'informe_diario_hora' => 'permit_empty|regex_match[/^(?:[01]\\d|2[0-3]):[0-5]\\d$/]',
            'informe_semanal_habilitado' => 'permit_empty|in_list[0,1]',
            'informe_semanal_dia' => 'permit_empty|in_list[1,2,3,4,5,6,7]',
            'informe_semanal_hora' => 'permit_empty|regex_match[/^(?:[01]\\d|2[0-3]):[0-5]\\d$/]',
            'telefono_gerencia' => 'permit_empty|max_length[20]',
            'informe_lecturas_whatsapp_habilitado' => 'permit_empty|in_list[0,1]',
            'informe_lecturas_hora' => 'permit_empty|regex_match[/^(?:[01]\\d|2[0-3]):[0-5]\\d$/]',
            'informe_lecturas_dias' => 'permit_empty|greater_than_equal_to[1]|less_than_equal_to[90]',
        ])) {
            return $this->validationFailure();
        }

        try {
            $postedAi = $this->request->getPost('ia_habilitada');
            if ($postedAi === null || $postedAi === '') {
                $row = db_connect()->table('empresas')->select('ia_habilitada')->where('id', $companyId)->get()->getRowArray();
                if ($row === null) {
                    throw new DomainException('La empresa no existe.');
                }
                $postedAi = (string) ((int) ($row['ia_habilitada'] ?? 0));
            }

            $companyData = [
                'razon_social' => trim((string) $this->request->getPost('razon_social')),
                'nombre_fantasia' => $this->nullablePost('nombre_fantasia'),
                'cuit' => $this->nullablePost('cuit'),
                'email' => $this->nullablePost('email'),
                'email_notificaciones' => $this->nullablePost('email_notificaciones'),
                'notificaciones_email_habilitadas' => (int) $this->request->getPost('notificaciones_email_habilitadas'),
                'notificaciones_whatsapp_habilitadas' => (int) $this->request->getPost('notificaciones_whatsapp_habilitadas'),
                'whatsapp_instance_id' => $this->nullablePost('whatsapp_instance_id'),
                'idioma_notificaciones' => strtoupper((string) $this->request->getPost('idioma_notificaciones')),
                'ia_habilitada' => (int) $postedAi,
                'telefono' => $this->nullablePost('telefono'),
                'estado' => (int) $this->request->getPost('estado'),
            ];

            $database = db_connect();
            $hasReportInput = $this->request->getPost('emails_informes') !== null
                || $this->request->getPost('informe_diario_habilitado') !== null
                || $this->request->getPost('informe_semanal_habilitado') !== null;
            if ($hasReportInput && $database->fieldExists('informe_diario_habilitado', 'empresas')) {
                $reportEmails = trim((string) $this->request->getPost('emails_informes'));
                $this->assertValidReportEmails($reportEmails);
                $companyData += [
                    'emails_informes' => $reportEmails === '' ? null : $reportEmails,
                    'informe_diario_habilitado' => (int) ($this->request->getPost('informe_diario_habilitado') ?? 0),
                    'informe_diario_hora' => trim((string) ($this->request->getPost('informe_diario_hora') ?: '07:00')),
                    'informe_semanal_habilitado' => (int) ($this->request->getPost('informe_semanal_habilitado') ?? 0),
                    'informe_semanal_dia' => (int) ($this->request->getPost('informe_semanal_dia') ?: 1),
                    'informe_semanal_hora' => trim((string) ($this->request->getPost('informe_semanal_hora') ?: '07:00')),
                ];
            }

            // El informe de lecturas a gerencia se configura por separado del
            // informe por email: son canales distintos y pueden activarse por
            // separado. Si el formulario no manda estos campos, no se tocan.
            $hasReadingReportInput = $this->request->getPost('telefono_gerencia') !== null
                || $this->request->getPost('informe_lecturas_whatsapp_habilitado') !== null
                || $this->request->getPost('informe_lecturas_hora') !== null
                || $this->request->getPost('informe_lecturas_dias') !== null;
            if ($hasReadingReportInput && $database->fieldExists('informe_lecturas_whatsapp_habilitado', 'empresas')) {
                $managementPhone = trim((string) $this->request->getPost('telefono_gerencia'));
                $this->assertValidManagementPhone($managementPhone);
                $companyData += [
                    'telefono_gerencia' => $managementPhone === '' ? null : $managementPhone,
                    'informe_lecturas_whatsapp_habilitado' => (int) ($this->request->getPost('informe_lecturas_whatsapp_habilitado') ?? 0),
                    'informe_lecturas_hora' => trim((string) ($this->request->getPost('informe_lecturas_hora') ?: '08:00')),
                    'informe_lecturas_dias' => max(1, (int) ($this->request->getPost('informe_lecturas_dias') ?: 7)),
                ];
            }

            /** @var UpdateCompanyHandler $handler */
            $handler = service('updateCompany');
            $handler->execute($this->actor(), $companyId, $companyData);
            return redirect()->to('/superadmin')->with('success', 'Empresa actualizada correctamente.');
        } catch (Throwable $exception) {
            return $this->operationFailure($exception);
        }
    }

    public function testCompanyNotificationEmail(int $companyId): RedirectResponse
    {
        try {
            $recipient = (new CodeIgniterCompanyNotificationRecipientResolver(db_connect()))->resolve($companyId);
            if ($recipient === null) {
                throw new DomainException('La empresa no tiene un correo de notificaciones habilitado. Guardá un destinatario válido y habilitá el envío antes de probar.');
            }
            service('globalNotificationEmailGateway')->sendDigest($recipient, [[
                'titulo' => 'Correo de prueba',
                'resumen' => 'La configuración SMTP y el destinatario de mantenimiento funcionan correctamente para esta empresa.',
                'url' => base_url('superadmin'),
            ]]);
            log_message('notice', 'Superadministrador {actor} envió correo de prueba para empresa {company} a {recipient}.', [
                'actor' => $this->actor()->userId(), 'company' => $companyId, 'recipient' => $recipient,
            ]);
            return redirect()->to('/superadmin')->with('success', 'Correo de prueba enviado a ' . $recipient . '.');
        } catch (Throwable $exception) {
            return $this->operationFailure($exception);
        }
    }

    public function testCompanyManagementReport(int $companyId): RedirectResponse
    {
        try {
            $type = strtoupper(trim((string) ($this->request->getPost('tipo_informe') ?: 'DAILY')));
            if (! in_array($type, ['DAILY', 'WEEKLY'], true)) {
                throw new DomainException('El tipo de informe no es válido.');
            }

            $queued = service('managementReports')->queueTest($companyId, $type);
            if ($queued !== 'queued') {
                throw new DomainException('No se pudo preparar el informe. Revisá que la empresa tenga un destinatario de informes válido.');
            }

            $result = service('notificationDispatch')->execute(
                'management-report-test-' . $companyId . '-' . strtolower($type) . '-' . date('YmdHis'),
            );
            if ((int) ($result['company_email_sent'] ?? 0) < 1) {
                throw new DomainException('El informe quedó preparado pero no se confirmó el envío por email. Revisá la configuración SMTP.');
            }

            return redirect()->to('/superadmin')->with(
                'success',
                'Informe ' . ($type === 'DAILY' ? 'diario' : 'semanal') . ' de prueba enviado correctamente.',
            );
        } catch (Throwable $exception) {
            return $this->operationFailure($exception);
        }
    }

    public function testCompanyReadingReport(int $companyId): RedirectResponse
    {
        try {
            $queued = service('managementReadingReport')->queueTest($companyId);
            if ($queued !== 'queued') {
                throw new DomainException('No se pudo preparar el informe de lecturas. Revisá que la empresa tenga un teléfono de gerencia válido.');
            }

            $result = service('notificationDispatch')->execute(
                'management-reading-report-test-' . $companyId . '-' . date('YmdHis'),
            );

            if ((int) ($result['whatsapp_sent'] ?? 0) < 1) {
                // El lote de WhatsApp sale acotado (alerts.whatsappBatchLimit). Si
                // hay mensajes en cola por delante, el aviso queda encolado y sale
                // en el proximo ciclo: no es un error.
                return redirect()->to('/superadmin')->with(
                    'success',
                    'El informe de lecturas quedó encolado. Se envía en el próximo ciclo de notificaciones.',
                );
            }

            return redirect()->to('/superadmin')->with(
                'success',
                'Informe de lecturas de prueba enviado correctamente.',
            );
        } catch (Throwable $exception) {
            return $this->operationFailure($exception);
        }
    }

    public function seedTsaTripMasterCatalogs(): RedirectResponse
    {
        try {
            $counts = service('seedTsaTripMasterCatalogs')->execute($this->actor());
            $total = array_sum($counts);
            $breakdown = implode(', ', array_map(
                static fn (string $label, int $count): string => $label . ': ' . $count,
                array_keys($counts),
                array_values($counts),
            ));
            $message = $total === 0
                ? 'Los catálogos de TSA ya estaban completos; no se modificaron datos.'
                : 'Se agregaron ' . $total . ' opciones a los catálogos de TSA (' . $breakdown . ').';

            log_message('notice', 'Superadministrador {actor} completó maestros de Viajes para TSA: {counts}', [
                'actor' => $this->actor()->userId(),
                'counts' => $breakdown,
            ]);

            return redirect()->to('/superadmin')->with('success', $message);
        } catch (DomainException $exception) {
            return redirect()->to('/superadmin')->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            log_message('error', 'Falló la carga de maestros de Viajes para TSA desde Superadmin: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return redirect()->to('/superadmin')->with('error', 'No se pudieron completar los catálogos de TSA. Revisá el registro de errores.');
        }
    }

    public function assignCompanyPresentationProfile(int $companyId): RedirectResponse
    {
        if (! $this->validate([
            'frontend_profile' => 'required|max_length[64]',
            'companies_page' => 'permit_empty|is_natural_no_zero',
            'companies_per_page' => 'permit_empty|is_natural_no_zero',
            'users_page' => 'permit_empty|is_natural_no_zero',
            'users_per_page' => 'permit_empty|is_natural_no_zero',
        ])) {
            return $this->validationFailure();
        }

        try {
            /** @var \App\Application\Platform\PresentationProfiles\AssignCompanyPresentationProfile $handler */
            $handler = service('assignCompanyPresentationProfile');
            $handler->execute($this->actor(), $companyId, trim((string) $this->request->getPost('frontend_profile')));

            return redirect()->to($this->superadminReturnUrl())->with('success', 'El perfil visual de la empresa se actualizó correctamente.');
        } catch (Throwable $exception) {
            if (! $exception instanceof DomainException) {
                log_message('error', 'Falló la asignación de perfil visual: {message}', ['message' => $exception->getMessage()]);
            }
            $message = $exception instanceof DomainException ? $exception->getMessage() : 'No se pudo actualizar el perfil visual.';

            return redirect()->to($this->superadminReturnUrl())->with('error', $message);
        }
    }

    private function superadminReturnUrl(): string
    {
        $query = [
            'companies_page' => max(1, (int) $this->request->getPost('companies_page')),
            'companies_per_page' => PageSize::normalize($this->request->getPost('companies_per_page')),
            'users_page' => max(1, (int) $this->request->getPost('users_page')),
            'users_per_page' => PageSize::normalize($this->request->getPost('users_per_page')),
        ];

        return base_url('superadmin?' . http_build_query($query));
    }

    public function auditDriverPhones(): RedirectResponse
    {
        try {
            $result = service('notifyAdminsMissingDriverPhones')->execute(true);

            return redirect()->to('/superadmin')->with(
                'success',
                'Auditoría de celulares completada. Empresas con observaciones: '
                . (int) ($result['companies'] ?? 0)
                . '. Choferes que requieren corrección: ' . (int) ($result['drivers'] ?? 0)
                . '. Avisos nuevos al Responsable de mantenimiento: ' . (int) ($result['notifications'] ?? 0)
                . '. Avisos actualizados: ' . (int) ($result['updated'] ?? 0)
                . '. Avisos regularizados por corrección: ' . (int) ($result['regularized'] ?? 0)
                . '. Avisos sin cambios: ' . (int) ($result['duplicates'] ?? 0)
                . '. No se enviaron WhatsApp a choferes.',
            );
        } catch (Throwable $exception) {
            return $this->operationFailure($exception);
        }
    }

    public function testWeeklyReadingReminderByPlate(): RedirectResponse
    {
        try {
            $settings = service('globalNotificationSettingsStore')->get();
            $gateway = service('whatsAppGateway');

            if ($gateway->normalizePhone((string) ($settings['whatsapp_pilot_phone'] ?? '')) === null) {
                throw new DomainException('Configurá un teléfono piloto internacional válido antes de probar una patente.');
            }

            $search = strtoupper(trim((string) $this->request->getPost('patente_equipo')));
            if ($search === '') {
                throw new DomainException('Ingresá una patente o código de equipo.');
            }

            $stage = strtolower(trim((string) ($this->request->getPost('etapa') ?: 'initial')));
            if (! in_array($stage, ['initial', 'wednesday', 'friday'], true)) {
                throw new DomainException('La etapa de prueba no es válida.');
            }

            $db = db_connect();
            $matches = $db->table('equipos')
                ->select('id, empresa_id, codigo, patente')
                ->where('estado', 'ACTIVO')
                ->where('deleted_at', null)
                ->groupStart()
                    ->where('codigo', $search)
                    ->orWhere('patente', $search)
                ->groupEnd()
                ->get()
                ->getResultArray();

            if ($matches === []) {
                throw new DomainException('No se encontró un equipo activo con patente/código ' . $search . '.');
            }
            if (count($matches) > 1) {
                throw new DomainException('La patente/código ' . $search . ' coincide con más de un equipo. Corregí el dato antes de probar.');
            }

            $equipment = $matches[0];
            $equipmentId = (int) $equipment['id'];
            $companyId = (int) $equipment['empresa_id'];

            $driver = $db->table('employee_equipment_assignments a')
                ->select('emp.nombre, emp.apellido, emp.telefono')
                ->join('empleados emp', 'emp.id = a.empleado_id AND emp.empresa_id = a.empresa_id', 'inner')
                ->where('a.empresa_id', $companyId)
                ->where('a.equipo_id', $equipmentId)
                ->where('a.rol', 'CHOFER')
                ->where('a.fecha_hasta', null)
                ->where('emp.activo', 1)
                ->where('emp.deleted_at', null)
                ->orderBy('a.id', 'DESC')
                ->get()
                ->getRowArray();

            if ($driver === null) {
                throw new DomainException('El equipo ' . $search . ' no tiene un chofer activo asignado.');
            }

            $queue = service('whatsAppNotificationDeliveryQueue');
            $testKey = 'patente-' . $equipmentId . '-' . date('YmdHis') . '-actor-' . $this->actor()->userId();
            $scheduled = $queue->scheduleWeeklyReadingReminders(
                true,
                $testKey,
                1,
                $stage,
                true,
                $equipmentId,
                true,
            );
            if ($scheduled !== 1) {
                throw new DomainException('No se pudo preparar la prueba dirigida para ' . $search . '. Revisá control de km, teléfono y configuración WhatsApp.');
            }

            $sent = 0;
            foreach ($queue->due(1000) as $delivery) {
                if (! str_contains((string) ($delivery['external_ref'] ?? ''), ':prueba:' . $testKey)) {
                    continue;
                }
                if ((int) ($delivery['equipo_id'] ?? 0) !== $equipmentId) {
                    throw new DomainException('Se bloqueó la prueba: la entrega preparada no corresponde al equipo solicitado.');
                }

                $result = $gateway->sendText(
                    (string) ($delivery['telefono'] ?? ''),
                    (string) ($delivery['mensaje'] ?? ''),
                    (string) ($delivery['external_ref'] ?? ''),
                    (string) $this->actor()->userId(),
                    'Superadmin Mantenimiento',
                    empty($delivery['instance_id']) ? null : (string) $delivery['instance_id'],
                );
                $queue->accepted((int) $delivery['id'], $result['messageId'], $result['status']);
                $sent++;
            }

            if ($sent !== 1) {
                throw new DomainException('La prueba dirigida se preparó pero no se encontró exactamente una entrega para despachar.');
            }

            $driverName = trim((string) ($driver['nombre'] ?? '') . ' ' . (string) ($driver['apellido'] ?? ''));
            $label = trim((string) ($equipment['patente'] ?? '')) !== ''
                ? (string) $equipment['patente']
                : (string) $equipment['codigo'];

            return redirect()->to('/superadmin')->with(
                'success',
                'Prueba dirigida enviada sólo al teléfono piloto configurado, sin importar el estado del piloto global. Equipo #' . $equipmentId
                . ' · ' . $label
                . ' · chofer ' . ($driverName === '' ? '(sin nombre)' : $driverName)
                . ' · etapa ' . $stage
                . '. El token público fue validado contra este mismo equipo antes del envío.',
            );
        } catch (Throwable $exception) {
            return $this->operationFailure($exception);
        }
    }

    public function testUserDailyDigestWhatsApp(): RedirectResponse
    {
        $db = db_connect();
        $notificationId = null;

        try {
            $userId = max(0, (int) $this->request->getPost('usuario_id'));
            $equipmentId = max(0, (int) $this->request->getPost('equipo_id'));
            if ($userId <= 0 || $equipmentId <= 0) {
                throw new DomainException('Seleccioná un usuario y un equipo para la prueba.');
            }

            $gateway = service('whatsAppGateway');
            if (! $gateway->available()) {
                throw new DomainException('WhatsApp no está disponible.');
            }
            if (! $db->fieldExists('telefono', 'usuarios')) {
                throw new DomainException('Falta aplicar la migración que agrega el celular a usuarios.');
            }
            if (! $db->fieldExists('usuario_id', 'notificacion_whatsapp_entregas')) {
                throw new DomainException('Falta aplicar la migración 2026-10-07-192500_AddUserToWhatsAppNotificationDeliveries.');
            }

            $user = $db->table('usuarios')
                ->select('id, empresa_id, nombre, telefono')
                ->where('id', $userId)
                ->where('activo', 1)
                ->where('deleted_at', null)
                ->get()
                ->getRowArray();
            if ($user === null || $gateway->normalizePhone((string) ($user['telefono'] ?? '')) === null) {
                throw new DomainException('El usuario seleccionado no tiene un celular WhatsApp válido.');
            }

            $equipment = $db->table('equipos')
                ->select('id, empresa_id, sucursal_id, codigo, patente')
                ->where('id', $equipmentId)
                ->where('empresa_id', (int) $user['empresa_id'])
                ->where('estado', 'ACTIVO')
                ->where('deleted_at', null)
                ->get()
                ->getRowArray();
            if ($equipment === null) {
                throw new DomainException('El equipo seleccionado no pertenece a la empresa del usuario o no está activo.');
            }

            $label = trim((string) ($equipment['codigo'] ?? 'Equipo #' . $equipmentId));
            $plate = trim((string) ($equipment['patente'] ?? ''));
            if ($plate !== '' && mb_strtoupper($plate) !== mb_strtoupper($label)) {
                $label .= ' · ' . $plate;
            }

            $testKey = date('YmdHis') . '-usuario-' . $userId . '-actor-' . $this->actor()->userId();
            $eventKey = 'prueba.resumen_usuario:empresa:' . (int) $user['empresa_id']
                . ':usuario:' . $userId . ':equipo:' . $equipmentId . ':' . $testKey;
            $now = date('Y-m-d H:i:s');

            $db->table('notificaciones')->insert([
                'empresa_id' => (int) $user['empresa_id'],
                'sucursal_id' => (int) ($equipment['sucursal_id'] ?? 0) ?: null,
                'usuario_id' => $userId,
                'tipo_evento' => 'equipo.vencimiento_vencido',
                'severidad' => NotificationSeverity::WARNING->value,
                'titulo' => $label . ' · Vencimiento de prueba',
                'resumen' => 'El vencimiento documental de prueba del equipo ' . $label . ' requiere revisión. Este aviso fue generado desde Superadmin para validar el resumen diario por WhatsApp.',
                'entidad_tipo' => 'equipo',
                'entidad_id' => (string) $equipmentId,
                'url' => '/mantenimiento/equipos/' . $equipmentId,
                'clave_evento' => $eventKey,
                'estado' => 'PENDIENTE',
                'created_at' => $now,
            ]);
            $notificationId = (int) $db->insertID();

            $queue = service('whatsAppNotificationDeliveryQueue');
            if ($queue->scheduleUserDailyDigestTest($userId, $equipmentId, $testKey) < 1) {
                throw new DomainException('No se pudo preparar el resumen WhatsApp de prueba.');
            }

            $sent = 0;
            foreach ($queue->due(1000) as $delivery) {
                if (! str_contains((string) ($delivery['external_ref'] ?? ''), ':prueba:' . $testKey)) {
                    continue;
                }

                $result = $gateway->sendText(
                    (string) ($delivery['telefono'] ?? ''),
                    (string) ($delivery['mensaje'] ?? ''),
                    (string) ($delivery['external_ref'] ?? ''),
                    (string) $this->actor()->userId(),
                    'Superadmin Mantenimiento',
                    empty($delivery['instance_id']) ? null : (string) $delivery['instance_id'],
                );
                $queue->accepted((int) $delivery['id'], $result['messageId'], $result['status']);
                $sent++;
            }

            if ($sent < 1) {
                throw new DomainException('El resumen se preparó pero no se encontró la entrega de prueba para despachar.');
            }

            return redirect()->to('/superadmin')->with(
                'success',
                'Resumen diario de prueba enviado para ' . trim((string) ($user['nombre'] ?? ('Usuario #' . $userId)))
                . ' usando el equipo ' . $label . '.',
            );
        } catch (Throwable $exception) {
            log_message('error', 'Falló prueba de resumen WhatsApp de usuario: {message}', [
                'message' => $exception->getMessage(),
            ]);

            if (ENVIRONMENT !== 'production' && ! $exception instanceof DomainException) {
                return redirect()->to('/superadmin')->withInput()->with(
                    'error',
                    'Prueba resumen usuario: ' . $exception->getMessage(),
                );
            }

            return $this->operationFailure($exception);
        } finally {
            if ($notificationId !== null && $notificationId > 0) {
                $db->table('notificaciones')->where('id', $notificationId)->delete();
            }
        }
    }

    public function testPreventiveMaintenanceWhatsApp(): RedirectResponse
    {
        try {
            $settings = service('globalNotificationSettingsStore')->get();
            $gateway = service('whatsAppGateway');
            if ($gateway->normalizePhone((string) ($settings['whatsapp_pilot_phone'] ?? '')) === null) {
                throw new DomainException('Configurá un teléfono piloto válido antes de enviar esta prueba.');
            }
            if (! $gateway->available()) {
                throw new DomainException('WhatsApp no está disponible. Revisá URL, API key, instanceId y que el canal esté habilitado.');
            }

            $planId = max(0, (int) $this->request->getPost('plan_id'));
            if ($planId <= 0) {
                throw new DomainException('Indicá el plan_id preventivo que querés probar.');
            }

            $queue = service('whatsAppNotificationDeliveryQueue');
            $testKey = date('YmdHis') . '-preventivo-actor-' . $this->actor()->userId();
            if ($queue->schedulePreventivePilotTest($planId, $testKey) < 1) {
                throw new DomainException('No se pudo preparar la prueba. Revisá que el plan esté activo, tenga equipo y chofer asignado.');
            }

            $sent = 0;
            foreach ($queue->due(1000) as $delivery) {
                if (! str_contains((string) ($delivery['external_ref'] ?? ''), ':prueba:' . $testKey)) {
                    continue;
                }
                $result = $gateway->sendText(
                    (string) ($delivery['telefono'] ?? ''),
                    (string) ($delivery['mensaje'] ?? ''),
                    (string) ($delivery['external_ref'] ?? ''),
                    (string) $this->actor()->userId(),
                    'Superadmin Mantenimiento',
                    empty($delivery['instance_id']) ? null : (string) $delivery['instance_id'],
                );
                $queue->accepted((int) $delivery['id'], $result['messageId'], $result['status']);
                $sent++;
            }
            if ($sent < 1) {
                throw new DomainException('La prueba preventiva se preparó pero no se encontró la entrega para despachar.');
            }

            return redirect()->to('/superadmin')->with(
                'success',
                'Prueba de mantenimiento preventivo enviada únicamente al teléfono piloto. Plan #' . $planId . '. No se contactó al chofer real.',
            );
        } catch (Throwable $exception) {
            return $this->operationFailure($exception);
        }
    }

    public function testWeeklyReadingReminderWhatsApp(): RedirectResponse
    {
        try {
            $settings = service('globalNotificationSettingsStore')->get();
            $gateway = service('whatsAppGateway');

            if (! (bool) ($settings['whatsapp_pilot_enabled'] ?? false)) {
                throw new DomainException('Activá el modo piloto de WhatsApp antes de enviar esta prueba.');
            }
            if ($gateway->normalizePhone((string) ($settings['whatsapp_pilot_phone'] ?? '')) === null) {
                throw new DomainException('Configurá un teléfono piloto válido antes de enviar esta prueba.');
            }
            if (! $gateway->available()) {
                throw new DomainException('WhatsApp no está disponible. Revisá URL, API key, instanceId y que el canal esté habilitado.');
            }

            $stage = strtolower(trim((string) ($this->request->getPost('etapa') ?: 'initial')));
            if (! in_array($stage, ['initial', 'wednesday', 'friday'], true)) {
                throw new DomainException('La etapa de prueba no es válida.');
            }
            $scenario = strtolower(trim((string) ($this->request->getPost('escenario') ?: 'missing')));
            if (! in_array($scenario, ['missing', 'actual'], true)) {
                throw new DomainException('El escenario de lectura no es válido.');
            }

            $queue = service('whatsAppNotificationDeliveryQueue');
            $testKey = date('YmdHis') . '-' . $stage . '-actor-' . $this->actor()->userId();
            $batchLimit = max(1, (int) env('alerts.whatsappBatchLimit', 5));
            $intervalMs = max(0, min(10000, (int) env('alerts.whatsappSendIntervalMs', 2000)));
            $scheduled = $queue->scheduleWeeklyReadingReminders(
                true,
                $testKey,
                $batchLimit,
                $stage,
                $scenario === 'missing',
            );
            if ($scheduled < 1) {
                if ($scenario === 'actual' && $stage !== 'initial') {
                    return redirect()->to('/superadmin')->with(
                        'success',
                        'Simulación correcta: no se envió ' . $stage . ' porque los equipos elegibles ya tienen lectura de km esta semana.',
                    );
                }
                throw new DomainException('No hay choferes/equipos elegibles para esta simulación. Revisá el escenario piloto y la configuración de equipos con control de km.');
            }

            $sent = 0;
            foreach ($queue->due(1000) as $delivery) {
                if (! str_contains((string) ($delivery['external_ref'] ?? ''), ':prueba:' . $testKey)) {
                    continue;
                }

                $result = $gateway->sendText(
                    (string) ($delivery['telefono'] ?? ''),
                    (string) ($delivery['mensaje'] ?? ''),
                    (string) ($delivery['external_ref'] ?? ''),
                    (string) $this->actor()->userId(),
                    'Superadmin Mantenimiento',
                    empty($delivery['instance_id']) ? null : (string) $delivery['instance_id'],
                );
                $queue->accepted(
                    (int) $delivery['id'],
                    $result['messageId'],
                    $result['status'],
                );
                $sent++;
                if ($sent < $scheduled && $intervalMs > 0) {
                    usleep($intervalMs * 1000);
                }
            }

            if ($sent < 1) {
                throw new DomainException('El recordatorio se preparó pero no se encontró la entrega de prueba para despachar.');
            }

            return redirect()->to('/superadmin')->with(
                'success',
                'Prueba semanal (' . $stage . ') enviada al teléfono piloto. Entregas: ' . $sent . '. No se contactó a ningún chofer real.',
            );
        } catch (Throwable $exception) {
            return $this->operationFailure($exception);
        }
    }

    public function prepareWhatsAppPilotScenario(): RedirectResponse
    {
        $db = db_connect();
        $db->transBegin();

        try {
            $settings = service('globalNotificationSettingsStore')->get();
            $gateway = service('whatsAppGateway');

            if (! (bool) ($settings['whatsapp_pilot_enabled'] ?? false)) {
                throw new DomainException('Activá el modo piloto de WhatsApp antes de preparar la prueba.');
            }

            $pilotPhone = $gateway->normalizePhone((string) ($settings['whatsapp_pilot_phone'] ?? ''));
            if ($pilotPhone === null) {
                throw new DomainException('Configurá un teléfono piloto válido antes de preparar la prueba.');
            }

            $instanceId = trim((string) ($settings['whatsapp_instance_id'] ?? 'default'));
            if ($instanceId === '') {
                throw new DomainException('Configurá una instancia de WhatsApp antes de preparar la prueba.');
            }

            $company = $db->table('empresas')
                ->where('es_demo', 1)
                ->where('estado', 1)
                ->where('deleted_at', null)
                ->orderBy('id', 'ASC')
                ->get()->getRowArray();
            if ($company === null) {
                throw new DomainException('No existe una empresa demo activa. Creala o regenerala antes de preparar la prueba.');
            }
            $companyId = (int) $company['id'];

            $db->table('empresas')->where('id', $companyId)->update([
                'notificaciones_whatsapp_habilitadas' => 1,
                'whatsapp_instance_id' => $instanceId,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            $equipment = $db->table('equipos')
                ->select('id, sucursal_id, codigo')
                ->where('empresa_id', $companyId)
                ->where('codigo', 'DEMO98-CAM01')
                ->where('estado', 'ACTIVO')
                ->where('deleted_at', null)
                ->get()->getRowArray();

            if ($equipment === null) {
                $equipment = $db->table('equipos')
                    ->select('id, sucursal_id, codigo')
                    ->where('empresa_id', $companyId)
                    ->where('estado', 'ACTIVO')
                    ->where('deleted_at', null)
                    ->orderBy('id', 'ASC')
                    ->get()->getRowArray();
            }
            if ($equipment === null) {
                throw new DomainException('La empresa demo no tiene equipos activos para preparar la prueba.');
            }

            $equipmentId = (int) $equipment['id'];
            $now = date('Y-m-d H:i:s');
            $today = date('Y-m-d');

            $driver = $db->table('empleados')
                ->where('empresa_id', $companyId)
                ->where('legajo', 'WA-PILOT-CHOFER')
                ->get()->getRowArray();

            $driverPayload = [
                'nombre' => 'Chofer',
                'apellido' => 'Piloto WhatsApp',
                'telefono' => '3764000001',
                'activo' => 1,
                'deleted_at' => null,
                'updated_at' => $now,
            ];

            if ($driver === null) {
                $db->table('empleados')->insert($driverPayload + [
                    'empresa_id' => $companyId,
                    'legajo' => 'WA-PILOT-CHOFER',
                    'observaciones' => 'Empleado ficticio exclusivo para pruebas controladas de WhatsApp.',
                    'created_at' => $now,
                ]);
                $driverId = (int) $db->insertID();
            } else {
                $driverId = (int) $driver['id'];
                $db->table('empleados')->where('id', $driverId)->where('empresa_id', $companyId)->update($driverPayload);
            }

            $db->table('employee_equipment_assignments')
                ->where('empresa_id', $companyId)
                ->where('equipo_id', $equipmentId)
                ->where('rol', 'CHOFER')
                ->where('fecha_hasta', null)
                ->where('empleado_id !=', $driverId)
                ->update([
                    'fecha_hasta' => $today,
                    'updated_at' => $now,
                ]);

            $assignment = $db->table('employee_equipment_assignments')
                ->where('empresa_id', $companyId)
                ->where('equipo_id', $equipmentId)
                ->where('empleado_id', $driverId)
                ->where('rol', 'CHOFER')
                ->where('fecha_hasta', null)
                ->get()->getRowArray();

            if ($assignment === null) {
                $db->table('employee_equipment_assignments')->insert([
                    'empresa_id' => $companyId,
                    'empleado_id' => $driverId,
                    'equipo_id' => $equipmentId,
                    'rol' => 'CHOFER',
                    'fecha_desde' => $today,
                    'fecha_hasta' => null,
                    'observaciones' => 'Asignación exclusiva para prueba piloto de WhatsApp.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $type = $db->table('tipos_vencimiento')
                ->where('empresa_id', $companyId)
                ->where('nombre', 'PRUEBA WHATSAPP PILOTO')
                ->get()->getRowArray();

            if ($type === null) {
                $db->table('tipos_vencimiento')->insert([
                    'empresa_id' => $companyId,
                    'nombre' => 'PRUEBA WHATSAPP PILOTO',
                    'aplica_a' => 'EQUIPO',
                    'descripcion' => 'Tipo exclusivo para validar notificaciones WhatsApp en modo piloto.',
                    'dias_aviso_previo' => 30,
                    'requiere_documento' => 0,
                    'activo' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $typeId = (int) $db->insertID();
            } else {
                $typeId = (int) $type['id'];
                $db->table('tipos_vencimiento')->where('id', $typeId)->where('empresa_id', $companyId)->update([
                    'aplica_a' => 'EQUIPO',
                    'dias_aviso_previo' => 30,
                    'activo' => 1,
                    'deleted_at' => null,
                    'updated_at' => $now,
                ]);
            }

            // Eliminar sólo vencimientos de este escenario de prueba para generar una clave lógica nueva en cada ejecución.
            $db->table('vencimientos')
                ->where('empresa_id', $companyId)
                ->where('equipo_id', $equipmentId)
                ->where('tipo_vencimiento_id', $typeId)
                ->where('origen', 'PRUEBA_WHATSAPP')
                ->delete();

            $expiresAt = date('Y-m-d', strtotime('+1 day'));
            $db->table('vencimientos')->insert([
                'empresa_id' => $companyId,
                'sucursal_id' => $equipment['sucursal_id'] === null ? null : (int) $equipment['sucursal_id'],
                'tipo_vencimiento_id' => $typeId,
                'sujeto_tipo' => 'EQUIPO',
                'equipo_id' => $equipmentId,
                'empleado_id' => null,
                'fecha_emision' => $today,
                'fecha_vencimiento' => $expiresAt,
                'numero_documento' => 'WA-PILOT-' . date('YmdHis'),
                'observaciones' => 'Escenario generado automáticamente para prueba piloto de WhatsApp.',
                'origen' => 'PRUEBA_WHATSAPP',
                'activo' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $expirationId = (int) $db->insertID();

            if ($db->transStatus() === false) {
                throw new \RuntimeException('La base de datos rechazó la preparación del escenario piloto.');
            }

            $db->transCommit();

            return redirect()->to('/superadmin')->with(
                'success',
                'Prueba piloto preparada: empresa demo, equipo ' . (string) $equipment['codigo']
                . ', chofer Chofer Piloto WhatsApp, vencimiento #' . $expirationId
                . ' para ' . date('d/m/Y', strtotime($expiresAt))
                . '. Destino seguro: ' . $pilotPhone . '. Ahora ejecutá "Procesar notificaciones ahora".',
            );
        } catch (Throwable $exception) {
            $db->transRollback();

            return $this->operationFailure($exception);
        }
    }

    public function testWhatsApp(): RedirectResponse
    {
        $phone = trim((string) $this->request->getPost('telefono_prueba'));
        if ($phone === '') {
            return redirect()->to('/superadmin')->withInput()->with('error', 'Ingresá un celular para la prueba de WhatsApp.');
        }

        try {
            $gateway = service('whatsAppGateway');
            if (! $gateway->available()) {
                throw new DomainException('WhatsApp no está disponible. Revisá URL, API key, instanceId y que el canal esté habilitado.');
            }

            $normalized = $gateway->normalizePhone($phone);
            if ($normalized === null) {
                throw new DomainException('El celular de prueba no tiene un formato válido.');
            }

            $result = $gateway->sendText(
                $normalized,
                'Mensaje de prueba del Sistema de Mantenimiento. La integración con WhatsApp está funcionando correctamente.',
                'mantenimiento:superadmin:prueba:' . date('YmdHis'),
                (string) $this->actor()->userId(),
                'Superadmin Mantenimiento',
            );

            return redirect()->to('/superadmin')->with(
                'success',
                'WhatsApp de prueba aceptado para ' . $normalized . '. Message ID: ' . $result['messageId'],
            );
        } catch (Throwable $exception) {
            return $this->operationFailure($exception);
        }
    }

    public function createCompanyAdministrator(): RedirectResponse
    {
        if (! $this->validate([
            'admin_empresa_id' => 'required|is_natural_no_zero', 'admin_nombre' => 'required|max_length[255]',
            'admin_email' => 'required|valid_email|max_length[255]', 'admin_password' => 'required|min_length[8]|max_length[255]',
            'admin_password_confirmation' => 'required|matches[admin_password]', 'admin_motivo' => 'required|min_length[5]|max_length[255]',
        ])) {
            return $this->validationFailure();
        }
        try {
            /** @var CreateCompanyAdministratorHandler $handler */
            $handler = service('createCompanyAdministrator');
            $handler->execute($this->actor(), new CreateCompanyAdministratorCommand(
                (int) $this->request->getPost('admin_empresa_id'), (string) $this->request->getPost('admin_nombre'),
                (string) $this->request->getPost('admin_email'), (string) $this->request->getPost('admin_password'),
                (string) $this->request->getPost('admin_motivo'),
            ));
            return redirect()->to('/superadmin')->with('success', 'Administrador creado y asignado a la empresa correctamente.');
        } catch (Throwable $exception) {
            return $this->operationFailure($exception);
        }
    }

    public function assignCompany(int $userId): RedirectResponse
    {
        if (! $this->validate(['empresa_id' => 'required|is_natural_no_zero', 'motivo' => 'required|min_length[5]|max_length[255]'])) {
            return $this->validationFailure();
        }
        try {
            /** @var AssignUserCompanyHandler $handler */
            $handler = service('assignUserCompany');
            $handler->execute($this->actor(), $userId, (int) $this->request->getPost('empresa_id'), (string) $this->request->getPost('motivo'));
            return redirect()->to('/superadmin')->with('success', 'Empresa asignada. Si cambió, los roles y sucursales anteriores fueron retirados.');
        } catch (Throwable $exception) {
            return $this->operationFailure($exception);
        }
    }

    public function assignRoles(int $userId): RedirectResponse
    {
        $postedRoles = $this->request->getPost('roles');
        $roleIds = is_array($postedRoles) ? array_values(array_map('intval', $postedRoles)) : [];
        if (! $this->validate(['motivo' => 'required|min_length[5]|max_length[255]'])) {
            return $this->validationFailure();
        }
        try {
            /** @var AssignUserRolesHandler $handler */
            $handler = service('assignUserRoles');
            $handler->execute($this->actor(), $userId, $roleIds, (string) $this->request->getPost('motivo'));
            return redirect()->to('/superadmin')->with('success', 'Roles actualizados correctamente.');
        } catch (Throwable $exception) {
            return $this->operationFailure($exception);
        }
    }

    /** @return array{pendingCount:int,pending:list<string>,appliedCount:int,target319Registered:bool,duplicateActiveGroups:int,duplicateActiveRows:int} */
    private function migrationDiagnostics(): array
    {
        $runner = service('migrations');
        $history = $runner->getHistory();
        $appliedVersions = [];
        foreach ($history as $entry) {
            $version = trim((string) ($entry->version ?? ''));
            if ($version !== '') {
                $appliedVersions[$version] = true;
            }
        }

        $available = [];
        $migrationDir = APPPATH . 'Database/Migrations';
        foreach (scandir($migrationDir) ?: [] as $filename) {
            if (! str_ends_with($filename, '.php')) {
                continue;
            }
            $name = basename($filename, '.php');
            if (preg_match('/^(\\d{4}-\\d{2}-\\d{2}-\\d{6})_(.+)$/', $name, $matches) !== 1) {
                continue;
            }
            $available[$matches[1]] = $name;
        }
        ksort($available);

        $pending = [];
        foreach ($available as $version => $name) {
            if (! isset($appliedVersions[$version])) {
                $pending[] = $name;
            }
        }

        $duplicateActiveGroups = 0;
        $duplicateActiveRows = 0;
        $db = db_connect();
        if ($db->tableExists('vencimientos')) {
            $rows = $db->query(
                "SELECT COUNT(*) AS total
                 FROM vencimientos
                 WHERE activo = 1 AND deleted_at IS NULL
                 GROUP BY empresa_id, tipo_vencimiento_id, sujeto_tipo, COALESCE(equipo_id, 0), COALESCE(empleado_id, 0)
                 HAVING COUNT(*) > 1"
            )->getResultArray();

            $duplicateActiveGroups = count($rows);
            foreach ($rows as $row) {
                $duplicateActiveRows += (int) ($row['total'] ?? 0);
            }
        }

        return [
            'pendingCount' => count($pending),
            'pending' => $pending,
            'appliedCount' => count($history),
            'target319Registered' => isset($appliedVersions['2026-09-18-083000'])
                || isset($appliedVersions['2026-09-18-140500']),
            'duplicateActiveGroups' => $duplicateActiveGroups,
            'duplicateActiveRows' => $duplicateActiveRows,
        ];
    }

    private function actor(): \App\Application\Identity\ActorContext
    {
        $actor = (new SessionActorContext())->current();
        if ($actor === null) {
            throw new DomainException('No existe un contexto autenticado válido.');
        }
        return $actor;
    }

    private function nullablePost(string $field): ?string
    {
        $value = trim((string) $this->request->getPost($field));
        return $value === '' ? null : $value;
    }

    private function assertValidReportEmails(string $raw): void
    {
        if ($raw === '') {
            return;
        }

        $emails = preg_split('/[,;\\r\\n]+/', $raw) ?: [];
        foreach ($emails as $email) {
            $email = trim($email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new DomainException('Uno de los correos de informes gerenciales no es válido: ' . $email);
            }
        }
    }

    private function assertValidManagementPhone(string $raw): void
    {
        if ($raw === '') {
            return;
        }

        if (WhatsAppPhone::normalize($raw) === null) {
            throw new DomainException('El teléfono de gerencia no es un número válido para WhatsApp. Cargalo en formato internacional, solo dígitos (ejemplo: 54911333333333).');
        }
    }

    private function validationFailure(): RedirectResponse
    {
        return redirect()->to('/superadmin')->withInput()->with('error', implode(' ', $this->validator->getErrors()));
    }

    private function operationFailure(Throwable $exception): RedirectResponse
    {
        if (! $exception instanceof DomainException) {
            log_message('error', 'Falló administración global: {message}', ['message' => $exception->getMessage()]);
        }
        $message = $exception instanceof DomainException ? $exception->getMessage() : 'No se pudo completar la operación.';
        return redirect()->to('/superadmin')->withInput()->with('error', $message);
    }
}
