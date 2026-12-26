<?php

declare(strict_types=1);

use App\Application\Notifications\Port\GlobalNotificationSettingsStore;
use App\Application\Notifications\Port\NotificationClock;
use App\Application\Notifications\Port\OperationalNotificationEventSource;
use App\Application\Notifications\Port\WhatsAppNotificationGateway;
use App\Infrastructure\Notifications\CodeIgniterWhatsAppNotificationDeliveryQueue;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class WhatsAppUserDailyDigestPreviewTest extends TestCase
{
    private BaseConnection $db;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La vista previa de digest requiere sqlite3.');
        }

        $this->db = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);
        $this->createSchema();
        $this->seedCompanyAndUser(1, 8, 'Carlos Gomez', 'TSA');
        $this->db->table('tipos_equipo')->insert(['id' => 1, 'controla_km' => 1, 'controla_horas' => 0]);
        $this->db->table('tipos_servicio')->insert(['id' => 1, 'nombre' => 'Servicio Motor']);
        $this->db->table('tipos_vencimiento')->insert([
            'id' => 1, 'empresa_id' => 1, 'nombre' => 'VTV / ITV', 'dias_aviso_previo' => 30, 'deleted_at' => null,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
        parent::tearDown();
    }

    public function testPreviewUsesCurrentPlanStateAndDoesNotRegularizeStoredNotices(): void
    {
        $this->insertEquipment(501, 'RHB2H00', 491115);
        $this->insertPlan(501, 501, 526115, 491115);
        $this->insertEquipment(502, 'AB499OK', 216000);
        $this->insertPlan(502, 502, 215000, 180000);
        $this->insertNotification(601, [
            'tipo_evento' => 'preventivo.proximo',
            'clave_evento' => 'preventivo.proximo:plan:501:ciclo:526115:-:-',
            'entidad_tipo' => 'plan_mantenimiento',
            'entidad_id' => '501',
            'titulo' => 'Aviso viejo de RHB2H00',
            'resumen' => 'Aviso viejo de RHB2H00',
        ]);
        $this->insertNotification(602, [
            'tipo_evento' => 'preventivo.vencido',
            'clave_evento' => 'preventivo.vencido:plan:502:ciclo:215000:-:-',
            'entidad_tipo' => 'plan_mantenimiento',
            'entidad_id' => '502',
            'titulo' => 'Mantenimiento vencido: AB499OK',
            'resumen' => 'Servicio Motor · 1 día vencido',
        ]);

        $previews = $this->queue()->previewUserDailyDigests(1);

        self::assertCount(1, $previews);
        self::assertSame(1, $previews[0]['itemCount']);
        self::assertStringContainsString('🔴 *Service vencido: Servicio Motor*', $previews[0]['message']);
        self::assertStringContainsString('• AB499OK: pasado por 1.000 km', $previews[0]['message']);
        self::assertStringNotContainsString('RHB2H00', $previews[0]['message']);
        self::assertSame('PENDIENTE', $this->notificationState(601));
        self::assertSame('PENDIENTE', $this->notificationState(602));
    }

    public function testExpiredNoticeUsesCurrentDaysInsteadOfStoredSummary(): void
    {
        $this->insertEquipment(1, 'IUU5G88', 0);
        $this->insertExpiration(1, 1, 1, '2026-12-04');
        $this->insertNotification(1, [
            'tipo_evento' => 'equipo.vencimiento_vencido',
            'clave_evento' => 'equipo.vencimiento_vencido:vencimiento:1:fecha:20261204',
            'entidad_tipo' => 'equipo',
            'entidad_id' => '1',
            'titulo' => 'Vencimiento vencido: IUU5G88',
            'resumen' => 'VTV / ITV · 1 día vencido',
            'created_at' => '2026-12-04 07:00:00',
        ]);

        $previews = $this->queue()->previewUserDailyDigests(1);

        self::assertCount(1, $previews);
        self::assertStringContainsString('🔴 *VTV / ITV vencida: sacar turno*', $previews[0]['message']);
        self::assertStringContainsString('• IUU5G88: hace 20 días', $previews[0]['message']);
        self::assertStringNotContainsString('1 día vencido', $previews[0]['message']);
    }

    public function testPreviewAndSendProduceTheSameTextAndPreviewDoesNotModifyRows(): void
    {
        $this->insertEquipment(1, 'IUU5G88', 0);
        $this->insertExpiration(1, 1, 1, '2026-12-03');
        $this->insertNotification(1, [
            'tipo_evento' => 'equipo.vencimiento_vencido',
            'clave_evento' => 'equipo.vencimiento_vencido:vencimiento:1:fecha:20261203',
            'entidad_tipo' => 'equipo',
            'entidad_id' => '1',
            'titulo' => 'Vencimiento vencido: IUU5G88',
            'resumen' => 'VTV / ITV · 1 día vencido',
            'created_at' => '2026-12-24 07:00:00',
        ]);

        $before = $this->db->table('notificaciones')->orderBy('id')->get()->getResultArray();
        $queue = $this->queue();
        $previews = $queue->previewUserDailyDigests(1);
        $afterPreview = $this->db->table('notificaciones')->orderBy('id')->get()->getResultArray();
        self::assertSame($before, $afterPreview, 'La vista previa no debe modificar filas.');
        self::assertCount(1, $previews);
        $previewMessage = $previews[0]['message'];
        self::assertStringContainsString('• IUU5G88: hace 21 días', $previewMessage);

        $this->insertDelivery(1, [
            'usuario_id' => 8,
            'tipo_evento' => 'usuario.resumen_diario',
            'clave_entrega' => 'resumen_usuario_diario:empresa:1:usuario:8:fecha:20261224',
            'proximo_intento' => '2026-12-24 08:00:00',
        ]);
        $batch = $queue->due(10);

        self::assertCount(1, $batch);
        self::assertSame($previewMessage, $batch[0]['mensaje']);
        self::assertSame($previewMessage, $this->delivery(1)['mensaje']);
    }

    public function testResolvedExpirationRecentReadingAndHealthyPlanDoNotAppearEvenIfPending(): void
    {
        $this->insertEquipment(1, 'REN001', 0);
        $this->insertExpiration(1, 1, 1, '2027-06-30');
        $this->insertNotification(1, [
            'tipo_evento' => 'equipo.vencimiento_vencido',
            'clave_evento' => 'equipo.vencimiento_vencido:vencimiento:1:fecha:20261101',
            'entidad_tipo' => 'equipo',
            'entidad_id' => '1',
        ]);

        $this->insertEquipment(2, 'KMOK01', 1000);
        $this->db->table('lecturas_equipo')->insert([
            'id' => 1, 'empresa_id' => 1, 'equipo_id' => 2, 'fecha_lectura' => '2026-12-24 07:00:00',
            'kilometraje' => 1000, 'horometro' => null, 'anulada' => 0,
        ]);
        $this->insertNotification(2, [
            'tipo_evento' => 'equipo.sin_lectura',
            'clave_evento' => 'equipo_sin_lectura:equipo:2:dim:KM:ultima:20261201080000',
            'entidad_tipo' => 'equipo',
            'entidad_id' => '2',
        ]);

        $this->insertEquipment(3, 'PLANOK', 1000);
        $this->insertPlan(3, 3, 100000, 65000);
        $this->insertNotification(3, [
            'tipo_evento' => 'preventivo.proximo',
            'clave_evento' => 'preventivo.proximo:plan:3:ciclo:100000:-:-',
            'entidad_tipo' => 'plan_mantenimiento',
            'entidad_id' => '3',
        ]);

        // Equipo con evento vigente pero sin notificación PENDIENTE del usuario.
        $this->insertEquipment(4, 'SINL01', 0);

        $previews = $this->queue()->previewUserDailyDigests(1);

        self::assertSame([], $previews);
        self::assertSame('PENDIENTE', $this->notificationState(1));
        self::assertSame('PENDIENTE', $this->notificationState(2));
        self::assertSame('PENDIENTE', $this->notificationState(3));
    }

    public function testReadNotificationsFromOtherUserOrCompanyAreExcluded(): void
    {
        $this->seedCompanyAndUser(2, 9, 'Ana', 'OTRA');
        $this->db->table('tipos_vencimiento')->insert([
            'id' => 2, 'empresa_id' => 2, 'nombre' => 'Seguro', 'dias_aviso_previo' => 30, 'deleted_at' => null,
        ]);
        $this->db->table('usuarios')->insert([
            'id' => 10, 'empresa_id' => 1, 'nombre' => 'Beto', 'telefono' => '+5491100000001',
            'activo' => 1, 'deleted_at' => null,
        ]);
        $this->db->table('usuario_roles')->insert(['usuario_id' => 10, 'rol_id' => 1]);

        // Aviso válido del usuario 8.
        $this->insertEquipment(1, 'EQ0001', 0);
        $this->insertExpiration(1, 1, 1, '2026-12-03');
        $this->insertNotification(1, [
            'tipo_evento' => 'equipo.vencimiento_vencido',
            'clave_evento' => 'equipo.vencimiento_vencido:vencimiento:1:fecha:20261203',
            'entidad_tipo' => 'equipo', 'entidad_id' => '1',
        ]);
        // Aviso marcado como LEÍDO del usuario 8.
        $this->insertEquipment(2, 'EQ0002', 0);
        $this->insertExpiration(2, 1, 2, '2026-12-03');
        $this->insertNotification(2, [
            'tipo_evento' => 'equipo.vencimiento_vencido',
            'clave_evento' => 'equipo.vencimiento_vencido:vencimiento:2:fecha:20261203',
            'entidad_tipo' => 'equipo', 'entidad_id' => '2', 'estado' => 'LEIDA', 'leida_en' => '2026-12-24 07:30:00',
        ]);
        // Aviso PENDIENTE de otro usuario de la misma empresa.
        $this->insertEquipment(3, 'EQ0003', 0);
        $this->insertExpiration(3, 1, 3, '2026-12-03');
        $this->insertNotification(3, [
            'usuario_id' => 10,
            'tipo_evento' => 'equipo.vencimiento_vencido',
            'clave_evento' => 'equipo.vencimiento_vencido:vencimiento:3:fecha:20261203',
            'entidad_tipo' => 'equipo', 'entidad_id' => '3',
        ]);
        // Aviso de otra empresa.
        $this->insertEquipment(4, 'EQ0004', 0, null, 2, 1);
        $this->insertExpiration(4, 2, 4, '2026-12-03', 2);
        $this->insertNotification(4, [
            'empresa_id' => 2, 'usuario_id' => 9,
            'tipo_evento' => 'equipo.vencimiento_vencido',
            'clave_evento' => 'equipo.vencimiento_vencido:vencimiento:4:fecha:20261203',
            'entidad_tipo' => 'equipo', 'entidad_id' => '4',
        ]);

        $previews = $this->indexByUser($this->queue()->previewUserDailyDigests(1));

        self::assertArrayHasKey(8, $previews);
        self::assertArrayHasKey(10, $previews);
        self::assertStringContainsString('EQ0001', $previews[8]['message']);
        self::assertStringNotContainsString('EQ0002', $previews[8]['message']);
        self::assertStringNotContainsString('EQ0003', $previews[8]['message']);
        self::assertStringNotContainsString('EQ0004', $previews[8]['message']);
        self::assertStringContainsString('EQ0003', $previews[10]['message']);
        self::assertStringNotContainsString('EQ0001', $previews[10]['message']);

        $otherCompany = $this->queue()->previewUserDailyDigests(2);
        self::assertCount(1, $otherCompany);
        self::assertStringContainsString('EQ0004', $otherCompany[0]['message']);
        self::assertStringNotContainsString('EQ0001', $otherCompany[0]['message']);
    }

    public function testTelemetryAndAiDiscrepancyOnlyPendingSkipsTheDigest(): void
    {
        $this->insertNotification(1, [
            'tipo_evento' => 'telemetria.sensor_sin_datos',
            'clave_evento' => 'telemetria:sensor:1', 'entidad_tipo' => 'sensor', 'entidad_id' => '1',
        ]);
        $this->insertNotification(2, [
            'tipo_evento' => 'ia.discrepancia',
            'clave_evento' => 'ia:discrepancia:2', 'entidad_tipo' => 'equipo', 'entidad_id' => '2',
        ]);
        $this->insertDelivery(1, [
            'usuario_id' => 8,
            'tipo_evento' => 'usuario.resumen_diario',
            'clave_entrega' => 'resumen_usuario_diario:empresa:1:usuario:8:fecha:20261224',
            'proximo_intento' => '2026-12-24 08:00:00',
        ]);

        $queue = $this->queue();
        self::assertSame([], $queue->previewUserDailyDigests(1));
        self::assertSame([], $queue->due(10));

        $delivery = $this->delivery(1);
        self::assertSame('OMITIDA', $delivery['estado']);
        self::assertStringContainsString('Sin notificaciones pendientes', (string) $delivery['ultimo_error']);
        self::assertSame('PENDIENTE', $this->notificationState(1));
    }

    public function testOldNonUrgentDigestIsSkippedWhileNewOrRedOneIsSent(): void
    {
        $this->insertEquipment(1, 'PROX01', 0);
        $this->insertExpiration(1, 1, 1, '2026-12-29');
        $this->insertNotification(1, [
            'tipo_evento' => 'equipo.vencimiento_proximo',
            'clave_evento' => 'equipo.vencimiento_proximo:vencimiento:1:fecha:20261229',
            'entidad_tipo' => 'equipo', 'entidad_id' => '1',
            'created_at' => '2026-12-24 07:00:00',
        ]);
        $this->insertDelivery(100, [
            'usuario_id' => 8, 'estado' => 'ACEPTADA',
            'tipo_evento' => 'usuario.resumen_diario',
            'clave_entrega' => 'resumen_previo:usuario:8:fecha:20261223',
            'updated_at' => '2026-12-24 08:30:00', 'enviada_en' => '2026-12-24 08:30:00',
        ]);
        $this->insertDelivery(1, [
            'usuario_id' => 8,
            'tipo_evento' => 'usuario.resumen_diario',
            'clave_entrega' => 'resumen_usuario_diario:empresa:1:usuario:8:fecha:20261224',
            'proximo_intento' => '2026-12-24 08:00:00',
        ]);

        self::assertSame([], $this->queue()->previewUserDailyDigests(1));
        self::assertSame([], $this->queue()->due(10));
        $skipped = $this->delivery(1);
        self::assertSame('OMITIDA', $skipped['estado']);
        self::assertStringContainsString('urgentes ni nuevos', (string) $skipped['ultimo_error']);

        // Con un ítem nuevo (creado después del último resumen ACEPTADA) se envía.
        $this->db->table('notificaciones')->where('id', 1)->update(['created_at' => '2026-12-24 08:45:00']);
        $previews = $this->queue()->previewUserDailyDigests(1);
        self::assertCount(1, $previews);
        self::assertStringContainsString('🟠 *VTV / ITV por vencer*', $previews[0]['message']);
        self::assertStringContainsString('• PROX01: faltan 5 días', $previews[0]['message']);

        // Con un ítem rojo ya enviado también se envía.
        $this->db->table('notificaciones')->where('id', 1)->update([
            'tipo_evento' => 'equipo.vencimiento_vencido',
            'clave_evento' => 'equipo.vencimiento_vencido:vencimiento:1:fecha:20261220',
            'created_at' => '2026-12-23 07:00:00',
        ]);
        $this->db->table('vencimientos')->where('id', 1)->update(['fecha_vencimiento' => '2026-12-20']);
        $red = $this->queue()->previewUserDailyDigests(1);
        self::assertCount(1, $red);
        self::assertStringContainsString('🔴 *VTV / ITV vencida: sacar turno*', $red[0]['message']);
        self::assertStringContainsString('• PROX01: hace 4 días', $red[0]['message']);
    }

    public function testLastDigestUsesDeliveryCreatedAtInsteadOfUpdatedAt(): void
    {
        $this->insertEquipment(1, 'PROX01', 0);
        $this->insertExpiration(1, 1, 1, '2026-12-29');
        $this->insertNotification(1, [
            'tipo_evento' => 'equipo.vencimiento_proximo',
            'clave_evento' => 'equipo.vencimiento_proximo:vencimiento:1:fecha:20261229',
            'entidad_tipo' => 'equipo', 'entidad_id' => '1',
            'created_at' => '2026-12-24 09:00:00',
        ]);
        $this->insertDelivery(100, [
            'usuario_id' => 8, 'estado' => 'ACEPTADA',
            'tipo_evento' => 'usuario.resumen_diario',
            'clave_entrega' => 'resumen_previo:usuario:8:fecha:20261223',
            'created_at' => '2026-12-24 00:05:00',
            'updated_at' => '2026-12-24 10:00:00',
            'enviada_en' => null,
        ]);

        $previews = $this->queue()->previewUserDailyDigests(1);

        self::assertCount(1, $previews);
        self::assertStringContainsString('• PROX01: faltan 5 días', $previews[0]['message']);
    }

    public function testStalePendingConfirmationDeliveryStillCountsAsLastDigest(): void
    {
        $this->insertEquipment(1, 'PROX01', 0);
        $this->insertExpiration(1, 1, 1, '2026-12-29');
        $this->insertNotification(1, [
            'tipo_evento' => 'equipo.vencimiento_proximo',
            'clave_evento' => 'equipo.vencimiento_proximo:vencimiento:1:fecha:20261229',
            'entidad_tipo' => 'equipo', 'entidad_id' => '1',
            'created_at' => '2026-12-09 07:00:00',
        ]);

        self::assertCount(1, $this->queue()->previewUserDailyDigests(1));

        // Entrega vieja, ya fuera del plazo de confirmación pero reconocida
        // como último resumen: el aviso anterior a su creación deja de ser nuevo.
        $this->insertDelivery(100, [
            'usuario_id' => 8,
            'estado' => 'PENDIENTE_CONFIRMACION',
            'tipo_evento' => 'usuario.resumen_diario',
            'clave_entrega' => 'resumen_previo:usuario:8:fecha:20261210',
            'gateway_message_id' => 'msg-viejo',
            'created_at' => '2026-12-10 08:00:00',
            'updated_at' => '2026-12-10 08:05:00',
        ]);

        self::assertSame([], $this->queue()->previewUserDailyDigests(1));
    }

    public function testCollectionFailureLeavesDigestPendingAndDoesNotStopTheBatch(): void
    {
        $this->insertDelivery(1, [
            'usuario_id' => 8,
            'tipo_evento' => 'usuario.resumen_diario',
            'clave_entrega' => 'resumen_usuario_diario:empresa:1:usuario:8:fecha:20261224',
            'proximo_intento' => '2026-12-24 08:00:00',
        ]);
        $this->insertDelivery(2, [
            'equipo_id' => null, 'empleado_id' => null, 'usuario_id' => null,
            'tipo_evento' => 'informe.gerencial.diario',
            'clave_entrega' => 'informe:gerencial:20261224',
            'proximo_intento' => '2026-12-24 08:00:00',
        ]);

        $queue = new CodeIgniterWhatsAppNotificationDeliveryQueue(
            new DigestPreviewTestClock(),
            new DigestPreviewTestGateway(),
            new DigestPreviewTestSettings(),
            $this->db,
            null,
            null,
            null,
            null,
            new DigestThrowingEventSource(),
        );
        $batch = $this->runQueue($queue);

        self::assertCount(1, $batch);
        self::assertSame(2, (int) $batch[0]['id']);
        $pending = $this->delivery(1);
        self::assertSame('PENDIENTE', $pending['estado']);
        self::assertNull($pending['ultimo_error']);
    }

    /** @return array<string,mixed> */
    private function runQueue(CodeIgniterWhatsAppNotificationDeliveryQueue $queue): array
    {
        return $queue->due(10);
    }

    private function queue(): CodeIgniterWhatsAppNotificationDeliveryQueue
    {
        return new CodeIgniterWhatsAppNotificationDeliveryQueue(
            new DigestPreviewTestClock(),
            new DigestPreviewTestGateway(),
            new DigestPreviewTestSettings(),
            $this->db,
        );
    }

    /** @return array<int,array<string,mixed>> */
    private function indexByUser(array $previews): array
    {
        $indexed = [];
        foreach ($previews as $preview) {
            $indexed[(int) $preview['userId']] = $preview;
        }
        return $indexed;
    }

    private function seedCompanyAndUser(int $companyId, int $userId, string $name, string $fantasia): void
    {
        $this->db->table('empresas')->insert([
            'id' => $companyId, 'razon_social' => $fantasia . ' SRL', 'nombre_fantasia' => $fantasia,
            'estado' => 1, 'deleted_at' => null, 'notificaciones_whatsapp_habilitadas' => 1,
            'whatsapp_instance_id' => null,
        ]);
        $this->db->table('usuarios')->insert([
            'id' => $userId, 'empresa_id' => $companyId, 'nombre' => $name, 'telefono' => '+549110000' . str_pad((string) $userId, 4, '0', STR_PAD_LEFT),
            'activo' => 1, 'deleted_at' => null,
        ]);
        $this->db->table('usuario_roles')->insert(['usuario_id' => $userId, 'rol_id' => 1]);
        if ($this->db->table('permisos')->where('id', 1)->countAllResults() === 0) {
            $this->db->table('permisos')->insert(['id' => 1, 'clave' => 'notificaciones.ver']);
            $this->db->table('rol_permisos')->insert(['rol_id' => 1, 'permiso_id' => 1]);
        }
    }

    private function insertEquipment(
        int $id,
        string $code,
        int $km,
        ?float $hours = null,
        int $companyId = 1,
        int $branchId = 1,
        string $estado = 'ACTIVO',
        ?string $deletedAt = null,
    ): void {
        $this->db->table('equipos')->insert([
            'id' => $id, 'empresa_id' => $companyId, 'sucursal_id' => $branchId, 'tipo_equipo_id' => 1,
            'codigo' => $code, 'km_actual' => $km, 'horas_actuales' => $hours,
            'estado' => $estado, 'deleted_at' => $deletedAt,
        ]);
    }

    private function insertPlan(int $id, int $equipmentId, int $nextKm, int $baseKm): void
    {
        $this->db->table('planes_mantenimiento')->insert([
            'id' => $id, 'empresa_id' => 1, 'equipo_id' => $equipmentId, 'tipo_servicio_id' => 1,
            'intervalo_km' => $nextKm - $baseKm, 'intervalo_horas' => null, 'intervalo_dias' => null,
            'anticipacion_km' => 2000, 'anticipacion_horas' => null, 'anticipacion_dias' => null,
            'base_km' => $baseKm, 'base_horas' => null, 'base_fecha' => null,
            'proximo_km' => $nextKm, 'proximas_horas' => null, 'proxima_fecha' => null,
            'prioridad' => 'MEDIA', 'activo' => 1, 'deleted_at' => null, 'observaciones' => null,
        ]);
    }

    private function insertExpiration(
        int $id,
        int $companyId,
        int $equipmentId,
        string $date,
        int $typeId = 1,
    ): void {
        $this->db->table('vencimientos')->insert([
            'id' => $id, 'empresa_id' => $companyId, 'sucursal_id' => 1, 'tipo_vencimiento_id' => $typeId,
            'sujeto_tipo' => 'EQUIPO', 'equipo_id' => $equipmentId, 'empleado_id' => null,
            'fecha_vencimiento' => $date, 'activo' => 1, 'deleted_at' => null,
        ]);
    }

    /** @param array<string,mixed> $overrides */
    private function insertNotification(int $id, array $overrides = []): void
    {
        $this->db->table('notificaciones')->insert(array_merge([
            'id' => $id, 'empresa_id' => 1, 'usuario_id' => 8, 'tipo_evento' => 'equipo.vencimiento_vencido',
            'severidad' => 'ADVERTENCIA', 'titulo' => 'Aviso ' . $id, 'resumen' => 'Resumen ' . $id,
            'entidad_tipo' => 'equipo', 'entidad_id' => (string) $id, 'estado' => 'PENDIENTE',
            'clave_evento' => 'test:' . $id, 'leida_en' => null,
            'created_at' => '2026-12-24 07:00:00', 'updated_at' => null,
        ], $overrides));
    }

    /** @param array<string,mixed> $overrides */
    private function insertDelivery(int $id, array $overrides = []): void
    {
        $this->db->table('notificacion_whatsapp_entregas')->insert(array_merge([
            'id' => $id, 'empresa_id' => 1, 'equipo_id' => null, 'empleado_id' => null, 'usuario_id' => 8,
            'tipo_evento' => 'usuario.resumen_diario', 'clave_entrega' => 'entrega:' . $id,
            'external_ref' => 'mantenimiento:entrega:' . $id, 'telefono' => '+5491100000000',
            'instance_id' => 'default', 'mensaje' => '', 'estado' => 'PENDIENTE', 'intentos' => 0,
            'proximo_intento' => '2026-12-24 08:00:00', 'enviada_en' => null, 'ultimo_error' => null,
            'gateway_message_id' => null, 'gateway_status' => null,
            'created_at' => '2026-12-24 07:00:00', 'updated_at' => '2026-12-24 07:00:00',
        ], $overrides));
    }

    private function notificationState(int $id): string
    {
        return (string) $this->db->table('notificaciones')->select('estado')->where('id', $id)->get()->getRowArray()['estado'];
    }

    /** @return array<string,mixed> */
    private function delivery(int $id): array
    {
        $row = $this->db->table('notificacion_whatsapp_entregas')->where('id', $id)->get()->getRowArray();
        self::assertNotNull($row);
        return $row;
    }

    private function createSchema(): void
    {
        $statements = [
            'CREATE TABLE empresas (
                id INTEGER PRIMARY KEY, razon_social TEXT, nombre_fantasia TEXT, estado INTEGER,
                deleted_at TEXT NULL, notificaciones_whatsapp_habilitadas INTEGER, whatsapp_instance_id TEXT NULL
            )',
            'CREATE TABLE usuarios (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, telefono TEXT,
                activo INTEGER, deleted_at TEXT NULL
            )',
            'CREATE TABLE usuario_roles (usuario_id INTEGER, rol_id INTEGER)',
            'CREATE TABLE rol_permisos (rol_id INTEGER, permiso_id INTEGER)',
            'CREATE TABLE permisos (id INTEGER PRIMARY KEY, clave TEXT)',
            'CREATE TABLE tipos_equipo (id INTEGER PRIMARY KEY, controla_km INTEGER, controla_horas INTEGER)',
            'CREATE TABLE equipos (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, tipo_equipo_id INTEGER,
                codigo TEXT, km_actual INTEGER, horas_actuales DECIMAL NULL, estado TEXT, deleted_at TEXT NULL
            )',
            'CREATE TABLE tipos_servicio (id INTEGER PRIMARY KEY, nombre TEXT)',
            'CREATE TABLE planes_mantenimiento (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, equipo_id INTEGER, tipo_servicio_id INTEGER,
                intervalo_km INTEGER NULL, intervalo_horas DECIMAL NULL, intervalo_dias INTEGER NULL,
                anticipacion_km INTEGER NULL, anticipacion_horas DECIMAL NULL, anticipacion_dias INTEGER NULL,
                base_km INTEGER NULL, base_horas DECIMAL NULL, base_fecha TEXT NULL, proximo_km INTEGER NULL,
                proximas_horas DECIMAL NULL, proxima_fecha TEXT NULL, prioridad TEXT, activo INTEGER,
                deleted_at TEXT NULL, observaciones TEXT NULL
            )',
            'CREATE TABLE lecturas_equipo (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, equipo_id INTEGER, anulada INTEGER,
                kilometraje INTEGER NULL, horometro DECIMAL NULL, fecha_lectura TEXT
            )',
            'CREATE TABLE ordenes_trabajo (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, equipo_id INTEGER,
                numero TEXT, estado TEXT, responsable_usuario_id INTEGER NULL, fecha_objetivo TEXT NULL,
                fecha_apertura TEXT NULL, motivo_espera TEXT NULL
            )',
            'CREATE TABLE orden_repuestos (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, orden_id INTEGER, descripcion TEXT,
                garantia_fecha TEXT NULL, garantia_km INTEGER NULL, garantia_horas DECIMAL NULL
            )',
            'CREATE TABLE tipos_vencimiento (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, dias_aviso_previo INTEGER, deleted_at TEXT NULL
            )',
            'CREATE TABLE vencimientos (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER NULL, tipo_vencimiento_id INTEGER,
                sujeto_tipo TEXT, equipo_id INTEGER NULL, empleado_id INTEGER NULL,
                fecha_vencimiento TEXT, activo INTEGER, deleted_at TEXT NULL
            )',
            'CREATE TABLE empleados (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT NULL, apellido TEXT NULL, telefono TEXT NULL
            )',
            'CREATE TABLE notificaciones (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER NULL, usuario_id INTEGER,
                tipo_evento TEXT, severidad TEXT, titulo TEXT, resumen TEXT, entidad_tipo TEXT,
                entidad_id TEXT, url TEXT NULL, clave_evento TEXT, estado TEXT, leida_en TEXT NULL,
                created_at TEXT, updated_at TEXT NULL, motivo_regularizacion TEXT NULL
            )',
            'CREATE TABLE notificacion_whatsapp_entregas (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, equipo_id INTEGER NULL, empleado_id INTEGER NULL,
                usuario_id INTEGER NULL, tipo_evento TEXT, clave_entrega TEXT, external_ref TEXT,
                telefono TEXT NULL, instance_id TEXT NULL, mensaje TEXT, estado TEXT, intentos INTEGER DEFAULT 0,
                proximo_intento TEXT NULL, enviada_en TEXT NULL, ultimo_error TEXT NULL,
                gateway_message_id TEXT NULL, gateway_status TEXT NULL, motivo_cancelacion TEXT NULL,
                provider_message_id TEXT NULL, created_at TEXT, updated_at TEXT NULL
            )',
        ];
        foreach ($statements as $sql) {
            $this->db->query($sql);
        }
    }
}

final class DigestPreviewTestClock implements NotificationClock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-24 08:00:00');
    }
}

final class DigestPreviewTestGateway implements WhatsAppNotificationGateway
{
    public function sendText(string $phone, string $message, string $externalRef, ?string $actorId = null, ?string $actorName = null, ?string $instanceId = null): array { return ['messageId' => 'test', 'status' => 'sent']; }
    public function getMessageStatus(string $messageId, ?string $instanceId = null): array { return ['status' => 'sent', 'providerMessageId' => $messageId, 'error' => null]; }
    public function available(): bool { return true; }
    public function normalizePhone(string $phone): ?string { return preg_match('/^\+?[0-9]{10,15}$/', $phone) === 1 ? $phone : null; }
}

final class DigestPreviewTestSettings implements GlobalNotificationSettingsStore
{
    public function get(): array { return ['whatsapp_pilot_enabled' => false]; }
    public function save(array $settings, int $actorId): void { }
}

final class DigestThrowingEventSource implements OperationalNotificationEventSource
{
    public function collect(): array
    {
        throw new RuntimeException('Falla simulada de recolección');
    }
}
