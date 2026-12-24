<?php

declare(strict_types=1);

namespace App\Infrastructure\Notifications;

use App\Application\Notifications\Port\NotificationClock;
use App\Application\Notifications\Port\OperationalNotificationEventSource;
use App\Domain\Measurement\ReadingAttentionPolicy;
use App\Domain\Notifications\NotifiableEvent;
use App\Domain\Notifications\NotificationBrief;
use App\Domain\Notifications\NotificationSeverity;
use App\Domain\PreventiveMaintenance\CriterioPlan;
use App\Domain\PreventiveMaintenance\EstadoPlan;
use App\Domain\PreventiveMaintenance\EvaluacionPlan;
use App\Domain\PreventiveMaintenance\EvaluadorVencimiento;
use App\Domain\PreventiveMaintenance\PlanMantenimiento;
use App\Domain\PreventiveMaintenance\UsoActual;
use App\Domain\WorkOrders\WorkOrderStatus;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use Throwable;

final class CodeIgniterOperationalNotificationEventSource implements OperationalNotificationEventSource
{
    public function __construct(
        private NotificationClock $clock,
        private int $staleReadingDays = 30,
        private int $delayedOrderDays = 5,
        private int $orderDueSoonDays = 2,
        private ?BaseConnection $db = null,
    ) {
        $this->db ??= Database::connect();
    }

    public function collect(): array
    {
        return [
            ...$this->preventiveEvents(),
            ...$this->expirationEvents(),
            ...$this->staleReadingEvents(),
            ...$this->workOrderEvents(),
            ...$this->warrantyEvents(),
        ];
    }

    /** @return list<NotifiableEvent> */
    private function expirationEvents(): array
    {
        if (! $this->db->tableExists('vencimientos') || ! $this->db->tableExists('tipos_vencimiento')) {
            return [];
        }

        $rows = $this->db->table('vencimientos v')
            ->select('v.id, v.empresa_id, v.sucursal_id, v.sujeto_tipo, v.equipo_id, v.empleado_id, v.fecha_vencimiento, t.nombre tipo_nombre, t.dias_aviso_previo, e.codigo equipo_codigo, emp.nombre empleado_nombre, emp.apellido empleado_apellido')
            ->join('tipos_vencimiento t', 't.id = v.tipo_vencimiento_id AND t.empresa_id = v.empresa_id', 'inner')
            ->join('equipos e', 'e.id = v.equipo_id AND e.empresa_id = v.empresa_id', 'left')
            ->join('empleados emp', 'emp.id = v.empleado_id AND emp.empresa_id = v.empresa_id', 'left')
            ->where('v.activo', 1)
            ->where('v.deleted_at', null)
            ->where('t.deleted_at', null)
            ->get()->getResultArray();

        $now = $this->clock->now();
        $today = new DateTimeImmutable($now->format('Y-m-d'));
        $events = [];

        foreach ($rows as $row) {
            $expiresAt = $this->date($row['fecha_vencimiento']);
            if ($expiresAt === null) {
                continue;
            }

            $expiresDate = new DateTimeImmutable($expiresAt->format('Y-m-d'));
            $warningDays = max(0, (int) ($row['dias_aviso_previo'] ?? 30));
            $overdue = $expiresDate < $today;
            if (! $overdue && $expiresDate > $today->modify('+' . $warningDays . ' days')) {
                continue;
            }

            $isEmployee = (string) $row['sujeto_tipo'] === 'EMPLEADO';
            if ($isEmployee) {
                if ($row['empleado_id'] === null) {
                    continue;
                }
                $subjectId = (int) $row['empleado_id'];
                $subjectName = trim((string) ($row['empleado_nombre'] ?? '') . ' ' . (string) ($row['empleado_apellido'] ?? ''));
                if ($subjectName === '') {
                    $subjectName = 'Empleado #' . $subjectId;
                }
                $entityType = 'empleado';
                $url = $this->path('mantenimiento/empleados') . '?q=' . rawurlencode($subjectName);
                $type = $overdue ? 'empleado.vencimiento_vencido' : 'empleado.vencimiento_proximo';
            } else {
                if ($row['equipo_id'] === null) {
                    continue;
                }
                $subjectId = (int) $row['equipo_id'];
                $subjectName = trim((string) ($row['equipo_codigo'] ?? ''));
                if ($subjectName === '') {
                    $subjectName = 'Equipo #' . $subjectId;
                }
                $entityType = 'equipo';
                $url = $this->path('mantenimiento/equipos/' . $subjectId);
                $type = $overdue ? 'equipo.vencimiento_vencido' : 'equipo.vencimiento_proximo';
            }

            $days = (int) $today->diff($expiresDate)->format('%r%a');
            $summary = (string) $row['tipo_nombre'] . ' · vence el ' . $expiresDate->format('d/m/Y');
            $summary .= $overdue
                ? ' · ' . abs($days) . ' día' . (abs($days) === 1 ? '' : 's') . ' vencido'
                : ' · faltan ' . $days . ' día' . ($days === 1 ? '' : 's');

            $events[] = new NotifiableEvent(
                (int) $row['empresa_id'],
                $row['sucursal_id'] === null ? null : (int) $row['sucursal_id'],
                $type,
                $overdue ? NotificationSeverity::CRITICAL : NotificationSeverity::WARNING,
                ($overdue ? 'Vencimiento vencido: ' : 'Vencimiento próximo: ') . $subjectName,
                $summary,
                $entityType,
                (string) $subjectId,
                "{$type}:vencimiento:{$row['id']}:fecha:{$expiresDate->format('Ymd')}",
                $url,
                $now,
                null,
                new NotificationBrief(
                    $subjectName,
                    trim((string) $row['tipo_nombre']),
                    $this->expirationDetail($days),
                    $overdue ? abs($days) : -$days,
                ),
            );
        }

        return $events;
    }

    /** @return list<NotifiableEvent> */
    private function preventiveEvents(): array
    {
        $rows = $this->db->table('planes_mantenimiento p')
            ->select('p.*, e.sucursal_id, e.codigo equipo_codigo, e.km_actual, e.horas_actuales, ts.nombre servicio_nombre')
            ->join('equipos e', 'e.id = p.equipo_id AND e.empresa_id = p.empresa_id', 'inner')
            ->join('tipos_servicio ts', 'ts.id = p.tipo_servicio_id', 'inner')
            ->where('p.activo', 1)->where('p.deleted_at', null)->where('e.deleted_at', null)->get()->getResultArray();
        $events = [];
        foreach ($rows as $row) {
            // Un solo plan incoherente no puede silenciar el resto del lote (#167).
            // La reconstitucion y la evaluacion van dentro del mismo try a proposito:
            // EvaluadorVencimiento lanza DomainException, PlanMantenimiento
            // InvalidArgumentException y una fecha mal formada lanza una excepcion
            // nativa; sin este wrapping una fila inválida abortaria la corrida
            // entera de notificaciones.
            try {
                $plan = PlanMantenimiento::reconstituir(
                    (int) $row['id'], (int) $row['empresa_id'], (int) $row['equipo_id'], (int) $row['tipo_servicio_id'],
                    $this->integer($row['intervalo_km']), $this->tenths($row['intervalo_horas']), $this->integer($row['intervalo_dias']),
                    $this->integer($row['anticipacion_km']), $this->tenths($row['anticipacion_horas']), $this->integer($row['anticipacion_dias']),
                    $this->integer($row['base_km']), $this->tenths($row['base_horas']), $this->date($row['base_fecha']),
                    $this->integer($row['proximo_km']), $this->tenths($row['proximas_horas']), $this->date($row['proxima_fecha']),
                    (string) $row['prioridad'], true, $row['observaciones'] === null ? null : (string) $row['observaciones'],
                );
                $evaluation = (new EvaluadorVencimiento())->evaluar($plan, new UsoActual($this->integer($row['km_actual']), $this->tenths($row['horas_actuales'])), $this->clock->now());
                if (! in_array($evaluation->estado(), [EstadoPlan::PROXIMO, EstadoPlan::VENCIDO], true)) { continue; }
                $overdue = $evaluation->estado() === EstadoPlan::VENCIDO;
                $now = $this->clock->now();
                $today = new DateTimeImmutable($now->format('Y-m-d'));
                $cycle = implode(':', [$row['proximo_km'] ?? '-', $row['proximas_horas'] ?? '-', $row['proxima_fecha'] ?? '-']);
                $type = $overdue ? 'preventivo.vencido' : 'preventivo.proximo';
                $events[] = new NotifiableEvent(
                    (int) $row['empresa_id'], (int) $row['sucursal_id'], $type,
                    $overdue ? NotificationSeverity::CRITICAL : NotificationSeverity::WARNING,
                    ($overdue ? 'Mantenimiento vencido' : 'Mantenimiento próximo') . ': ' . $row['equipo_codigo'],
                    (string) $row['servicio_nombre'] . ' · criterios: ' . implode(', ', $evaluation->criteriosDisparadores()),
                    'plan_mantenimiento', (string) $row['id'], "{$type}:plan:{$row['id']}:ciclo:{$cycle}",
                    $this->path('mantenimiento/planes') . '?equipo_id=' . (int) $row['equipo_id'], $now,
                    null,
                    new NotificationBrief(
                        $this->equipmentCode(['id' => $row['equipo_id'], 'codigo' => $row['equipo_codigo']]),
                        trim((string) $row['servicio_nombre']),
                        $this->preventiveDetail($evaluation, $plan, $row, $today),
                        $this->preventiveUrgency($evaluation, $plan, $row, $today),
                    ),
                );
            } catch (Throwable $domainError) {
                log_message('warning', 'Se omitió el plan {plan} de la empresa {company} por datos inválidos: {message}', [
                    'plan' => (int) $row['id'],
                    'company' => (int) $row['empresa_id'],
                    'message' => $domainError->getMessage(),
                ]);
            }
        }
        return $events;
    }

    /** @return list<NotifiableEvent> */
    private function staleReadingEvents(): array
    {
        $rows = $this->db->table('equipos e')
            ->select(
                'e.id, e.empresa_id, e.sucursal_id, e.codigo, te.controla_km, te.controla_horas, '
                . 'MAX(CASE WHEN l.kilometraje IS NOT NULL THEN l.fecha_lectura END) ultima_km, '
                . 'MAX(CASE WHEN l.horometro IS NOT NULL THEN l.fecha_lectura END) ultima_horas',
                false,
            )
            ->join('tipos_equipo te', 'te.id = e.tipo_equipo_id', 'inner')
            ->join('lecturas_equipo l', 'l.equipo_id = e.id AND l.empresa_id = e.empresa_id AND l.anulada = 0', 'left')
            ->where('e.estado', 'ACTIVO')->where('e.deleted_at', null)
            ->groupBy(['e.id', 'e.empresa_id', 'e.sucursal_id', 'e.codigo', 'te.controla_km', 'te.controla_horas'])
            ->get()->getResultArray();

        $policy = new ReadingAttentionPolicy();
        $now = $this->clock->now();
        $today = new DateTimeImmutable($now->format('Y-m-d'));
        $events = [];
        foreach ($rows as $row) {
            $tracksKm = (int) ($row['controla_km'] ?? 0) === 1;
            $tracksHours = (int) ($row['controla_horas'] ?? 0) === 1;
            if (! $tracksKm && ! $tracksHours) {
                continue;
            }

            $attention = $policy->evaluate(
                $tracksKm,
                $tracksHours,
                $this->date($row['ultima_km']),
                $this->date($row['ultima_horas']),
                $today,
                $this->staleReadingDays,
            );
            if ($attention === null) {
                continue;
            }

            $cycle = $attention->lastReadingDate?->format('YmdHis') ?? 'sin_lectura';
            $detail = $attention->detail();
            if ($attention->lastReadingDate !== null) {
                $detail .= ' · Última lectura: ' . $attention->lastReadingDate->format('d/m/Y H:i');
            }
            $events[] = new NotifiableEvent(
                (int) $row['empresa_id'], (int) $row['sucursal_id'], 'equipo.sin_lectura', NotificationSeverity::WARNING,
                'Equipo sin lectura reciente: ' . $row['codigo'],
                $detail,
                'equipo', (string) $row['id'],
                "equipo_sin_lectura:equipo:{$row['id']}:dim:{$attention->dimension}:ultima:{$cycle}",
                $this->path('mantenimiento/equipos/' . $row['id']), $now,
                null,
                new NotificationBrief(
                    $this->equipmentCode($row),
                    null,
                    $attention->detail(),
                    (int) ($attention->daysSinceReading ?? 0),
                ),
            );
        }
        return $events;
    }

    /** @return list<NotifiableEvent> */
    private function workOrderEvents(): array
    {
        $rows = $this->db->table('ordenes_trabajo o')->select('o.*, e.codigo equipo_codigo')
            ->join('equipos e', 'e.id = o.equipo_id AND e.empresa_id = o.empresa_id', 'inner')
            ->whereNotIn('o.estado', [WorkOrderStatus::COMPLETED->value, WorkOrderStatus::CANCELLED->value])->get()->getResultArray();

        $now = $this->clock->now();
        $fallbackDelayedBefore = $now->modify('-' . max(1, $this->delayedOrderDays) . ' days');
        $dueSoonUntil = $now->modify('+' . max(1, $this->orderDueSoonDays) . ' days');
        $events = [];

        foreach ($rows as $row) {
            $target = $row['responsable_usuario_id'] === null ? null : [(int) $row['responsable_usuario_id']];
            $orderUrl = $this->path('mantenimiento/ordenes') . '?orden_id=' . (int) $row['id'];
            $orderSubject = trim((string) ($row['numero'] ?? ''));
            if ($orderSubject === '') {
                $orderSubject = 'Orden #' . (int) $row['id'];
            }

            if ($target !== null) {
                $events[] = new NotifiableEvent(
                    (int) $row['empresa_id'], (int) $row['sucursal_id'], 'orden.asignada', NotificationSeverity::INFO,
                    'Orden asignada: ' . $row['numero'], 'Equipo ' . $row['equipo_codigo'], 'orden_trabajo', (string) $row['id'],
                    "orden_asignada:ot:{$row['id']}:usuario:{$row['responsable_usuario_id']}", $orderUrl, $now, $target,
                    new NotificationBrief(
                        $orderSubject,
                        null,
                        'Equipo ' . trim((string) $row['equipo_codigo']),
                        0,
                    ),
                );
            }

            $objective = $this->date($row['fecha_objetivo']);
            if ($objective !== null && $objective >= $now && $objective <= $dueSoonUntil) {
                $events[] = new NotifiableEvent(
                    (int) $row['empresa_id'], (int) $row['sucursal_id'], 'orden.proxima_objetivo', NotificationSeverity::WARNING,
                    'Orden próxima a fecha objetivo: ' . $row['numero'],
                    'Equipo ' . $row['equipo_codigo'] . ' · objetivo ' . $objective->format('d/m/Y H:i'),
                    'orden_trabajo', (string) $row['id'], "orden_proxima_objetivo:ot:{$row['id']}:objetivo:{$objective->format('YmdHi')}",
                    $orderUrl, $now, $target,
                    new NotificationBrief(
                        $orderSubject,
                        null,
                        'Equipo ' . trim((string) $row['equipo_codigo']) . ' · objetivo ' . $objective->format('d/m'),
                        -$this->minutesBetween($now, $objective),
                    ),
                );
            }

            if ((string) $row['estado'] === WorkOrderStatus::WAITING_FOR_PARTS->value) {
                $reason = trim((string) ($row['motivo_espera'] ?? ''));
                $events[] = new NotifiableEvent(
                    (int) $row['empresa_id'], (int) $row['sucursal_id'], 'orden.espera_repuestos', NotificationSeverity::WARNING,
                    'Orden en espera de repuestos: ' . $row['numero'],
                    'Equipo ' . $row['equipo_codigo'] . ($reason === '' ? '' : ' · ' . $reason),
                    'orden_trabajo', (string) $row['id'], "orden_espera_repuestos:ot:{$row['id']}:estado:" . WorkOrderStatus::WAITING_FOR_PARTS->value,
                    $orderUrl, $now, $target,
                    new NotificationBrief(
                        $orderSubject,
                        null,
                        'Equipo ' . trim((string) $row['equipo_codigo']) . ($reason === '' ? '' : ' · ' . $reason),
                        0,
                    ),
                );
            }

            $opening = $this->date($row['fecha_apertura']);
            $isDelayed = $objective !== null ? $objective < $now : ($opening !== null && $opening < $fallbackDelayedBefore);
            $delayReference = $objective ?? $opening;
            if ($isDelayed && $delayReference !== null) {
                $events[] = new NotifiableEvent(
                    (int) $row['empresa_id'], (int) $row['sucursal_id'], 'orden.demorada', NotificationSeverity::CRITICAL,
                    'Orden demorada: ' . $row['numero'], 'Equipo ' . $row['equipo_codigo'] . ' · estado ' . $row['estado'],
                    'orden_trabajo', (string) $row['id'], "orden_demorada:ot:{$row['id']}:referencia:{$delayReference->format('YmdHi')}",
                    $orderUrl, $now, $target,
                    new NotificationBrief(
                        $orderSubject,
                        null,
                        'Equipo ' . trim((string) $row['equipo_codigo']) . ' · estado ' . $this->workOrderStatusLabel((string) $row['estado']),
                        max(0, $this->minutesBetween($delayReference, $now)),
                    ),
                );
            }
        }
        return $events;
    }

    /** @return list<NotifiableEvent> */
    private function warrantyEvents(): array
    {
        if (! $this->db->tableExists('orden_repuestos')) return [];
        $rows = $this->db->table('orden_repuestos r')
            ->select('r.id, r.empresa_id, r.orden_id, r.descripcion, r.garantia_fecha, r.garantia_km, r.garantia_horas, o.sucursal_id, o.equipo_id, e.codigo equipo_codigo, e.km_actual, e.horas_actuales')
            ->join('ordenes_trabajo o', 'o.id = r.orden_id AND o.empresa_id = r.empresa_id', 'inner')
            ->join('equipos e', 'e.id = o.equipo_id AND e.empresa_id = o.empresa_id', 'inner')
            ->where('r.garantia_fecha IS NOT NULL OR r.garantia_km IS NOT NULL OR r.garantia_horas IS NOT NULL', null, false)
            ->get()->getResultArray();
        $now = $this->clock->now();
        $today = new DateTimeImmutable($now->format('Y-m-d'));
        $events = [];
        foreach ($rows as $row) {
            $reasons = [];
            $critical = false;
            $urgencyValues = [];
            $dateToken = 'none';
            if ($row['garantia_fecha'] !== null) {
                $date = new DateTimeImmutable((string) $row['garantia_fecha']);
                $dateToken = $date->format('Ymd');
                $days = (int) $today->diff($date)->format('%r%a');
                if ($days <= 30) {
                    $reasons[] = 'fecha ' . $date->format('d/m/Y');
                    $critical = $critical || $days < 0;
                    $urgencyValues[] = -$days;
                }
            }
            if ($row['garantia_km'] !== null && $row['km_actual'] !== null) {
                $remaining = (int) $row['garantia_km'] - (int) $row['km_actual'];
                if ($remaining <= 1000) {
                    $reasons[] = 'km restantes ' . max(0, $remaining);
                    $critical = $critical || $remaining < 0;
                    $urgencyValues[] = -$remaining;
                }
            }
            if ($row['garantia_horas'] !== null && $row['horas_actuales'] !== null) {
                $remaining = (float) $row['garantia_horas'] - (float) $row['horas_actuales'];
                if ($remaining <= 100) {
                    $reasons[] = 'horas restantes ' . max(0, $remaining);
                    $critical = $critical || $remaining < 0;
                    $urgencyValues[] = (int) round(-$remaining);
                }
            }
            if ($reasons === []) continue;
            $type = 'garantia.proxima';
            // La clave depende del repuesto, del estado y de los límites configurados;
            // nunca de los km/horas restantes, que cambian con cada lectura.
            $logicalKey = 'garantia.proxima:repuesto:' . (int) $row['id']
                . ':estado:' . ($critical ? 'vencida' : 'proxima')
                . ':limite_fecha:' . $dateToken
                . ':limite_km:' . ($row['garantia_km'] !== null ? (string) (int) $row['garantia_km'] : 'none')
                . ':limite_horas:' . $this->warrantyHoursToken($row['garantia_horas']);
            $equipmentCode = $this->equipmentCode(['id' => $row['equipo_id'], 'codigo' => $row['equipo_codigo']]);
            $description = trim((string) $row['descripcion']);
            $events[] = new NotifiableEvent(
                (int) $row['empresa_id'], (int) $row['sucursal_id'], $type,
                $critical ? NotificationSeverity::CRITICAL : NotificationSeverity::WARNING,
                ($critical ? 'Garantía vencida: ' : 'Garantía próxima a vencer: ') . $row['equipo_codigo'],
                (string) $row['descripcion'] . ' · ' . implode(', ', $reasons),
                'orden_repuesto', (string) $row['id'], $logicalKey,
                $this->path('mantenimiento/ordenes?orden_id=' . (int) $row['orden_id']), $now,
                null,
                new NotificationBrief(
                    $equipmentCode,
                    null,
                    ($description === '' ? '' : $description . ' · ') . implode(', ', $reasons),
                    $urgencyValues === [] ? 0 : max($urgencyValues),
                ),
            );
        }
        return $events;
    }

    private function expirationDetail(int $days): string
    {
        if ($days <= -2) {
            return 'hace ' . abs($days) . ' días';
        }
        if ($days === -1) {
            return 'venció ayer';
        }
        if ($days === 0) {
            return 'vence hoy';
        }
        if ($days === 1) {
            return 'vence mañana';
        }
        return 'faltan ' . $days . ' días';
    }

    /** @param array<string,mixed> $row */
    private function preventiveDetail(EvaluacionPlan $evaluation, PlanMantenimiento $plan, array $row, DateTimeImmutable $today): string
    {
        $parts = [];
        foreach ($evaluation->criteriosDisparadores() as $criterio) {
            $text = match ($criterio) {
                CriterioPlan::KILOMETRAJE->value => $this->kilometresDetail($plan->proximoKm(), $this->integer($row['km_actual'] ?? null)),
                CriterioPlan::HOROMETRO->value => $this->hoursDetail($plan->proximasHorasDecimas(), $this->tenths($row['horas_actuales'] ?? null)),
                CriterioPlan::FECHA->value => $this->dateDetail($plan->proximaFecha(), $today),
                default => null,
            };
            if ($text !== null && $text !== '') {
                $parts[] = $text;
            }
        }
        return implode(' / ', $parts);
    }

    /** @param array<string,mixed> $row */
    private function preventiveUrgency(EvaluacionPlan $evaluation, PlanMantenimiento $plan, array $row, DateTimeImmutable $today): int
    {
        $values = [];
        foreach ($evaluation->criteriosDisparadores() as $criterio) {
            if ($criterio === CriterioPlan::KILOMETRAJE->value) {
                $objective = $plan->proximoKm();
                $current = $this->integer($row['km_actual'] ?? null);
                if ($objective !== null && $current !== null) {
                    $values[] = $current - $objective;
                }
            } elseif ($criterio === CriterioPlan::HOROMETRO->value) {
                $objective = $plan->proximasHorasDecimas();
                $current = $this->tenths($row['horas_actuales'] ?? null);
                if ($objective !== null && $current !== null) {
                    $values[] = (int) round(($current - $objective) / 10);
                }
            } elseif ($criterio === CriterioPlan::FECHA->value) {
                $objective = $plan->proximaFecha();
                if ($objective !== null) {
                    $days = (int) $today->diff($objective->setTime(0, 0))->format('%r%a');
                    $values[] = -$days;
                }
            }
        }
        return $values === [] ? 0 : max($values);
    }

    private function kilometresDetail(?int $target, ?int $current): ?string
    {
        if ($target === null || $current === null) {
            return null;
        }
        $remaining = $target - $current;
        if ($remaining < 0) {
            return 'pasado por ' . number_format(abs($remaining), 0, ',', '.') . ' km';
        }
        if ($remaining === 0) {
            return 'llegó al límite de km';
        }
        return 'faltan ' . number_format($remaining, 0, ',', '.') . ' km';
    }

    private function hoursDetail(?int $targetTenths, ?int $currentTenths): ?string
    {
        if ($targetTenths === null || $currentTenths === null) {
            return null;
        }
        $remaining = $targetTenths - $currentTenths;
        if ($remaining < 0) {
            return 'pasado por ' . $this->formatHours(abs($remaining)) . ' h';
        }
        if ($remaining === 0) {
            return 'llegó al límite de horas';
        }
        return 'faltan ' . $this->formatHours($remaining) . ' h';
    }

    private function dateDetail(?DateTimeImmutable $target, DateTimeImmutable $today): ?string
    {
        if ($target === null) {
            return null;
        }
        $days = (int) $today->diff($target->setTime(0, 0))->format('%r%a');
        if ($days < 0) {
            $overdue = abs($days);
            return 'venció hace ' . $overdue . ' día' . ($overdue === 1 ? '' : 's');
        }
        if ($days === 0) {
            return 'vence hoy';
        }
        if ($days === 1) {
            return 'vence mañana';
        }
        return 'vence en ' . $days . ' días';
    }

    private function formatHours(int $tenths): string
    {
        $absolute = abs($tenths);
        $formatted = number_format(intdiv($absolute, 10), 0, ',', '.');
        $fraction = $absolute % 10;
        return $fraction === 0 ? $formatted : $formatted . ',' . $fraction;
    }

    private function minutesBetween(DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        return (int) round(($to->getTimestamp() - $from->getTimestamp()) / 60);
    }

    private function warrantyHoursToken(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'none';
        }
        $normalized = rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
        return $normalized === '' ? '0' : $normalized;
    }

    private function workOrderStatusLabel(string $status): string
    {
        return match ($status) {
            WorkOrderStatus::DRAFT->value => 'borrador',
            WorkOrderStatus::ISSUED->value => 'emitida',
            WorkOrderStatus::IN_PROGRESS->value => 'en proceso',
            WorkOrderStatus::WAITING_FOR_PARTS->value => 'esperando repuestos',
            default => mb_strtolower(str_replace('_', ' ', trim($status)), 'UTF-8'),
        };
    }

    /** @param array<string,mixed> $row */
    private function equipmentCode(array $row): string
    {
        $code = trim((string) ($row['codigo'] ?? ''));
        return $code !== '' ? $code : 'Equipo #' . (int) ($row['id'] ?? 0);
    }

    private function integer(mixed $value): ?int { return $value === null ? null : (int) $value; }
    private function tenths(mixed $value): ?int { return $value === null ? null : (int) round((float) $value * 10); }
    private function date(mixed $value): ?DateTimeImmutable { return $value === null || $value === '' ? null : new DateTimeImmutable((string) $value); }
    private function path(string $route): string { return (string) parse_url(base_url($route), PHP_URL_PATH); }
}
