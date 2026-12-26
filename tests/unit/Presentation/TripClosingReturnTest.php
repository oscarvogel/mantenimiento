<?php

declare(strict_types=1);

use App\Presentation\TripClosingReturn;
use PHPUnit\Framework\TestCase;

final class TripClosingReturnTest extends TestCase
{
    public function testAceptaElListadoConFiltrosYCierre(): void
    {
        self::assertSame('/viajes/operativos', TripClosingReturn::sanitize('/viajes/operativos'));
        self::assertSame(
            '/viajes/operativos?estado=FINALIZADO&orden=asc&pagina=2&cierre=42',
            TripClosingReturn::sanitize(' /viajes/operativos?estado=FINALIZADO&orden=asc&pagina=2&cierre=42 '),
        );
        self::assertSame(
            '/viajes/operativos?buscar=AA111AA',
            TripClosingReturn::sanitize('/viajes/operativos?buscar=AA111AA'),
        );
    }

    public function testAceptaElResultadoParaLaEmpresa(): void
    {
        self::assertSame('/viajes/operativos/42/resultado-empresa', TripClosingReturn::sanitize('/viajes/operativos/42/resultado-empresa'));
    }

    public function testRechazaDestinosExternosYFueraDelPanel(): void
    {
        foreach ([
            null,
            '',
            '//evil.example/viajes/operativos',
            'https://evil.example/viajes/operativos',
            '/viajes/operativos/42',
            '/viajes/operativos/0/resultado-empresa',
            '/viajes/operativos/42/resultado-empresa/../../x',
            '//evil.example/viajes/operativos/42/resultado-empresa',
            '/viajes/operativos?volver=https://evil.example',
            '/viajes/operativos#fragmento',
            '/mantenimiento/viajes/operativos',
        ] as $value) {
            self::assertNull(TripClosingReturn::sanitize($value), var_export($value, true));
        }
    }
}
