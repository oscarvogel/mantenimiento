<?php

declare(strict_types=1);

use App\Domain\Trips\TripLeg;
use App\Domain\Trips\TripLegAmount;
use App\Domain\Trips\TripLegCommercialData;
use App\Domain\Trips\TripLegLiquidationBasis;
use PHPUnit\Framework\TestCase;

final class TripLegCommercialDataTest extends TestCase
{
    public function testBuildsTheCommercialDataFromTheLeg(): void
    {
        $data = TripLegCommercialData::fromLeg($this->leg());

        self::assertSame(3, $data->customerId);
        self::assertSame('Rosario', $data->origin);
        self::assertSame('Córdoba', $data->destination);
        self::assertSame(101, $data->originLocalityId);
        self::assertSame(202, $data->destinationLocalityId);
        self::assertSame('2026-11-02', $data->startDate?->format('Y-m-d'));
        self::assertSame('2026-11-04', $data->endDate?->format('Y-m-d'));
        self::assertSame('ARS', $data->currency);
        self::assertSame(1.0, $data->exchangeRate);
        self::assertSame(1_000.0, $data->invoiceAmount);
    }

    public function testDetectsEachCommercialFieldChange(): void
    {
        $cases = [
            'cliente' => [$this->stored(), $this->leg(customerId: 4)],
            'origen' => [$this->stored(), $this->leg(originLocalityId: 102)],
            'destino' => [$this->stored(), $this->leg(destinationLocalityId: 203)],
            'fecha de inicio' => [$this->stored(), $this->leg(startDate: new DateTimeImmutable('2026-11-03'))],
            'fecha de fin' => [$this->stored(), $this->leg(endDate: new DateTimeImmutable('2026-11-05'))],
            'moneda' => [
                $this->stored(['currency' => 'USD', 'exchangeRate' => 1_250.0]),
                $this->leg(currency: 'BRL', exchangeRate: 1_250.0),
            ],
            'cotización' => [
                $this->stored(['currency' => 'USD', 'exchangeRate' => 1_250.0]),
                $this->leg(currency: 'USD', exchangeRate: 1_300.0),
            ],
            'flete de facturación' => [$this->stored(), $this->leg(invoiceAmount: 1_500.0)],
        ];

        foreach ($cases as $expected => [$stored, $leg]) {
            self::assertContains($expected, $stored->changedFields($leg), 'No detectó el cambio de ' . $expected);
        }
    }

    public function testListsAllChangedFieldsInOrder(): void
    {
        $leg = $this->leg(customerId: 4, invoiceAmount: 1_500.0);

        self::assertSame(['cliente', 'flete de facturación'], $this->stored()->changedFields($leg));
    }

    public function testTreatsEquivalentStoredValuesAsEqual(): void
    {
        $data = new TripLegCommercialData(
            3,
            ' Rosario ',
            'Córdoba   Norte',
            null,
            null,
            new DateTimeImmutable('2026-11-02 17:30:00'),
            new DateTimeImmutable('2026-11-04 09:00:00'),
            'ars',
            1.0000001,
            1_000.00004,
        );
        $leg = new TripLeg(
            'Rosario',
            'Córdoba Norte',
            new TripLegAmount(1_000.0000, 'ARS', 1.0),
            new TripLegAmount(800.0),
            320,
            3,
            'Notas',
            947,
            24.5,
            null,
            null,
            new DateTimeImmutable('2026-11-02'),
            new DateTimeImmutable('2026-11-04'),
        );

        self::assertSame([], $data->changedFields($leg));
        self::assertSame(1_000.0, TripLegCommercialData::fromLeg($this->leg(invoiceAmount: 1_000.0000))->invoiceAmount);
    }

    public function testTreatsNullAsDifferentFromZero(): void
    {
        $storedWithoutAmount = $this->stored(['invoiceAmount' => null]);

        self::assertSame(['flete de facturación'], $storedWithoutAmount->changedFields($this->leg(invoiceAmount: 0.0)));
        self::assertSame([], $storedWithoutAmount->changedFields($this->leg(invoiceAmount: null)));
    }

    public function testComparesLocalityIdsWhenBothSidesHaveThemAndNamesOtherwise(): void
    {
        self::assertSame([], $this->stored()->changedFields($this->leg(origin: 'Rosario Viejo')));

        $withoutIds = $this->stored(['originLocalityId' => null, 'destinationLocalityId' => null]);
        $candidate = new TripLeg(
            'Santa Fe',
            'Córdoba',
            new TripLegAmount(1_000.0, 'ARS', 1.0),
            new TripLegAmount(800.0),
            320,
            3,
            'Notas',
            947,
            24.5,
            null,
            null,
            new DateTimeImmutable('2026-11-02'),
            new DateTimeImmutable('2026-11-04'),
        );
        self::assertSame(['origen'], $withoutIds->changedFields($candidate));
    }

    public function testIgnoresLiquidationKilometersTonnesNotesAndCode(): void
    {
        $leg = new TripLeg(
            'Rosario',
            'Córdoba',
            new TripLegAmount(1_000.0, 'ARS', 1.0),
            new TripLegAmount(900_000.0),
            400,
            3,
            'Otra nota',
            123,
            30.0,
            101,
            202,
            new DateTimeImmutable('2026-11-02'),
            new DateTimeImmutable('2026-11-04'),
            TripLegLiquidationBasis::perTonne(30.0, 30_000.0),
        );

        self::assertSame([], $this->stored()->changedFields($leg));
    }

    private function stored(array $overrides = []): TripLegCommercialData
    {
        $values = array_merge([
            'customerId' => 3,
            'origin' => 'Rosario',
            'destination' => 'Córdoba',
            'originLocalityId' => 101,
            'destinationLocalityId' => 202,
            'startDate' => new DateTimeImmutable('2026-11-02'),
            'endDate' => new DateTimeImmutable('2026-11-04'),
            'currency' => 'ARS',
            'exchangeRate' => 1.0,
            'invoiceAmount' => 1_000.0,
        ], $overrides);

        return new TripLegCommercialData(
            $values['customerId'],
            $values['origin'],
            $values['destination'],
            $values['originLocalityId'],
            $values['destinationLocalityId'],
            $values['startDate'],
            $values['endDate'],
            $values['currency'],
            $values['exchangeRate'],
            $values['invoiceAmount'],
        );
    }

    private function leg(
        string $origin = 'Rosario',
        string $destination = 'Córdoba',
        int $customerId = 3,
        int $originLocalityId = 101,
        int $destinationLocalityId = 202,
        ?DateTimeImmutable $startDate = null,
        ?DateTimeImmutable $endDate = null,
        string $currency = 'ARS',
        float $exchangeRate = 1.0,
        ?float $invoiceAmount = 1_000.0,
    ): TripLeg {
        return new TripLeg(
            $origin,
            $destination,
            new TripLegAmount($invoiceAmount, $currency, $exchangeRate),
            new TripLegAmount(800.0),
            320,
            $customerId,
            'Notas',
            947,
            24.5,
            $originLocalityId,
            $destinationLocalityId,
            $startDate ?? new DateTimeImmutable('2026-11-02'),
            $endDate ?? new DateTimeImmutable('2026-11-04'),
        );
    }
}
