<?php

declare(strict_types=1);

namespace App\Infrastructure\Expirations;

use App\Application\Expirations\Port\ExpirationRegularizationRepository;
use App\Domain\Expirations\ExpirationRegularization;
use App\Domain\Expirations\ExpirationRegularizationStatus;
use CodeIgniter\Database\BaseConnection;
use DomainException;

final class CodeIgniterExpirationRegularizationRepository implements ExpirationRegularizationRepository
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function hasPending(int $companyId, int $expirationId): bool
    {
        return $this->database->table('vencimiento_regularizaciones')
            ->where('empresa_id', $companyId)
            ->where('vencimiento_id', $expirationId)
            ->where('estado', ExpirationRegularizationStatus::PENDING->value)
            ->countAllResults() > 0;
    }

    public function createPending(ExpirationRegularization $regularization): int
    {
        $expiration = $this->database->table('vencimientos')
            ->select('id')
            ->where('id', $regularization->expirationId)
            ->where('empresa_id', $regularization->companyId)
            ->where('activo', 1)
            ->where('deleted_at', null)
            ->get()->getRowArray();
        if ($expiration === null) {
            throw new DomainException('El vencimiento no pertenece a la empresa o no está activo.');
        }

        if ($regularization->employeeId !== null) {
            $employee = $this->database->table('empleados')
                ->select('id')
                ->where('id', $regularization->employeeId)
                ->where('empresa_id', $regularization->companyId)
                ->where('deleted_at', null)
                ->get()->getRowArray();
            if ($employee === null) {
                throw new DomainException('El empleado no pertenece a la empresa.');
            }
        }

        $this->database->transBegin();
        try {
            // Serializa por vencimiento para que dos requests concurrentes no creen dos PENDIENTES.
            // SQLite (tests) no admite FOR UPDATE; en MySQL/MariaDB sí bloquea.
            $lockSql = 'SELECT id FROM vencimientos WHERE id = ? AND empresa_id = ?';
            if ($this->database->DBDriver !== 'SQLite3') {
                $lockSql .= ' FOR UPDATE';
            }
            $this->database->query(
                $lockSql,
                [$regularization->expirationId, $regularization->companyId]
            );
            if ($this->hasPending($regularization->companyId, $regularization->expirationId)) {
                throw new DomainException('El vencimiento ya tiene una regularización pendiente.');
            }

            $now = date('Y-m-d H:i:s');
            $data = [
                'empresa_id' => $regularization->companyId,
                'vencimiento_id' => $regularization->expirationId,
                'empleado_id' => $regularization->employeeId,
                'fecha_regularizacion' => $regularization->regularizedAt->format('Y-m-d'),
                'nueva_fecha_vencimiento' => $regularization->proposedExpiresAt->format('Y-m-d'),
                'observaciones' => $regularization->notes,
                'estado' => ExpirationRegularizationStatus::PENDING->value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            // Columnas de la propuesta pública (migración aditiva): antes de
            // aplicarla el repo sigue funcionando sin ellas.
            $proposalColumns = $this->proposalColumns();
            if (in_array('fecha_emision', $proposalColumns, true)) {
                $data['fecha_emision'] = $regularization->issuedAt?->format('Y-m-d');
            }
            if (in_array('numero_documento', $proposalColumns, true)) {
                $data['numero_documento'] = $regularization->documentNumber;
            }
            if (in_array('datos_extraccion', $proposalColumns, true)) {
                $data['datos_extraccion'] = $regularization->extraction === null
                    ? null
                    : mb_substr((string) json_encode($regularization->extraction, JSON_UNESCAPED_UNICODE), 0, 8000);
            }
            $this->database->table('vencimiento_regularizaciones')->insert($data);
            $id = (int) $this->database->insertID();
            if (! $this->database->transStatus()) {
                throw new DomainException('No se pudo registrar la regularización.');
            }
            $this->database->transCommit();
            return $id;
        } catch (\Throwable $exception) {
            $this->database->transRollback();
            throw $exception;
        }
    }

    public function reject(int $companyId, int $regularizationId, int $reviewerUserId, string $reason, string $reviewedAt): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException('El motivo de rechazo es obligatorio.');
        }
        $this->review($companyId, $regularizationId, $reviewerUserId, ExpirationRegularizationStatus::REJECTED, $reviewedAt, $reason);
    }

    public function approve(int $companyId, int $regularizationId, int $reviewerUserId, string $reviewedAt): void
    {
        $this->review($companyId, $regularizationId, $reviewerUserId, ExpirationRegularizationStatus::APPROVED, $reviewedAt, null);
    }

    public function addAttachment(int $companyId, int $regularizationId, string $storedPath, string $originalName, string $mimeType, int $sizeBytes): int
    {
        $parent = $this->database->table('vencimiento_regularizaciones')
            ->select('id')->where('id', $regularizationId)->where('empresa_id', $companyId)->get()->getRowArray();
        if ($parent === null) {
            throw new DomainException('La regularización no pertenece a la empresa.');
        }
        if (trim($storedPath) === '' || trim($originalName) === '' || trim($mimeType) === '' || $sizeBytes <= 0) {
            throw new DomainException('Los datos del adjunto son inválidos.');
        }
        $this->database->table('vencimiento_regularizacion_adjuntos')->insert([
            'empresa_id' => $companyId,
            'regularizacion_id' => $regularizationId,
            'ruta_archivo' => $storedPath,
            'nombre_original' => $originalName,
            'mime_type' => $mimeType,
            'tamano_bytes' => $sizeBytes,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return (int) $this->database->insertID();
    }

    public function findReviewContext(int $companyId, int $regularizationId): ?array
    {
        $columns = $this->proposalColumns();
        $proposalSelect = implode(', ', [
            in_array('fecha_emision', $columns, true) ? 'r.fecha_emision AS propuesta_fecha_emision' : 'NULL AS propuesta_fecha_emision',
            in_array('numero_documento', $columns, true) ? 'r.numero_documento AS propuesta_numero_documento' : 'NULL AS propuesta_numero_documento',
            in_array('datos_extraccion', $columns, true) ? 'r.datos_extraccion AS datos_extraccion' : 'NULL AS datos_extraccion',
        ]);

        $row = $this->database->table('vencimiento_regularizaciones r')
            ->select('r.id, r.vencimiento_id, r.empleado_id, r.estado, r.fecha_regularizacion, r.nueva_fecha_vencimiento, ' . $proposalSelect
                . ', v.sujeto_tipo, v.tipo_vencimiento_id, v.equipo_id, v.empleado_id AS sujeto_empleado_id, v.sucursal_id'
                . ', v.fecha_vencimiento AS fecha_vencimiento_actual, v.fecha_emision AS fecha_emision_actual'
                . ', v.numero_documento AS numero_documento_actual, v.activo AS vencimiento_activo, v.deleted_at AS vencimiento_deleted_at'
                . ', t.nombre AS tipo_nombre, t.dias_aviso_previo'
                . ', e.codigo AS equipo_codigo, e.patente AS patente'
                . ', emp.nombre AS empleado_nombre, emp.apellido AS empleado_apellido', false)
            ->join('vencimientos v', 'v.id = r.vencimiento_id AND v.empresa_id = r.empresa_id', 'inner')
            ->join('tipos_vencimiento t', 't.id = v.tipo_vencimiento_id AND t.empresa_id = v.empresa_id', 'inner')
            ->join('equipos e', 'e.id = v.equipo_id AND e.empresa_id = v.empresa_id', 'left')
            ->join('empleados emp', 'emp.id = r.empleado_id AND emp.empresa_id = r.empresa_id', 'left')
            ->where('r.id', $regularizationId)
            ->where('r.empresa_id', $companyId)
            ->get()->getRowArray();

        return $row === null ? null : [
            ...$row,
            'id' => (int) $row['id'],
            'vencimiento_id' => (int) $row['vencimiento_id'],
            'empleado_id' => $row['empleado_id'] === null ? null : (int) $row['empleado_id'],
            'equipo_id' => $row['equipo_id'] === null ? null : (int) $row['equipo_id'],
            'tipo_vencimiento_id' => (int) $row['tipo_vencimiento_id'],
            'sucursal_id' => $row['sucursal_id'] === null ? null : (int) $row['sucursal_id'],
            'nueva_fecha_vencimiento' => (string) $row['nueva_fecha_vencimiento'],
            'fecha_vencimiento_actual' => (string) $row['fecha_vencimiento_actual'],
        ];
    }

    public function listPendingEquipment(int $companyId, ?array $branchIds): array
    {
        $columns = $this->proposalColumns();
        $proposalSelect = implode(', ', [
            in_array('fecha_emision', $columns, true) ? 'r.fecha_emision AS propuesta_fecha_emision' : 'NULL AS propuesta_fecha_emision',
            in_array('numero_documento', $columns, true) ? 'r.numero_documento AS propuesta_numero_documento' : 'NULL AS propuesta_numero_documento',
            in_array('datos_extraccion', $columns, true) ? 'r.datos_extraccion AS datos_extraccion' : 'NULL AS datos_extraccion',
        ]);

        $builder = $this->database->table('vencimiento_regularizaciones r')
            ->select('r.id, r.vencimiento_id, r.empleado_id, r.fecha_regularizacion, r.nueva_fecha_vencimiento, r.created_at, ' . $proposalSelect
                . ', v.sujeto_tipo, v.sucursal_id, v.fecha_vencimiento AS fecha_vencimiento_actual, v.activo AS vencimiento_activo'
                . ', t.nombre AS tipo_nombre, e.codigo AS equipo_codigo, e.patente AS patente'
                . ', emp.nombre AS empleado_nombre, emp.apellido AS empleado_apellido', false)
            ->join('vencimientos v', 'v.id = r.vencimiento_id AND v.empresa_id = r.empresa_id', 'inner')
            ->join('tipos_vencimiento t', 't.id = v.tipo_vencimiento_id AND t.empresa_id = v.empresa_id', 'inner')
            ->join('equipos e', 'e.id = v.equipo_id AND e.empresa_id = v.empresa_id', 'left')
            ->join('empleados emp', 'emp.id = r.empleado_id AND emp.empresa_id = r.empresa_id', 'left')
            ->where('r.empresa_id', $companyId)
            ->where('r.estado', ExpirationRegularizationStatus::PENDING->value)
            ->where('v.sujeto_tipo', 'EQUIPO')
            ->orderBy('r.created_at', 'ASC')
            ->orderBy('r.id', 'ASC');

        if ($branchIds !== null) {
            $builder->groupStart()
                ->whereIn('v.sucursal_id', $branchIds === [] ? [0] : $branchIds)
                ->orWhere('v.sucursal_id', null)
            ->groupEnd();
        }

        $rows = $builder->get()->getResultArray();
        foreach ($rows as $index => $row) {
            $attachment = $this->database->table('vencimiento_regularizacion_adjuntos')
                ->select('id, ruta_archivo, nombre_original, mime_type, tamano_bytes')
                ->where('empresa_id', $companyId)
                ->where('regularizacion_id', (int) $row['id'])
                ->orderBy('id', 'ASC')
                ->get()->getRowArray();
            $rows[$index] = [
                ...$row,
                'id' => (int) $row['id'],
                'vencimiento_id' => (int) $row['vencimiento_id'],
                'empleado_id' => $row['empleado_id'] === null ? null : (int) $row['empleado_id'],
                'attachment' => $attachment === null ? null : [
                    'id' => (int) $attachment['id'],
                    'path' => (string) $attachment['ruta_archivo'],
                    'name' => (string) $attachment['nombre_original'],
                    'mime' => (string) $attachment['mime_type'],
                    'bytes' => (int) $attachment['tamano_bytes'],
                ],
            ];
        }

        return $rows;
    }

    /** @return list<string> */
    private function proposalColumns(): array
    {
        try {
            $columns = $this->database->getFieldNames('vencimiento_regularizaciones');
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_intersect($columns, ['fecha_emision', 'numero_documento', 'datos_extraccion']));
    }

    private function review(int $companyId, int $regularizationId, int $reviewerUserId, ExpirationRegularizationStatus $status, string $reviewedAt, ?string $reason): void
    {
        $row = $this->database->table('vencimiento_regularizaciones')
            ->select('id, estado')->where('id', $regularizationId)->where('empresa_id', $companyId)->get()->getRowArray();
        if ($row === null || (string) $row['estado'] !== ExpirationRegularizationStatus::PENDING->value) {
            throw new DomainException('La regularización no existe o ya fue revisada.');
        }
        $this->database->table('vencimiento_regularizaciones')
            ->where('id', $regularizationId)->where('empresa_id', $companyId)->update([
                'estado' => $status->value,
                'revisado_por' => $reviewerUserId,
                'revisado_at' => $reviewedAt,
                'motivo_rechazo' => $reason,
                'updated_at' => $reviewedAt,
            ]);
    }
}
