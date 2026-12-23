<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

/**
 * Datos fiscales mínimos del receptor, leídos del padrón compartido de
 * clientes y siempre dentro de la empresa del actor.
 *
 * Que los campos sean null no es un dato incompleto que se complete al
 * emitir: un cliente sin tipo de documento o sin condición de IVA no puede
 * ser receptor (bloqueante D4). La validación final vive en el caso de uso.
 */
final readonly class ClienteFiscal
{
    public function __construct(
        public int $id,
        public string $nombre,
        public ?string $identificacionFiscal,
        public ?int $identificacionFiscalTipo,
        public ?int $condicionIvaReceptorId,
        public ?string $paisExportacionCodigo = null,
        public ?string $paisExportacionNombre = null,
        public ?string $domicilioExportacion = null,
        public ?string $direccion = null,
        public ?string $cuitPaisCliente = null,
        public ?string $idImpositivoExtranjero = null,
    ) {
    }
}
