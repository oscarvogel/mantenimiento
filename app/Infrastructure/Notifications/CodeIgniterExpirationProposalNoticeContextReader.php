<?php

declare(strict_types=1);

namespace App\Infrastructure\Notifications;

use App\Application\Notifications\Port\ExpirationProposalNoticeContextReader;
use CodeIgniter\Database\BaseConnection;

/**
 * Contexto del aviso al responsable de una regularización PENDIENTE:
 * la propuesta (equipo, tipo, vigente → propuesto, chofer y extracción de
 * la IA), la empresa y sus usuarios «Responsable de mantenimiento» activos.
 */
final class CodeIgniterExpirationProposalNoticeContextReader implements ExpirationProposalNoticeContextReader
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function contextForRegularization(int $regularizationId): ?array
    {
        if ($regularizationId <= 0) {
            return null;
        }

        // La extracción de la IA vive en la migración aditiva de la propuesta
        // pública; si todavía no está aplicada, el aviso sale sin advertencias.
        $extractionSelect = in_array('datos_extraccion', $this->proposalColumns(), true)
            ? 'r.datos_extraccion AS datos_extraccion'
            : 'NULL AS datos_extraccion';

        $row = $this->database->table('vencimiento_regularizaciones r')
            ->select('r.id, r.empresa_id, r.vencimiento_id, r.empleado_id, r.nueva_fecha_vencimiento, ' . $extractionSelect
                . ', v.equipo_id, v.fecha_vencimiento AS fecha_vencimiento_actual'
                . ', t.nombre AS tipo_nombre'
                . ', e.codigo AS equipo_codigo, e.patente AS patente'
                . ', emp.nombre AS empleado_nombre, emp.apellido AS empleado_apellido'
                . ', co.razon_social, co.nombre_fantasia, co.estado AS empresa_estado'
                . ', co.deleted_at AS empresa_deleted_at, co.notificaciones_whatsapp_habilitadas'
                . ', co.whatsapp_instance_id', false)
            ->join('vencimientos v', 'v.id = r.vencimiento_id AND v.empresa_id = r.empresa_id', 'inner')
            ->join('tipos_vencimiento t', 't.id = v.tipo_vencimiento_id AND t.empresa_id = v.empresa_id', 'inner')
            ->join('empresas co', 'co.id = r.empresa_id', 'inner')
            ->join('equipos e', 'e.id = v.equipo_id AND e.empresa_id = v.empresa_id', 'left')
            ->join('empleados emp', 'emp.id = r.empleado_id AND emp.empresa_id = r.empresa_id', 'left')
            ->where('r.id', $regularizationId)
            ->get()->getRowArray();

        if ($row === null) {
            return null;
        }

        $companyId = (int) $row['empresa_id'];
        $extraction = $this->decodeExtraction($row['datos_extraccion'] ?? null);

        $equipmentLabel = trim((string) ($row['equipo_codigo'] ?? ''));
        $plate = trim((string) ($row['patente'] ?? ''));
        if ($plate !== '' && mb_strtoupper($plate) !== mb_strtoupper($equipmentLabel)) {
            $equipmentLabel .= ($equipmentLabel === '' ? '' : ' · ') . $plate;
        }
        if ($equipmentLabel === '' && (int) ($row['equipo_id'] ?? 0) > 0) {
            $equipmentLabel = 'Equipo #' . (int) $row['equipo_id'];
        }

        $companyName = trim((string) ($row['nombre_fantasia'] ?? ''));
        if ($companyName === '') {
            $companyName = trim((string) ($row['razon_social'] ?? ''));
        }

        // El vigente que vio el chofer al enviar quedó en la extracción; si
        // no está, se usa el del vencimiento al momento del aviso.
        $currentExpiresAt = $extraction['vencimiento_vigente_al_enviar'] ?? null;
        if (! is_string($currentExpiresAt) || trim($currentExpiresAt) === '') {
            $currentExpiresAt = $row['fecha_vencimiento_actual'] ?? null;
        }

        $whatsappEnabled = (int) ($row['empresa_estado'] ?? 0) === 1
            && ($row['empresa_deleted_at'] ?? null) === null
            && (int) ($row['notificaciones_whatsapp_habilitadas'] ?? 0) === 1;

        return [
            'companyId' => $companyId,
            'companyName' => $companyName,
            'whatsappEnabled' => $whatsappEnabled,
            'whatsappInstanceId' => isset($row['whatsapp_instance_id']) && trim((string) $row['whatsapp_instance_id']) !== ''
                ? trim((string) $row['whatsapp_instance_id'])
                : null,
            'regularizationId' => (int) $row['id'],
            'equipmentId' => ($row['equipo_id'] ?? null) === null ? null : (int) $row['equipo_id'],
            'equipmentLabel' => $equipmentLabel,
            'expirationType' => trim((string) ($row['tipo_nombre'] ?? '')),
            'currentExpiresAt' => $currentExpiresAt === null ? null : trim((string) $currentExpiresAt),
            'proposedExpiresAt' => trim((string) ($row['nueva_fecha_vencimiento'] ?? '')),
            'driverName' => trim((string) ($row['empleado_nombre'] ?? '') . ' ' . (string) ($row['empleado_apellido'] ?? '')),
            'extraction' => $extraction,
            'recipients' => $this->responsibleRecipients($companyId),
        ];
    }

    /**
     * @return list<array{userId:int,name:string,phone:?string}>
     */
    private function responsibleRecipients(int $companyId): array
    {
        $rows = $this->database->table('usuarios u')
            ->select('DISTINCT u.id, u.nombre, u.telefono', false)
            ->join('usuario_roles ur', 'ur.usuario_id = u.id', 'inner')
            ->join('roles r', 'r.id = ur.rol_id', 'inner')
            ->where('u.empresa_id', $companyId)
            ->where('u.activo', 1)
            ->where('u.deleted_at', null)
            ->where('r.nombre', 'Responsable de mantenimiento')
            ->orderBy('u.nombre', 'ASC')
            ->orderBy('u.id', 'ASC')
            ->get()
            ->getResultArray();

        $recipients = [];
        $seen = [];
        foreach ($rows as $row) {
            $userId = (int) ($row['id'] ?? 0);
            if ($userId <= 0 || isset($seen[$userId])) {
                continue;
            }
            $seen[$userId] = true;
            $recipients[] = [
                'userId' => $userId,
                'name' => trim((string) ($row['nombre'] ?? '')),
                'phone' => isset($row['telefono']) && trim((string) $row['telefono']) !== ''
                    ? trim((string) $row['telefono'])
                    : null,
            ];
        }

        return $recipients;
    }

    /** @return array<string,mixed> */
    private function decodeExtraction(mixed $raw): array
    {
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @return list<string> */
    private function proposalColumns(): array
    {
        try {
            $columns = $this->database->getFieldNames('vencimiento_regularizaciones');
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_intersect($columns, ['datos_extraccion']));
    }
}
