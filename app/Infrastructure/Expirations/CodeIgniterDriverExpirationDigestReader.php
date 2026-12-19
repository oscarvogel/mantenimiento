<?php

declare(strict_types=1);

namespace App\Infrastructure\Expirations;

use App\Application\Expirations\Port\DriverExpirationDigestReader;
use App\Application\Notifications\Port\DriverNotificationEligibilityReader;
use App\Infrastructure\Notifications\CodeIgniterDriverNotificationEligibilityReader;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * Selección única de los vencimientos del digest diario al chofer: equipos
 * asignados y elegibles, vencimientos activos por hitos o vencidos, sin
 * regularización PENDIENTE. Extraída de la cola de WhatsApp para compartirla
 * con la página pública sin duplicar la SQL.
 */
final class CodeIgniterDriverExpirationDigestReader implements DriverExpirationDigestReader
{
    private readonly DriverNotificationEligibilityReader $eligibility;

    public function __construct(
        private readonly BaseConnection $database,
        ?DriverNotificationEligibilityReader $eligibility = null,
    ) {
        $this->eligibility = $eligibility ?? new CodeIgniterDriverNotificationEligibilityReader($database);
    }

    public function itemsForDriver(int $companyId, int $employeeId, DateTimeImmutable $date): array
    {
        $date = new DateTimeImmutable($date->format('Y-m-d'));
        $today = $date->format('Y-m-d');

        $assignedEquipment = $this->database->table('employee_equipment_assignments')
            ->select('equipo_id')
            ->where('empresa_id', $companyId)
            ->where('empleado_id', $employeeId)
            ->where('rol', 'CHOFER')
            ->where('fecha_desde <=', $today)
            ->groupStart()
                ->where('fecha_hasta', null)
                ->orWhere('fecha_hasta >=', $today)
            ->groupEnd()
            ->get()->getResultArray();

        $equipmentIds = [];
        foreach ($assignedEquipment as $assigned) {
            $candidateId = (int) ($assigned['equipo_id'] ?? 0);
            if ($candidateId <= 0 || in_array($candidateId, $equipmentIds, true)) {
                continue;
            }
            if ($this->eligibility->evaluate($companyId, $candidateId, $employeeId, $today)->isBlocked()) {
                continue;
            }
            $equipmentIds[] = $candidateId;
        }
        if ($equipmentIds === []) {
            return [];
        }

        $builder = $this->database->table('vencimientos v')
            ->select('v.id, v.equipo_id, v.sucursal_id, v.fecha_vencimiento, t.id tipo_id, t.nombre tipo_nombre, t.dias_aviso_previo, e.codigo equipo_codigo, e.patente')
            ->join('tipos_vencimiento t', 't.id = v.tipo_vencimiento_id AND t.empresa_id = v.empresa_id', 'inner')
            ->join('equipos e', 'e.id = v.equipo_id AND e.empresa_id = v.empresa_id', 'inner')
            ->where('v.empresa_id', $companyId)
            ->whereIn('v.equipo_id', $equipmentIds)
            ->where('v.sujeto_tipo', 'EQUIPO')
            ->where('v.activo', 1)
            ->where('v.deleted_at', null)
            ->where('t.deleted_at', null);

        if ($this->database->tableExists('vencimiento_regularizaciones')) {
            $builder->where(
                'NOT EXISTS (SELECT 1 FROM vencimiento_regularizaciones vr'
                . ' WHERE vr.empresa_id = v.empresa_id AND vr.vencimiento_id = v.id'
                . " AND vr.estado = 'PENDIENTE')",
                null,
                false,
            );
        }

        $items = [];
        foreach ($builder->get()->getResultArray() as $row) {
            try {
                $expires = new DateTimeImmutable((string) $row['fecha_vencimiento']);
            } catch (\Throwable) {
                continue;
            }
            $expires = new DateTimeImmutable($expires->format('Y-m-d'));
            $days = (int) $date->diff($expires)->format('%r%a');
            $warningDays = max(0, (int) ($row['dias_aviso_previo'] ?? 30));
            $milestones = array_values(array_unique([$warningDays, 15, 7, 0]));
            if ($days >= 0 && ! in_array($days, $milestones, true)) {
                continue;
            }

            $equipmentLabel = trim((string) ($row['equipo_codigo'] ?? ''));
            $plate = trim((string) ($row['patente'] ?? ''));
            if ($plate !== '' && mb_strtoupper($plate) !== mb_strtoupper($equipmentLabel)) {
                $equipmentLabel .= ($equipmentLabel === '' ? '' : ' · ') . $plate;
            }
            if ($equipmentLabel === '') {
                $equipmentLabel = 'Equipo #' . (int) $row['equipo_id'];
            }

            $items[] = [
                'expiration_id' => (int) $row['id'],
                'equipment_id' => (int) $row['equipo_id'],
                'equipment' => $equipmentLabel,
                'plate' => $plate,
                'type_id' => (int) $row['tipo_id'],
                'type' => trim((string) $row['tipo_nombre']),
                'expires_at' => $expires,
                'days' => $days,
                'warning_days' => $warningDays,
                'branch_id' => isset($row['sucursal_id']) && $row['sucursal_id'] !== null ? (int) $row['sucursal_id'] : null,
            ];
        }

        usort($items, static function (array $a, array $b): int {
            $aOverdue = $a['days'] < 0;
            $bOverdue = $b['days'] < 0;
            if ($aOverdue !== $bOverdue) {
                return $aOverdue ? -1 : 1;
            }

            return $a['days'] <=> $b['days'];
        });

        return $items;
    }

    public function driverIsAssignedToEquipment(int $companyId, int $employeeId, int $equipmentId, DateTimeImmutable $date): bool
    {
        $today = $date->format('Y-m-d');
        $assigned = $this->database->table('employee_equipment_assignments')
            ->select('id')
            ->where('empresa_id', $companyId)
            ->where('empleado_id', $employeeId)
            ->where('equipo_id', $equipmentId)
            ->where('rol', 'CHOFER')
            ->where('fecha_desde <=', $today)
            ->groupStart()
                ->where('fecha_hasta', null)
                ->orWhere('fecha_hasta >=', $today)
            ->groupEnd()
            ->countAllResults() > 0;

        if (! $assigned) {
            return false;
        }

        return ! $this->eligibility->evaluate($companyId, $equipmentId, $employeeId, $today)->isBlocked();
    }
}
