<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Audit\AuditAction;
use App\Application\Audit\AuditEntry;
use App\Application\Audit\AuditScope;
use App\Application\Audit\Port\AuditTrail;
use App\Application\Facturacion\Port\FacturacionConnectionSettings;
use App\Application\Facturacion\Port\FacturacionUnitOfWork;
use App\Application\Identity\ActorContext;
use DomainException;
use InvalidArgumentException;

/**
 * Guarda la conexión con el Portal Vogel de la empresa del actor.
 *
 * Reemplaza al comando `facturacion:conexion` en entornos sin CLI (Ferozo):
 * mismas reglas de validación, la clave viaja cifrada y nunca se registra. La
 * auditoría (`facturacion.conexion_guardada`) se escribe en la misma
 * transacción que el guardado, con antes/después sin la clave: si la auditoría
 * falla, no queda nada guardado.
 */
final class GuardarConexionFacturacion
{
    public function __construct(
        private readonly FacturacionConnectionSettings $conexiones,
        private readonly FacturacionUnitOfWork $unitOfWork,
        private readonly AuditTrail $audit,
    ) {
    }

    /**
     * @param array<string,mixed> $input Claves del formulario: base_url,
     *                                   ambiente, api_key, timeout_segundos y
     *                                   cuit_emisor.
     */
    public function execute(ActorContext $actor, array $input): void
    {
        $companyId = FacturacionAccess::configure($actor);

        $baseUrl = trim((string) ($input['base_url'] ?? ''));
        $ambiente = trim((string) ($input['ambiente'] ?? ''));
        $apiKey = trim((string) ($input['api_key'] ?? ''));
        $timeoutCrudo = $input['timeout_segundos'] ?? null;
        $cuitCrudo = preg_replace('/\D+/', '', trim((string) ($input['cuit_emisor'] ?? ''))) ?? '';

        if ($baseUrl === '') {
            throw new DomainException('Indicá la URL base del Portal Vogel.');
        }

        if (preg_match('/\s/', $baseUrl) === 1 || ! str_starts_with(strtolower($baseUrl), 'https://')) {
            throw new DomainException('La URL base debe empezar con https:// y no tener espacios.');
        }

        if (filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            throw new DomainException('La URL base del Portal Vogel no es válida.');
        }

        if (! in_array($ambiente, FacturacionConnection::AMBIENTES, true)) {
            throw new DomainException('Elegí el ambiente: homologación o producción.');
        }

        $timeout = 60;
        if ($timeoutCrudo !== null && trim((string) $timeoutCrudo) !== '') {
            $timeoutValidado = filter_var(trim((string) $timeoutCrudo), FILTER_VALIDATE_INT);
            if ($timeoutValidado === false || $timeoutValidado < 1) {
                throw new DomainException('El timeout debe ser un entero positivo en segundos.');
            }
            $timeout = $timeoutValidado;
        }

        $cuitEmisor = null;
        if ($cuitCrudo !== '') {
            if (preg_match('/^\d{11}$/', $cuitCrudo) !== 1) {
                throw new DomainException('El CUIT del certificado emisor debe tener 11 dígitos.');
            }
            $cuitEmisor = $cuitCrudo;
        }

        $before = $this->conexiones->vista($companyId);
        $conservaClave = $apiKey === '' && $before !== null && $before->tieneApiKey;

        if ($apiKey === '' && ! $conservaClave) {
            throw new DomainException('Indicá la clave de API del Portal Vogel.');
        }

        // Misma validación que el DTO que usa el gateway: si se conserva la
        // clave guardada se valida con una clave centinela, que nunca se
        // persiste (el adaptador guarda la cifrada que ya existe).
        try {
            new FacturacionConnection(
                $baseUrl,
                $ambiente,
                $apiKey === '' ? 'clave-conservada' : $apiKey,
                $timeout,
                $cuitEmisor,
            );
        } catch (InvalidArgumentException $exception) {
            throw new DomainException($exception->getMessage(), previous: $exception);
        }

        $datos = new ConexionFacturacionInput(
            baseUrl: $baseUrl,
            ambiente: $ambiente,
            apiKey: $apiKey === '' ? null : $apiKey,
            timeoutSegundos: $timeout,
            cuitEmisor: $cuitEmisor,
        );

        $this->unitOfWork->transactional(function () use ($actor, $companyId, $datos, $before, $apiKey): void {
            $this->conexiones->guardar($companyId, $datos);

            $after = $this->conexiones->vista($companyId);
            $entityId = $after?->id ?? $before?->id ?? $companyId;

            $this->audit->record(new AuditEntry(
                scope: AuditScope::EMPRESA,
                companyId: $companyId,
                branchId: null,
                action: AuditAction::FACTURACION_CONEXION_GUARDADA,
                entity: 'facturacion_conexiones',
                entityId: (string) $entityId,
                actorUserId: $actor->userId(),
                actorCompanyId: $actor->companyId(),
                before: $before === null ? null : $this->auditar($before, false),
                after: $after === null ? null : $this->auditar($after, $apiKey !== ''),
            ));
        });
    }

    /** @return array<string,mixed> */
    private function auditar(ConexionFacturacionVista $vista, bool $claveActualizada): array
    {
        return [
            'base_url' => $vista->baseUrl,
            'ambiente' => $vista->ambiente,
            'timeout_segundos' => $vista->timeoutSegundos,
            'cuit_emisor' => $vista->cuitEmisor,
            'activo' => $vista->activo,
            // Sin la clave y con nombres que el sanitizador de auditoria no
            // enmascara: alcanza para saber si habia y si cambio.
            'clave_configurada' => $vista->tieneApiKey,
            'clave_actualizada' => $claveActualizada,
        ];
    }
}
