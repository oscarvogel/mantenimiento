<?php

declare(strict_types=1);

use App\Application\Notifications\PendingDigestNotification;
use App\Application\Notifications\UserDailyDigestAssembler;
use App\Domain\Notifications\NotifiableEvent;
use App\Domain\Notifications\NotificationBrief;
use App\Domain\Notifications\NotificationSeverity;
use PHPUnit\Framework\TestCase;

final class UserDailyDigestAssemblerTest extends TestCase
{
    private const NOW = '2026-12-24 08:00:00';

    public function testOnlyPendingNotificationOfSameCompanyWithMatchingEventEnters(): void
    {
        $event = $this->event(1, 'equipo.vencimiento_proximo', 'equipo_vencimiento_proximo:vencimiento:1:fecha:20270101', 'equipo', '1', 'AAA111', 'VTV', 'faltan 8 días', -8);
        $otherCompanyEvent = $this->event(2, 'equipo.vencimiento_proximo', 'equipo_vencimiento_proximo:vencimiento:9:fecha:20270101', 'equipo', '9', 'ZZZ999', 'VTV', 'faltan 8 días', -8);
        $events = [
            $event,
            $otherCompanyEvent,
            $this->event(1, 'equipo.vencimiento_proximo', 'equipo_vencimiento_proximo:vencimiento:2:fecha:20270101', 'equipo', '2', 'BBB222', 'VTV', 'faltan 8 días', -8),
        ];
        $pending = [
            new PendingDigestNotification(1, 'equipo.vencimiento_proximo', $event->logicalKey(), new DateTimeImmutable('2026-12-24 07:00:00'), 'equipo', '1'),
            // Notificación de otra empresa con la misma clave y del mismo usuario no debe cruzar.
            new PendingDigestNotification(2, 'equipo.vencimiento_proximo', $event->logicalKey(), new DateTimeImmutable('2026-12-24 07:00:00'), 'equipo', '1'),
        ];

        $digest = $this->assemble($events, $pending, null);

        self::assertSame(['AAA111'], $this->subjects($digest));
        self::assertSame(1, $digest->topicCount());
    }

    public function testTelemetryAndAiDiscrepancyAreNeverDetailedAndDoNotSend(): void
    {
        $pending = [
            new PendingDigestNotification(1, 'telemetria.sensor_sin_datos', 'telemetria:sensor:1', new DateTimeImmutable('2026-12-24 07:00:00'), 'sensor', '1'),
            new PendingDigestNotification(1, 'ia.discrepancia', 'ia:discrepancia:2', new DateTimeImmutable('2026-12-24 07:00:00'), 'equipo', '2'),
            new PendingDigestNotification(1, 'evento.desconocido', 'raro:3', new DateTimeImmutable('2026-12-24 07:00:00'), 'equipo', '3'),
        ];

        $digest = $this->assemble([], $pending, null);

        self::assertTrue($digest->isEmpty());
        self::assertFalse($digest->shouldSend());
    }

    public function testOldNonUrgentItemsAreSkippedButNewOrRedOnesSend(): void
    {
        $preventive = $this->event(1, 'preventivo.proximo', 'preventivo.proximo:plan:1:ciclo:1000:-:-', 'plan_mantenimiento', '1', 'AAA111', 'Servicio Motor', 'faltan 800 km', -800);
        $lastDigest = new DateTimeImmutable('2026-12-24 08:00:00');

        $old = $this->assemble(
            [$preventive],
            [new PendingDigestNotification(1, $preventive->type(), $preventive->logicalKey(), new DateTimeImmutable('2026-12-24 07:00:00'), 'plan_mantenimiento', '1')],
            $lastDigest,
        );
        self::assertFalse($old->isEmpty());
        self::assertFalse($old->shouldSend(), 'Un aviso naranja ya enviado no vuelve a disparar el resumen.');

        $new = $this->assemble(
            [$preventive],
            [new PendingDigestNotification(1, $preventive->type(), $preventive->logicalKey(), new DateTimeImmutable('2026-12-24 09:00:00'), 'plan_mantenimiento', '1')],
            $lastDigest,
        );
        self::assertTrue($new->shouldSend(), 'Un aviso nuevo dispara el resumen aunque no sea urgente.');

        $red = $this->event(1, 'equipo.vencimiento_vencido', 'equipo_vencimiento_vencido:vencimiento:2:fecha:20261201', 'equipo', '2', 'BBB222', 'VTV', 'hace 23 días', 23);
        $urgentOld = $this->assemble(
            [$red],
            [new PendingDigestNotification(1, $red->type(), $red->logicalKey(), new DateTimeImmutable('2026-12-23 07:00:00'), 'equipo', '2')],
            $lastDigest,
        );
        self::assertTrue($urgentOld->shouldSend(), 'Un aviso rojo ya enviado sigue disparando el resumen.');
    }

    public function testOrderIsNewThenUrgencyThenSubject(): void
    {
        $make = fn (string $subject, int $urgency, string $id): NotifiableEvent => $this->event(
            1, 'equipo.vencimiento_proximo', 'equipo_vencimiento_proximo:vencimiento:' . $id . ':fecha:20270101',
            'equipo', $id, $subject, 'VTV', 'faltan 5 días', $urgency,
        );
        $events = [
            $make('BBB111', 5, '1'),
            $make('AAA111', 5, '2'),
            $make('CCC111', -10, '3'),
            $make('DDD111', 9, '4'),
        ];
        $lastDigest = new DateTimeImmutable('2026-12-24 08:00:00');
        $pending = [
            new PendingDigestNotification(1, 'equipo.vencimiento_proximo', $events[0]->logicalKey(), new DateTimeImmutable('2026-12-24 07:00:00'), 'equipo', '1'),
            new PendingDigestNotification(1, 'equipo.vencimiento_proximo', $events[1]->logicalKey(), new DateTimeImmutable('2026-12-24 07:00:00'), 'equipo', '2'),
            new PendingDigestNotification(1, 'equipo.vencimiento_proximo', $events[2]->logicalKey(), new DateTimeImmutable('2026-12-24 09:00:00'), 'equipo', '3'),
            new PendingDigestNotification(1, 'equipo.vencimiento_proximo', $events[3]->logicalKey(), new DateTimeImmutable('2026-12-24 07:00:00'), 'equipo', '4'),
        ];

        $digest = $this->assemble($events, $pending, $lastDigest);

        self::assertSame(['CCC111', 'DDD111', 'AAA111', 'BBB111'], $this->subjects($digest));
    }

    public function testEquipmentIsListedOnceBetweenStaleReadingAndWeeklyNotice(): void
    {
        $stale = $this->event(1, 'equipo.sin_lectura', 'equipo_sin_lectura:equipo:5:dim:KM:ultima:sin_lectura', 'equipo', '5', 'NEB021', null, 'Hace 45 días que no registra km', 45);
        $pending = [
            new PendingDigestNotification(1, 'equipo.sin_lectura', $stale->logicalKey(), new DateTimeImmutable('2026-12-24 07:00:00'), 'equipo', '5'),
            new PendingDigestNotification(1, 'equipo.lectura_semanal_incumplida', 'lectura.semanal.incumplida:empresa:1:equipo:5:chofer:9:semana:2026-W51:usuario:8', new DateTimeImmutable('2026-12-24 07:30:00'), 'equipo', '5', 'NEB021'),
            new PendingDigestNotification(1, 'equipo.lectura_semanal_incumplida', 'lectura.semanal.incumplida:empresa:1:equipo:6:chofer:9:semana:2026-W51:usuario:8', new DateTimeImmutable('2026-12-24 07:30:00'), 'equipo', '6', 'GZD587'),
            // Aviso semanal de un equipo dado de baja: el adaptador no pudo resolver el código.
            new PendingDigestNotification(1, 'equipo.lectura_semanal_incumplida', 'lectura.semanal.incumplida:empresa:1:equipo:7:chofer:9:semana:2026-W51:usuario:8', new DateTimeImmutable('2026-12-24 07:30:00'), 'equipo', '7', null),
        ];

        $digest = $this->assemble([$stale], $pending, null);

        self::assertCount(1, $digest->groups());
        $group = $digest->groups()[0];
        self::assertTrue($group->isInline());
        self::assertSame(0, $digest->topicCount());
        $subjects = array_map(static fn ($item) => $item->subject(), $group->items());
        sort($subjects);
        self::assertSame(['GZD587', 'NEB021'], $subjects);
    }

    public function testOverdueHeadersDifferBetweenEquipmentAndEmployees(): void
    {
        $equipment = $this->event(1, 'equipo.vencimiento_vencido', 'equipo_vencimiento_vencido:vencimiento:1:fecha:20261201', 'equipo', '1', 'AAA111', 'VTV / ITV', 'hace 23 días', 23);
        $employee = $this->event(1, 'empleado.vencimiento_vencido', 'empleado_vencimiento_vencido:vencimiento:2:fecha:20261201', 'empleado', '2', 'Juan Perez', 'Licencia de conducir', 'hace 23 días', 23);
        $pending = [
            new PendingDigestNotification(1, $equipment->type(), $equipment->logicalKey(), null, 'equipo', '1'),
            new PendingDigestNotification(1, $employee->type(), $employee->logicalKey(), null, 'empleado', '2'),
        ];

        $digest = $this->assemble([$equipment, $employee], $pending, null);

        $headers = array_map(static fn ($group) => $group->header(), $digest->groups());
        self::assertContains('🔴 *VTV / ITV vencida: sacar turno*', $headers);
        self::assertContains('🔴 *Licencia de conducir: renovar, está vencido*', $headers);
    }

    public function testGroupsAreOrderedAndEmptyOnesAreOmitted(): void
    {
        $types = [
            ['equipo.vencimiento_vencido', 'equipo_vencimiento_vencido:vencimiento:9:fecha:20261201', 'equipo', '9', 'FFF111', 'hace 23 días', 23],
            ['orden.asignada', 'orden_asignada:ot:1:usuario:8', 'orden_trabajo', '1', 'OT-1', 'Equipo AAA', 0],
            ['garantia.proxima', 'garantia.proxima:repuesto:1:estado:proxima:limite_fecha:none:limite_km:1:limite_horas:none', 'orden_repuesto', '1', 'AAA111', 'Batería · km restantes 800', 800],
            ['orden.espera_repuestos', 'orden_espera_repuestos:ot:2:estado:EN_ESPERA_REPUESTOS', 'orden_trabajo', '2', 'OT-2', 'Equipo BBB', 0],
            ['preventivo.proximo', 'preventivo.proximo:plan:1:ciclo:1:-:-', 'plan_mantenimiento', '1', 'CCC111', 'Servicio Motor', -800],
            ['equipo.vencimiento_proximo', 'equipo_vencimiento_proximo:vencimiento:1:fecha:20270101', 'equipo', '1', 'DDD111', 'VTV', -5],
            ['orden.demorada', 'orden_demorada:ot:3:referencia:20261220', 'orden_trabajo', '3', 'OT-3', 'Equipo CCC', 100],
            ['preventivo.vencido', 'preventivo.vencido:plan:2:ciclo:1:-:-', 'plan_mantenimiento', '2', 'EEE111', 'Servicio Motor', 800],
        ];
        $events = [];
        $pending = [];
        foreach ($types as $row) {
            [$type, $key, $entityType, $entityId, $subject, $detail, $urgency] = $row;
            $category = in_array($type, ['equipo.vencimiento_proximo', 'equipo.vencimiento_vencido'], true)
                ? 'VTV'
                : ($type === 'garantia.proxima' || str_starts_with($type, 'orden.') ? null : 'Servicio Motor');
            $severity = $type === 'garantia.proxima' ? NotificationSeverity::WARNING : NotificationSeverity::CRITICAL;
            $event = $this->event(1, $type, $key, $entityType, $entityId, $subject, $category, $detail, $urgency, $severity);
            $events[] = $event;
            $pending[] = new PendingDigestNotification(1, $type, $key, null, $entityType, $entityId);
        }

        $digest = $this->assemble($events, $pending, null);

        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], array_map(static fn ($group) => $group->order(), $digest->groups()));
    }

    public function testRepeatedWorkOrderAppearsOnceInHighestPriorityGroupAndKeepsNewMark(): void
    {
        $lastDigest = new DateTimeImmutable('2026-12-24 08:00:00');
        $delayed = $this->event(1, 'orden.demorada', 'orden_demorada:ot:42:referencia:20261220', 'orden_trabajo', '42', 'OT-42-A', null, 'Equipo AAA · estado en proceso', 100);
        $waiting = $this->event(1, 'orden.espera_repuestos', 'orden_espera_repuestos:ot:42:estado:EN_ESPERA_REPUESTOS', 'orden_trabajo', '42', 'OT-42-A', null, 'Equipo AAA · Filtro', 0);
        $assigned = $this->event(1, 'orden.asignada', 'orden_asignada:ot:42:usuario:8', 'orden_trabajo', '42', 'OT-42-A', null, 'Equipo AAA', 0);
        $otherCompany = $this->event(2, 'orden.asignada', 'orden_asignada:ot:42:usuario:8', 'orden_trabajo', '42', 'OT-42-B', null, 'Equipo BBB', 0);
        $events = [$delayed, $waiting, $assigned, $otherCompany];
        $pending = [
            new PendingDigestNotification(1, $delayed->type(), $delayed->logicalKey(), new DateTimeImmutable('2026-12-24 07:00:00'), 'orden_trabajo', '42'),
            new PendingDigestNotification(1, $waiting->type(), $waiting->logicalKey(), new DateTimeImmutable('2026-12-24 07:00:00'), 'orden_trabajo', '42'),
            new PendingDigestNotification(1, $assigned->type(), $assigned->logicalKey(), new DateTimeImmutable('2026-12-24 09:00:00'), 'orden_trabajo', '42'),
            new PendingDigestNotification(2, $otherCompany->type(), $otherCompany->logicalKey(), new DateTimeImmutable('2026-12-24 07:00:00'), 'orden_trabajo', '42'),
        ];

        $digest = $this->assemble($events, $pending, $lastDigest);

        $orders = [];
        foreach ($digest->groups() as $group) {
            foreach ($group->items() as $item) {
                $orders[] = [$group->order(), $item->subject(), $item->isNew(), $item->detail()];
            }
        }
        self::assertSame([
            [3, 'OT-42-A', true, 'Equipo AAA · estado en proceso'],
            [8, 'OT-42-B', false, 'Equipo BBB'],
        ], $orders);
        self::assertSame(2, $digest->topicCount());
    }

    public function testEquipmentOverdueHeadersUseTurnoOnlyForVtvItvAndDoNotMixKinds(): void
    {
        $vtv = $this->event(1, 'equipo.vencimiento_vencido', 'equipo_vencimiento_vencido:vencimiento:1:fecha:20261201', 'equipo', '1', 'AAA111', 'VTV', 'hace 23 días', 23);
        $fire = $this->event(1, 'equipo.vencimiento_vencido', 'equipo_vencimiento_vencido:vencimiento:2:fecha:20261201', 'equipo', '2', 'BBB222', 'Matafuego', 'hace 23 días', 23);
        $policyEquipment = $this->event(1, 'equipo.vencimiento_vencido', 'equipo_vencimiento_vencido:vencimiento:3:fecha:20261201', 'equipo', '3', 'CCC333', 'Póliza', 'hace 23 días', 23);
        $policyEmployee = $this->event(1, 'empleado.vencimiento_vencido', 'empleado_vencimiento_vencido:vencimiento:4:fecha:20261201', 'empleado', '4', 'Juan Perez', 'Póliza', 'hace 23 días', 23);
        $pending = [
            new PendingDigestNotification(1, $vtv->type(), $vtv->logicalKey(), null, 'equipo', '1'),
            new PendingDigestNotification(1, $fire->type(), $fire->logicalKey(), null, 'equipo', '2'),
            new PendingDigestNotification(1, $policyEquipment->type(), $policyEquipment->logicalKey(), null, 'equipo', '3'),
            new PendingDigestNotification(1, $policyEmployee->type(), $policyEmployee->logicalKey(), null, 'empleado', '4'),
        ];

        $digest = $this->assemble([$vtv, $fire, $policyEquipment, $policyEmployee], $pending, null);

        $headers = array_map(static fn ($group) => $group->header(), $digest->groups());
        self::assertContains('🔴 *VTV vencida: sacar turno*', $headers);
        self::assertContains('🔴 *Matafuego: renovar, está vencido*', $headers);
        self::assertNotContains('🔴 *Matafuego vencida: sacar turno*', $headers);
        self::assertNotContains('🔴 *Póliza vencida: sacar turno*', $headers);

        $policyGroups = array_values(array_filter(
            $digest->groups(),
            static fn ($group) => $group->header() === '🔴 *Póliza: renovar, está vencido*',
        ));
        self::assertCount(2, $policyGroups);
        $policySubjects = [];
        foreach ($policyGroups as $group) {
            foreach ($group->items() as $item) {
                $policySubjects[] = $item->subject();
            }
        }
        sort($policySubjects);
        self::assertSame(['CCC333', 'Juan Perez'], $policySubjects);
    }

    public function testExpiredWarrantyIsNotIncludedInDailyDigest(): void
    {
        $expired = $this->event(1, 'garantia.proxima', 'garantia.proxima:repuesto:1:estado:vencida:limite_fecha:20261220:limite_km:none:limite_horas:none', 'orden_repuesto', '1', 'AAA111', null, 'Batería · fecha 20/12/2026', 4, NotificationSeverity::CRITICAL);
        $expiring = $this->event(1, 'garantia.proxima', 'garantia.proxima:repuesto:2:estado:proxima:limite_fecha:20270110:limite_km:none:limite_horas:none', 'orden_repuesto', '2', 'BBB222', null, 'Batería · fecha 10/01/2027', -17, NotificationSeverity::WARNING);
        $pending = [
            new PendingDigestNotification(1, 'garantia.proxima', $expired->logicalKey(), null, 'orden_repuesto', '1'),
            new PendingDigestNotification(1, 'garantia.proxima', $expiring->logicalKey(), null, 'orden_repuesto', '2'),
        ];

        $digest = $this->assemble([$expired, $expiring], $pending, null);

        self::assertCount(1, $digest->groups());
        self::assertSame(7, $digest->groups()[0]->order());
        self::assertSame(['BBB222'], array_map(static fn ($item) => $item->subject(), $digest->groups()[0]->items()));

        $onlyExpired = $this->assemble(
            [$expired],
            [new PendingDigestNotification(1, 'garantia.proxima', $expired->logicalKey(), null, 'orden_repuesto', '1')],
            null,
        );
        self::assertTrue($onlyExpired->isEmpty());
        self::assertFalse($onlyExpired->shouldSend());
    }

    private function assemble(array $events, array $pending, ?DateTimeImmutable $lastDigestAt): \App\Application\Notifications\DailyDigest
    {
        return (new UserDailyDigestAssembler())->assemble($events, $pending, new DateTimeImmutable(self::NOW), $lastDigestAt);
    }

    /** @return list<string> */
    private function subjects(\App\Application\Notifications\DailyDigest $digest): array
    {
        $subjects = [];
        foreach ($digest->groups() as $group) {
            foreach ($group->items() as $item) {
                $subjects[] = $item->subject();
            }
        }
        return $subjects;
    }

    private function event(
        int $companyId,
        string $type,
        string $logicalKey,
        string $entityType,
        string $entityId,
        string $subject,
        ?string $category,
        string $detail,
        int $urgency,
        ?NotificationSeverity $severity = null,
    ): NotifiableEvent {
        return new NotifiableEvent(
            $companyId,
            1,
            $type,
            $severity ?? NotificationSeverity::CRITICAL,
            'Título ' . $subject,
            'Resumen ' . $subject,
            $entityType,
            $entityId,
            $logicalKey,
            '/mantenimiento/notificaciones',
            new DateTimeImmutable('2026-12-24 07:00:00'),
            null,
            new NotificationBrief($subject, $category, $detail, $urgency),
        );
    }
}
