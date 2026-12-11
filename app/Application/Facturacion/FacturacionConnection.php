<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use InvalidArgumentException;

/**
 * Conexion de una empresa con la API de facturacion del Portal Vogel.
 *
 * La API key llega ya descifrada desde infraestructura: es el unico momento
 * en que el secreto sale de la capa de persistencia, y viaja dentro de este
 * DTO hacia el gateway. Nunca se loguea ni forma parte de un resultado.
 */
final readonly class FacturacionConnection
{
    /** @var list<string> */
    public const AMBIENTES = ['homologacion', 'produccion'];

    public function __construct(
        public string $baseUrl,
        public string $ambiente,
        #[\SensitiveParameter]
        public string $apiKey,
        public int $timeoutSegundos = 60,
        public ?string $cuitEmisor = null,
    ) {
        if (trim($baseUrl) === '') {
            throw new InvalidArgumentException('La URL base de la conexion de facturacion es obligatoria.');
        }

        if (! in_array($ambiente, self::AMBIENTES, true)) {
            throw new InvalidArgumentException('El ambiente de facturacion debe ser homologacion o produccion.');
        }

        if (trim($apiKey) === '') {
            throw new InvalidArgumentException('La conexion de facturacion no tiene clave de API.');
        }

        if ($timeoutSegundos < 1) {
            throw new InvalidArgumentException('El timeout de la conexion de facturacion debe ser positivo.');
        }

        $cuitEmisor = $cuitEmisor === null ? null : trim($cuitEmisor);
        if ($cuitEmisor !== null && preg_match('/^\d{11}$/', $cuitEmisor) !== 1) {
            throw new InvalidArgumentException('El CUIT del certificado del emisor debe tener 11 dígitos.');
        }
    }

    /**
     * La clave nunca aparece en volcados (`var_dump`, `print_r`): el secreto
     * solo se usa en el header `X-API-Key` hacia el portal.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'baseUrl' => $this->baseUrl,
            'ambiente' => $this->ambiente,
            'apiKey' => '***',
            'timeoutSegundos' => $this->timeoutSegundos,
            'cuitEmisor' => $this->cuitEmisor,
        ];
    }
}
