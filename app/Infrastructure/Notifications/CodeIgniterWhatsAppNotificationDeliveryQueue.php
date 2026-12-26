<?php

declare(strict_types=1);

namespace App\Infrastructure\Notifications;

use App\Application\Audit\AuditAction;
use App\Application\Audit\AuditEntry;
use App\Application\Audit\AuditScope;
use App\Application\Audit\Port\AuditTrail;
use App\Application\Expirations\Port\DriverExpirationDigestReader;
use App\Application\Expirations\Port\ExpirationPublicLinkRepository;
use App\Application\Notifications\Port\DriverNotificationEligibilityReader;
use App\Application\Notifications\Port\ExpirationProposalNoticeQueue;
use App\Application\Notifications\DailyDigest;
use App\Application\Notifications\PendingDigestNotification;
use App\Application\Notifications\Port\GlobalNotificationSettingsStore;
use App\Application\Notifications\Port\NotificationClock;
use App\Application\Notifications\Port\OperationalNotificationEventSource;
use App\Application\Notifications\Port\WhatsAppNotificationDeliveryQueue;
use App\Application\Notifications\Port\WhatsAppNotificationGateway;
use App\Application\Notifications\ReadingReminderMessageBuilder;
use App\Application\Notifications\ScheduleManagementReadingReport;
use App\Application\Notifications\UserDailyDigestAssembler;
use App\Application\Notifications\UserWhatsAppDigestSchedule;
use App\Application\Notifications\WhatsAppDeliveryConfirmationWindow;
use App\Domain\Notifications\DriverNotificationEligibility;
use App\Domain\Notifications\DriverNotificationTypes;
use App\Domain\Notifications\NotifiableEvent;
use App\Domain\Notifications\NotificationSeverity;
use App\Infrastructure\Audit\CodeIgniterAuditTrail;
use App\Infrastructure\Expirations\CodeIgniterDriverExpirationDigestReader;
use App\Infrastructure\Expirations\CodeIgniterExpirationPublicLinkRepository;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use App\Infrastructure\PublicEquipmentAccess\CodeIgniterPublicEquipmentTokenRepository;
use Throwable;

final class CodeIgniterWhatsAppNotificationDeliveryQueue implements WhatsAppNotificationDeliveryQueue, ExpirationProposalNoticeQueue
{
    private readonly DriverNotificationEligibilityReader $eligibility;

    private readonly AuditTrail $audit;

    private readonly DriverExpirationDigestReader $expirationDigestReader;

    private readonly ExpirationPublicLinkRepository $expirationPublicLinks;

    private readonly OperationalNotificationEventSource $eventSource;

    /** @var array<string,int> */
    private array $lastCancellationSummary = ['total' => 0];

    private ?bool $supportsCancellationReason = null;

    public function __construct(
        private readonly NotificationClock $clock,
        private readonly WhatsAppNotificationGateway $gateway,
        private readonly GlobalNotificationSettingsStore $settings,
        private ?BaseConnection $db = null,
        ?DriverNotificationEligibilityReader $eligibility = null,
        ?AuditTrail $audit = null,
        ?DriverExpirationDigestReader $expirationDigestReader = null,
        ?ExpirationPublicLinkRepository $expirationPublicLinks = null,
        ?OperationalNotificationEventSource $eventSource = null,
    ) {
        $this->db ??= Database::connect();
        $this->eligibility = $eligibility ?? new CodeIgniterDriverNotificationEligibilityReader($this->db);
        $this->audit = $audit ?? new CodeIgniterAuditTrail($this->db);
        $this->expirationDigestReader = $expirationDigestReader
            ?? new CodeIgniterDriverExpirationDigestReader($this->db, $this->eligibility);
        $this->expirationPublicLinks = $expirationPublicLinks
            ?? new CodeIgniterExpirationPublicLinkRepository($this->db);
        $this->eventSource = $eventSource ?? new CodeIgniterOperationalNotificationEventSource(
            $this->clock,
            (int) env('alerts.lecturasVencidasDias', 30),
            (int) env('alerts.ordenDemoradaDias', 5),
            2,
            $this->db,
        );
    }

    public function scheduleUserDailyDigests(): int
    {
        if (! $this->gateway->available()) {
            return 0;
        }

        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $slot = (new UserWhatsAppDigestSchedule())->slot(
            $now,
            (string) env('alerts.userWhatsAppDigestTime', '08:00'),
        );
        if ($slot === null) {
            return 0;
        }

        $settings = $this->settings->get();
        $pilotEnabled = (bool) ($settings['whatsapp_pilot_enabled'] ?? true);
        $pilotPhone = $this->gateway->normalizePhone((string) ($settings['whatsapp_pilot_phone'] ?? ''));
        $globalInstanceId = trim((string) ($settings['whatsapp_instance_id'] ?? 'default'));
        $dateKey = $slot->format('Ymd');
        $scheduled = 0;

        $users = $this->db->table('usuarios u')
            ->select('u.id, u.empresa_id, u.nombre, u.telefono')
            ->select('co.whatsapp_instance_id')
            ->join('empresas co', 'co.id = u.empresa_id', 'inner')
            ->where('u.activo', 1)
            ->where('u.deleted_at', null)
            ->where('co.estado', 1)
            ->where('co.deleted_at', null)
            ->where('co.notificaciones_whatsapp_habilitadas', 1)
            ->where("EXISTS (SELECT 1 FROM usuario_roles ur INNER JOIN rol_permisos rp ON rp.rol_id = ur.rol_id INNER JOIN permisos p ON p.id = rp.permiso_id WHERE ur.usuario_id = u.id AND p.clave = 'notificaciones.ver')", null, false)
            ->get()
            ->getResultArray();

        foreach ($users as $user) {
            $userId = (int) ($user['id'] ?? 0);
            $companyId = (int) ($user['empresa_id'] ?? 0);
            if ($userId <= 0 || $companyId <= 0) {
                continue;
            }

            $realPhone = $this->gateway->normalizePhone((string) ($user['telefono'] ?? ''));
            $phone = $realPhone === null ? null : ($pilotEnabled ? $pilotPhone : $realPhone);
            if ($phone === null) {
                continue;
            }

            $key = 'resumen_usuario_diario:empresa:' . $companyId
                . ':usuario:' . $userId
                . ':fecha:' . $dateKey;
            if ($this->db->table('notificacion_whatsapp_entregas')
                ->where('clave_entrega', $key)
                ->countAllResults() > 0) {
                continue;
            }

            $instanceId = trim((string) ($user['whatsapp_instance_id'] ?? ''));
            if ($instanceId === '') {
                $instanceId = $globalInstanceId;
            }

            $timestamp = $now->format('Y-m-d H:i:s');
            $this->db->table('notificacion_whatsapp_entregas')->ignore(true)->insert([
                'empresa_id' => $companyId,
                'equipo_id' => null,
                'empleado_id' => null,
                'usuario_id' => $userId,
                'tipo_evento' => 'usuario.resumen_diario',
                'clave_entrega' => $key,
                'external_ref' => 'mantenimiento:' . $key,
                'telefono' => $phone,
                'instance_id' => $instanceId,
                'mensaje' => '',
                'estado' => 'PENDIENTE',
                'proximo_intento' => $slot->format('Y-m-d H:i:s'),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
            $scheduled++;
        }

        return $scheduled;
    }

    public function previewUserDailyDigests(int $companyId): array
    {
        if ($companyId <= 0) {
            return [];
        }

        $company = $this->db->table('empresas')
            ->select('id, razon_social, nombre_fantasia, estado, deleted_at, notificaciones_whatsapp_habilitadas')
            ->where('id', $companyId)
            ->where('estado', 1)
            ->where('deleted_at', null)
            ->get()->getRowArray();
        if ($company === null) {
            return [];
        }

        $settings = $this->settings->get();
        $pilotEnabled = (bool) ($settings['whatsapp_pilot_enabled'] ?? true);
        $pilotPhone = $this->gateway->normalizePhone((string) ($settings['whatsapp_pilot_phone'] ?? ''));
        $users = $this->db->table('usuarios u')
            ->select('u.id, u.nombre, u.telefono')
            ->where('u.empresa_id', $companyId)
            ->where('u.activo', 1)
            ->where('u.deleted_at', null)
            ->where('u.telefono IS NOT NULL', null, false)
            ->where("TRIM(u.telefono) <> ''", null, false)
            ->where("EXISTS (SELECT 1 FROM usuario_roles ur INNER JOIN rol_permisos rp ON rp.rol_id = ur.rol_id INNER JOIN permisos p ON p.id = rp.permiso_id WHERE ur.usuario_id = u.id AND p.clave = 'notificaciones.ver')", null, false)
            ->orderBy('u.nombre', 'ASC')
            ->get()->getResultArray();

        $companyName = trim((string) ($company['nombre_fantasia'] ?? ''));
        if ($companyName === '') {
            $companyName = trim((string) ($company['razon_social'] ?? 'Empresa'));
        }

        $previews = [];
        $now = $this->clock->now();
        $events = null;
        if ($users !== []) {
            try {
                $events = $this->eventSource->collect();
            } catch (Throwable $exception) {
                log_message('error', 'No se pudo recolectar eventos para la vista previa del resumen diario ({type}).', [
                    'type' => $exception::class,
                ]);
                return [];
            }
        }
        foreach ($users as $user) {
            $realPhone = $this->gateway->normalizePhone((string) ($user['telefono'] ?? ''));
            $targetPhone = $pilotEnabled ? $pilotPhone : $realPhone;
            if ($realPhone === null || $targetPhone === null) {
                continue;
            }

            $userId = (int) $user['id'];
            $digest = $this->buildUserDailyDigest($companyId, $userId, $now, $events ?? []);
            if (! $digest->shouldSend()) {
                continue;
            }

            $name = trim((string) ($user['nombre'] ?? ''));
            $previews[] = [
                'userId' => $userId,
                'userName' => $name === '' ? 'Usuario #' . $userId : $name,
                'target' => $pilotEnabled ? 'Teléfono piloto' : 'Celular del usuario',
                'itemCount' => $digest->totalItemCount(),
                'message' => $this->digestMessage($companyName, $name, $digest, $pilotEnabled, $realPhone !== null, $now),
            ];
        }

        return $previews;
    }

    public function scheduleUserDailyDigestTest(int $userId, int $equipmentId, string $testKey): int
    {
        if (! $this->gateway->available()) {
            return 0;
        }

        $user = $this->db->table('usuarios u')
            ->select('u.id, u.empresa_id, u.telefono, co.whatsapp_instance_id')
            ->join('empresas co', 'co.id = u.empresa_id', 'inner')
            ->where('u.id', $userId)
            ->where('u.activo', 1)
            ->where('u.deleted_at', null)
            ->where('co.estado', 1)
            ->where('co.deleted_at', null)
            ->where('co.notificaciones_whatsapp_habilitadas', 1)
            ->get()
            ->getRowArray();
        if ($user === null) {
            return 0;
        }

        $equipment = $this->db->table('equipos')
            ->select('id')
            ->where('id', $equipmentId)
            ->where('empresa_id', (int) $user['empresa_id'])
            ->where('estado', 'ACTIVO')
            ->where('deleted_at', null)
            ->get()
            ->getRowArray();
        if ($equipment === null) {
            return 0;
        }

        $settings = $this->settings->get();
        $pilotEnabled = (bool) ($settings['whatsapp_pilot_enabled'] ?? true);
        $pilotPhone = $this->gateway->normalizePhone((string) ($settings['whatsapp_pilot_phone'] ?? ''));
        $realPhone = $this->gateway->normalizePhone((string) ($user['telefono'] ?? ''));
        $phone = $pilotEnabled ? $pilotPhone : $realPhone;
        if ($phone === null) {
            return 0;
        }

        $instanceId = trim((string) ($user['whatsapp_instance_id'] ?? ''));
        if ($instanceId === '') {
            $instanceId = trim((string) ($settings['whatsapp_instance_id'] ?? 'default'));
        }

        $safeTestKey = preg_replace('/[^A-Za-z0-9_.-]+/', '-', trim($testKey));
        if ($safeTestKey === '') {
            return 0;
        }

        $companyId = (int) $user['empresa_id'];
        $key = 'resumen_usuario_diario:empresa:' . $companyId
            . ':usuario:' . $userId
            . ':prueba:' . $safeTestKey;
        if ($this->db->table('notificacion_whatsapp_entregas')->where('clave_entrega', $key)->countAllResults() > 0) {
            return 0;
        }

        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $this->db->table('notificacion_whatsapp_entregas')->insert([
            'empresa_id' => $companyId,
            'equipo_id' => $equipmentId,
            'empleado_id' => null,
            'usuario_id' => $userId,
            'tipo_evento' => 'usuario.resumen_diario',
            'clave_entrega' => $key,
            'external_ref' => 'mantenimiento:' . $key,
            'telefono' => $phone,
            'instance_id' => $instanceId,
            'mensaje' => '',
            'estado' => 'PENDIENTE',
            'proximo_intento' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return 1;
    }

    public function scheduleDriverForEvent(NotifiableEvent $event): void
    {
        if (! $this->gateway->available()) {
            return;
        }

        if (in_array($event->type(), ['preventivo.proximo', 'preventivo.vencido'], true)
            && $event->entityType() === 'plan_mantenimiento') {
            $this->schedulePreventiveDriverEvent($event);
            return;
        }

        if (! in_array($event->type(), ['equipo.vencimiento_proximo', 'equipo.vencimiento_vencido'], true)
            || $event->entityType() !== 'equipo') {
            return;
        }

        $companyId = $event->companyId();
        $equipmentId = (int) $event->entityId();
        if ($equipmentId <= 0) {
            return;
        }

        $company = $this->db->table('empresas')
            ->select('razon_social, nombre_fantasia, notificaciones_whatsapp_habilitadas, whatsapp_instance_id')
            ->where('id', $companyId)
            ->where('estado', 1)
            ->where('deleted_at', null)
            ->get()->getRowArray();
        if ($company === null || (int) ($company['notificaciones_whatsapp_habilitadas'] ?? 0) !== 1) {
            return;
        }

        $todayDate = \DateTimeImmutable::createFromInterface($this->clock->now())->setTime(0, 0);
        $today = $todayDate->format('Y-m-d');
        $employeeId = $this->eligibility->findCurrentDriver($companyId, $equipmentId, $today);
        if ($employeeId === null) {
            return;
        }

        $driver = $this->db->table('empleados')
            ->select('nombre, apellido, telefono')
            ->where('id', $employeeId)
            ->where('empresa_id', $companyId)
            ->get()->getRowArray();
        if ($driver === null) {
            return;
        }

        $todayKey = $todayDate->format('Ymd');
        $key = 'resumen_vencimientos:empresa:' . $companyId . ':chofer:' . $employeeId . ':fecha:' . $todayKey;
        if ($this->db->table('notificacion_whatsapp_entregas')->where('clave_entrega', $key)->countAllResults() > 0) {
            return;
        }

        // Selección única compartida con la página pública del enlace: ver
        // DriverExpirationDigestReader. Acá solo se arma el mensaje.
        $readerItems = $this->expirationDigestReader->itemsForDriver($companyId, $employeeId, $todayDate);
        $items = [];
        foreach ($readerItems as $readerItem) {
            $items[] = [
                'equipment_id' => (int) $readerItem['equipment_id'],
                'equipment' => (string) $readerItem['equipment'],
                'type' => (string) $readerItem['type'],
                'expires' => $readerItem['expires_at'],
                'days' => (int) $readerItem['days'],
            ];
        }
        if ($items === []) {
            return;
        }

        $settings = $this->settings->get();
        $pilotEnabled = (bool) ($settings['whatsapp_pilot_enabled'] ?? true);
        $pilotPhone = $this->gateway->normalizePhone((string) ($settings['whatsapp_pilot_phone'] ?? ''));
        $realPhone = $this->gateway->normalizePhone((string) ($driver['telefono'] ?? ''));
        $phone = $realPhone === null ? null : ($pilotEnabled ? $pilotPhone : $realPhone);

        $instanceId = trim((string) ($company['whatsapp_instance_id'] ?? ''));
        if ($instanceId === '') {
            $instanceId = trim((string) ($settings['whatsapp_instance_id'] ?? 'default'));
        }
        $companyName = trim((string) ($company['nombre_fantasia'] ?? ''));
        if ($companyName === '') {
            $companyName = trim((string) ($company['razon_social'] ?? ''));
        }
        // Enlace público efímero (72 h) para subir la foto del comprobante.
        // Vale para el chofer real aunque el mensaje vaya al teléfono piloto.
        // Si la tabla todavía no existe en este entorno, el digest sale como
        // antes, sin el renglón del enlace.
        $publicUrl = null;
        try {
            if ($this->expirationPublicLinks->available()) {
                $issuedAt = \DateTimeImmutable::createFromInterface($this->clock->now());
                $plainToken = $this->expirationPublicLinks->issueOrReuse(
                    $companyId,
                    $employeeId,
                    $key,
                    $issuedAt->modify('+72 hours'),
                    $issuedAt->format('Y-m-d H:i:s'),
                );
                $publicUrl = base_url('mantenimiento/publico/vencimientos/' . rawurlencode($plainToken));
            }
        } catch (\Throwable $exception) {
            log_message('warning', 'No se pudo emitir el enlace público de vencimientos para el chofer {employee}: {message}', [
                'employee' => $employeeId,
                'message' => $exception->getMessage(),
            ]);
            $publicUrl = null;
        }

        $message = $this->expirationDigestMessage(
            $items,
            $driver,
            $pilotEnabled,
            $realPhone !== null,
            $companyName,
            $publicUrl,
        );
        $now = $this->clock->now()->format('Y-m-d H:i:s');

        $this->db->table('notificacion_whatsapp_entregas')->ignore(true)->insert([
            'empresa_id' => $companyId,
            'equipo_id' => (int) $items[0]['equipment_id'],
            'empleado_id' => $employeeId,
            'tipo_evento' => 'equipo.resumen_vencimientos',
            'clave_entrega' => $key,
            'external_ref' => 'mantenimiento:' . $key,
            'telefono' => $phone,
            'instance_id' => $instanceId,
            'mensaje' => $message,
            'estado' => $phone === null ? 'OMITIDA' : 'PENDIENTE',
            'ultimo_error' => $phone === null
                ? ($pilotEnabled
                    ? 'Modo piloto activo pero no hay un teléfono piloto válido configurado.'
                    : 'El chofer asignado no tiene un celular válido para WhatsApp.')
                : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function schedulePreventiveDriverEvent(NotifiableEvent $event, ?string $testKey = null, bool $forcePilot = false): int
    {
        $companyId = $event->companyId();
        $planId = (int) $event->entityId();
        if ($planId <= 0) {
            return 0;
        }

        $plan = $this->db->table('planes_mantenimiento p')
            ->select('p.id, p.equipo_id, p.proximo_km, e.codigo equipo_codigo, e.patente, e.km_actual, ts.nombre servicio_nombre')
            ->join('equipos e', 'e.id = p.equipo_id AND e.empresa_id = p.empresa_id', 'inner')
            ->join('tipos_servicio ts', 'ts.id = p.tipo_servicio_id', 'inner')
            ->where('p.id', $planId)->where('p.empresa_id', $companyId)
            ->where('p.activo', 1)->where('p.deleted_at', null)->where('e.deleted_at', null)
            ->get()->getRowArray();
        if ($plan === null) {
            return 0;
        }

        $equipmentId = (int) $plan['equipo_id'];
        $today = $this->clock->now()->format('Y-m-d');
        $employeeId = $this->eligibility->findCurrentDriver($companyId, $equipmentId, $today);
        if ($employeeId === null) {
            return 0;
        }

        $driver = $this->db->table('empleados')
            ->select('nombre, apellido, telefono')
            ->where('id', $employeeId)
            ->where('empresa_id', $companyId)
            ->get()->getRowArray();
        if ($driver === null) {
            return 0;
        }

        $company = $this->db->table('empresas')
            ->select('razon_social, nombre_fantasia, notificaciones_whatsapp_habilitadas, whatsapp_instance_id')
            ->where('id', $companyId)->where('estado', 1)->where('deleted_at', null)->get()->getRowArray();
        if ($company === null || (int) ($company['notificaciones_whatsapp_habilitadas'] ?? 0) !== 1) {
            return 0;
        }

        $settings = $this->settings->get();
        $pilotEnabled = (bool) ($settings['whatsapp_pilot_enabled'] ?? true);
        $effectivePilot = $pilotEnabled || $forcePilot;
        $pilotPhone = $this->gateway->normalizePhone((string) ($settings['whatsapp_pilot_phone'] ?? ''));
        $realPhone = $this->gateway->normalizePhone((string) ($driver['telefono'] ?? ''));
        $phone = $effectivePilot ? $pilotPhone : $realPhone;
        if ($phone === null) {
            return 0;
        }

        $cycle = preg_replace('/[^A-Za-z0-9_.:-]+/', '-', $event->logicalKey());
        $key = 'preventivo_chofer:empresa:' . $companyId . ':plan:' . $planId . ':chofer:' . $employeeId . ':ciclo:' . $cycle;
        if ($testKey !== null && trim($testKey) !== '') {
            $key .= ':prueba:' . preg_replace('/[^A-Za-z0-9_.-]+/', '-', trim($testKey));
        }
        if ($this->db->table('notificacion_whatsapp_entregas')->where('clave_entrega', $key)->countAllResults() > 0) {
            return 0;
        }

        $equipmentLabel = trim((string) ($plan['equipo_codigo'] ?? ''));
        $plate = trim((string) ($plan['patente'] ?? ''));
        if ($plate !== '' && mb_strtoupper($plate) !== mb_strtoupper($equipmentLabel)) {
            $equipmentLabel .= ($equipmentLabel === '' ? '' : ' · ') . $plate;
        }
        if ($equipmentLabel === '') {
            $equipmentLabel = 'Equipo #' . $equipmentId;
        }
        $companyName = trim((string) ($company['nombre_fantasia'] ?? '')) ?: trim((string) ($company['razon_social'] ?? 'Empresa'));
        $driverName = trim((string) ($driver['nombre'] ?? '') . ' ' . (string) ($driver['apellido'] ?? ''));
        $firstName = trim((string) ($driver['nombre'] ?? ''));
        $status = $event->type() === 'preventivo.vencido' ? 'MANTENIMIENTO VENCIDO' : 'MANTENIMIENTO PRÓXIMO';
        $pilotHeader = $effectivePilot
            ? "🧪 *PRUEBA CONTROLADA · NO ENVIADO AL DESTINATARIO REAL*\n"
                . "*Destinatario previsto:* " . ($driverName === '' ? 'Chofer asignado' : $driverName) . "\n"
                . "*Teléfono real:* " . ($realPhone === null ? 'no válido o no cargado' : 'configurado') . "\n\n"
            : '';
        $serviceName = trim((string) ($plan['servicio_nombre'] ?? 'Servicio preventivo'));
        $detail = trim($event->summary());
        if ($serviceName !== '' && str_starts_with(mb_strtolower($detail), mb_strtolower($serviceName))) {
            $detail = trim((string) preg_replace('/^[^·]+·?\\s*/u', '', $detail, 1));
        }
        $detail = preg_replace_callback('/(?<![\\d.,])(\\d{4,})(?![\\d.,])/u', static function (array $match): string {
            return number_format((int) $match[1], 0, ',', '.');
        }, $detail) ?? $detail;

        $kilometrajeDetail = '';
        if (
            str_contains(mb_strtoupper($detail), 'KILOMETRAJE')
            && $plan['proximo_km'] !== null
            && $plan['km_actual'] !== null
        ) {
            $currentKm = (int) $plan['km_actual'];
            $targetKm = (int) $plan['proximo_km'];
            $differenceKm = $targetKm - $currentKm;
            $kilometrajeDetail = $differenceKm < 0
                ? 'Kilometraje actual: ' . number_format($currentKm, 0, ',', '.') . ' km · servicio previsto a los '
                    . number_format($targetKm, 0, ',', '.') . ' km · excedido por '
                    . number_format(abs($differenceKm), 0, ',', '.') . " km.\n"
                : 'Kilometraje actual: ' . number_format($currentKm, 0, ',', '.') . ' km · servicio previsto a los '
                    . number_format($targetKm, 0, ',', '.') . ' km · faltan '
                    . number_format($differenceKm, 0, ',', '.') . " km.\n";
        }

        $message = $pilotHeader
            . "*" . $companyName . " · Mantenimiento*\n\n"
            . ($firstName === '' ? 'Hola 👋' : 'Hola ' . $firstName . ' 👋') . "\n\n"
            . "🔧 *" . $status . "*\n"
            . "🚛 *" . $equipmentLabel . "*\n"
            . "*" . ($serviceName === '' ? 'Servicio preventivo' : $serviceName) . "*\n"
            . ($detail === '' ? '' : ucfirst($detail) . ".\n")
            . $kilometrajeDetail
            . "\nPor favor, coordiná este mantenimiento con el responsable de mantenimiento.\n\n"
            . "_Sistema de mantenimiento desarrollado por Vogel Consultoría._";

        $instanceId = trim((string) ($company['whatsapp_instance_id'] ?? ''));
        if ($instanceId === '') {
            $instanceId = trim((string) ($settings['whatsapp_instance_id'] ?? 'default'));
        }
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $this->db->table('notificacion_whatsapp_entregas')->ignore(true)->insert([
            'empresa_id' => $companyId, 'equipo_id' => $equipmentId, 'empleado_id' => $employeeId,
            'tipo_evento' => $event->type(), 'clave_entrega' => $key, 'external_ref' => 'mantenimiento:' . $key,
            'telefono' => $phone, 'instance_id' => $instanceId, 'mensaje' => $message, 'estado' => 'PENDIENTE',
            'ultimo_error' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        return 1;
    }

    public function schedulePreventivePilotTest(int $planId, string $testKey): int
    {
        $row = $this->db->table('planes_mantenimiento p')
            ->select('p.id, p.empresa_id, p.equipo_id, p.proximo_km, p.proximas_horas, p.proxima_fecha, e.codigo equipo_codigo, e.km_actual, e.horas_actuales, ts.nombre servicio_nombre')
            ->join('equipos e', 'e.id = p.equipo_id AND e.empresa_id = p.empresa_id', 'inner')
            ->join('tipos_servicio ts', 'ts.id = p.tipo_servicio_id', 'inner')
            ->where('p.id', $planId)->where('p.activo', 1)->where('p.deleted_at', null)->where('e.deleted_at', null)
            ->get()->getRowArray();
        if ($row === null) {
            return 0;
        }

        $parts = [];
        if ($row['proximo_km'] !== null && $row['km_actual'] !== null) {
            $remaining = (int) $row['proximo_km'] - (int) $row['km_actual'];
            $parts[] = $remaining < 0 ? 'excedido por ' . number_format(abs($remaining), 0, ',', '.') . ' km' : 'faltan ' . number_format($remaining, 0, ',', '.') . ' km';
        }
        if ($row['proximas_horas'] !== null && $row['horas_actuales'] !== null) {
            $remaining = (float) $row['proximas_horas'] - (float) $row['horas_actuales'];
            $parts[] = $remaining < 0 ? 'excedido por ' . abs($remaining) . ' h' : 'faltan ' . $remaining . ' h';
        }
        if ($row['proxima_fecha'] !== null) {
            $parts[] = 'fecha objetivo ' . (new \DateTimeImmutable((string) $row['proxima_fecha']))->format('d/m/Y');
        }
        $summary = $parts === [] ? 'Mantenimiento preventivo próximo' : implode(', ', $parts);
        $event = new NotifiableEvent(
            (int) $row['empresa_id'], null, 'preventivo.proximo',
            \App\Domain\Notifications\NotificationSeverity::WARNING,
            'Mantenimiento próximo: ' . (string) $row['equipo_codigo'], $summary,
            'plan_mantenimiento', (string) $planId, 'prueba_preventivo:plan:' . $planId,
            '/mantenimiento/planes?equipo_id=' . (int) $row['equipo_id'], $this->clock->now(),
        );
        return $this->schedulePreventiveDriverEvent($event, $testKey, true);
    }

    /** @param list<array{equipment_id:int,equipment:string,type:string,expires:\DateTimeImmutable,days:int}> $items */
    private function expirationDigestMessage(array $items, array $driver, bool $pilotEnabled, bool $realPhoneValid, string $companyName, ?string $publicUrl = null): string
    {
        $name = trim((string) ($driver['nombre'] ?? '') . ' ' . (string) ($driver['apellido'] ?? ''));
        $firstName = trim((string) ($driver['nombre'] ?? ''));
        $greeting = $firstName === '' ? 'Hola 👋' : 'Hola ' . $firstName . ' 👋';
        $pilotHeader = $pilotEnabled
            ? "🧪 *PRUEBA CONTROLADA · NO ENVIADO AL DESTINATARIO REAL*\n"
                . "*Destinatario previsto:* " . ($name === '' ? 'Chofer asignado' : $name) . "\n"
                . "*Teléfono real:* " . ($realPhoneValid ? 'configurado' : 'no válido o no cargado') . "\n\n"
            : '';

        $groups = [];
        foreach ($items as $item) {
            $groups[$item['equipment']][] = $item;
        }
        $body = '';
        foreach ($groups as $equipment => $group) {
            $body .= "🚛 *" . $equipment . "*\n";
            foreach ($group as $item) {
                $days = (int) $item['days'];
                $status = $days < 0
                    ? 'venció hace ' . abs($days) . ' día' . (abs($days) === 1 ? '' : 's')
                    : ($days === 0 ? 'vence hoy' : 'faltan ' . $days . ' día' . ($days === 1 ? '' : 's'));
                $body .= '• ' . $item['type'] . ' — vence ' . $item['expires']->format('d/m/Y') . ' (' . $status . ")\n";
            }
            $body .= "\n";
        }

        return $pilotHeader
            . "*" . ($companyName !== '' ? $companyName : 'Empresa') . " · Mantenimiento*\n\n"
            . $greeting . "\n"
            . "Tenés vencimientos para revisar:\n\n"
            . $body
            . ($publicUrl !== null && trim($publicUrl) !== ''
                ? "Subí la foto del comprobante desde este enlace (válido por 72 horas):\n" . $publicUrl . "\n\n"
                : '')
            . "Por favor, coordiná la regularización con el responsable de mantenimiento.\n\n"
            . "_Sistema de mantenimiento desarrollado por Vogel Consultoría._";
    }

    public function scheduleWeeklyReadingReminders(bool $force = false, ?string $testKey = null, ?int $maxScheduled = null, ?string $forcedStage = null, bool $simulateMissingReading = false, ?int $onlyEquipmentId = null, bool $forcePilotDestination = false): int
    {
        if (! $this->gateway->available()) {
            return 0;
        }

        $settings = $this->settings->get();
        $pilotEnabled = (bool) ($settings['whatsapp_pilot_enabled'] ?? true);
        $pilotPhone = $this->gateway->normalizePhone((string) ($settings['whatsapp_pilot_phone'] ?? ''));
        $effectivePilot = $pilotEnabled || $forcePilotDestination;
        $globalInstanceId = trim((string) ($settings['whatsapp_instance_id'] ?? 'default'));
        $now = $this->clock->now();
        $forcedStage = strtolower(trim((string) $forcedStage));
        if ($forcedStage !== '' && ! in_array($forcedStage, ['initial', 'wednesday', 'friday'], true)) {
            throw new \InvalidArgumentException('La etapa semanal forzada no es válida.');
        }
        $stage = $forcedStage !== '' ? $forcedStage : ($force ? 'initial' : $this->weeklyReadingStage($now));
        if ($stage === null) {
            return 0;
        }

        $weekKey = $now->format('o-\\WW');
        $weekStart = \DateTimeImmutable::createFromInterface($now)->modify('monday this week')->setTime(0, 0);
        $today = $now->format('Y-m-d');
        $timestamp = $now->format('Y-m-d H:i:s');
        $testSuffix = trim((string) $testKey) === ''
            ? ''
            : ':prueba:' . preg_replace('/[^A-Za-z0-9_.-]+/', '-', trim((string) $testKey));

        // La consulta solo carga candidatos: filtra por rol y por la ventana de
        // vigencia para no leer todo el historial. La decisión final la toma el
        // predicado único (política de dominio) dentro del bucle.
        $rows = $this->db->table('employee_equipment_assignments a')
            ->select('a.id assignment_id, a.empresa_id, a.equipo_id, a.empleado_id')
            ->select('emp.nombre, emp.apellido, emp.telefono')
            ->select('e.codigo equipo_codigo, e.patente, e.estado equipo_estado, e.sucursal_id')
            ->select('te.controla_km')
            ->select('co.razon_social, co.nombre_fantasia, co.notificaciones_whatsapp_habilitadas, co.whatsapp_instance_id, co.idioma_notificaciones')
            ->select('s.idioma_notificaciones sucursal_idioma_notificaciones')
            ->join('empleados emp', 'emp.id = a.empleado_id AND emp.empresa_id = a.empresa_id', 'inner')
            ->join('equipos e', 'e.id = a.equipo_id AND e.empresa_id = a.empresa_id', 'inner')
            ->join('tipos_equipo te', 'te.id = e.tipo_equipo_id', 'inner')
            ->join('sucursales s', 's.id = e.sucursal_id AND s.empresa_id = e.empresa_id', 'inner')
            ->join('empresas co', 'co.id = a.empresa_id', 'inner')
            ->where('a.rol', 'CHOFER')
            ->where('a.fecha_desde <=', $today)
            ->groupStart()
                ->where('a.fecha_hasta', null)
                ->orWhere('a.fecha_hasta >=', $today)
            ->groupEnd()
            ->orderBy('a.fecha_desde', 'DESC')
            ->orderBy('a.id', 'DESC')
            ->get()
            ->getResultArray();

        $seenEquipment = [];
        $scheduled = 0;
        $limitedCandidates = 0;
        foreach ($rows as $row) {
            $equipmentId = (int) $row['equipo_id'];
            $companyId = (int) $row['empresa_id'];
            if ($onlyEquipmentId !== null && $equipmentId !== $onlyEquipmentId) {
                continue;
            }
            $equipmentKey = $companyId . ':' . $equipmentId;
            if ($companyId <= 0 || $equipmentId <= 0 || isset($seenEquipment[$equipmentKey])) {
                continue;
            }

            $employeeId = (int) $row['empleado_id'];
            $branchId = (int) ($row['sucursal_id'] ?? 0);

            if ($this->eligibility->evaluate($companyId, $equipmentId, $employeeId, $today)->isBlocked()) {
                continue;
            }
            $seenEquipment[$equipmentKey] = true;

            if ($stage !== 'initial' && ! $simulateMissingReading
                && $this->hasKilometerReadingSince($companyId, $equipmentId, $weekStart)) {
                continue;
            }

            $realPhone = $this->gateway->normalizePhone((string) ($row['telefono'] ?? ''));
            $phone = $realPhone === null ? null : ($effectivePilot ? $pilotPhone : $realPhone);
            $instanceId = trim((string) ($row['whatsapp_instance_id'] ?? ''));
            if ($instanceId === '') {
                $instanceId = $globalInstanceId;
            }

            $name = trim((string) ($row['nombre'] ?? '') . ' ' . (string) ($row['apellido'] ?? ''));
            $equipmentLabel = trim((string) ($row['equipo_codigo'] ?? ''));
            $plate = trim((string) ($row['patente'] ?? ''));
            if ($plate !== '' && mb_strtoupper($plate) !== mb_strtoupper($equipmentLabel)) {
                $equipmentLabel .= ($equipmentLabel === '' ? '' : ' · ') . $plate;
            }
            if ($equipmentLabel === '') {
                $equipmentLabel = 'Equipo #' . $equipmentId;
            }

            $token = null;
            try {
                $tokenRepository = new CodeIgniterPublicEquipmentTokenRepository($this->db);
                $token = $tokenRepository->ensureActivePlainTokenForEquipment($companyId, $equipmentId, $timestamp);
                if (is_string($token) && trim($token) !== '') {
                    $resolved = $tokenRepository->resolveActiveToken(hash('sha256', $token));
                    if ($resolved === null
                        || (int) ($resolved['empresa_id'] ?? 0) !== $companyId
                        || (int) ($resolved['equipo_id'] ?? 0) !== $equipmentId) {
                        log_message('error', 'Token público inconsistente para equipo {equipment}; se omite el WhatsApp para evitar enlace cruzado.', [
                            'equipment' => $equipmentId,
                        ]);
                        $token = null;
                    }
                }
            } catch (Throwable $exception) {
                log_message('warning', 'No se pudo asegurar el acceso público para seguimiento semanal del equipo {equipment}: {message}', [
                    'equipment' => $equipmentId,
                    'message' => $exception->getMessage(),
                ]);
            }
            if (! is_string($token) || trim($token) === '') {
                continue;
            }

            $url = base_url('mantenimiento/publico/equipo/' . rawurlencode($token) . '/lectura');
            $keyPrefix = match ($stage) {
                'wednesday' => 'seguimiento_lectura_miercoles',
                'friday' => 'seguimiento_lectura_viernes',
                default => 'recordatorio_lectura_semanal',
            };
            // El simulador piloto debe poder repetirse sin debilitar la idempotencia
            // productiva. Cada ejecución forzada usa una base aislada por testKey.
            if ($forcedStage !== '' && $testSuffix !== '') {
                $keyPrefix = 'simulacion_' . $stage . ':' . substr(hash('sha256', (string) $testKey), 0, 12);
            }
            $baseDeliveryKey = $keyPrefix . ':empresa:' . $companyId
                . ':equipo:' . $equipmentId
                . ':chofer:' . $employeeId
                . ':semana:' . $weekKey;
            $deliveryKey = $baseDeliveryKey . $testSuffix;

            if ($maxScheduled !== null) {
                $limitedCandidates++;
            }

            $existingDelivery = $this->db->table('notificacion_whatsapp_entregas');
            if ($testSuffix !== '') {
                $existingDelivery->like('clave_entrega', $baseDeliveryKey . ':prueba:', 'after');
            } else {
                $existingDelivery->where('clave_entrega', $baseDeliveryKey);
            }
            if ($existingDelivery->countAllResults() > 0) {
                if ($maxScheduled !== null && $limitedCandidates >= max(1, $maxScheduled)) {
                    break;
                }
                continue;
            }

            $branchLocale = trim((string) ($row['sucursal_idioma_notificaciones'] ?? ''));
            $locale = $this->normalizeLocale($branchLocale !== '' ? $branchLocale : (string) ($row['idioma_notificaciones'] ?? 'ES'));

            $companyName = trim((string) ($row['nombre_fantasia'] ?? ''));
            if ($companyName === '') {
                $companyName = trim((string) ($row['razon_social'] ?? ''));
            }
            $message = (new ReadingReminderMessageBuilder())->build(
                $locale,
                $stage,
                $name,
                $equipmentLabel,
                $url,
                $companyName,
                $effectivePilot,
                $realPhone !== null,
            );

            $this->db->table('notificacion_whatsapp_entregas')->ignore(true)->insert([
                'empresa_id' => $companyId,
                'equipo_id' => $equipmentId,
                'empleado_id' => $employeeId,
                'tipo_evento' => 'equipo.recordatorio_lectura_semanal',
                'clave_entrega' => $deliveryKey,
                'external_ref' => 'mantenimiento:' . $deliveryKey,
                'telefono' => $phone,
                'instance_id' => $instanceId,
                'mensaje' => $message,
                'estado' => $phone === null ? 'OMITIDA' : 'PENDIENTE',
                'ultimo_error' => $phone === null
                    ? ($effectivePilot
                        ? 'Prueba dirigida/piloto activa pero no hay un teléfono piloto válido configurado.'
                        : 'El chofer asignado no tiene un celular válido para WhatsApp.')
                    : null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
            $whatsAppInserted = $this->db->affectedRows() > 0;

            if ($stage === 'friday' && $testSuffix === '') {
                $this->notifyMaintenanceResponsible(
                    $companyId,
                    $branchId > 0 ? $branchId : null,
                    $equipmentId,
                    $employeeId,
                    $name,
                    $equipmentLabel,
                    $weekKey,
                    $now,
                );
            }

            if ($phone !== null && $whatsAppInserted) {
                $scheduled++;
            }
            if ($maxScheduled !== null && $limitedCandidates >= max(1, $maxScheduled)) {
                break;
            }
        }

        return $scheduled;
    }

    private function weeklyReadingStage(\DateTimeInterface $now): ?string
    {
        $time = trim((string) env('alerts.weeklyReadingReminderTime', '08:00'));
        if (preg_match('/^(\\d{1,2}):(\\d{2})$/', $time, $matches) !== 1) {
            $matches = [null, '08', '00'];
        }
        $hour = max(0, min(23, (int) ($matches[1] ?? 8)));
        $minute = max(0, min(59, (int) ($matches[2] ?? 0)));
        $monday = \DateTimeImmutable::createFromInterface($now)->modify('monday this week')->setTime($hour, $minute);
        $wednesday = $monday->modify('+2 days');
        $friday = $monday->modify('+4 days');

        if ($now >= $friday) {
            return 'friday';
        }
        if ($now >= $wednesday) {
            return 'wednesday';
        }
        if ($now >= $monday) {
            return 'initial';
        }

        return null;
    }

    private function today(): string
    {
        return $this->clock->now()->format('Y-m-d');
    }

    /**
     * Aplica el predicado único a una fila de la cola.
     *
     * @param array<string,mixed> $row
     */
    private function blockedReasonForRow(array $row): ?DriverNotificationEligibility
    {
        if (! DriverNotificationTypes::targetsDriver((string) ($row['tipo_evento'] ?? ''))) {
            return null;
        }

        $result = $this->eligibility->evaluate(
            (int) ($row['empresa_id'] ?? 0),
            (int) ($row['equipo_id'] ?? 0),
            (int) ($row['empleado_id'] ?? 0),
            $this->today(),
        );

        return $result->isBlocked() ? $result : null;
    }

    private function hasKilometerReadingSince(int $companyId, int $equipmentId, \DateTimeInterface $since): bool
    {
        return $this->db->table('lecturas_equipo')
            ->where('empresa_id', $companyId)
            ->where('equipo_id', $equipmentId)
            ->where('anulada', 0)
            ->where('kilometraje IS NOT NULL', null, false)
            ->where('fecha_lectura >=', $since->format('Y-m-d H:i:s'))
            ->countAllResults() > 0;
    }

    private function notifyMaintenanceResponsible(
        int $companyId,
        ?int $branchId,
        int $equipmentId,
        int $employeeId,
        string $driverName,
        string $equipmentLabel,
        string $weekKey,
        \DateTimeInterface $now,
    ): void {
        $responsibles = $this->db->table('usuarios u')
            ->select('DISTINCT u.id', false)
            ->join('usuario_roles ur', 'ur.usuario_id = u.id', 'inner')
            ->join('roles r', 'r.id = ur.rol_id', 'inner')
            ->where('u.empresa_id', $companyId)
            ->where('u.activo', 1)
            ->where('u.deleted_at', null)
            ->where('r.nombre', 'Responsable de mantenimiento')
            ->get()
            ->getResultArray();
        if ($responsibles === []) {
            return;
        }

        $lastReading = $this->db->table('lecturas_equipo')
            ->select('kilometraje, fecha_lectura')
            ->where('empresa_id', $companyId)
            ->where('equipo_id', $equipmentId)
            ->where('anulada', 0)
            ->where('kilometraje IS NOT NULL', null, false)
            ->orderBy('fecha_lectura', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        $readingText = 'sin lecturas previas';
        if ($lastReading !== null) {
            $lastAt = new \DateTimeImmutable((string) $lastReading['fecha_lectura']);
            $days = max(0, (int) $lastAt->diff(\DateTimeImmutable::createFromInterface($now))->format('%a'));
            $readingText = (int) $lastReading['kilometraje'] . ' km el ' . $lastAt->format('d/m/Y')
                . ' (' . $days . ' día' . ($days === 1 ? '' : 's') . ')';
        }

        $driver = trim($driverName) === '' ? 'Chofer #' . $employeeId : trim($driverName);
        $summary = $driver . ' no registró el kilometraje semanal de ' . $equipmentLabel
            . '. Última lectura: ' . $readingText . '.';
        $createdAt = $now->format('Y-m-d H:i:s');

        foreach ($responsibles as $responsible) {
            $userId = (int) ($responsible['id'] ?? 0);
            if ($userId <= 0) {
                continue;
            }
            $key = 'lectura.semanal.incumplida:empresa:' . $companyId
                . ':equipo:' . $equipmentId . ':chofer:' . $employeeId
                . ':semana:' . $weekKey . ':usuario:' . $userId;

            if ($this->db->table('notificaciones')->where('clave_evento', $key)->countAllResults() > 0) {
                continue;
            }

            $this->db->table('notificaciones')->ignore(true)->insert([
                'empresa_id' => $companyId,
                'sucursal_id' => $branchId,
                'usuario_id' => $userId,
                'tipo_evento' => 'equipo.lectura_semanal_incumplida',
                'severidad' => NotificationSeverity::WARNING->value,
                'titulo' => 'Kilometraje semanal pendiente',
                'resumen' => $summary,
                'entidad_tipo' => 'equipo',
                'entidad_id' => (string) $equipmentId,
                'url' => '/mantenimiento/equipos/' . $equipmentId,
                'clave_evento' => $key,
                'estado' => 'PENDIENTE',
                'created_at' => $createdAt,
            ]);
        }
    }

    private function weeklyReadingReminderIsDue(\DateTimeInterface $now): bool
    {
        $day = max(1, min(7, (int) env('alerts.weeklyReadingReminderDay', 1)));
        $time = trim((string) env('alerts.weeklyReadingReminderTime', '08:00'));
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $time, $matches) !== 1) {
            $time = '08:00';
            preg_match('/^(\d{1,2}):(\d{2})$/', $time, $matches);
        }

        $hour = max(0, min(23, (int) ($matches[1] ?? 8)));
        $minute = max(0, min(59, (int) ($matches[2] ?? 0)));
        $weekStart = \DateTimeImmutable::createFromInterface($now)
            ->modify('monday this week')
            ->setTime(0, 0);
        $dueAt = $weekStart
            ->modify('+' . ($day - 1) . ' days')
            ->setTime($hour, $minute);

        return $now >= $dueAt;
    }

    public function enqueueManagementReadingReport(
        int $companyId,
        string $deliveryKey,
        string $phone,
        string $instanceId,
        string $message,
        string $scheduledAt,
    ): int {
        $deliveryKey = trim($deliveryKey);
        $phone = trim($phone);
        $message = trim($message);
        if ($companyId <= 0 || $deliveryKey === '' || $phone === '' || $message === '') {
            return 0;
        }

        if ($this->db->table('notificacion_whatsapp_entregas')
            ->where('clave_entrega', $deliveryKey)
            ->countAllResults() > 0) {
            return 0;
        }

        $timestamp = $this->clock->now()->format('Y-m-d H:i:s');
        $this->db->table('notificacion_whatsapp_entregas')->ignore(true)->insert([
            'empresa_id' => $companyId,
            'equipo_id' => null,
            'empleado_id' => null,
            'usuario_id' => null,
            'tipo_evento' => ScheduleManagementReadingReport::EVENT_TYPE,
            'clave_entrega' => $deliveryKey,
            'external_ref' => 'mantenimiento:' . $deliveryKey,
            'telefono' => $phone,
            'instance_id' => trim($instanceId) !== '' ? trim($instanceId) : 'default',
            'mensaje' => $message,
            'estado' => 'PENDIENTE',
            'ultimo_error' => null,
            'proximo_intento' => trim($scheduledAt) !== '' ? trim($scheduledAt) : $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        if ($this->db->affectedRows() <= 0) {
            return 0;
        }

        return (int) $this->db->insertID();
    }

    /**
     * Aviso al responsable de una propuesta de vencimiento recién creada.
     * Una fila por usuario responsable: `usuario_id` seteado y
     * `empleado_id` null (es una entrega a usuario, no al chofer). La clave
     * de entrega determinística hace idempotente el aviso ante reintentos.
     */
    public function enqueueExpirationProposalNoticeForUser(
        int $companyId,
        ?int $equipmentId,
        int $userId,
        string $eventType,
        string $deliveryKey,
        string $phone,
        string $instanceId,
        string $message,
        string $scheduledAt,
    ): int {
        $deliveryKey = trim($deliveryKey);
        $phone = trim($phone);
        $message = trim($message);
        if ($companyId <= 0 || $userId <= 0 || $deliveryKey === '' || $eventType === '' || $phone === '' || $message === '') {
            return 0;
        }

        if ($this->db->table('notificacion_whatsapp_entregas')
            ->where('clave_entrega', $deliveryKey)
            ->countAllResults() > 0) {
            return 0;
        }

        $timestamp = $this->clock->now()->format('Y-m-d H:i:s');
        $this->db->table('notificacion_whatsapp_entregas')->ignore(true)->insert([
            'empresa_id' => $companyId,
            'equipo_id' => $equipmentId,
            'empleado_id' => null,
            'usuario_id' => $userId,
            'tipo_evento' => $eventType,
            'clave_entrega' => $deliveryKey,
            'external_ref' => 'mantenimiento:' . $deliveryKey,
            'telefono' => $phone,
            'instance_id' => trim($instanceId) !== '' ? trim($instanceId) : 'default',
            'mensaje' => $message,
            'estado' => 'PENDIENTE',
            'ultimo_error' => null,
            'proximo_intento' => trim($scheduledAt) !== '' ? trim($scheduledAt) : $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        if ($this->db->affectedRows() <= 0) {
            return 0;
        }

        return (int) $this->db->insertID();
    }

    public function due(int $limit): array
    {
        $this->lastCancellationSummary = ['total' => 0];

        $dispatchLimit = max(1, min(1000, $limit));
        // Leemos por delante del batch real porque una entrega puede quedar
        // obsoleta por un cambio de chofer. Si sólo leyéramos exactamente el
        // batch, esas filas viejas podrían demorar el mensaje de la unidad actual.
        $scanLimit = min(1000, max($dispatchLimit, $dispatchLimit * 10));

        $rows = $this->db->table('notificacion_whatsapp_entregas')
            ->whereIn('estado', ['PENDIENTE', 'REINTENTO'])
            ->where('telefono IS NOT NULL', null, false)
            ->groupStart()
                ->where('proximo_intento', null)
                ->orWhere('proximo_intento <=', $this->clock->now()->format('Y-m-d H:i:s'))
            ->groupEnd()
            // El acuse de lectura confirma una acción que el chofer acaba de hacer:
            // sale antes que alertas y recordatorios. El recordatorio semanal, en
            // cambio, queda último para no demorar una alerta más urgente.
            ->orderBy("tipo_evento = 'equipo.lectura_registrada'", 'DESC', false)
            ->orderBy("tipo_evento = 'equipo.recordatorio_lectura_semanal'", 'ASC', false)
            ->orderBy('id', 'ASC')
            ->limit($scanLimit)
            ->get()
            ->getResultArray();

        if ($rows === []) {
            return [];
        }

        // Segunda defensa: aunque una fila duplicada hubiera quedado en cola por
        // datos históricos o una carrera, nunca devolver dos recordatorios semanales
        // equivalentes para despacho. Si ya existe uno aceptado, o ya elegimos uno
        // equivalente en este mismo batch, el duplicado se omite con auditoría.
        $seenWeekly = [];
        $dispatchable = [];
        $events = null;
        $collectionFailed = false;
        foreach ($rows as $row) {
            if (count($dispatchable) >= $dispatchLimit) {
                break;
            }

            if ((string) ($row['tipo_evento'] ?? '') === 'usuario.resumen_diario') {
                // La recolección se hace una sola vez por lote. Si falla, el resumen
                // queda PENDIENTE para reintentar y el resto de las entregas sigue.
                if ($events === null && ! $collectionFailed) {
                    try {
                        $events = $this->eventSource->collect();
                    } catch (Throwable $exception) {
                        $collectionFailed = true;
                        log_message('error', 'No se pudo recolectar eventos para el resumen diario ({type}); las entregas quedan pendientes.', [
                            'type' => $exception::class,
                        ]);
                    }
                }
                if ($collectionFailed) {
                    continue;
                }
                $skipReason = null;
                $digest = $this->hydrateUserDailyDigest($row, $events ?? [], $skipReason);
                if ($digest === null) {
                    $this->skipped(
                        (int) ($row['id'] ?? 0),
                        $skipReason ?? 'Sin notificaciones pendientes para incluir en el resumen diario.',
                    );
                    continue;
                }
                $dispatchable[] = $digest;
                continue;
            }

            // Predicado único para todos los tipos dirigidos al chofer. La cola
            // conserva la foto del destinatario al momento de programar; antes de
            // enviar hay que validar la realidad actual. Si ya no es elegible, la
            // entrega se cancela con motivo estructurado.
            $blocked = $this->blockedReasonForRow($row);
            if ($blocked !== null) {
                $this->cancelled(
                    (int) ($row['id'] ?? 0),
                    (string) $blocked->reasonCode(),
                    (string) $blocked->reasonText(),
                );
                continue;
            }

            if ((string) ($row['tipo_evento'] ?? '') !== DriverNotificationTypes::WEEKLY_READING_REMINDER) {
                $dispatchable[] = $row;
                continue;
            }

            $deliveryId = (int) ($row['id'] ?? 0);
            $deliveryKey = (string) ($row['clave_entrega'] ?? '');

            if ((str_starts_with($deliveryKey, 'seguimiento_lectura_miercoles:')
                    || str_starts_with($deliveryKey, 'seguimiento_lectura_viernes:'))
                && $this->hasKilometerReadingSince(
                    (int) ($row['empresa_id'] ?? 0),
                    (int) ($row['equipo_id'] ?? 0),
                    new \DateTimeImmutable((string) ($row['created_at'] ?? 'now')),
                )) {
                $this->skipped(
                    $deliveryId,
                    'Regularizado: se registró kilometraje después de programar el seguimiento semanal.',
                );
                continue;
            }
            $testPosition = strpos($deliveryKey, ':prueba:');
            $isTest = $testPosition !== false;
            $baseKey = $isTest ? substr($deliveryKey, 0, $testPosition) : $deliveryKey;
            $dedupeKey = ($isTest ? 'test|' : 'prod|') . $baseKey;

            $accepted = $this->db->table('notificacion_whatsapp_entregas')
                ->where('tipo_evento', 'equipo.recordatorio_lectura_semanal')
                ->whereIn('estado', ['PENDIENTE_CONFIRMACION', 'ACEPTADA'])
                ->where('id !=', $deliveryId);
            if ($isTest) {
                $accepted->like('clave_entrega', $baseKey . ':prueba:', 'after');
            } else {
                $accepted->where('clave_entrega', $baseKey);
            }

            if (isset($seenWeekly[$dedupeKey]) || $accepted->countAllResults() > 0) {
                $this->skipped(
                    $deliveryId,
                    'Omitido por blindaje anti-duplicado: ya existe un recordatorio semanal equivalente enviado o seleccionado.',
                );
                continue;
            }

            $seenWeekly[$dedupeKey] = true;
            $dispatchable[] = $row;
        }
        $rows = $dispatchable;

        if ($rows === []) {
            return [];
        }

        $globalSettings = $this->settings->get();
        $globalInstanceId = trim((string) ($globalSettings['whatsapp_instance_id'] ?? 'default'));
        $companyIds = array_values(array_unique(array_map(static fn (array $row): int => (int) ($row['empresa_id'] ?? 0), $rows)));
        $instancesByCompany = [];

        if ($companyIds !== []) {
            foreach ($this->db->table('empresas')
                ->select('id, whatsapp_instance_id')
                ->whereIn('id', $companyIds)
                ->get()
                ->getResultArray() as $company) {
                $companyInstanceId = trim((string) ($company['whatsapp_instance_id'] ?? ''));
                $instancesByCompany[(int) $company['id']] = $companyInstanceId !== ''
                    ? $companyInstanceId
                    : $globalInstanceId;
            }
        }

        foreach ($rows as &$row) {
            $companyId = (int) ($row['empresa_id'] ?? 0);
            $row['instance_id'] = $instancesByCompany[$companyId] ?? $globalInstanceId;
        }
        unset($row);

        return $rows;
    }

    public function stillPending(int $deliveryId): bool
    {
        if ($deliveryId <= 0) {
            return false;
        }

        $row = $this->db->table('notificacion_whatsapp_entregas')
            ->select('estado')
            ->where('id', $deliveryId)
            ->get()
            ->getRowArray();

        return $row !== null
            && in_array((string) ($row['estado'] ?? ''), ['PENDIENTE', 'REINTENTO'], true);
    }

    public function lastCancellationSummary(): array
    {
        return $this->lastCancellationSummary;
    }

    public function revalidateBeforeSend(int $deliveryId): ?DriverNotificationEligibility
    {
        if ($deliveryId <= 0) {
            return null;
        }

        $row = $this->db->table('notificacion_whatsapp_entregas')
            ->select('empresa_id, equipo_id, empleado_id, tipo_evento')
            ->where('id', $deliveryId)
            ->get()
            ->getRowArray();

        if ($row === null) {
            return null;
        }

        return $this->blockedReasonForRow($row);
    }

    public function cancelled(int $deliveryId, string $reasonCode, string $reasonText): void
    {
        if ($deliveryId <= 0) {
            return;
        }

        $reasonCode = strtoupper(trim($reasonCode));
        $reasonText = trim(preg_replace('/\s+/u', ' ', $reasonText) ?? '');
        if ($reasonCode === '' || $reasonText === '') {
            return;
        }

        $row = $this->db->table('notificacion_whatsapp_entregas')
            ->select('id, empresa_id, equipo_id, empleado_id, tipo_evento, estado, clave_entrega')
            ->where('id', $deliveryId)
            ->get()
            ->getRowArray();
        if ($row === null) {
            return;
        }

        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $updates = [
            'estado' => 'OMITIDA',
            'ultimo_error' => mb_substr($reasonCode . ': ' . $reasonText, 0, 1000),
            'proximo_intento' => null,
            'updated_at' => $now,
        ];
        // Compatibilidad de despliegue: si el archivo nuevo llegara antes que la
        // migración, la cancelación sigue funcionando con el texto en
        // ultimo_error; el código estructurado se agrega cuando la columna existe.
        if ($this->supportsCancellationReason()) {
            $updates['motivo_cancelacion'] = $reasonCode;
        }

        $this->db->table('notificacion_whatsapp_entregas')
            ->where('id', $deliveryId)
            ->whereIn('estado', ['PENDIENTE', 'REINTENTO'])
            ->update($updates);

        if ($this->db->affectedRows() <= 0) {
            return;
        }

        $this->lastCancellationSummary['total'] = ((int) ($this->lastCancellationSummary['total'] ?? 0)) + 1;
        $this->lastCancellationSummary[$reasonCode] = ((int) ($this->lastCancellationSummary[$reasonCode] ?? 0)) + 1;

        $this->recordCancellationAudit($row, $reasonCode, $reasonText, $now);
    }

    private function supportsCancellationReason(): bool
    {
        return $this->supportsCancellationReason ??= $this->db->fieldExists(
            'motivo_cancelacion',
            'notificacion_whatsapp_entregas',
        );
    }

    /** @param array<string,mixed> $row */
    private function recordCancellationAudit(array $row, string $reasonCode, string $reasonText, string $now): void
    {
        try {
            $this->audit->record(new AuditEntry(
                scope: AuditScope::EMPRESA,
                companyId: (int) ($row['empresa_id'] ?? 0),
                branchId: null,
                action: AuditAction::NOTIFICACION_WHATSAPP_CANCELADA,
                entity: 'notificacion_whatsapp_entregas',
                entityId: (string) (int) ($row['id'] ?? 0),
                actorUserId: null,
                actorCompanyId: null,
                before: [
                    'estado' => (string) ($row['estado'] ?? ''),
                    'tipo_evento' => (string) ($row['tipo_evento'] ?? ''),
                    'equipo_id' => $row['equipo_id'] ?? null,
                    'empleado_id' => $row['empleado_id'] ?? null,
                    'clave_entrega' => (string) ($row['clave_entrega'] ?? ''),
                ],
                after: [
                    'estado' => 'OMITIDA',
                    'motivo_cancelacion' => $reasonCode,
                    'detalle' => $reasonText,
                ],
                reason: $reasonText,
                occurredAt: new \DateTimeImmutable($now),
            ));
        } catch (Throwable $exception) {
            log_message('error', 'No se pudo auditar la cancelación de la entrega WhatsApp {delivery}: {message}', [
                'delivery' => (int) ($row['id'] ?? 0),
                'message' => $exception->getMessage(),
            ]);
        }
    }

    public function accepted(int $deliveryId, string $messageId, string $status): void
    {        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $normalizedStatus = strtolower(trim($status));
        $final = in_array($normalizedStatus, ['accepted', 'delivered', 'read'], true);

        $this->db->table('notificacion_whatsapp_entregas')->where('id', $deliveryId)->update([
            'estado' => $final ? 'ACEPTADA' : 'PENDIENTE_CONFIRMACION',
            'gateway_message_id' => $messageId,
            'gateway_status' => $normalizedStatus === '' ? 'queued' : $normalizedStatus,
            'enviada_en' => $final ? $now : null,
            'ultimo_error' => null,
            'updated_at' => $now,
        ]);
    }

    public function awaitingConfirmation(int $limit): array
    {
        $cutoff = WhatsAppDeliveryConfirmationWindow::cutoff($this->clock->now());

        return $this->db->table('notificacion_whatsapp_entregas')
            ->where('estado', 'PENDIENTE_CONFIRMACION')
            ->where('gateway_message_id IS NOT NULL', null, false)
            ->where('COALESCE(updated_at, created_at) >= ' . $this->db->escape($cutoff), null, false)
            ->orderBy('updated_at', 'ASC')
            ->limit(max(1, min(1000, $limit)))
            ->get()
            ->getResultArray();
    }

    public function reconcileStatus(
        int $deliveryId,
        string $status,
        ?string $providerMessageId = null,
        ?string $error = null,
    ): void {
        $normalizedStatus = strtolower(trim($status));
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $updates = [
            'gateway_status' => $normalizedStatus,
            'provider_message_id' => $providerMessageId,
            'updated_at' => $now,
        ];

        if (in_array($normalizedStatus, ['accepted', 'delivered', 'read'], true)) {
            $updates['estado'] = 'ACEPTADA';
            $updates['enviada_en'] = $now;
            $updates['ultimo_error'] = null;
            $updates['proximo_intento'] = null;
        } elseif ($normalizedStatus === 'failed') {
            $failure = $error === null || trim($error) === ''
                ? 'Vogel WhatsApp API informó estado failed sin detalle adicional.'
                : $error;
            $updates['estado'] = 'FALLIDA';
            $updates['ultimo_error'] = mb_substr($failure, 0, 1000);
            $updates['proximo_intento'] = null;
        } else {
            $updates['estado'] = 'PENDIENTE_CONFIRMACION';
            if ($error !== null && trim($error) !== '') {
                $updates['ultimo_error'] = mb_substr($error, 0, 1000);
            }
        }

        $this->db->table('notificacion_whatsapp_entregas')
            ->where('id', $deliveryId)
            ->update($updates);

        if ($normalizedStatus === 'failed') {
            $this->notifyMaintenanceResponsibleOfWhatsAppFailure(
                $deliveryId,
                (string) ($updates['ultimo_error'] ?? 'Fallo de entrega WhatsApp.'),
            );
        }
    }

    private function notifyMaintenanceResponsibleOfWhatsAppFailure(int $deliveryId, string $error): void
    {
        $delivery = $this->db->table('notificacion_whatsapp_entregas n')
            ->select('n.empresa_id, n.equipo_id, n.empleado_id, n.telefono, n.external_ref')
            ->select('emp.nombre, emp.apellido')
            ->select('e.codigo equipo_codigo, e.sucursal_id')
            ->join('empleados emp', 'emp.id = n.empleado_id AND emp.empresa_id = n.empresa_id', 'left')
            ->join('equipos e', 'e.id = n.equipo_id AND e.empresa_id = n.empresa_id', 'left')
            ->where('n.id', $deliveryId)
            ->get()
            ->getRowArray();
        if ($delivery === null) {
            return;
        }

        $companyId = (int) ($delivery['empresa_id'] ?? 0);
        if ($companyId <= 0) {
            return;
        }
        $admins = $this->db->table('usuarios u')
            ->select('DISTINCT u.id', false)
            ->join('usuario_roles ur', 'ur.usuario_id = u.id', 'inner')
            ->join('roles r', 'r.id = ur.rol_id', 'inner')
            ->where('u.empresa_id', $companyId)
            ->where('u.activo', 1)
            ->where('u.deleted_at', null)
            ->where('r.nombre', 'Responsable de mantenimiento')
            ->get()
            ->getResultArray();

        $driver = trim((string) ($delivery['nombre'] ?? '') . ' ' . (string) ($delivery['apellido'] ?? ''));
        $equipment = trim((string) ($delivery['equipo_codigo'] ?? ''));
        $phone = trim((string) ($delivery['telefono'] ?? ''));
        $summary = 'Falló el envío WhatsApp'
            . ($driver === '' ? '' : ' a ' . $driver)
            . ($equipment === '' ? '' : ' para el equipo ' . $equipment)
            . ($phone === '' ? '' : ' (destino ' . $phone . ')')
            . '. Error: ' . mb_substr($error, 0, 500);
        $createdAt = $this->clock->now()->format('Y-m-d H:i:s');

        foreach ($admins as $admin) {
            $userId = (int) ($admin['id'] ?? 0);
            if ($userId <= 0) {
                continue;
            }
            $key = 'whatsapp.fallido:entrega:' . $deliveryId . ':usuario:' . $userId;
            if ($this->db->table('notificaciones')->where('clave_evento', $key)->countAllResults() > 0) {
                continue;
            }
            $this->db->table('notificaciones')->ignore(true)->insert([
                'empresa_id' => $companyId,
                'sucursal_id' => isset($delivery['sucursal_id']) ? (int) $delivery['sucursal_id'] : null,
                'usuario_id' => $userId,
                'tipo_evento' => 'whatsapp.entrega_fallida',
                'severidad' => NotificationSeverity::WARNING->value,
                'titulo' => 'Falló una notificación WhatsApp',
                'resumen' => $summary,
                'entidad_tipo' => 'empleado',
                'entidad_id' => (string) ((int) ($delivery['empleado_id'] ?? 0)),
                'url' => '/empleados',
                'clave_evento' => $key,
                'estado' => 'PENDIENTE',
                'created_at' => $createdAt,
            ]);
        }
    }

    public function skipped(int $deliveryId, string $reason): void
    {
        $this->db->table('notificacion_whatsapp_entregas')->where('id', $deliveryId)->update([
            'estado' => 'OMITIDA',
            'ultimo_error' => mb_substr($reason, 0, 1000),
            'updated_at' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);
    }

    public function failed(int $deliveryId, string $error, bool $retryable): void
    {
        $row = $this->db->table('notificacion_whatsapp_entregas')
            ->select('intentos')
            ->where('id', $deliveryId)
            ->get()
            ->getRowArray();
        $attempts = ((int) ($row['intentos'] ?? 0)) + 1;
        $now = $this->clock->now();

        $this->db->table('notificacion_whatsapp_entregas')->where('id', $deliveryId)->update([
            'estado' => $retryable ? 'REINTENTO' : 'FALLIDA',
            'intentos' => $attempts,
            'proximo_intento' => $retryable
                ? $now->modify('+' . min(3600, 60 * (2 ** ($attempts - 1))) . ' seconds')->format('Y-m-d H:i:s')
                : null,
            'ultimo_error' => mb_substr($error, 0, 1000),
            'updated_at' => $now->format('Y-m-d H:i:s'),
        ]);
    }

    /** @param array<string,mixed> $driver */
    private function message(NotifiableEvent $event, array $driver, bool $pilotEnabled, bool $realPhoneValid, string $companyName): string
    {
        $name = trim((string) ($driver['nombre'] ?? '') . ' ' . (string) ($driver['apellido'] ?? ''));
        $greeting = $name === '' ? 'Hola.' : 'Hola ' . $name . '.';
        $pilotHeader = $pilotEnabled
            ? "🧪 *PRUEBA CONTROLADA · NO ENVIADO AL DESTINATARIO REAL*\n"
                . "*Destinatario previsto:* " . ($name === '' ? 'Chofer asignado' : $name) . "\n"
                . "*Teléfono real:* " . ($realPhoneValid ? 'configurado' : 'no válido o no cargado') . "\n\n"
            : '';

        return $pilotHeader
            . "*" . ($companyName !== '' ? $companyName : 'Empresa') . "* · Mantenimiento\n\n"
            . $greeting . "\n\n"
            . "⚠️ *" . trim($event->title()) . "*\n"
            . rtrim(trim($event->summary()), ".") . ".\n\n"
            . "Por favor, revisá la situación del equipo y coordiná la regularización con el responsable.\n\n"
            . "🌐 *Vogel Consultoría · Mantenimiento*\n"
            . "https://vogelconsultoria.com.ar/mantenimiento\n\n"
            . "_Aviso automático del Sistema de Mantenimiento._";
    }

    /**
     * @param array<string,mixed> $row
     * @param list<NotifiableEvent> $events
     */
    private function hydrateUserDailyDigest(array $row, array $events = [], ?string &$skipReason = null): ?array
    {
        $userId = (int) ($row['usuario_id'] ?? 0);
        $companyId = (int) ($row['empresa_id'] ?? 0);
        if ($userId <= 0 || $companyId <= 0) {
            $skipReason = 'La entrega del resumen diario no tiene un destinatario válido.';
            return null;
        }

        $user = $this->db->table('usuarios u')
            ->select('u.nombre, u.telefono, co.razon_social, co.nombre_fantasia')
            ->join('empresas co', 'co.id = u.empresa_id', 'inner')
            ->where('u.id', $userId)
            ->where('u.empresa_id', $companyId)
            ->where('u.activo', 1)
            ->where('u.deleted_at', null)
            ->get()
            ->getRowArray();
        if ($user === null) {
            $skipReason = 'El usuario del resumen diario no está activo o fue eliminado.';
            return null;
        }

        // Las notificaciones semanales y preventivas persisten hasta que alguien
        // las lee; una lectura posterior puede regularizar la deuda antes de enviar.
        (new WeeklyReadingNotificationRevalidator($this->db))
            ->revalidate($companyId, $userId, $this->clock->now());
        (new PreventiveNotificationRevalidator($this->db))
            ->revalidate($companyId, $userId, $this->clock->now());

        $count = $this->db->table('notificaciones')
            ->where('empresa_id', $companyId)
            ->where('usuario_id', $userId)
            ->where('estado', 'PENDIENTE')
            ->countAllResults();
        if ($count <= 0) {
            $skipReason = 'Sin notificaciones pendientes para incluir en el resumen diario.';
            return null;
        }

        $now = $this->clock->now();
        $digest = $this->buildUserDailyDigest($companyId, $userId, $now, $events, (int) ($row['id'] ?? 0));
        if ($digest->isEmpty()) {
            $skipReason = 'Sin notificaciones pendientes para incluir en el resumen diario.';
            return null;
        }
        if (! $digest->shouldSend()) {
            $skipReason = 'El resumen diario no tiene temas urgentes ni nuevos para enviar.';
            return null;
        }

        $settings = $this->settings->get();
        $pilotEnabled = (bool) ($settings['whatsapp_pilot_enabled'] ?? true);
        $realPhone = $this->gateway->normalizePhone((string) ($user['telefono'] ?? ''));
        $name = trim((string) ($user['nombre'] ?? ''));
        $companyName = trim((string) ($user['nombre_fantasia'] ?? ''));
        if ($companyName === '') {
            $companyName = trim((string) ($user['razon_social'] ?? 'Empresa'));
        }
        $message = $this->digestMessage($companyName, $name, $digest, $pilotEnabled, $realPhone !== null, $now);

        $this->db->table('notificacion_whatsapp_entregas')
            ->where('id', (int) ($row['id'] ?? 0))
            ->update([
                'mensaje' => $message,
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ]);
        $row['mensaje'] = $message;

        return $row;
    }

    /**
     * Camino único de armado compartido por la vista previa y el envío.
     *
     * @param list<NotifiableEvent> $events
     */
    private function buildUserDailyDigest(
        int $companyId,
        int $userId,
        \DateTimeImmutable $now,
        array $events,
        ?int $excludeDeliveryId = null,
    ): DailyDigest {
        $regularizedIds = [
            ...(new WeeklyReadingNotificationRevalidator($this->db))->notificationIdsToRegularize($companyId, $userId, $now),
            ...(new PreventiveNotificationRevalidator($this->db))->notificationIdsToRegularize($companyId, $userId, $now),
        ];
        $regularized = array_fill_keys($regularizedIds, true);

        $rows = $this->db->table('notificaciones')
            ->select('id, tipo_evento, clave_evento, entidad_tipo, entidad_id, created_at')
            ->where('empresa_id', $companyId)
            ->where('usuario_id', $userId)
            ->where('estado', 'PENDIENTE')
            ->get()
            ->getResultArray();

        $pending = [];
        foreach ($rows as $notification) {
            if (isset($regularized[(int) ($notification['id'] ?? 0)])) {
                continue;
            }
            $type = trim((string) ($notification['tipo_evento'] ?? ''));
            $logicalKey = trim((string) ($notification['clave_evento'] ?? ''));
            if ($type === '' || $logicalKey === '') {
                continue;
            }
            $entityType = isset($notification['entidad_tipo']) ? trim((string) $notification['entidad_tipo']) : null;
            $entityId = isset($notification['entidad_id']) ? trim((string) $notification['entidad_id']) : null;
            $subject = null;
            if ($type === 'equipo.lectura_semanal_incumplida') {
                $subject = $entityId === null ? null : $this->activeEquipmentCode($companyId, $entityId);
                if ($subject === null) {
                    continue;
                }
            }
            $pending[] = new PendingDigestNotification(
                $companyId,
                $type,
                $logicalKey,
                $this->dateTimeOrNull($notification['created_at'] ?? null),
                $entityType,
                $entityId,
                $subject,
            );
        }

        $lastDigestAt = $this->lastUserDigestAt($companyId, $userId, $excludeDeliveryId);
        return (new UserDailyDigestAssembler())->assemble($events, $pending, $now, $lastDigestAt);
    }

    private function lastUserDigestAt(int $companyId, int $userId, ?int $excludeDeliveryId = null): ?\DateTimeImmutable
    {
        $builder = $this->db->table('notificacion_whatsapp_entregas')
            ->select('created_at')
            ->where('empresa_id', $companyId)
            ->where('usuario_id', $userId)
            ->where('tipo_evento', 'usuario.resumen_diario')
            ->whereIn('estado', ['ACEPTADA', 'PENDIENTE_CONFIRMACION']);
        if ($excludeDeliveryId !== null && $excludeDeliveryId > 0) {
            $builder->where('id !=', $excludeDeliveryId);
        }
        $row = $builder
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();
        if ($row === null) {
            return null;
        }
        return $this->dateTimeOrNull($row['created_at'] ?? null);
    }

    private function activeEquipmentCode(int $companyId, string $entityId): ?string
    {
        $equipmentId = filter_var($entityId, FILTER_VALIDATE_INT);
        if ($equipmentId === false || $equipmentId <= 0) {
            return null;
        }
        $equipment = $this->db->table('equipos')
            ->select('codigo')
            ->where('id', $equipmentId)
            ->where('empresa_id', $companyId)
            ->where('estado', 'ACTIVO')
            ->where('deleted_at', null)
            ->get()
            ->getRowArray();
        if ($equipment === null) {
            return null;
        }
        $code = trim((string) ($equipment['codigo'] ?? ''));
        return $code === '' ? 'Equipo #' . $equipmentId : $code;
    }

    private function dateTimeOrNull(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable((string) $value);
        } catch (Throwable) {
            return null;
        }
    }

    private function digestMessage(
        string $companyName,
        string $name,
        DailyDigest $digest,
        bool $pilotEnabled,
        bool $realPhoneValid,
        \DateTimeImmutable $now,
    ): string {
        return (new UserDailyDigestMessageBuilder())->build(
            $companyName,
            $name,
            $digest,
            $pilotEnabled,
            $realPhoneValid,
            base_url('notificaciones'),
            $now,
        );
    }

    private function normalizeLocale(string $locale): string
    {
        return strtoupper(trim($locale)) === 'PT' ? 'PT' : 'ES';
    }
}
