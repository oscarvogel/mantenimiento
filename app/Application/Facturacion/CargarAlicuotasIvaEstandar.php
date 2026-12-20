<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Audit\AuditAction;
use App\Application\Audit\AuditEntry;
use App\Application\Audit\AuditScope;
use App\Application\Audit\Port\AuditTrail;
use App\Application\Facturacion\Port\AlicuotaIvaAdmin;
use App\Application\Facturacion\Port\FacturacionUnitOfWork;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\AlicuotasIvaEstandar;

/**
 * Carga las alícuotas estándar de ARCA que falten para la empresa del actor.
 *
 * Es idempotente: una segunda corrida no duplica filas y no audita nada
 * (`facturacion.alicuotas_cargadas` solo se registra si insertó alguna).
 */
final class CargarAlicuotasIvaEstandar
{
    public function __construct(
        private readonly AlicuotaIvaAdmin $alicuotas,
        private readonly FacturacionUnitOfWork $unitOfWork,
        private readonly AuditTrail $audit,
    ) {
    }

    public function execute(ActorContext $actor): int
    {
        $companyId = FacturacionAccess::configure($actor);

        return $this->unitOfWork->transactional(function () use ($actor, $companyId): int {
            $insertadas = $this->alicuotas->cargarEstandares($companyId, AlicuotasIvaEstandar::ALICUOTAS);

            if ($insertadas > 0) {
                $this->audit->record(new AuditEntry(
                    scope: AuditScope::EMPRESA,
                    companyId: $companyId,
                    branchId: null,
                    action: AuditAction::FACTURACION_ALICUOTAS_CARGADAS,
                    entity: 'facturacion_referencias_contables',
                    entityId: (string) $companyId,
                    actorUserId: $actor->userId(),
                    actorCompanyId: $actor->companyId(),
                    before: null,
                    after: ['insertadas' => $insertadas],
                ));
            }

            return $insertadas;
        });
    }
}
