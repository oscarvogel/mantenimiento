<?php

declare(strict_types=1);

namespace Tests\Unit\TripMasters;

use App\Application\Identity\ActorContext;
use App\Application\TripMasters\Port\TripMasterRepository;
use App\Application\TripMasters\TripMasterCatalog;
use DomainException;
use PHPUnit\Framework\TestCase;

final class TripMasterCatalogTest extends TestCase
{
    private function actor(array $permissions = ['viajes.maestros.ver', 'viajes.maestros.editar']): ActorContext
    {
        return new ActorContext(12, 7, false, true, [], $permissions, []);
    }

    public function testEditingImportedCustomerAcceptsOnlySharedFieldsAndIgnoresPostedSourceAndCompany(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->method('belongsToCompany')->with('clientes', 7, 91)->willReturn(true);
        $repository->expects(self::once())->method('update')->with('clientes', 7, 91, [
            'nombre' => 'Nombre editado', 'identificacion_fiscal' => '30-123', 'identificacion_fiscal_tipo' => null,
            'condicion_iva_receptor_id' => null, 'telefono' => null, 'email' => 'a@example.test',
            'pais_exportacion_codigo' => null, 'pais_exportacion_nombre' => null,
            'domicilio_exportacion' => null, 'cuit_pais_cliente' => null, 'id_impositivo_extranjero' => null,
        ], 12);
        self::assertSame(91, (new TripMasterCatalog($repository))->save($this->actor(), 'clientes', [
            'nombre' => ' Nombre editado ', 'identificacion_fiscal' => '30-123', 'email' => 'a@example.test',
            'empresa_id' => 8, 'origen' => 'MANUAL_VIAJES', 'codigo_origen' => 'reemplazo', 'direccion' => 'No copiar',
        ], 91));
    }

    public function testCannotEditAnotherCompanyCustomer(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->method('belongsToCompany')->with('clientes', 7, 92)->willReturn(false);
        $repository->expects(self::never())->method('update');
        $this->expectException(DomainException::class);
        (new TripMasterCatalog($repository))->save($this->actor(), 'clientes', ['nombre' => 'Otro'], 92);
    }

    public function testCannotInactivateAnotherCompanyCustomer(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->method('belongsToCompany')->with('clientes', 7, 92)->willReturn(false);
        $repository->expects(self::never())->method('setActive');
        $this->expectException(DomainException::class);
        (new TripMasterCatalog($repository))->setActive($this->actor(), 'clientes', 92, false);
    }

    public function testDomicileKeepsCanonicalCustomerIdAndRequiresCompanyMembership(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->method('belongsToCompany')->with('clientes', 7, 91)->willReturn(true);
        $repository->method('countryIsActive')->with(1)->willReturn(true);
        $repository->expects(self::once())->method('add')->with('domicilios', 7, [
            'cliente_id' => 91, 'alias' => 'Planta', 'calle' => 'Ruta 12', 'localidad' => 'Posadas',
            'provincia' => null, 'pais_id' => 1, 'codigo_postal' => null,
        ], 12)->willReturn(3);
        self::assertSame(3, (new TripMasterCatalog($repository))->save($this->actor(), 'domicilios', [
            'cliente_id' => '91', 'alias' => 'Planta', 'calle' => 'Ruta 12', 'localidad' => 'Posadas', 'pais_id' => '1',
        ]));
    }

    public function testDomicileRejectsCustomerFromAnotherCompany(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->method('belongsToCompany')->with('clientes', 7, 92)->willReturn(false);
        $repository->expects(self::never())->method('add');
        $this->expectException(DomainException::class);
        (new TripMasterCatalog($repository))->save($this->actor(), 'domicilios', [
            'cliente_id' => 92, 'alias' => 'Planta', 'calle' => 'Ruta 12', 'localidad' => 'Posadas', 'pais_id' => 1,
        ]);
    }

    public function testReadOnlyActorCannotCreateCustomers(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->expects(self::never())->method('add');
        $this->expectException(DomainException::class);
        (new TripMasterCatalog($repository))->save($this->actor(['viajes.maestros.ver']), 'clientes', ['nombre' => 'Nuevo']);
    }

    public function testConceptAcceptsDecimalRateAndDailyUnit(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->method('sharedCurrencyExists')->with('ARS')->willReturn(true);
        $repository->expects(self::once())->method('add')->with('conceptos', 7, [
            'nombre' => 'Estadía Sider',
            'categoria' => 'HABER',
            'unidad' => 'DIA',
            'importe_unitario' => '50000',
            'moneda' => 'ARS',
            'permite_editar_importe' => '1',
        ], 12)->willReturn(5);

        self::assertSame(5, (new TripMasterCatalog($repository))->save($this->actor(), 'conceptos', [
            'nombre' => ' Estadía Sider ',
            'categoria' => 'haber',
            'unidad' => 'dia',
            'importe_unitario' => '50000',
            'moneda' => 'ars',
            'permite_editar_importe' => '1',
        ]));
    }

    public function testConceptAcceptsCommaDecimalAndFractionalRate(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->method('sharedCurrencyExists')->with('ARS')->willReturn(true);
        $repository->expects(self::once())->method('add')->with('conceptos', 7, [
            'nombre' => 'Estadía Cámara de frío',
            'categoria' => 'HABER',
            'unidad' => 'DIA',
            'importe_unitario' => '80000.50',
            'moneda' => 'ARS',
            'permite_editar_importe' => '0',
        ], 12)->willReturn(6);

        (new TripMasterCatalog($repository))->save($this->actor(), 'conceptos', [
            'nombre' => 'Estadía Cámara de frío',
            'categoria' => 'HABER',
            'unidad' => 'DIA',
            'importe_unitario' => '80000,50',
            'moneda' => 'ARS',
            'permite_editar_importe' => '0',
        ]);
    }

    public function testConceptRejectsUnknownCategory(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->expects(self::never())->method('add');
        $this->expectException(DomainException::class);
        (new TripMasterCatalog($repository))->save($this->actor(), 'conceptos', [
            'nombre' => 'Concepto inválido',
            'categoria' => 'OTRO',
            'unidad' => 'DIA',
            'importe_unitario' => '100',
        ]);
    }

    public function testConceptRejectsCurrencyOutsideSharedCatalog(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->method('sharedCurrencyExists')->with('XXX')->willReturn(false);
        $repository->expects(self::never())->method('add');
        $this->expectException(DomainException::class);
        (new TripMasterCatalog($repository))->save($this->actor(), 'conceptos', [
            'nombre' => 'Concepto en moneda rara',
            'categoria' => 'GASTO',
            'unidad' => 'UNIDAD',
            'importe_unitario' => '100',
            'moneda' => 'XXX',
        ]);
    }

    public function testExchangeRatesAreScopedToCompanyAndIgnoreArsOrEmptyValues(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->method('sharedCurrencyExists')->with('USD')->willReturn(true);
        $repository->expects(self::once())->method('saveExchangeRates')->with(7, ['USD' => 1250.5], 12);
        (new TripMasterCatalog($repository))->saveExchangeRates($this->actor(), [
            'ARS' => '1', 'USD' => ' 1250.5 ', 'EUR' => '',
        ]);
    }

    public function testExchangeRateRequiresASharedCurrency(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->method('sharedCurrencyExists')->with('XXX')->willReturn(false);
        $repository->expects(self::never())->method('saveExchangeRates');
        $this->expectException(DomainException::class);
        (new TripMasterCatalog($repository))->saveExchangeRates($this->actor(), ['XXX' => '100']);
    }

    public function testExchangeRateMustBePositive(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->method('sharedCurrencyExists')->with('USD')->willReturn(true);
        $repository->expects(self::never())->method('saveExchangeRates');
        $this->expectException(DomainException::class);
        (new TripMasterCatalog($repository))->saveExchangeRates($this->actor(), ['USD' => '0']);
    }

    public function testReadOnlyActorCannotSaveExchangeRates(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->expects(self::never())->method('saveExchangeRates');
        $this->expectException(DomainException::class);
        (new TripMasterCatalog($repository))->saveExchangeRates($this->actor(['viajes.maestros.ver']), ['USD' => '100']);
    }

    public function testCustomerWithFiscalDataNormalizesTheDocumentToDigits(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->expects(self::once())->method('add')->with('clientes', 7, [
            'nombre' => 'Cliente fiscal', 'identificacion_fiscal' => '30712345678', 'identificacion_fiscal_tipo' => 80,
            'condicion_iva_receptor_id' => 1, 'telefono' => null, 'email' => null,
            'pais_exportacion_codigo' => null, 'pais_exportacion_nombre' => null,
            'domicilio_exportacion' => null, 'cuit_pais_cliente' => null, 'id_impositivo_extranjero' => null,
        ], 12)->willReturn(91);

        self::assertSame(91, (new TripMasterCatalog($repository))->save($this->actor(), 'clientes', [
            'nombre' => 'Cliente fiscal', 'identificacion_fiscal' => '30-71234567-8',
            'identificacion_fiscal_tipo' => '80', 'condicion_iva_receptor_id' => '1',
        ]));
    }

    public function testCustomerFiscalTypeWithoutNumberIsRejectedWithHumanMessage(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->expects(self::never())->method('add');

        try {
            (new TripMasterCatalog($repository))->save($this->actor(), 'clientes', [
                'nombre' => 'Sin numero', 'identificacion_fiscal_tipo' => '80', 'condicion_iva_receptor_id' => '1',
            ]);
            self::fail('Debió exigir el número de documento.');
        } catch (DomainException $exception) {
            self::assertSame('Indicá el número de CUIT/DNI para el tipo de documento elegido.', $exception->getMessage());
        }
    }

    public function testCustomerRejectsCuitWithoutElevenDigits(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->expects(self::never())->method('add');
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('11 dígitos');

        (new TripMasterCatalog($repository))->save($this->actor(), 'clientes', [
            'nombre' => 'CUIT corto', 'identificacion_fiscal' => '20-1234567-9',
            'identificacion_fiscal_tipo' => '80', 'condicion_iva_receptor_id' => '1',
        ]);
    }

    public function testCustomerAcceptsDniWithSevenOrEightDigits(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->expects(self::once())->method('add')->with(self::anything(), 7, self::callback(
            static fn (array $data): bool => $data['identificacion_fiscal'] === '12345678'
                && $data['identificacion_fiscal_tipo'] === 96
                && $data['condicion_iva_receptor_id'] === 5,
        ), 12)->willReturn(92);

        (new TripMasterCatalog($repository))->save($this->actor(), 'clientes', [
            'nombre' => 'Con DNI', 'identificacion_fiscal' => '12.345.678',
            'identificacion_fiscal_tipo' => '96', 'condicion_iva_receptor_id' => '5',
        ]);
    }

    public function testCustomerRejectsInvalidIvaConditionAndDocumentType(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->expects(self::never())->method('add');

        foreach ([
            ['identificacion_fiscal_tipo' => '999', 'condicion_iva_receptor_id' => '1', 'identificacion_fiscal' => '12345678'],
            ['identificacion_fiscal_tipo' => '80', 'condicion_iva_receptor_id' => '999', 'identificacion_fiscal' => '20123456789'],
            ['identificacion_fiscal_tipo' => '80', 'condicion_iva_receptor_id' => 'abc', 'identificacion_fiscal' => '20123456789'],
        ] as $fiscal) {
            try {
                (new TripMasterCatalog($repository))->save($this->actor(), 'clientes', ['nombre' => 'Invalido'] + $fiscal);
                self::fail('Debió rechazar los datos fiscales: ' . json_encode($fiscal));
            } catch (DomainException) {
                // Esperado: tipo o condición fuera del catálogo de ARCA.
            }
        }
    }

    public function testEditingLegacyCustomerWithoutFiscalTypeKeepsFreeTextNumber(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->method('belongsToCompany')->with('clientes', 7, 91)->willReturn(true);
        $repository->expects(self::once())->method('update')->with('clientes', 7, 91, [
            'nombre' => 'Cliente historico', 'identificacion_fiscal' => 'CUIT/ID 30-123',
            'identificacion_fiscal_tipo' => null, 'condicion_iva_receptor_id' => null,
            'telefono' => '3764-000000', 'email' => null,
            'pais_exportacion_codigo' => null, 'pais_exportacion_nombre' => null,
            'domicilio_exportacion' => null, 'cuit_pais_cliente' => null, 'id_impositivo_extranjero' => null,
        ], 12);

        self::assertSame(91, (new TripMasterCatalog($repository))->save($this->actor(), 'clientes', [
            'nombre' => 'Cliente historico', 'identificacion_fiscal' => 'CUIT/ID 30-123',
            'telefono' => '3764-000000', 'identificacion_fiscal_tipo' => '', 'condicion_iva_receptor_id' => '',
        ], 91));
    }

    public function testCustomerExportDataIsValidatedAndSaved(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->expects(self::once())->method('add')->with('clientes', 7, [
            'nombre' => 'Exportadora Sur', 'identificacion_fiscal' => null, 'identificacion_fiscal_tipo' => null,
            'condicion_iva_receptor_id' => 9, 'telefono' => null, 'email' => null,
            'pais_exportacion_codigo' => '200', 'pais_exportacion_nombre' => 'Paraguay',
            'domicilio_exportacion' => 'Avda. Mariscal López 1234', 'cuit_pais_cliente' => '800123456',
            'id_impositivo_extranjero' => '800123456-1',
        ], 12)->willReturn(93);

        self::assertSame(93, (new TripMasterCatalog($repository))->save($this->actor(), 'clientes', [
            'nombre' => 'Exportadora Sur',
            'condicion_iva_receptor_id' => '9',
            'pais_exportacion_codigo' => ' 200 ',
            'pais_exportacion_nombre' => ' Paraguay ',
            'domicilio_exportacion' => ' Avda. Mariscal López 1234 ',
            'cuit_pais_cliente' => '800123456',
            'id_impositivo_extranjero' => '800123456-1',
        ]));
    }

    public function testCustomerRejectsInvalidExportFieldsWithHumanMessages(): void
    {
        $invalid = [
            ['pais_exportacion_codigo' => 'ARG'],
            ['pais_exportacion_codigo' => '12345678901'],
            ['pais_exportacion_nombre' => str_repeat('a', 101)],
            ['domicilio_exportacion' => str_repeat('a', 301)],
            ['cuit_pais_cliente' => '80-123'],
            ['cuit_pais_cliente' => '123456789012'],
            ['id_impositivo_extranjero' => str_repeat('a', 51)],
        ];

        foreach ($invalid as $campos) {
            $repository = $this->createMock(TripMasterRepository::class);
            $repository->expects(self::never())->method('add');
            try {
                (new TripMasterCatalog($repository))->save($this->actor(), 'clientes', ['nombre' => 'Invalido'] + $campos);
                self::fail('Debió rechazar los datos de exportación: ' . json_encode($campos));
            } catch (DomainException) {
                // Esperado: mensaje humano de validación.
            }
        }
    }

    public function testThePageExposesTheCompanyDefaultPercentage(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->method('list')->willReturn([]);
        $repository->method('liquidationDefault')->with(7)->willReturn(14.0);

        $page = (new TripMasterCatalog($repository))->page($this->actor());

        self::assertSame(14.0, $page['liquidationDefault']);
    }

    public function testTheCompanyDefaultPercentageIsSavedForTheCompany(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->expects(self::once())->method('saveLiquidationDefault')->with(7, 14.0, 12);

        (new TripMasterCatalog($repository))->saveLiquidationDefault($this->actor(), 14.0);
    }

    public function testTheCompanyDefaultPercentageCanBeCleared(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->expects(self::once())->method('saveLiquidationDefault')->with(7, null, 12);

        (new TripMasterCatalog($repository))->saveLiquidationDefault($this->actor(), null);
    }

    public function testTheCompanyDefaultPercentageCannotBeOutOfRange(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->expects(self::never())->method('saveLiquidationDefault');
        $this->expectException(DomainException::class);
        (new TripMasterCatalog($repository))->saveLiquidationDefault($this->actor(), 140.0);
    }

    public function testReadOnlyActorCannotSaveTheCompanyDefaultPercentage(): void
    {
        $repository = $this->createMock(TripMasterRepository::class);
        $repository->expects(self::never())->method('saveLiquidationDefault');
        $this->expectException(DomainException::class);
        (new TripMasterCatalog($repository))->saveLiquidationDefault($this->actor(['viajes.maestros.ver']), 14.0);
    }
}
