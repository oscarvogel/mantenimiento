<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Facturacion;

use App\Application\Facturacion\ComprobanteFilters;
use App\Application\Facturacion\FacturacionConnection;
use App\Application\Facturacion\GetComprobanteFicha;
use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Identity\ActorContext;
use PHPUnit\Framework\TestCase;
use Tests\Support\Facturacion\InMemoryFacturacionConnectionStore;

final class GetComprobanteFichaTest extends TestCase
{
    public function testLasObservacionesSeMuestranJuntoAlResultadoDeArca(): void
    {
        $ficha = (new GetComprobanteFicha(new FichaStubReadModel()))->execute($this->actor(), 5);

        self::assertSame('<u>Conforme</u>', $ficha['observaciones'], 'Las observaciones del usuario no se anulan cuando hay resultado.');
        self::assertSame('El comprobante no cumple con los requisitos.', $ficha['resultado']['detalle']);
        self::assertSame('10016', $ficha['resultado']['codigo']);
    }

    public function testPendienteNoRecibidaHabilitaReintentarYDescartarConElAmbienteDeLaConexion(): void
    {
        $conexiones = new InMemoryFacturacionConnectionStore();
        $conexiones->registrar(7, new FacturacionConnection('https://portal.example.test', 'produccion', 'sk-test'));

        $ficha = (new GetComprobanteFicha(
            new FichaStubReadModel(['estado' => 'PENDIENTE', 'codigo_resultado' => 'NO_RECIBIDA']),
            null,
            null,
            $conexiones,
        ))->execute($this->actor(['facturacion.ver', 'facturacion.emitir']), 5);

        self::assertTrue($ficha['puedeConsultar']);
        self::assertTrue($ficha['puedeReintentar']);
        self::assertTrue($ficha['puedeDescartar']);
        self::assertSame('produccion', $ficha['ambiente']);
    }

    public function testPendienteInciertaOUnViewerNoOfrecenDescartar(): void
    {
        $incierta = (new GetComprobanteFicha(
            new FichaStubReadModel(['estado' => 'PENDIENTE', 'codigo_resultado' => 'EMISION_INCIERTA']),
        ))->execute($this->actor(['facturacion.ver', 'facturacion.emitir']), 5);

        self::assertTrue($incierta['puedeReintentar']);
        self::assertFalse($incierta['puedeDescartar'], 'Con emisión incierta no se ofrece descartar.');

        $viewer = (new GetComprobanteFicha(
            new FichaStubReadModel(['estado' => 'PENDIENTE', 'codigo_resultado' => 'NO_RECIBIDA']),
        ))->execute($this->actor(['facturacion.ver']), 5);

        self::assertFalse($viewer['puedeConsultar']);
        self::assertFalse($viewer['puedeReintentar']);
        self::assertFalse($viewer['puedeDescartar']);
    }

    public function testDescartadoSeMuestraComoComprobanteDescartadoConSuMotivo(): void
    {
        $ficha = (new GetComprobanteFicha(new FichaStubReadModel([
            'estado' => 'ERROR',
            'codigo_resultado' => 'DESCARTADO',
            'historial' => [[
                'id' => 2,
                'estado' => 'ERROR',
                'codigo' => 'DESCARTADO',
                'detalle' => 'Se cargó dos veces el mismo viaje.',
            ]],
        ])))->execute($this->actor(), 5);

        self::assertSame('Comprobante descartado', $ficha['resultado']['titulo']);
        self::assertSame('Se cargó dos veces el mismo viaje.', $ficha['resultado']['detalle']);
        self::assertSame('DESCARTADO', $ficha['resultado']['codigo']);
    }

    public function testErrorComunMantieneElTituloDeErrorDeEmision(): void
    {
        $ficha = (new GetComprobanteFicha(new FichaStubReadModel([
            'estado' => 'ERROR',
            'codigo_resultado' => 'AFIP_NO_DISPONIBLE',
            'historial' => [[
                'id' => 2,
                'estado' => 'ERROR',
                'codigo' => 'AFIP_NO_DISPONIBLE',
                'detalle' => 'Fallo interno del portal.',
            ]],
        ])))->execute($this->actor(), 5);

        self::assertSame('La emisión quedó con error', $ficha['resultado']['titulo']);
        self::assertSame('Fallo interno del portal.', $ficha['resultado']['detalle']);
        self::assertSame('AFIP_NO_DISPONIBLE', $ficha['resultado']['codigo']);
    }

    /** @param list<string>|null $permissions */
    private function actor(?array $permissions = null): ActorContext
    {
        return new ActorContext(1, 7, false, true, [], $permissions ?? ['facturacion.ver'], []);
    }
}

final class FichaStubReadModel implements ComprobanteReadModel
{
    /** @param array<string,mixed> $overrides */
    public function __construct(private readonly array $overrides = [])
    {
    }

    public function list(int $companyId, ComprobanteFilters $filters): array
    {
        return ['rows' => [], 'pagination' => ['page' => 1, 'perPage' => 10, 'total' => 0, 'totalPages' => 1]];
    }

    public function find(int $companyId, int $comprobanteId): ?array
    {
        return $this->overrides + [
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
