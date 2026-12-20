<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

/**
 * Datos ya validados y normalizados de la conexión de facturación.
 *
 * La validación de formato vive en el caso de uso; este DTO es lo que el
 * adaptador persiste. `apiKey === null` significa «conservar la clave
 * guardada» y solo es válido si ya existe una fila.
 */
final readonly class ConexionFacturacionInput
{
    public function __construct(
        public string $baseUrl,
        public string $ambiente,
        #[\SensitiveParameter]
        public ?string $apiKey,
        public int $timeoutSegundos = 60,
        public ?string $cuitEmisor = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function __debugInfo(): array
    {
        return [
            'baseUrl' => $this->baseUrl,
            'ambiente' => $this->ambiente,
            'apiKey' => $this->apiKey === null ? null : '***',
            'timeoutSegundos' => $this->timeoutSegundos,
            'cuitEmisor' => $this->cuitEmisor,
        ];
    }
}
