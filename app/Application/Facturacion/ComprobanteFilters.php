<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

/**
 * Filtros y paginación del listado de comprobantes de venta.
 *
 * El texto busca por nombre de cliente, número autorizado por ARCA o
 * referencia externa. Los valores inválidos se descartan en vez de viajar a la
 * consulta: un `tipo` o un `estado` que no existe no puede ampliar el
 * resultado.
 */
final class ComprobanteFilters
{
    public const ESTADOS = ['BORRADOR', 'AUTORIZADO', 'RECHAZADO', 'PENDIENTE', 'ERROR'];

    /** Tipos que la pantalla de H3a permite emitir. */
    public const TIPOS_EMITIBLES = [1, 6, 11, 19];

    public const TIPOS = [
        1 => 'Factura A',
        6 => 'Factura B',
        11 => 'Factura C',
        19 => 'Factura E',
    ];

    public readonly ?string $search;
    public readonly ?int $tipo;
    public readonly ?string $estado;
    public readonly ?string $from;
    public readonly ?string $to;
    public readonly int $page;
    public readonly int $perPage;

    public function __construct(
        ?string $search = null,
        ?int $tipo = null,
        ?string $estado = null,
        ?string $from = null,
        ?string $to = null,
        int $page = 1,
        int $perPage = 10,
    ) {
        $search = $search === null ? null : trim($search);
        $estado = $estado === null ? null : strtoupper(trim($estado));

        $this->search = $search === null || $search === '' ? null : mb_substr($search, 0, 120);
        $this->tipo = $tipo !== null && isset(self::TIPOS[$tipo]) ? $tipo : null;
        $this->estado = in_array($estado, self::ESTADOS, true) ? $estado : null;
        $this->from = $from !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1 ? $from : null;
        $this->to = $to !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1 ? $to : null;
        $this->page = max(1, $page);
        $this->perPage = max(1, min(100, $perPage));
    }

    /** @return array<string,string|int|null> */
    public function toQuery(): array
    {
        return [
            'q' => $this->search,
            'tipo' => $this->tipo,
            'estado' => $this->estado,
            'desde' => $this->from,
            'hasta' => $this->to,
        ];
    }
}
