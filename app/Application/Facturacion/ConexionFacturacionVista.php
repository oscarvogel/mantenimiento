<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

/**
 * Vista enmascarada de la conexión de facturación de una empresa.
 *
 * Nunca lleva la API key ni su valor cifrado: la consulta que la arma ni
 * siquiera descifra. `tieneApiKey` alcanza para que la pantalla sepa si hay
 * una clave guardada y si el campo puede quedar vacío para conservarla.
 */
final readonly class ConexionFacturacionVista
{
    public function __construct(
        public ?int $id,
        public string $baseUrl,
        public string $ambiente,
        public int $timeoutSegundos,
        public ?string $cuitEmisor,
        public bool $activo,
        public bool $tieneApiKey,
        public ?string $actualizadoEn,
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'base_url' => $this->baseUrl,
            'ambiente' => $this->ambiente,
            'timeout_segundos' => $this->timeoutSegundos,
            'cuit_emisor' => $this->cuitEmisor,
            'activo' => $this->activo,
            'tiene_api_key' => $this->tieneApiKey,
            'actualizado_en' => $this->actualizadoEn,
        ];
    }
}
