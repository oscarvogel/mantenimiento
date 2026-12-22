<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Facturacion;

use App\Application\Facturacion\ComprobanteFilters;
use App\Application\Facturacion\GetComprobanteFicha;
use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Identity\ActorContext;
use PHPUnit\Framework\TestCase;

final class GetComprobanteFichaTest extends TestCase
{
    public function testLasObservacionesSeMuestranJuntoAlResultadoDeArca(): void
    {
        $ficha = (new GetComprobanteFicha(new FichaStubReadModel()))->execute($this->actor(), 5);

        self::assertSame('<u>Conforme</u>', $ficha['observaciones'], 'Las observaciones del usuario no se anulan cuando hay resultado.');
        self::assertSame('El comprobante no cumple con los requisitos.', $ficha['resultado']['detalle']);
        self::assertSame('10016', $ficha['resultado']['codigo']);
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 7, false, true, [], ['facturacion.ver'], []);
    }
}

final class FichaStubReadModel implements ComprobanteReadModel
{
    public function list(int $companyId, ComprobanteFilters $filters): array
    {
        return ['rows' => [], 'pagination' => ['page' => 1, 'perPage' => 10, 'total' => 0, 'totalPages' => 1]];
    }

    public function find(int $companyId, int $comprobanteId): ?array
    {
        return [
            'id' => 5,
            'estado' => 'RECHAZADO',
            'numero' => null,
            'cae' => null,
            'observaciones' => '<u>Conforme</u>',
            'codigo_resultado' => '10016',
            'historial' => [[
                'id' => 1,
                'estado' => 'RECHAZADO',
                'codigo' => '10016',
                'detalle' => 'El comprobante no cumple con los requisitos.',
            ]],
            'renglones' => [],
        ];
    }

    public function searchClientes(int $companyId, string $term, int $limit = 20): array
    {
        return [];
    }

    public function cliente(int $companyId, int $clienteId): ?array
    {
        return null;
    }

    public function alicuotas(int $companyId): array
    {
        return [];
    }

    public function alicuota(int $companyId, int $alicuotaId): ?array
    {
        return null;
    }
}
