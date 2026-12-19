<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Presentation\ExpirationSummary;
use App\Application\Identity\ActorContext;
use App\Domain\Expirations\Expiration;
use App\Domain\Expirations\ExpirationSubjectType;
use App\Infrastructure\Identity\SessionActorContext;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use DateTimeImmutable;
use DomainException;
use Throwable;

final class Expirations extends BaseController
{
    public function index(): string|ResponseInterface
    {
        try {
            $actor = $this->actor();
            $canSeeEquipment = $actor->hasPermission('equipos.ver');
            $canSeeEmployees = $actor->hasPermission('empleados.ver');
            if (! $canSeeEquipment && ! $canSeeEmployees) {
                throw new DomainException('No tenés permiso para consultar vencimientos.');
            }

            $subject = mb_strtoupper(trim((string) $this->request->getGet('tipo')));
            if (! in_array($subject, ['TODOS', 'EQUIPO', 'EMPLEADO'], true)) {
                $subject = 'TODOS';
            }
            if (! $canSeeEquipment) {
                $subject = 'EMPLEADO';
            } elseif (! $canSeeEmployees) {
                $subject = 'EQUIPO';
            }
            $status = mb_strtolower(trim((string) $this->request->getGet('estado')));
            if (! in_array($status, ['todos', 'vencidos', '7', '15', '30', 'vigentes'], true)) {
                $status = 'todos';
            }
            $branchId = (int) $this->request->getGet('sucursal_id');
            $expirationTypeId = (int) $this->request->getGet('tipo_vencimiento_id');
            $search = trim((string) $this->request->getGet('q'));

            $allowedBranches = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
            if ($branchId > 0 && $allowedBranches !== null && ! in_array($branchId, $allowedBranches, true)) {
                throw new DomainException('No tenés acceso a la sucursal seleccionada.');
            }

            $companyId = (int) $actor->companyId();
            $readModel = new \App\Infrastructure\Expirations\CodeIgniterExpirationReadModel(db_connect());
            $expirationTypes = array_values(array_filter(
                $readModel->catalog($companyId),
                static fn (array $type): bool => (bool) ($type['active'] ?? false),
            ));
            $validExpirationTypeIds = array_map(
                static fn (array $type): int => (int) $type['id'],
                $expirationTypes,
            );
            if ($expirationTypeId > 0 && ! in_array($expirationTypeId, $validExpirationTypeIds, true)) {
                $expirationTypeId = 0;
            }

            $filters = [
                'subject' => $subject,
                'status' => $status,
                'branchId' => $branchId > 0 ? $branchId : null,
                'expirationTypeId' => $expirationTypeId > 0 ? $expirationTypeId : null,
                'q' => $search,
            ];
            $items = $readModel->upcoming($companyId, $filters, $allowedBranches);
            // Las píldoras cuentan con los demás filtros pero sin el de estado: elegir "Vencidos"
            // no deja en cero a "Próximos 7 días".
            $summary = ExpirationSummary::of($status === 'todos'
                ? $items
                : $readModel->upcoming($companyId, ['status' => 'todos'] + $filters, $allowedBranches));

            return $this->renderApp($actor, 'expirations', 'expirations-index', 'Próximos vencimientos', [
                'items' => $items,
                'regularizations' => $actor->hasPermission('equipos.editar')
                    ? $this->pendingRegularizations($companyId, $allowedBranches)
                    : [],
                'summary' => $summary,
                'branches' => $readModel->branches($companyId, $allowedBranches),
                'expirationTypes' => $expirationTypes,
                'filters' => [
                    'subject' => $subject,
                    'status' => $status,
                    'branchId' => $branchId > 0 ? $branchId : '',
                    'expirationTypeId' => $expirationTypeId > 0 ? $expirationTypeId : '',
                    'q' => $search,
                ],
                'routes' => [
                    'index' => base_url('mantenimiento/vencimientos'),
                    'types' => base_url('mantenimiento/maestros/vencimientos'),
                ],
                'canSeeEquipment' => $canSeeEquipment,
                'canSeeEmployees' => $canSeeEmployees,
                'canEditEquipment' => $actor->hasPermission('equipos.editar'),
                'canEditEmployees' => $actor->hasPermission('empleados.editar'),
                'canManageTypes' => $actor->hasPermission('equipos.editar') || $actor->hasPermission('empleados.editar'),
            ]);
        } catch (Throwable $exception) {
            if (! $exception instanceof DomainException) {
                log_message('error', 'Falló la consulta de próximos vencimientos: {message}', ['message' => $exception->getMessage()]);
            }

            return $this->response
                ->setStatusCode($exception instanceof DomainException ? 403 : 500)
                ->setHeader('Cache-Control', 'no-store')
                ->setContentType('text/plain')
                ->setBody($exception instanceof DomainException ? $exception->getMessage() : 'No se pudieron cargar los próximos vencimientos.');
        }
    }

    public function typesIndex(): string|ResponseInterface
    {
        try {
            $actor = $this->actor();
            $this->assertCanEditAny($actor);
            $readModel = new \App\Infrastructure\Expirations\CodeIgniterExpirationReadModel(db_connect());

            return $this->renderApp($actor, 'masters-expirations', 'expiration-types-master', 'Tipos de vencimiento', [
                'types' => $readModel->catalog((int) $actor->companyId()),
                'routes' => [
                    'create' => base_url('mantenimiento/vencimientos/tipos'),
                    'index' => base_url('mantenimiento/maestros/vencimientos'),
                ],
            ]);
        } catch (Throwable $exception) {
            if (! $exception instanceof DomainException) {
                log_message('error', 'Falló la carga del maestro de vencimientos: {message}', ['message' => $exception->getMessage()]);
            }

            return $this->response
                ->setStatusCode($exception instanceof DomainException ? 403 : 500)
                ->setHeader('Cache-Control', 'no-store')
                ->setContentType('text/plain')
                ->setBody($exception instanceof DomainException ? $exception->getMessage() : 'No se pudo cargar el maestro de tipos de vencimiento.');
        }
    }

    public function updateType(int $typeId): RedirectResponse
    {
        $returnTo = $this->returnTo();
        try {
            $actor = $this->actor();
            $this->assertCanEditAny($actor);
            $companyId = (int) $actor->companyId();
            $db = db_connect();

            $current = $db->table('tipos_vencimiento')
                ->select('id')
                ->where('empresa_id', $companyId)
                ->where('id', $typeId)
                ->where('deleted_at', null)
                ->get()->getRowArray();
            if ($current === null) {
                throw new DomainException('El tipo de vencimiento no existe.');
            }

            $name = trim((string) $this->request->getPost('nombre'));
            if ($name === '' || mb_strlen($name) > 100) {
                throw new DomainException('El nombre del tipo es obligatorio y admite hasta 100 caracteres.');
            }
            $appliesTo = mb_strtoupper(trim((string) $this->request->getPost('aplica_a')));
            if (! in_array($appliesTo, ['EQUIPO', 'EMPLEADO', 'AMBOS'], true)) {
                throw new DomainException('El tipo debe aplicar a EQUIPO, EMPLEADO o AMBOS.');
            }
            $warningDays = (int) $this->request->getPost('dias_aviso_previo');
            if ($warningDays < 0 || $warningDays > 3650) {
                throw new DomainException('Los días de aviso previo deben estar entre 0 y 3650.');
            }

            $duplicate = $db->table('tipos_vencimiento')
                ->where('empresa_id', $companyId)
                ->where('nombre', $name)
                ->where('id !=', $typeId)
                ->where('deleted_at', null)
                ->countAllResults() > 0;
            if ($duplicate) {
                throw new DomainException('Ya existe un tipo de vencimiento con ese nombre.');
            }

            $db->table('tipos_vencimiento')
                ->where('empresa_id', $companyId)
                ->where('id', $typeId)
                ->update([
                    'nombre' => $name,
                    'aplica_a' => $appliesTo,
                    'descripcion' => $this->nullable('descripcion', 500),
                    'dias_aviso_previo' => $warningDays,
                    'requiere_documento' => $this->request->getPost('requiere_documento') === null ? 0 : 1,
                    'updated_by' => $actor->userId(),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            return redirect()->to($returnTo)->with('success', 'Tipo de vencimiento actualizado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, $returnTo);
        }
    }

    public function createType(): RedirectResponse
    {
        $returnTo = $this->returnTo();
        try {
            $actor = $this->actor();
            $this->assertCanEditAny($actor);

            $name = trim((string) $this->request->getPost('nombre'));
            if ($name === '' || mb_strlen($name) > 100) {
                throw new DomainException('El nombre del tipo es obligatorio y admite hasta 100 caracteres.');
            }

            $appliesTo = mb_strtoupper(trim((string) $this->request->getPost('aplica_a')));
            if (! in_array($appliesTo, ['EQUIPO', 'EMPLEADO', 'AMBOS'], true)) {
                throw new DomainException('El tipo debe aplicar a EQUIPO, EMPLEADO o AMBOS.');
            }

            $warningDays = (int) $this->request->getPost('dias_aviso_previo');
            if ($warningDays < 0 || $warningDays > 3650) {
                throw new DomainException('Los días de aviso previo deben estar entre 0 y 3650.');
            }

            $companyId = (int) $actor->companyId();
            $db = db_connect();
            if ($db->table('tipos_vencimiento')
                ->where('empresa_id', $companyId)
                ->where('nombre', $name)
                ->where('deleted_at', null)
                ->countAllResults() > 0) {
                throw new DomainException('Ya existe un tipo de vencimiento con ese nombre.');
            }

            $now = date('Y-m-d H:i:s');
            $db->table('tipos_vencimiento')->insert([
                'empresa_id' => $companyId,
                'nombre' => $name,
                'aplica_a' => $appliesTo,
                'descripcion' => $this->nullable('descripcion', 500),
                'dias_aviso_previo' => $warningDays,
                'requiere_documento' => $this->request->getPost('requiere_documento') === null ? 0 : 1,
                'activo' => 1,
                'created_by' => $actor->userId(),
                'updated_by' => $actor->userId(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return redirect()->to($returnTo)->with('success', 'Tipo de vencimiento creado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, $returnTo);
        }
    }

    public function toggleType(int $typeId): RedirectResponse
    {
        $returnTo = $this->returnTo();
        try {
            $actor = $this->actor();
            $this->assertCanEditAny($actor);
            $companyId = (int) $actor->companyId();
            $db = db_connect();

            $row = $db->table('tipos_vencimiento')
                ->select('id, activo')
                ->where('empresa_id', $companyId)
                ->where('id', $typeId)
                ->where('deleted_at', null)
                ->get()->getRowArray();

            if ($row === null) {
                throw new DomainException('El tipo de vencimiento no existe.');
            }

            $db->table('tipos_vencimiento')
                ->where('empresa_id', $companyId)
                ->where('id', $typeId)
                ->update([
                    'activo' => (int) $row['activo'] === 1 ? 0 : 1,
                    'updated_by' => $actor->userId(),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            return redirect()->to($returnTo)->with('success', 'Estado del tipo de vencimiento actualizado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, $returnTo);
        }
    }

    public function create(): RedirectResponse
    {
        $returnTo = $this->returnTo();
        try {
            $actor = $this->actor();
            $subjectType = $this->subjectType();
            $this->assertCanEdit($actor, $subjectType);

            $companyId = (int) $actor->companyId();
            $subjectId = $this->positiveInt('sujeto_id', 'sujeto');
            $typeId = $this->positiveInt('tipo_vencimiento_id', 'tipo de vencimiento');
            $expiresAt = $this->requiredDate('fecha_vencimiento');
            $issuedAt = $this->optionalDate('fecha_emision');
            if ($issuedAt !== null && $issuedAt > $expiresAt) {
                throw new DomainException('La fecha de emisión no puede ser posterior al vencimiento.');
            }

            $db = db_connect();
            $type = $db->table('tipos_vencimiento')
                ->select('id, aplica_a, requiere_documento')
                ->where('empresa_id', $companyId)
                ->where('id', $typeId)
                ->where('activo', 1)
                ->where('deleted_at', null)
                ->get()->getRowArray();

            if ($type === null || ! $this->typeApplies((string) $type['aplica_a'], $subjectType)) {
                throw new DomainException('El tipo de vencimiento no aplica al sujeto seleccionado.');
            }

            $branchId = $this->assertSubjectAndBranch($db, $companyId, $subjectType, $subjectId);
            $documentNumber = $this->nullable('numero_documento', 100);
            if ((int) $type['requiere_documento'] === 1 && $documentNumber === null) {
                throw new DomainException('Este tipo de vencimiento requiere número de documento.');
            }

            $duplicate = $db->table('vencimientos')
                ->where('empresa_id', $companyId)
                ->where('tipo_vencimiento_id', $typeId)
                ->where($subjectType === ExpirationSubjectType::EQUIPMENT ? 'equipo_id' : 'empleado_id', $subjectId)
                ->where('fecha_vencimiento', $expiresAt->format('Y-m-d'))
                ->where('activo', 1)
                ->where('deleted_at', null)
                ->countAllResults() > 0;
            if ($duplicate) {
                throw new DomainException('Ya existe ese vencimiento para la misma fecha.');
            }

            $now = date('Y-m-d H:i:s');
            $db->table('vencimientos')->insert([
                'empresa_id' => $companyId,
                'sucursal_id' => $branchId,
                'tipo_vencimiento_id' => $typeId,
                'sujeto_tipo' => $subjectType->value,
                'equipo_id' => $subjectType === ExpirationSubjectType::EQUIPMENT ? $subjectId : null,
                'empleado_id' => $subjectType === ExpirationSubjectType::EMPLOYEE ? $subjectId : null,
                'fecha_emision' => $issuedAt?->format('Y-m-d'),
                'fecha_vencimiento' => $expiresAt->format('Y-m-d'),
                'numero_documento' => $documentNumber,
                'observaciones' => $this->nullable('observaciones', 2000),
                'origen' => 'MANUAL',
                'activo' => 1,
                'created_by' => $actor->userId(),
                'updated_by' => $actor->userId(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            (new \App\Infrastructure\Expirations\CodeIgniterExpirationActiveVersionManager($db))->reconcile(
                $companyId,
                $typeId,
                $subjectType,
                $subjectId,
                $actor->userId(),
            );

            return redirect()->to($returnTo)->with('success', 'Vencimiento registrado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, $returnTo);
        }
    }

    public function update(int $expirationId): RedirectResponse
    {
        $returnTo = $this->returnTo();
        try {
            $actor = $this->actor();
            $companyId = (int) $actor->companyId();
            $db = db_connect();

            $row = $db->table('vencimientos')
                ->select('*')
                ->where('empresa_id', $companyId)
                ->where('id', $expirationId)
                ->where('deleted_at', null)
                ->get()->getRowArray();
            if ($row === null) {
                throw new DomainException('El vencimiento no existe.');
            }

            $subjectType = ExpirationSubjectType::from((string) $row['sujeto_tipo']);
            $this->assertCanEdit($actor, $subjectType);

            $expiresAt = $this->requiredDate('fecha_vencimiento');
            $issuedAt = $this->optionalDate('fecha_emision');
            if ($issuedAt !== null && $issuedAt > $expiresAt) {
                throw new DomainException('La fecha de emisión no puede ser posterior al vencimiento.');
            }

            $type = $db->table('tipos_vencimiento')
                ->select('requiere_documento')
                ->where('empresa_id', $companyId)
                ->where('id', (int) $row['tipo_vencimiento_id'])
                ->where('deleted_at', null)
                ->get()->getRowArray();
            if ($type === null) {
                throw new DomainException('El tipo de vencimiento ya no existe.');
            }

            $documentNumber = $this->nullable('numero_documento', 100);
            if ((int) $type['requiere_documento'] === 1 && $documentNumber === null) {
                throw new DomainException('Este tipo de vencimiento requiere número de documento.');
            }

            $subjectField = $subjectType === ExpirationSubjectType::EQUIPMENT ? 'equipo_id' : 'empleado_id';
            $subjectId = (int) $row[$subjectField];
            $duplicate = $db->table('vencimientos')
                ->where('empresa_id', $companyId)
                ->where('tipo_vencimiento_id', (int) $row['tipo_vencimiento_id'])
                ->where($subjectField, $subjectId)
                ->where('fecha_vencimiento', $expiresAt->format('Y-m-d'))
                ->where('activo', 1)
                ->where('id !=', $expirationId)
                ->where('deleted_at', null)
                ->countAllResults() > 0;
            if ($duplicate) {
                throw new DomainException('Ya existe ese vencimiento para la misma fecha.');
            }

            $db->table('vencimientos')
                ->where('empresa_id', $companyId)
                ->where('id', $expirationId)
                ->update([
                    'fecha_emision' => $issuedAt?->format('Y-m-d'),
                    'fecha_vencimiento' => $expiresAt->format('Y-m-d'),
                    'numero_documento' => $documentNumber,
                    'observaciones' => $this->nullable('observaciones', 2000),
                    'updated_by' => $actor->userId(),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            return redirect()->to($returnTo)->with('success', 'Vencimiento actualizado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, $returnTo);
        }
    }

    public function renew(int $expirationId): RedirectResponse
    {
        $returnTo = $this->returnTo();
        try {
            $actor = $this->actor();
            $companyId = (int) $actor->companyId();
            $db = db_connect();

            $row = $db->table('vencimientos v')
                ->select('v.*, t.dias_aviso_previo, t.requiere_documento')
                ->join('tipos_vencimiento t', 't.id = v.tipo_vencimiento_id AND t.empresa_id = v.empresa_id', 'inner')
                ->where('v.empresa_id', $companyId)
                ->where('v.id', $expirationId)
                ->where('v.activo', 1)
                ->where('v.deleted_at', null)
                ->where('t.deleted_at', null)
                ->get()->getRowArray();
            if ($row === null) {
                throw new DomainException('El vencimiento no existe o ya no es la versión activa.');
            }

            $subjectType = ExpirationSubjectType::from((string) $row['sujeto_tipo']);
            $this->assertCanEdit($actor, $subjectType);
            $subjectField = $subjectType === ExpirationSubjectType::EQUIPMENT ? 'equipo_id' : 'empleado_id';
            $subjectId = (int) $row[$subjectField];
            if ($subjectId <= 0) {
                throw new DomainException('El vencimiento no tiene un sujeto válido asociado.');
            }

            $expiresAt = $this->requiredDate('fecha_vencimiento');
            $issuedAt = $this->optionalDate('fecha_emision');
            $documentNumber = $this->nullable('numero_documento', 100);
            $notes = $this->nullable('observaciones', 2000);
            if ((int) $row['requiere_documento'] === 1 && $documentNumber === null) {
                throw new DomainException('Este tipo de vencimiento requiere número de documento.');
            }

            $current = new Expiration(
                $companyId,
                (int) $row['tipo_vencimiento_id'],
                $subjectType,
                $subjectId,
                new DateTimeImmutable((string) $row['fecha_vencimiento']),
                (int) $row['dias_aviso_previo'],
                empty($row['fecha_emision']) ? null : new DateTimeImmutable((string) $row['fecha_emision']),
                $row['numero_documento'] === null ? null : (string) $row['numero_documento'],
                $row['observaciones'] === null ? null : (string) $row['observaciones'],
                $row['sucursal_id'] === null ? null : (int) $row['sucursal_id'],
                (int) $row['id'],
            );
            $renewed = $current->renewedVersion($expiresAt, $issuedAt, $documentNumber, $notes);

            $branchId = $this->assertSubjectAndBranch($db, $companyId, $subjectType, $subjectId);
            $latestActive = $db->table('vencimientos')
                ->select('id')
                ->where('empresa_id', $companyId)
                ->where('tipo_vencimiento_id', (int) $row['tipo_vencimiento_id'])
                ->where($subjectField, $subjectId)
                ->where('activo', 1)
                ->where('deleted_at', null)
                ->orderBy('fecha_vencimiento', 'DESC')
                ->orderBy('id', 'DESC')
                ->get()->getRowArray();
            if ($latestActive === null || (int) $latestActive['id'] !== $expirationId) {
                throw new DomainException('Hay una versión activa más reciente. Recargá el listado antes de renovar.');
            }

            $duplicate = $db->table('vencimientos')
                ->where('empresa_id', $companyId)
                ->where('tipo_vencimiento_id', (int) $row['tipo_vencimiento_id'])
                ->where($subjectField, $subjectId)
                ->where('fecha_vencimiento', $renewed->expiresAt->format('Y-m-d'))
                ->where('activo', 1)
                ->where('id !=', $expirationId)
                ->where('deleted_at', null)
                ->countAllResults() > 0;
            if ($duplicate) {
                throw new DomainException('Ya existe una versión activa de este vencimiento para la nueva fecha.');
            }

            $now = date('Y-m-d H:i:s');
            $db->transBegin();
            try {
                $db->table('vencimientos')->insert([
                    'empresa_id' => $companyId,
                    'sucursal_id' => $branchId,
                    'tipo_vencimiento_id' => $renewed->typeId,
                    'sujeto_tipo' => $renewed->subjectType->value,
                    'equipo_id' => $subjectType === ExpirationSubjectType::EQUIPMENT ? $subjectId : null,
                    'empleado_id' => $subjectType === ExpirationSubjectType::EMPLOYEE ? $subjectId : null,
                    'fecha_emision' => $renewed->issuedAt?->format('Y-m-d'),
                    'fecha_vencimiento' => $renewed->expiresAt->format('Y-m-d'),
                    'numero_documento' => $renewed->documentNumber,
                    'observaciones' => $renewed->notes,
                    'origen' => 'MANUAL',
                    'importacion_id' => null,
                    'activo' => 1,
                    'created_by' => $actor->userId(),
                    'updated_by' => $actor->userId(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $newExpirationId = (int) $db->insertID();

                (new \App\Infrastructure\Expirations\CodeIgniterExpirationActiveVersionManager($db))->reconcile(
                    $companyId,
                    $renewed->typeId,
                    $subjectType,
                    $subjectId,
                    $actor->userId(),
                );

                $newVersionIsActive = $db->table('vencimientos')
                    ->where('empresa_id', $companyId)
                    ->where('id', $newExpirationId)
                    ->where('activo', 1)
                    ->where('deleted_at', null)
                    ->countAllResults() === 1;
                if (! $newVersionIsActive) {
                    throw new \RuntimeException('La nueva versión del vencimiento no quedó activa.');
                }

                if (! $db->transStatus()) {
                    throw new \RuntimeException('La transacción de renovación falló.');
                }
                $db->transCommit();
            } catch (Throwable $exception) {
                $db->transRollback();
                throw $exception;
            }

            return redirect()->to($returnTo)->with('success', 'Vencimiento renovado. La vigencia anterior quedó conservada en el historial.');
        } catch (Throwable $exception) {
            return $this->failure($exception, $returnTo);
        }
    }

    public function approveRegularization(int $regularizationId): RedirectResponse
    {
        $returnTo = $this->returnTo();
        try {
            $actor = $this->actor();
            if (! $actor->hasPermission('equipos.editar')) {
                throw new DomainException('No tenés permiso para aprobar regularizaciones de vencimientos de equipos.');
            }
            $this->assertRegularizationInActorScope($actor, $regularizationId);

            $result = $this->regularizationReview()->approve(
                (int) $actor->companyId(),
                $regularizationId,
                (int) $actor->userId(),
                new DateTimeImmutable(),
            );

            return redirect()->to($returnTo)->with(
                'success',
                $result['status'] === 'YA_REVISADA'
                    ? 'La regularización ya había sido revisada; no se creó otra versión.'
                    : 'Regularización aprobada: se aplicó la nueva vigencia y la anterior quedó en el historial.',
            );
        } catch (Throwable $exception) {
            return $this->failure($exception, $returnTo);
        }
    }

    public function rejectRegularization(int $regularizationId): RedirectResponse
    {
        $returnTo = $this->returnTo();
        try {
            $actor = $this->actor();
            if (! $actor->hasPermission('equipos.editar')) {
                throw new DomainException('No tenés permiso para rechazar regularizaciones de vencimientos de equipos.');
            }
            $this->assertRegularizationInActorScope($actor, $regularizationId);

            $result = $this->regularizationReview()->reject(
                (int) $actor->companyId(),
                $regularizationId,
                (int) $actor->userId(),
                (string) $this->request->getPost('motivo'),
                new DateTimeImmutable(),
            );

            return redirect()->to($returnTo)->with(
                'success',
                $result['status'] === 'YA_REVISADA'
                    ? 'La regularización ya había sido revisada.'
                    : 'Regularización rechazada. El vencimiento vuelve a avisarse por los canales habituales.',
            );
        } catch (Throwable $exception) {
            return $this->failure($exception, $returnTo);
        }
    }

    public function downloadRegularizationAttachment(int $regularizationId): ResponseInterface
    {
        try {
            $actor = $this->actor();
            if (! $actor->hasPermission('equipos.editar')) {
                return $this->response->setStatusCode(403)->setContentType('text/plain')
                    ->setBody('No tenés permiso para descargar este adjunto.');
            }

            $companyId = (int) $actor->companyId();
            $allowedBranches = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
            $row = db_connect()->table('vencimiento_regularizacion_adjuntos a')
                ->select('a.ruta_archivo, a.nombre_original, a.mime_type, v.sucursal_id', false)
                ->join('vencimiento_regularizaciones r', 'r.id = a.regularizacion_id AND r.empresa_id = a.empresa_id', 'inner')
                ->join('vencimientos v', 'v.id = r.vencimiento_id AND v.empresa_id = r.empresa_id', 'inner')
                ->where('a.regularizacion_id', $regularizationId)
                ->where('a.empresa_id', $companyId)
                ->orderBy('a.id', 'ASC')
                ->get()->getRowArray();
            if ($row === null) {
                return $this->response->setStatusCode(404)->setContentType('text/plain')->setBody('El adjunto no existe.');
            }
            if ($allowedBranches !== null && $row['sucursal_id'] !== null && ! in_array((int) $row['sucursal_id'], $allowedBranches, true)) {
                return $this->response->setStatusCode(404)->setContentType('text/plain')->setBody('El adjunto no existe.');
            }

            $content = $this->regularizationAttachmentStorage()->read((string) $row['ruta_archivo']);
            $fileName = preg_replace('/["\r\n]/', '_', basename((string) $row['nombre_original']));

            return $this->response
                ->setHeader('Content-Type', (string) $row['mime_type'])
                ->setHeader('Content-Disposition', 'inline; filename="' . $fileName . '"')
                ->setHeader('Cache-Control', 'private, no-store')
                ->setBody($content);
        } catch (DomainException $exception) {
            return $this->response->setStatusCode(403)->setContentType('text/plain')->setBody($exception->getMessage());
        } catch (Throwable $exception) {
            log_message('error', 'Falló la descarga del adjunto de regularización {regularization}: {message}', [
                'regularization' => $regularizationId,
                'message' => $exception->getMessage(),
            ]);

            return $this->response->setStatusCode(404)->setContentType('text/plain')->setBody('El adjunto no está disponible.');
        }
    }

    private function assertRegularizationInActorScope(ActorContext $actor, int $regularizationId): void
    {
        if ($actor->hasAllCompanyBranches()) {
            return;
        }

        $context = (new \App\Infrastructure\Expirations\CodeIgniterExpirationRegularizationRepository(db_connect()))
            ->findReviewContext((int) $actor->companyId(), $regularizationId);
        if ($context === null) {
            return; // El caso de uso responde «no existe».
        }

        $branchId = $context['sucursal_id'] ?? null;
        if ($branchId !== null && ! in_array((int) $branchId, $actor->branchIds(), true)) {
            throw new DomainException('No tenés acceso a la sucursal de este equipo.');
        }
    }

    private function regularizationReview(): \App\Application\Expirations\ReviewExpirationRegularization
    {
        $db = db_connect();

        return new \App\Application\Expirations\ReviewExpirationRegularization(
            new \App\Infrastructure\Expirations\CodeIgniterExpirationRegularizationRepository($db),
            new \App\Infrastructure\Expirations\CodeIgniterExpirationVersionWriter($db),
            new \App\Infrastructure\Expirations\CodeIgniterExpirationUnitOfWork($db),
            new \App\Infrastructure\Audit\CodeIgniterAuditTrail($db),
        );
    }

    private function regularizationAttachmentStorage(): \App\Infrastructure\Assets\Attachment\LocalPrivateAttachmentStorage
    {
        $privateRoot = trim((string) env('uploads.privatePath', ''));

        return new \App\Infrastructure\Assets\Attachment\LocalPrivateAttachmentStorage(
            $privateRoot === '' ? null : rtrim($privateRoot, '\\/') . DIRECTORY_SEPARATOR . 'vencimientos',
            'vencimientos',
        );
    }

    /** @return list<array<string, mixed>> */
    private function pendingRegularizations(int $companyId, ?array $allowedBranches): array
    {
        try {
            $db = db_connect();
            if (! $db->tableExists('vencimiento_regularizaciones')) {
                return [];
            }
            $rows = (new \App\Infrastructure\Expirations\CodeIgniterExpirationRegularizationRepository($db))
                ->listPendingEquipment($companyId, $allowedBranches);
        } catch (Throwable $exception) {
            log_message('warning', 'No se pudieron cargar las regularizaciones pendientes: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return [];
        }

        return array_map(static function (array $row): array {
            $extraction = json_decode((string) ($row['datos_extraccion'] ?? ''), true);
            $extraction = is_array($extraction) ? $extraction : [];
            $warnings = is_array($extraction['advertencias'] ?? null) ? $extraction['advertencias'] : [];
            $equipment = trim((string) ($row['equipo_codigo'] ?? ''));
            $plate = trim((string) ($row['patente'] ?? ''));
            if ($plate !== '' && mb_strtoupper($plate) !== mb_strtoupper($equipment)) {
                $equipment .= ($equipment === '' ? '' : ' · ') . $plate;
            }
            $driverName = trim((string) ($row['empleado_nombre'] ?? '') . ' ' . (string) ($row['empleado_apellido'] ?? ''));
            $hasAttachment = ($row['attachment'] ?? null) !== null;

            return [
                'id' => (int) $row['id'],
                'equipment' => $equipment === '' ? 'Equipo #' . (int) ($row['vencimiento_id'] ?? 0) : $equipment,
                'typeName' => (string) ($row['tipo_nombre'] ?? ''),
                'currentExpiresAt' => isset($row['fecha_vencimiento_actual']) ? (string) $row['fecha_vencimiento_actual'] : null,
                'proposedExpiresAt' => (string) ($row['nueva_fecha_vencimiento'] ?? ''),
                'issuedAt' => $row['propuesta_fecha_emision'] ?? null,
                'documentNumber' => $row['propuesta_numero_documento'] ?? null,
                'driverName' => $driverName === '' ? '—' : $driverName,
                'proposedOn' => isset($row['fecha_regularizacion']) ? (string) $row['fecha_regularizacion'] : null,
                'warnings' => array_values(array_map(static fn ($w): string => (string) $w, $warnings)),
                'conditionalDeadline' => $extraction['plazo_condicional_leido'] ?? null,
                'hasAttachment' => $hasAttachment,
                'attachmentUrl' => $hasAttachment
                    ? base_url('mantenimiento/vencimientos/regularizaciones/' . (int) $row['id'] . '/adjunto')
                    : null,
                'approveUrl' => base_url('mantenimiento/vencimientos/regularizaciones/' . (int) $row['id'] . '/aprobar'),
                'rejectUrl' => base_url('mantenimiento/vencimientos/regularizaciones/' . (int) $row['id'] . '/rechazar'),
            ];
        }, $rows);
    }

    public function deactivate(int $expirationId): RedirectResponse
    {
        $returnTo = $this->returnTo();
        try {
            $actor = $this->actor();
            $companyId = (int) $actor->companyId();
            $db = db_connect();

            $row = $db->table('vencimientos')
                ->select('id, sujeto_tipo')
                ->where('empresa_id', $companyId)
                ->where('id', $expirationId)
                ->where('deleted_at', null)
                ->get()->getRowArray();
            if ($row === null) {
                throw new DomainException('El vencimiento no existe.');
            }

            $this->assertCanEdit($actor, ExpirationSubjectType::from((string) $row['sujeto_tipo']));
            $db->table('vencimientos')
                ->where('empresa_id', $companyId)
                ->where('id', $expirationId)
                ->update([
                    'activo' => 0,
                    'updated_by' => $actor->userId(),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            return redirect()->to($returnTo)->with('success', 'Vencimiento retirado del circuito activo.');
        } catch (Throwable $exception) {
            return $this->failure($exception, $returnTo);
        }
    }

    private function actor(): ActorContext
    {
        $actor = (new SessionActorContext())->current();
        if ($actor === null || $actor->isSuperAdmin() || $actor->companyId() === null) {
            throw new DomainException('La operación requiere un usuario de empresa.');
        }
        return $actor;
    }

    private function assertCanEditAny(ActorContext $actor): void
    {
        if (! $actor->hasPermission('equipos.editar') && ! $actor->hasPermission('empleados.editar')) {
            throw new DomainException('No tenés permiso para administrar vencimientos.');
        }
    }

    private function assertCanEdit(ActorContext $actor, ExpirationSubjectType $subjectType): void
    {
        $permission = $subjectType === ExpirationSubjectType::EQUIPMENT ? 'equipos.editar' : 'empleados.editar';
        if (! $actor->hasPermission($permission)) {
            throw new DomainException('No tenés permiso para editar vencimientos de este tipo de sujeto.');
        }
    }

    private function subjectType(): ExpirationSubjectType
    {
        return match (mb_strtoupper(trim((string) $this->request->getPost('sujeto_tipo')))) {
            'EQUIPO' => ExpirationSubjectType::EQUIPMENT,
            'EMPLEADO' => ExpirationSubjectType::EMPLOYEE,
            default => throw new DomainException('El sujeto debe ser EQUIPO o EMPLEADO.'),
        };
    }

    private function assertSubjectAndBranch($db, int $companyId, ExpirationSubjectType $subjectType, int $subjectId): ?int
    {
        if ($subjectType === ExpirationSubjectType::EQUIPMENT) {
            $row = $db->table('equipos')->select('sucursal_id')
                ->where('empresa_id', $companyId)
                ->where('id', $subjectId)
                ->where('estado', 'ACTIVO')
                ->where('deleted_at', null)
                ->get()->getRowArray();
            if ($row === null) {
                throw new DomainException('El equipo no existe o está inactivo.');
            }
            return (int) $row['sucursal_id'];
        }

        if ($db->table('empleados')
            ->where('empresa_id', $companyId)
            ->where('id', $subjectId)
            ->where('activo', 1)
            ->where('deleted_at', null)
            ->countAllResults() === 0) {
            throw new DomainException('El empleado no existe o está dado de baja.');
        }

        return null;
    }

    private function typeApplies(string $appliesTo, ExpirationSubjectType $subjectType): bool
    {
        $appliesTo = mb_strtoupper(trim($appliesTo));
        if (in_array($appliesTo, ['AMBOS', 'BOTH'], true)) {
            return true;
        }
        return $subjectType === ExpirationSubjectType::EQUIPMENT
            ? $appliesTo === 'EQUIPO'
            : in_array($appliesTo, ['EMPLEADO', 'EMPLOYEE'], true);
    }

    private function positiveInt(string $field, string $label): int
    {
        $value = (int) $this->request->getPost($field);
        if ($value <= 0) {
            throw new DomainException('Seleccioná un ' . $label . ' válido.');
        }
        return $value;
    }

    private function requiredDate(string $field): DateTimeImmutable
    {
        $value = trim((string) $this->request->getPost($field));
        if ($value === '') {
            throw new DomainException('La fecha de vencimiento es obligatoria.');
        }
        return $this->parseDate($value)
            ?? throw new DomainException('Usá día/mes/año (DD/MM/AAAA), por ejemplo 12/10/2027.');
    }

    private function optionalDate(string $field): ?DateTimeImmutable
    {
        $value = trim((string) $this->request->getPost($field));
        if ($value === '') {
            return null;
        }
        return $this->parseDate($value)
            ?? throw new DomainException('Usá día/mes/año (DD/MM/AAAA), por ejemplo 12/10/2027.');
    }

    private function parseDate(string $value): ?DateTimeImmutable
    {
        foreach (['!d/m/Y', '!Y-m-d'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                $expected = ltrim($format, '!');
                if ($date->format($expected) === $value) {
                    return $date;
                }
            }
        }

        return null;
    }

    private function nullable(string $field, int $max): ?string
    {
        $value = trim((string) $this->request->getPost($field));
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $max) {
            throw new DomainException('El valor de ' . $field . ' supera el máximo permitido.');
        }
        return $value;
    }

    private function returnTo(): string
    {
        $value = trim((string) $this->request->getPost('return_to'));
        if ($value === '' || ! str_starts_with($value, '/mantenimiento') || str_starts_with($value, '//')) {
            return '/mantenimiento';
        }
        return $value;
    }

    private function failure(Throwable $exception, string $returnTo): RedirectResponse
    {
        if (! $exception instanceof DomainException) {
            log_message('error', 'Falló la gestión de vencimientos: {message}', ['message' => $exception->getMessage()]);
        }
        return redirect()->to($returnTo)
            ->withInput()
            ->with('error', $exception instanceof DomainException ? $exception->getMessage() : 'No se pudo completar la operación de vencimientos.');
    }
}
