<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Audit\AuditAction;
use App\Application\Audit\AuditEntry;
use App\Application\Audit\AuditScope;
use App\Application\Audit\Port\AuditTrail;
use App\Application\Facturacion\Port\EmisorFiscalStore;
use App\Application\Facturacion\Port\FacturacionUnitOfWork;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\CatalogoFiscal;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;

/**
 * Guarda los datos fiscales del emisor de la empresa del actor.
 *
 * Los obligatorios son CUIT (11 dígitos, normalizado), razón social, domicilio,
 * localidad, provincia, código postal y condición de IVA dentro de las
 * condiciones de ARCA. La auditoría (`facturacion.emisor_guardado`) viaja en la
 * misma transacción que el guardado.
 */
final class GuardarEmisorFiscal
{
    /** @var array<string,int> Límites de largo de las columnas de `facturacion_emisores`. */
    private const LIMITES = [
        'razon_social' => 180,
        'domicilio' => 240,
        'localidad' => 120,
        'provincia' => 120,
        'codigo_postal' => 20,
        'ingresos_brutos' => 40,
        'nombre_fantasia' => 180,
    ];

    public function __construct(
        private readonly EmisorFiscalStore $emisores,
        private readonly FacturacionUnitOfWork $unitOfWork,
        private readonly AuditTrail $audit,
    ) {
    }

    /**
     * @param array<string,mixed> $input Claves del formulario con los nombres
     *                                   de las columnas de `facturacion_emisores`.
     */
    public function execute(ActorContext $actor, array $input): void
    {
        $companyId = FacturacionAccess::configure($actor);

        $cuit = preg_replace('/\D+/', '', trim((string) ($input['cuit'] ?? ''))) ?? '';
        if (preg_match('/^\d{11}$/', $cuit) !== 1) {
            throw new DomainException('El CUIT del emisor debe tener 11 dígitos.');
        }

        $razonSocial = $this->obligatorio($input, 'razon_social', 'la razón social');
        $domicilio = $this->obligatorio($input, 'domicilio', 'el domicilio fiscal');
        $localidad = $this->obligatorio($input, 'localidad', 'la localidad');
        $provincia = $this->obligatorio($input, 'provincia', 'la provincia');
        $codigoPostal = $this->obligatorio($input, 'codigo_postal', 'el código postal');

        $nombreFantasia = $this->opcional($input, 'nombre_fantasia');
        $ingresosBrutos = $this->opcional($input, 'ingresos_brutos');

        foreach ([
            'razon_social' => $razonSocial,
            'domicilio' => $domicilio,
            'localidad' => $localidad,
            'provincia' => $provincia,
            'codigo_postal' => $codigoPostal,
            'ingresos_brutos' => $ingresosBrutos,
            'nombre_fantasia' => $nombreFantasia,
        ] as $campo => $valor) {
            if ($valor !== null && mb_strlen($valor) > self::LIMITES[$campo]) {
                throw new DomainException('El campo ' . $campo . ' supera el largo permitido (' . self::LIMITES[$campo] . ' caracteres).');
            }
        }

        $condicionCruda = trim((string) ($input['condicion_iva_id'] ?? ''));
        $condicionIvaId = $condicionCruda === '' ? false : filter_var($condicionCruda, FILTER_VALIDATE_INT);
        if ($condicionIvaId === false || ! isset(CatalogoFiscal::CONDICIONES_IVA[$condicionIvaId])) {
            throw new DomainException('Elegí una condición de IVA válida para el emisor.');
        }

        $inicioActividades = $this->opcional($input, 'inicio_actividades');
        if ($inicioActividades !== null) {
            $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $inicioActividades);
            $errores = DateTimeImmutable::getLastErrors();
            if ($fecha === false || $fecha->format('Y-m-d') !== $inicioActividades
                || ($errores !== false && ($errores['warning_count'] > 0 || $errores['error_count'] > 0))) {
                throw new DomainException('El inicio de actividades no es una fecha válida.');
            }
        }

        try {
            $emisor = new EmisorFiscal(
                cuit: $cuit,
                razonSocial: $razonSocial,
                nombreFantasia: $nombreFantasia,
                domicilio: $domicilio,
                localidad: $localidad,
                provincia: $provincia,
                codigoPostal: $codigoPostal,
                condicionIvaId: $condicionIvaId,
                ingresosBrutos: $ingresosBrutos,
                inicioActividades: $inicioActividades,
            );
        } catch (InvalidArgumentException $exception) {
            throw new DomainException($exception->getMessage(), previous: $exception);
        }

        $before = $this->emisores->find($companyId);

        $this->unitOfWork->transactional(function () use ($actor, $companyId, $emisor, $before): void {
            $this->emisores->save($companyId, $emisor);

            $this->audit->record(new AuditEntry(
                scope: AuditScope::EMPRESA,
                companyId: $companyId,
                branchId: null,
                action: AuditAction::FACTURACION_EMISOR_GUARDADO,
                entity: 'facturacion_emisores',
                entityId: (string) $companyId,
                actorUserId: $actor->userId(),
                actorCompanyId: $actor->companyId(),
                before: $before === null ? null : $this->auditar($before),
                after: $this->auditar($emisor),
            ));
        });
    }

    /** @param array<string,mixed> $input */
    private function obligatorio(array $input, string $campo, string $etiqueta): string
    {
        $valor = trim((string) ($input[$campo] ?? ''));
        if ($valor === '') {
            throw new DomainException('Completá ' . $etiqueta . ' del emisor fiscal.');
        }

        return $valor;
    }

    /** @param array<string,mixed> $input */
    private function opcional(array $input, string $campo): ?string
    {
        $valor = trim((string) ($input[$campo] ?? ''));

        return $valor === '' ? null : $valor;
    }

    /** @return array<string,mixed> */
    private function auditar(EmisorFiscal $emisor): array
    {
        return [
            'cuit' => $emisor->cuit,
            'razon_social' => $emisor->razonSocial,
            'nombre_fantasia' => $emisor->nombreFantasia,
            'domicilio' => $emisor->domicilio,
            'localidad' => $emisor->localidad,
            'provincia' => $emisor->provincia,
            'codigo_postal' => $emisor->codigoPostal,
            'condicion_iva_id' => $emisor->condicionIvaId,
            'ingresos_brutos' => $emisor->ingresosBrutos,
            'inicio_actividades' => $emisor->inicioActividades,
        ];
    }
}
