<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use InvalidArgumentException;

/**
 * Datos de exportación listos para presentar a la autoridad de aplicación.
 *
 * Son primitivos y strings con el formato del contrato del portal: la
 * descripción de cada ítem viaja en texto plano y los importes con la escala
 * que espera ARCA. No conoce CodeIgniter ni el objeto de dominio.
 */
final readonly class ExportacionParaAutorizar
{
    /**
     * @param list<array{descripcion:string,cantidad:string,precioUnitario:string,umed:int,codigo:?string,bonificacion:string}> $items
     */
    public function __construct(
        public int $tipoExpo,
        public int $dstCmp,
        public string $domicilioCliente,
        public ?string $cuitPaisCliente,
        public ?string $idImpositivo,
        public string $formaPago,
        public ?string $incoterms,
        public ?string $incotermsDs,
        public int $idiomaCbte,
        public ?string $fechaPago,
        public string $permisoExistente,
        public array $items,
        public ?string $dstCmpNombre = null,
    ) {
        if (! in_array($tipoExpo, [1, 2, 4], true)) {
            throw new InvalidArgumentException('El tipo de exportacion debe ser 1 (bienes), 2 (servicios) o 4 (otros).');
        }

        if ($dstCmp <= 0) {
            throw new InvalidArgumentException('El pais destino de la exportacion debe ser valido.');
        }

        if (trim($domicilioCliente) === '') {
            throw new InvalidArgumentException('El domicilio del cliente en el exterior es obligatorio.');
        }

        if (($cuitPaisCliente === null || trim($cuitPaisCliente) === '')
            && ($idImpositivo === null || trim($idImpositivo) === '')
        ) {
            throw new InvalidArgumentException('La exportacion necesita CUIT del pais o identificador impositivo.');
        }

        if (trim($formaPago) === '') {
            throw new InvalidArgumentException('La forma de pago de la exportacion es obligatoria.');
        }

        if ($items === []) {
            throw new InvalidArgumentException('La exportacion necesita al menos un item.');
        }
    }
}
