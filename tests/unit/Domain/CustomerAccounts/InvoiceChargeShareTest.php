<?php

declare(strict_types=1);

use App\Domain\CustomerAccounts\InvoiceChargeShare;
use PHPUnit\Framework\TestCase;

final class InvoiceChargeShareTest extends TestCase
{
    public function testReparteElTotalSegunElNetoFacturadoDelTramo(): void
    {
        self::assertSame(363000.0, InvoiceChargeShare::suggested(605000.0, 300000.0, 500000.0));
        self::assertSame(242000.0, InvoiceChargeShare::suggested(605000.0, 200000.0, 500000.0));
    }

    public function testUsaElTotalCuandoFaltaElNetoDelTramoOElDelComprobante(): void
    {
        self::assertSame(605000.0, InvoiceChargeShare::suggested(605000.0, 0.0, 500000.0));
        self::assertSame(605000.0, InvoiceChargeShare::suggested(605000.0, 300000.0, 0.0));
        self::assertSame(605000.0, InvoiceChargeShare::suggested(605000.0, 0.0, 0.0));
    }

    public function testRedondeaAlCentavoHalfUp(): void
    {
        self::assertSame(33.33, InvoiceChargeShare::suggested(100.0, 1.0, 3.0));
        self::assertSame(66.67, InvoiceChargeShare::suggested(100.0, 2.0, 3.0));
    }
}
