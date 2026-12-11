<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Resultado de una operacion ante ARCA, a traves del portal de facturacion.
 *
 * Un rechazo no es una excepcion: es un resultado valido con codigo y mensaje,
 * porque el sistema lo tiene que mostrar al operador y guardarlo en la traza.
 * Lo mismo vale para un comprobante pendiente de procesamiento y para un
 * error del portal sin CAE: en ese caso no hay comprobante emitido y se
 * puede volver a emitir con una referencia nueva.
 *
 * El `numero` lo asigna ARCA y llega en este resultado: Mantenimiento no lo
 * conoce antes de autorizar.
 */
final readonly class AutorizacionResult
{
    public const ESTADO_AUTORIZADO = 'AUTORIZADO';
    public const ESTADO_RECHAZADO = 'RECHAZADO';
    public const ESTADO_PENDIENTE = 'PENDIENTE';
    public const ESTADO_ERROR = 'ERROR';

    /** @var string Estado del comprobante: AUTORIZADO, RECHAZADO, PENDIENTE o ERROR. */
    public string $estado;

    /**
     * @param list<string> $observaciones
     */
    public function __construct(
        public bool $aprobado,
        public ?string $cae = null,
        public ?DateTimeImmutable $caeVencimiento = null,
        public ?string $codigo = null,
        public ?string $mensaje = null,
        ?string $estado = null,
        public ?int $numero = null,
        public ?string $referenciaExterna = null,
        public array $observaciones = [],
    ) {
        $estado ??= $aprobado ? self::ESTADO_AUTORIZADO : self::ESTADO_RECHAZADO;

        if (! in_array($estado, [self::ESTADO_AUTORIZADO, self::ESTADO_RECHAZADO, self::ESTADO_PENDIENTE, self::ESTADO_ERROR], true)) {
            throw new InvalidArgumentException('El estado de la autorizacion debe ser AUTORIZADO, RECHAZADO, PENDIENTE o ERROR.');
        }

        if ($aprobado !== ($estado === self::ESTADO_AUTORIZADO)) {
            throw new InvalidArgumentException('El estado de la autorizacion contradice al indicador de aprobacion.');
        }

        $this->estado = $estado;
    }

    public function rechazado(): bool
    {
        return $this->estado === self::ESTADO_RECHAZADO;
    }

    public function pendiente(): bool
    {
        return $this->estado === self::ESTADO_PENDIENTE;
    }

    public function error(): bool
    {
        return $this->estado === self::ESTADO_ERROR;
    }
}
