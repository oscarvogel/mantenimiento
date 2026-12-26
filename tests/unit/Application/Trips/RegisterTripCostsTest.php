<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripCostRepository;
use App\Application\Trips\Port\TripDirectoryLookup;
use App\Application\Trips\Port\TripFleetLookup;
use App\Application\Trips\Port\TripLegRepository;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Application\Trips\RegisterTripCashMovement;
use App\Application\Trips\RegisterTripCashMovementCommand;
use App\Application\Trips\RegisterTripExpense;
use App\Application\Trips\RegisterTripExpenseCommand;
use App\Application\Trips\RegisterTripFuel;
use App\Application\Trips\RegisterTripFuelCommand;
use App\Application\Trips\RegisterTripOtherEarning;
use App\Application\Trips\RegisterTripOtherEarningCommand;
use App\Application\Trips\ReattributeTripExpensesToCash;
use App\Application\Trips\DeleteOperationalTripCost;
use App\Application\Trips\DeleteOperationalTripCostCommand;
use App\Application\Trips\UpdateTripCashMovement;
use App\Application\Trips\UpdateTripCashMovementCommand;
use App\Application\Trips\UpdateTripExpense;
use App\Application\Trips\UpdateTripExpenseCommand;
use App\Application\Trips\UpdateTripFuelLoad;
use App\Application\Trips\UpdateTripFuelLoadCommand;
use App\Application\Trips\UpdateTripOtherEarning;
use App\Application\Trips\UpdateTripOtherEarningCommand;
use App\Application\Trips\UpdateTripDriverPercentage;
use App\Application\Trips\UpdateTripDriverPercentageCommand;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripAssignment;
use App\Domain\Trips\TripCashMovement;
use App\Domain\Trips\TripExpense;
use App\Domain\Trips\TripFuelDestination;
use App\Domain\Trips\TripFuelLoad;
use App\Domain\Trips\TripOtherEarning;
use App\Domain\Trips\TripStop;
use PHPUnit\Framework\TestCase;

final class RegisterTripCostsTest extends TestCase
{
    public function testRegistersFuelInsideTripScope(): void
    {
        $costs = new CostRepositoryFake();
        $handler = new RegisterTripFuel(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostLegRepositoryFake(), new CostUnitOfWorkFake());

        $id = $handler->execute($this->actor(['viajes.operar']), new RegisterTripFuelCommand(
            55,
            new DateTimeImmutable('2026-10-20 10:00:00'),
            100.0,
            50_000.0,
            'ARS',
            1.0,
            145_000,
            'YPF',
            'A-1',
            'Carga en ruta',
        ));

        self::assertSame(1, $id);
        self::assertInstanceOf(TripFuelLoad::class, $costs->fuel);
        self::assertSame(100.0, $costs->fuel->liters());
        self::assertSame(55, $costs->tripId);
        self::assertSame(5, $costs->companyId);
        self::assertSame(10, $costs->branchId);
    }

    public function testRegistersChamberFuelWithItsDestination(): void
    {
        $costs = new CostRepositoryFake();
        $handler = new RegisterTripFuel(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostLegRepositoryFake(), new CostUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new RegisterTripFuelCommand(
            55,
            new DateTimeImmutable('2026-10-20 10:00:00'),
            80.0,
            60_000.0,
            destination: TripFuelDestination::CamaraFria,
        ));

        self::assertSame(TripFuelDestination::CamaraFria, $costs->fuel?->destination());
        self::assertFalse($costs->fuel?->countsForTruckConsumption());
    }

    public function testRegistersFuelWithoutPriceToCompleteLater(): void
    {
        $costs = new CostRepositoryFake();
        $handler = new RegisterTripFuel(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostLegRepositoryFake(), new CostUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new RegisterTripFuelCommand(
            55,
            new DateTimeImmutable('2026-10-20 10:00:00'),
            320.0,
            null,
        ));

        self::assertSame(320.0, $costs->fuel?->liters());
        self::assertNull($costs->fuel?->money());
        self::assertFalse($costs->fuel?->hasPrice());
    }

    public function testRegistersExpenseAndRejectsUnknownCategory(): void
    {
        $costs = new CostRepositoryFake();
        $handler = new RegisterTripExpense(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostLegRepositoryFake(), new CostUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new RegisterTripExpenseCommand(
            55,
            new DateTimeImmutable('2026-10-20 11:00:00'),
            20_000.0,
            3,
            'ARS',
            1.0,
            2,
            false,
            'T-1',
            'Peaje',
            null,
            'CHOFER',
        ));
        self::assertInstanceOf(TripExpense::class, $costs->expense);
        self::assertSame('CHOFER', $costs->expense->paidBy());
        self::assertFalse($costs->expense->paidFromCash());

        $directory = new CostDirectoryFake();
        $directory->categoryExists = false;
        $handler = new RegisterTripExpense(new CostTripRepositoryFake($this->trip()), $costs, $directory, new CostLegRepositoryFake(), new CostUnitOfWorkFake());

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('categoría');
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripExpenseCommand(
            55,
            new DateTimeImmutable('2026-10-20 11:00:00'),
            20_000.0,
            99,
        ));
    }

    public function testRegistersCashMovementAndRejectsInvalidType(): void
    {
        $costs = new CostRepositoryFake();
        $handler = new RegisterTripCashMovement(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(
            55,
            TripCashMovement::ANTICIPO,
            new DateTimeImmutable('2026-10-20 07:00:00'),
            100_000.0,
        ));
        self::assertInstanceOf(TripCashMovement::class, $costs->cashMovement);

        $this->expectException(DomainException::class);
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(
            55,
            'OTRO',
            new DateTimeImmutable('2026-10-20 07:00:00'),
            100_000.0,
        ));
    }

    public function testRegistersOtherEarningForAssignedDriver(): void
    {
        $costs = new CostRepositoryFake();
        $handler = new RegisterTripOtherEarning(
            new CostTripRepositoryFake($this->trip()),
            $costs,
            new CostFleetFake(),
            new CostDirectoryFake(),
            new CostUnitOfWorkFake(),
        );

        $id = $handler->execute($this->actor(['viajes.operar']), new RegisterTripOtherEarningCommand(
            55,
            11,
            new DateTimeImmutable('2026-10-20'),
            25_000.0,
            'ARS',
            1.0,
            'Espera en descarga',
        ));

        self::assertSame(1, $id);
        self::assertInstanceOf(TripOtherEarning::class, $costs->otherEarning);
        self::assertSame(11, $costs->otherEarning->employeeId());
        self::assertSame(25_000.0, $costs->otherEarning->money()->amount());
    }

    public function testRejectsOtherEarningForDriverNotAssignedToTrip(): void
    {
        $handler = new RegisterTripOtherEarning(
            new CostTripRepositoryFake($this->trip()),
            new CostRepositoryFake(),
            new CostFleetFake(),
            new CostDirectoryFake(),
            new CostUnitOfWorkFake(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no está asignado');
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripOtherEarningCommand(
            55,
            99,
            new DateTimeImmutable('2026-10-20'),
            25_000.0,
        ));
    }

    public function testRejectsActorWithoutOperatePermission(): void
    {
        $handler = new RegisterTripFuel(new CostTripRepositoryFake($this->trip()), new CostRepositoryFake(), new CostDirectoryFake(), new CostLegRepositoryFake(), new CostUnitOfWorkFake());

        $this->expectException(DomainException::class);
        $handler->execute($this->actor(['viajes.ver']), new RegisterTripFuelCommand(
            55,
            new DateTimeImmutable('2026-10-20 10:00:00'),
            100.0,
            50_000.0,
        ));
    }

    public function testExpenseWithFixedConceptCalculatesAmountFromFractionalQuantity(): void
    {
        $costs = new CostRepositoryFake();
        $directory = new CostDirectoryFake();
        $directory->concept = [
            'id' => 9,
            'nombre' => 'Estadía Sider',
            'categoria' => 'GASTO',
            'unidad' => 'DIA',
            'importe_unitario' => 50_000.0,
            'moneda' => 'ARS',
            'permite_editar_importe' => false,
        ];
        $handler = new RegisterTripExpense(new CostTripRepositoryFake($this->trip()), $costs, $directory, new CostLegRepositoryFake(), new CostUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new RegisterTripExpenseCommand(
            tripId: 55,
            date: new DateTimeImmutable('2026-10-20 11:00:00'),
            amount: 1.0,
            conceptId: 9,
            quantity: 1.5,
        ));

        self::assertInstanceOf(TripExpense::class, $costs->expense);
        self::assertSame(75_000.0, $costs->expense->money()->amount());
        self::assertSame(9, $costs->expense->conceptId());
        self::assertSame(1.5, $costs->expense->quantity());
        self::assertSame(50_000.0, $costs->expense->unitAmount());
    }

    public function testExpenseWithEditableConceptKeepsPostedAmountButSnapshotsUnitAmount(): void
    {
        $costs = new CostRepositoryFake();
        $directory = new CostDirectoryFake();
        $directory->concept = [
            'id' => 9,
            'nombre' => 'Peaje',
            'categoria' => 'AMBOS',
            'unidad' => 'UNIDAD',
            'importe_unitario' => 1_000.0,
            'moneda' => 'ARS',
            'permite_editar_importe' => true,
        ];
        $handler = new RegisterTripExpense(new CostTripRepositoryFake($this->trip()), $costs, $directory, new CostLegRepositoryFake(), new CostUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new RegisterTripExpenseCommand(
            tripId: 55,
            date: new DateTimeImmutable('2026-10-20 11:00:00'),
            amount: 1_800.0,
            conceptId: 9,
            quantity: 2.0,
        ));

        self::assertSame(1_800.0, $costs->expense->money()->amount());
        self::assertSame(1_000.0, $costs->expense->unitAmount());
    }

    public function testExpenseRejectsEarningConcept(): void
    {
        $directory = new CostDirectoryFake();
        $directory->concept = [
            'id' => 9,
            'nombre' => 'Estadía Sider',
            'categoria' => 'HABER',
            'unidad' => 'DIA',
            'importe_unitario' => 50_000.0,
            'moneda' => 'ARS',
            'permite_editar_importe' => false,
        ];
        $handler = new RegisterTripExpense(new CostTripRepositoryFake($this->trip()), new CostRepositoryFake(), $directory, new CostLegRepositoryFake(), new CostUnitOfWorkFake());

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no aplica a gastos');
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripExpenseCommand(
            tripId: 55,
            date: new DateTimeImmutable('2026-10-20 11:00:00'),
            amount: 1_000.0,
            conceptId: 9,
        ));
    }

    public function testOtherEarningWithFixedConceptComputesTotalAndUsesCatalogName(): void
    {
        $costs = new CostRepositoryFake();
        $directory = new CostDirectoryFake();
        $directory->concept = [
            'id' => 9,
            'nombre' => 'Estadía Sider',
            'categoria' => 'HABER',
            'unidad' => 'DIA',
            'importe_unitario' => 50_000.0,
            'moneda' => 'ARS',
            'permite_editar_importe' => false,
        ];
        $handler = new RegisterTripOtherEarning(
            new CostTripRepositoryFake($this->trip()),
            $costs,
            new CostFleetFake(),
            $directory,
            new CostUnitOfWorkFake(),
        );

        $handler->execute($this->actor(['viajes.operar']), new RegisterTripOtherEarningCommand(
            tripId: 55,
            employeeId: 11,
            date: new DateTimeImmutable('2026-10-20'),
            amount: 1.0,
            conceptId: 9,
            quantity: 1.5,
        ));

        self::assertSame(75_000.0, $costs->otherEarning->money()->amount());
        self::assertSame('Estadía Sider', $costs->otherEarning->concept());
        self::assertSame(9, $costs->otherEarning->conceptId());
        self::assertSame(1.5, $costs->otherEarning->quantity());
        self::assertSame(50_000.0, $costs->otherEarning->unitAmount());
    }

    public function testOtherEarningRejectsExpenseConcept(): void
    {
        $directory = new CostDirectoryFake();
        $directory->concept = [
            'id' => 9,
            'nombre' => 'Peaje',
            'categoria' => 'GASTO',
            'unidad' => 'UNIDAD',
            'importe_unitario' => 1_000.0,
            'moneda' => 'ARS',
            'permite_editar_importe' => false,
        ];
        $handler = new RegisterTripOtherEarning(
            new CostTripRepositoryFake($this->trip()),
            new CostRepositoryFake(),
            new CostFleetFake(),
            $directory,
            new CostUnitOfWorkFake(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no aplica a haberes');
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripOtherEarningCommand(
            tripId: 55,
            employeeId: 11,
            date: new DateTimeImmutable('2026-10-20'),
            amount: 1_000.0,
            conceptId: 9,
        ));
    }

    public function testUpdatesOtherEarningWithFixedConcept(): void
    {
        $costs = new CostRepositoryFake();
        $costs->otherEarningRow = ['importe' => 80000.0, 'moneda' => 'ARS', 'cotizacion' => 1.0, 'importe_ars' => 80000.0];
        $directory = new CostDirectoryFake();
        $directory->concept = [
            'id' => 9,
            'nombre' => 'Estadía Cámara de frío',
            'categoria' => 'HABER',
            'unidad' => 'DIA',
            'importe_unitario' => 80_000.0,
            'moneda' => 'ARS',
            'permite_editar_importe' => false,
        ];
        $handler = new UpdateTripOtherEarning(
            new CostTripRepositoryFake($this->trip()),
            $costs,
            new CostFleetFake(),
            $directory,
            new CostUnitOfWorkFake(),
        );

        $handler->execute($this->actor(['viajes.operar']), new UpdateTripOtherEarningCommand(
            tripId: 55,
            movementId: 77,
            employeeId: 11,
            date: new DateTimeImmutable('2026-10-20'),
            amount: 1.0,
            currency: 'ARS',
            exchangeRate: 1.0,
            conceptId: 9,
            quantity: 1.5,
            concept: '',
            notes: null,
            confirmForeignRateOne: false,
            changeReason: 'Corrección de cantidad',
        ));

        self::assertTrue($costs->otherEarningUpdated);
        self::assertSame(120_000.0, $costs->otherEarning->money()->amount());
        self::assertSame('Estadía Cámara de frío', $costs->otherEarning->concept());
        self::assertSame(9, $costs->otherEarning->conceptId());
    }

    public function testDeletesOtherEarning(): void
    {
        $costs = new CostRepositoryFake();
        $handler = new DeleteOperationalTripCost(
            new CostTripRepositoryFake($this->trip()),
            $costs,
            new CostUnitOfWorkFake(),
        );

        $handler->execute($this->actor(['viajes.operar']), new DeleteOperationalTripCostCommand(
            55,
            77,
            DeleteOperationalTripCost::EARNING,
        ));

        self::assertTrue($costs->otherEarningDeleted);
    }

    public function testUpdatesDriverPercentageForOpenTrip(): void
    {
        $trips = new CostTripRepositoryFake($this->trip());
        $handler = new UpdateTripDriverPercentage($trips, new CostUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new UpdateTripDriverPercentageCommand(
            tripId: 55,
            employeeId: 11,
            percentage: 14.0,
        ));

        self::assertSame(14.0, $trips->driverPercentage);
    }

    public function testRejectsDriverPercentageOutsideRange(): void
    {
        $handler = new UpdateTripDriverPercentage(new CostTripRepositoryFake($this->trip()), new CostUnitOfWorkFake());

        $this->expectException(DomainException::class);
        $handler->execute($this->actor(['viajes.operar']), new UpdateTripDriverPercentageCommand(
            tripId: 55,
            employeeId: 11,
            percentage: 101.0,
        ));
    }

    public function testReattributesCompanyExpensesToCashForOpenTrip(): void
    {
        $costs = new CostRepositoryFake();
        $costs->reattributedToCash = 2;
        $handler = new ReattributeTripExpensesToCash(
            new CostTripRepositoryFake($this->trip()),
            $costs,
            new CostUnitOfWorkFake(),
        );

        $count = $handler->execute($this->actor(['viajes.operar']), 55);

        self::assertSame(2, $count);
        self::assertSame(55, $costs->tripId);
        self::assertSame(5, $costs->companyId);
    }

    public function testRejectsReattributingExpensesWithoutOperatePermission(): void
    {
        $handler = new ReattributeTripExpensesToCash(
            new CostTripRepositoryFake($this->trip()),
            new CostRepositoryFake(),
            new CostUnitOfWorkFake(),
        );

        $this->expectException(DomainException::class);
        $handler->execute($this->actor(['viajes.ver']), 55);
    }

    public function testAnticiposHistoricosMantienenArsAunqueCambieCotizacionCatalogo(): void
    {
        $trip = $this->trip();
        $costs = new CostRepositoryFake();
        $lookup = new CostDirectoryFake();
        $lookup->exchangeRates = ['BRL' => 999.0]; // catálogo cambiado después de la carga histórica

        $handler = new RegisterTripCashMovement(
            new CostTripRepositoryFake($trip),
            $costs,
            $lookup,
            new CostUnitOfWorkFake(),
        );

        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(55, 'ANTICIPO', new DateTimeImmutable('2026-11-14 17:48:00'), 300.0, 'BRL', exchangeRate: 290.0));
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(55, 'ANTICIPO', new DateTimeImmutable('2026-11-14 18:00:00'), 150000.0, 'ARS', exchangeRate: 1.0));

        self::assertCount(2, $costs->cashMovements);
        self::assertSame(87000.0, $costs->cashMovements[0]->money()->amountArs());
        self::assertSame(290.0, $costs->cashMovements[0]->money()->exchangeRate());
        self::assertSame(150000.0, $costs->cashMovements[1]->money()->amountArs());
        self::assertSame(237000.0, $costs->cashMovements[0]->money()->amountArs() + $costs->cashMovements[1]->money()->amountArs());

        // Cambio de cotización de catálogo en entorno de prueba: no recalcula históricos.
        $lookup->exchangeRates['BRL'] = 500.0;
        self::assertSame(87000.0, $costs->cashMovements[0]->money()->amountArs());
        self::assertSame(290.0, $costs->cashMovements[0]->money()->exchangeRate());
    }

    public function testRegistersCashMovementInForeignCurrencyUsingCatalogRate(): void
    {
        $costs = new CostRepositoryFake();
        $costs->cashMovementRow = $this->cashRow('BRL', 1.0, 300.0);
        $directory = new CostDirectoryFake();
        $directory->exchangeRates['BRL'] = 280.0;
        $handler = new RegisterTripCashMovement(new CostTripRepositoryFake($this->trip()), $costs, $directory, new CostUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(
            55, 'ANTICIPO', new DateTimeImmutable('2026-11-14 17:48:00'), 300.0, 'BRL', null, 'PIX Mariela'
        ));

        self::assertSame('BRL', $costs->cashMovement?->money()->currency());
        self::assertSame(280.0, $costs->cashMovement?->money()->exchangeRate());
        self::assertSame(84000.0, $costs->cashMovement?->money()->amountArs());
    }

    public function testRejectsForeignCurrencyWithoutRateAndWithoutCatalog(): void
    {
        $handler = new RegisterTripCashMovement(new CostTripRepositoryFake($this->trip()), new CostRepositoryFake(), new CostDirectoryFake(), new CostUnitOfWorkFake());

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('cotización');
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(
            55, 'ANTICIPO', new DateTimeImmutable('2026-11-14 17:48:00'), 300.0, 'BRL', null, null
        ));
    }

    public function testRejectsForeignRateOneWithoutExplicitConfirmation(): void
    {
        $handler = new RegisterTripCashMovement(new CostTripRepositoryFake($this->trip()), new CostRepositoryFake(), new CostDirectoryFake(), new CostUnitOfWorkFake());

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Confirmá');
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(
            55, 'ANTICIPO', new DateTimeImmutable('2026-11-14 17:48:00'), 300.0, 'BRL', 1.0, null, false
        ));
    }

    public function testAllowsForeignRateOneWithExplicitConfirmation(): void
    {
        $costs = new CostRepositoryFake();
        $handler = new RegisterTripCashMovement(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(
            55, 'ANTICIPO', new DateTimeImmutable('2026-11-14 17:48:00'), 300.0, 'BRL', 1.0, null, true
        ));

        self::assertSame(1.0, $costs->cashMovement?->money()->exchangeRate());
        self::assertSame(300.0, $costs->cashMovement?->money()->amountArs());
    }

    public function testArsCashMovementForcesRateOne(): void
    {
        $costs = new CostRepositoryFake();
        $handler = new RegisterTripCashMovement(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(
            55, 'ANTICIPO', new DateTimeImmutable('2026-11-14 17:48:00'), 150000.0, 'ARS', 999.0, null
        ));

        self::assertSame(1.0, $costs->cashMovement?->money()->exchangeRate());
        self::assertSame(150000.0, $costs->cashMovement?->money()->amountArs());
    }

    public function testIssue591MandatoryCaseTotals(): void
    {
        $costs = new CostRepositoryFake();
        $handler = new RegisterTripCashMovement(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(
            55, 'ANTICIPO', new DateTimeImmutable('2026-11-14 17:48:00'), 300.0, 'BRL', 280.0, 'PIX Mariela', false
        ));
        $brlAdvance = $costs->cashMovement?->money()->amountArs();

        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(
            55, 'ANTICIPO', new DateTimeImmutable('2026-11-14 18:00:00'), 150000.0, 'ARS', 1.0, null, false
        ));
        $arsAdvance = $costs->cashMovement?->money()->amountArs();

        self::assertSame(84000.0, $brlAdvance);
        self::assertSame(150000.0, $arsAdvance);
        self::assertSame(234000.0, $brlAdvance + $arsAdvance);
    }

    public function testRejectsForeignCurrencyWithNegativeOrZeroRate(): void
    {
        $handler = new RegisterTripCashMovement(new CostTripRepositoryFake($this->trip()), new CostRepositoryFake(), new CostDirectoryFake(), new CostUnitOfWorkFake());
        $this->expectException(DomainException::class);
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(
            55, 'ANTICIPO', new DateTimeImmutable('2026-11-14 17:48:00'), 100.0, 'USD', 0.0, null, false
        ));
    }

    public function testRejectsForeignCurrencyWithInvalidCurrency(): void
    {
        $directory = new CostDirectoryFake();
        $directory->currencyExistsResult = false;
        $handler = new RegisterTripCashMovement(new CostTripRepositoryFake($this->trip()), new CostRepositoryFake(), $directory, new CostUnitOfWorkFake());
        $this->expectException(DomainException::class);
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(
            55, 'ANTICIPO', new DateTimeImmutable('2026-11-14 17:48:00'), 100.0, 'ZZZ', 10.0, null, false
        ));
    }

    public function testUpdateCashMovementRequiresReasonOnMonetaryChange(): void
    {
        $costs = new CostRepositoryFake();
        $costs->cashMovementRow = $this->cashRow('BRL', 280.0, 300.0);
        $handler = new UpdateTripCashMovement(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostUnitOfWorkFake());
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('motivo');
        $handler->execute($this->actor(['viajes.operar']), new UpdateTripCashMovementCommand(
            55, 77, 'ANTICIPO', new DateTimeImmutable('2026-11-14 17:48:00'), 300.0, 'BRL', 290.0, 'nota', false, null
        ));
    }

    public function testUpdateCashMovementNotesOnlyDoesNotRequireReason(): void
    {
        $costs = new CostRepositoryFake();
        $costs->cashMovementRow = $this->cashRow('BRL', 280.0, 300.0);
        $handler = new UpdateTripCashMovement(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostUnitOfWorkFake());
        $handler->execute($this->actor(['viajes.operar']), new UpdateTripCashMovementCommand(
            55, 77, 'ANTICIPO', new DateTimeImmutable('2026-11-14 17:48:00'), 300.0, 'BRL', null, 'solo nota', false, null
        ));
        self::assertSame(280.0, $costs->cashMovement?->money()->exchangeRate());
        self::assertSame(84000.0, $costs->cashMovement?->money()->amountArs());
        self::assertNull($costs->lastChangeReason);
    }

    public function testCatalogRateChangeDoesNotAffectExistingMovementOnNotesEdit(): void
    {
        $costs = new CostRepositoryFake();
        $costs->cashMovementRow = $this->cashRow('BRL', 280.0, 300.0);
        $directory = new CostDirectoryFake();
        $directory->exchangeRates['BRL'] = 999.0;
        $handler = new UpdateTripCashMovement(new CostTripRepositoryFake($this->trip()), $costs, $directory, new CostUnitOfWorkFake());
        $handler->execute($this->actor(['viajes.operar']), new UpdateTripCashMovementCommand(
            55, 77, 'ANTICIPO', new DateTimeImmutable('2026-11-14 17:48:00'), 300.0, 'BRL', null, 'nota', false, null
        ));
        self::assertSame(280.0, $costs->cashMovement?->money()->exchangeRate());
        self::assertSame(84000.0, $costs->cashMovement?->money()->amountArs());
    }

    public function testRegisterExpenseForeignCurrencyUsesCatalogRate(): void
    {
        $costs = new CostRepositoryFake();
        $directory = new CostDirectoryFake();
        $directory->exchangeRates['USD'] = 1500.0;
        $handler = new RegisterTripExpense(new CostTripRepositoryFake($this->trip()), $costs, $directory, new CostLegRepositoryFake(), new CostUnitOfWorkFake());
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripExpenseCommand(
            55, new DateTimeImmutable('2026-10-20 11:00:00'), 10.0, 3, 'USD', null, 2, false, 'T', 'obs', null, 'CHOFER'
        ));
        self::assertSame(1500.0, $costs->expense?->money()->exchangeRate());
        self::assertSame(15000.0, $costs->expense?->money()->amountArs());
    }

    public function testRegisterFuelForeignCurrencyRejectsMissingRate(): void
    {
        $handler = new RegisterTripFuel(new CostTripRepositoryFake($this->trip()), new CostRepositoryFake(), new CostDirectoryFake(), new CostLegRepositoryFake(), new CostUnitOfWorkFake());
        $this->expectException(DomainException::class);
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripFuelCommand(
            55, new DateTimeImmutable('2026-10-20 10:00:00'), 100.0, 50.0, 'USD', null
        ));
    }

    public function testRegisterFuelForeignRateOneRequiresConfirmation(): void
    {
        $handler = new RegisterTripFuel(new CostTripRepositoryFake($this->trip()), new CostRepositoryFake(), new CostDirectoryFake(), new CostLegRepositoryFake(), new CostUnitOfWorkFake());
        $this->expectException(DomainException::class);
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripFuelCommand(
            55, new DateTimeImmutable('2026-10-20 10:00:00'), 100.0, 50.0, 'USD', 1.0, null, null, null, null, null, false
        ));
    }

    public function testRegisterOtherEarningForeignCurrencyUsesExplicitRate(): void
    {
        $costs = new CostRepositoryFake();
        $handler = new RegisterTripOtherEarning(new CostTripRepositoryFake($this->trip()), $costs, new CostFleetFake(), new CostDirectoryFake(), new CostUnitOfWorkFake());
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripOtherEarningCommand(
            55, 11, new DateTimeImmutable('2026-10-20'), 100.0, 'USD', 1400.0, 'Bono', null, null, null, false
        ));
        self::assertSame(140000.0, $costs->otherEarning?->money()->amountArs());
    }

    public function testUpdateExpenseRequiresReasonOnMonetaryChange(): void
    {
        $costs = new CostRepositoryFake();
        $costs->expenseRow = ['importe' => 100.0, 'moneda' => 'USD', 'cotizacion' => 1000.0, 'importe_ars' => 100000.0, 'concepto_id' => 3, 'cantidad' => 1.0, 'importe_unitario' => null];
        $handler = new UpdateTripExpense(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostLegRepositoryFake(), new CostUnitOfWorkFake());
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('motivo');
        $handler->execute($this->actor(['viajes.operar']), new UpdateTripExpenseCommand(
            55, 77, new DateTimeImmutable('2026-10-20 11:00:00'), 100.0, 3, 'USD', 1100.0, 2, null, 'CHOFER', 'T', 'obs', false, null
        ));
    }

    public function testUpdateExpenseNotesOnlyPreservesHistoricalRate(): void
    {
        $costs = new CostRepositoryFake();
        $costs->expenseRow = ['importe' => 100.0, 'moneda' => 'USD', 'cotizacion' => 1000.0, 'importe_ars' => 100000.0, 'concepto_id' => 3, 'cantidad' => 1.0, 'importe_unitario' => null];
        $handler = new UpdateTripExpense(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostLegRepositoryFake(), new CostUnitOfWorkFake());
        $handler->execute($this->actor(['viajes.operar']), new UpdateTripExpenseCommand(
            55, 77, new DateTimeImmutable('2026-10-20 11:00:00'), 100.0, 3, 'USD', null, 2, null, 'CHOFER', 'T', 'solo nota', false, null
        ));
        self::assertSame(1000.0, $costs->expense?->money()->exchangeRate());
        self::assertSame(100000.0, $costs->expense?->money()->amountArs());
    }

    public function testUpdateFuelRequiresReasonOnMonetaryChange(): void
    {
        $costs = new CostRepositoryFake();
        $costs->fuelRow = ['importe' => 100.0, 'moneda' => 'USD', 'cotizacion' => 1000.0, 'importe_ars' => 100000.0, 'litros' => 50.0];
        $handler = new UpdateTripFuelLoad(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostLegRepositoryFake(), new CostUnitOfWorkFake());
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('motivo');
        $handler->execute($this->actor(['viajes.operar']), new UpdateTripFuelLoadCommand(
            55, 77, new DateTimeImmutable('2026-10-20 10:00:00'), 50.0, 100.0, 'USD', 1200.0, null, null, null, null, null, false, null
        ));
    }

    public function testRejectsMovementWhenTripIsFinalized(): void
    {
        $finalized = Trip::reconstitute(55, 5, 10, 42, Trip::FINALIZADO, new DateTimeImmutable('2026-10-20'), null, new DateTimeImmutable('2026-10-20'), new DateTimeImmutable('2026-10-21'), 100, 200, [new TripAssignment(TripAssignment::TRACTOR, 7, new DateTimeImmutable('2026-10-20')), new TripAssignment(TripAssignment::CHOFER, 11, new DateTimeImmutable('2026-10-20'))], [new TripStop(1, TripStop::CARGA, 'A'), new TripStop(2, TripStop::DESCARGA, 'B')], '');
        $handler = new RegisterTripCashMovement(new CostTripRepositoryFake($finalized), new CostRepositoryFake(), new CostDirectoryFake(), new CostUnitOfWorkFake());
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('finalizado');
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripCashMovementCommand(
            55, 'ANTICIPO', new DateTimeImmutable('2026-10-20 10:00:00'), 100.0, 'ARS', 1.0, null
        ));
    }

    public function testRejectsMovementFromOtherCompany(): void
    {
        $trips = new CostTripRepositoryFake($this->trip());
        $handler = new RegisterTripCashMovement($trips, new CostRepositoryFake(), new CostDirectoryFake(), new CostUnitOfWorkFake());
        $this->expectException(DomainException::class);
        $handler->execute(new ActorContext(1, 99, false, true, [], ['viajes.operar'], []), new RegisterTripCashMovementCommand(
            55, 'ANTICIPO', new DateTimeImmutable('2026-10-20 10:00:00'), 100.0, 'ARS', 1.0, null
        ));
    }

    public function testRejectsMovementFromUnauthorizedBranch(): void
    {
        $handler = new RegisterTripCashMovement(new CostTripRepositoryFake($this->trip()), new CostRepositoryFake(), new CostDirectoryFake(), new CostUnitOfWorkFake());
        $this->expectException(DomainException::class);
        $handler->execute(new ActorContext(1, 5, false, false, [], ['viajes.operar'], [999]), new RegisterTripCashMovementCommand(
            55, 'ANTICIPO', new DateTimeImmutable('2026-10-20 10:00:00'), 100.0, 'ARS', 1.0, null
        ));
    }

    public function testRejectsMovementWithoutPermission(): void
    {
        $handler = new RegisterTripCashMovement(new CostTripRepositoryFake($this->trip()), new CostRepositoryFake(), new CostDirectoryFake(), new CostUnitOfWorkFake());
        $this->expectException(DomainException::class);
        $handler->execute($this->actor(['viajes.ver']), new RegisterTripCashMovementCommand(
            55, 'ANTICIPO', new DateTimeImmutable('2026-10-20 10:00:00'), 100.0, 'ARS', 1.0, null
        ));
    }

    public function testRoundingPreservesFourDecimalsInArs(): void
    {
        $costs = new CostRepositoryFake();
        $handler = new RegisterTripExpense(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostLegRepositoryFake(), new CostUnitOfWorkFake());
        $handler->execute($this->actor(['viajes.operar']), new RegisterTripExpenseCommand(
            55, new DateTimeImmutable('2026-10-20 11:00:00'), 33.33, 3, 'USD', 3.3333, 2, false, 'T', 'obs', null, 'CHOFER'
        ));
        self::assertEqualsWithDelta(111.099, $costs->expense?->money()->amountArs(), 0.0002);
    }

    public function testUpdateFuelNotesOnlyPreservesHistoricalRate(): void
    {
        $costs = new CostRepositoryFake();
        $costs->fuelRow = ['importe' => 100.0, 'moneda' => 'USD', 'cotizacion' => 1000.0, 'importe_ars' => 100000.0, 'litros' => 50.0];
        $handler = new UpdateTripFuelLoad(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostLegRepositoryFake(), new CostUnitOfWorkFake());
        $handler->execute($this->actor(['viajes.operar']), new UpdateTripFuelLoadCommand(
            55, 77, new DateTimeImmutable('2026-10-20 10:00:00'), 50.0, 100.0, 'USD', null, null, null, null, 'nota', null, false, null
        ));
        self::assertSame(1000.0, $costs->fuel?->money()->exchangeRate());
        self::assertSame(100000.0, $costs->fuel?->money()->amountArs());
    }

    public function testUpdateOtherEarningRequiresReasonOnMonetaryChange(): void
    {
        $costs = new CostRepositoryFake();
        $costs->otherEarningRow = ['importe' => 100.0, 'moneda' => 'USD', 'cotizacion' => 1000.0, 'importe_ars' => 100000.0];
        $directory = new CostDirectoryFake();
        $directory->concept = ['id' => 9, 'nombre' => 'Bono', 'categoria' => 'HABER', 'unidad' => 'VIAJE', 'importe_unitario' => 0, 'moneda' => 'ARS', 'permite_editar_importe' => true];
        $handler = new UpdateTripOtherEarning(new CostTripRepositoryFake($this->trip()), $costs, new CostFleetFake(), $directory, new CostUnitOfWorkFake());
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('motivo');
        $handler->execute($this->actor(['viajes.operar']), new UpdateTripOtherEarningCommand(
            55, 77, 11, new DateTimeImmutable('2026-10-20'), 200.0, 'USD', 1000.0, 9, 1.0, 'Bono', null, false, null
        ));
    }

    public function testUpdateOtherEarningNotesOnlyPreservesHistoricalRate(): void
    {
        $costs = new CostRepositoryFake();
        $costs->otherEarningRow = ['importe' => 100.0, 'moneda' => 'USD', 'cotizacion' => 1000.0, 'importe_ars' => 100000.0];
        $directory = new CostDirectoryFake();
        $directory->concept = ['id' => 9, 'nombre' => 'Bono', 'categoria' => 'HABER', 'unidad' => 'VIAJE', 'importe_unitario' => 0, 'moneda' => 'ARS', 'permite_editar_importe' => true];
        $handler = new UpdateTripOtherEarning(new CostTripRepositoryFake($this->trip()), $costs, new CostFleetFake(), $directory, new CostUnitOfWorkFake());
        $handler->execute($this->actor(['viajes.operar']), new UpdateTripOtherEarningCommand(
            55, 77, 11, new DateTimeImmutable('2026-10-20'), 100.0, 'USD', null, 9, 1.0, 'Bono', 'solo nota', false, null
        ));
        self::assertSame(1000.0, $costs->otherEarning?->money()->exchangeRate());
        self::assertSame(100000.0, $costs->otherEarning?->money()->amountArs());
    }

    public function testRejectsUpdateOnFinalizedTrip(): void
    {
        $finalized = Trip::reconstitute(55, 5, 10, 42, Trip::FINALIZADO, new DateTimeImmutable('2026-10-20'), null, new DateTimeImmutable('2026-10-20'), new DateTimeImmutable('2026-10-21'), 100, 200, [new TripAssignment(TripAssignment::TRACTOR, 7, new DateTimeImmutable('2026-10-20')), new TripAssignment(TripAssignment::CHOFER, 11, new DateTimeImmutable('2026-10-20'))], [new TripStop(1, TripStop::CARGA, 'A'), new TripStop(2, TripStop::DESCARGA, 'B')], '');
        $costs = new CostRepositoryFake();
        $costs->cashMovementRow = $this->cashRow('ARS', 1.0, 100.0);
        $handler = new UpdateTripCashMovement(new CostTripRepositoryFake($finalized), $costs, new CostDirectoryFake(), new CostUnitOfWorkFake());
        $this->expectException(DomainException::class);
        $handler->execute($this->actor(['viajes.operar']), new UpdateTripCashMovementCommand(
            55, 77, 'ANTICIPO', new DateTimeImmutable('2026-10-20 10:00:00'), 100.0, 'ARS', 1.0, 'nota', false, null
        ));
    }

    public function testUpdateCashMovementPreservesHistoricalRateWhenMoneyUnchanged(): void
    {
        $costs = new CostRepositoryFake();
        $costs->cashMovementRow = $this->cashRow('BRL', 280.0, 300.0);
        $handler = new UpdateTripCashMovement(new CostTripRepositoryFake($this->trip()), $costs, new CostDirectoryFake(), new CostUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new UpdateTripCashMovementCommand(
            55, 77, 'ANTICIPO', new DateTimeImmutable('2026-11-14 17:48:00'), 300.0, 'BRL', null, 'nota nueva'
        ));

        self::assertSame(280.0, $costs->cashMovement?->money()->exchangeRate());
        self::assertSame(84000.0, $costs->cashMovement?->money()->amountArs());
        self::assertSame('nota nueva', $costs->cashMovement?->notes());
    }

    private function cashRow(string $currency, float $rate, float $amount): array
    {
        return ['id' => 77, 'viaje_id' => 55, 'empresa_id' => 5, 'sucursal_id' => 10, 'tipo' => 'ANTICIPO', 'fecha' => '2026-11-14 17:48:00', 'importe' => $amount, 'moneda' => $currency, 'cotizacion' => $rate, 'importe_ars' => round($amount * $rate, 4), 'observaciones' => 'PIX Mariela'];
    }

    /** @param list<string> $permissions */
    private function actor(array $permissions): ActorContext
    {
        return new ActorContext(1, 5, false, true, [], $permissions, []);
    }

    private function trip(): Trip
    {
        return Trip::reconstitute(
            55,
            5,
            10,
            42,
            Trip::PLANIFICADO,
            new DateTimeImmutable('2026-10-20 08:00:00'),
            new DateTimeImmutable('2026-10-21 18:00:00'),
            null,
            null,
            null,
            null,
            [
                new TripAssignment(TripAssignment::TRACTOR, 7, new DateTimeImmutable('2026-10-20 08:00:00')),
                new TripAssignment(TripAssignment::CHOFER, 11, new DateTimeImmutable('2026-10-20 08:00:00')),
            ],
            [
                new TripStop(1, TripStop::CARGA, 'Rosario'),
                new TripStop(2, TripStop::DESCARGA, 'Córdoba'),
            ],
            '',
        );
    }
}

final class CostTripRepositoryFake implements OperationalTripRepository
{
    public ?float $driverPercentage = null;
    public bool $returnNull = false;


    public function __construct(private readonly Trip $trip)
    {
    }

    public function nextNumber(int $companyId): int
    {
        return 1;
    }

    public function add(Trip $trip, int $actorUserId): int
    {
        return 1;
    }

    public function findForUpdate(int $companyId, ?array $branchIds, int $tripId): ?Trip
    {
        if ($this->returnNull) {
            return null;
        }
        if ($branchIds !== null && ! in_array($this->trip->branchId(), $branchIds, true)) {
            return null;
        }
        if ($this->trip->companyId() !== $companyId) {
            return null;
        }
        return $this->trip;
    }

    public function save(Trip $trip, int $actorUserId): void
    {
    }

    public function updateDetails(Trip $trip, int $actorUserId): void
    {
    }

    public function updateDriverPercentage(int $companyId, int $tripId, int $employeeId, float $percentage, int $actorUserId): void
    {
        $this->tripId = $tripId;
        $this->companyId = $companyId;
        $this->driverPercentage = $percentage;
    }

    public function conflicts(
        int $companyId,
        array $equipmentIds,
        array $employeeIds,
        DateTimeImmutable $from,
        ?DateTimeImmutable $to,
        ?int $excludeTripId = null,
    ): array {
        return [];
    }
    public function updatePlannedReturn(int $companyId, int $tripId, ?DateTimeImmutable $returnAt, int $actorUserId): void {}
}

final class CostRepositoryFake implements TripCostRepository
{
    public ?TripFuelLoad $fuel = null;
    public ?TripExpense $expense = null;
    public ?TripCashMovement $cashMovement = null;
    /** @var list<TripCashMovement> */
    public array $cashMovements = [];
    public ?TripOtherEarning $otherEarning = null;
    public ?array $cashMovementRow = null;
    public ?array $fuelRow = null;
    public ?array $expenseRow = null;
    public ?array $otherEarningRow = null;
    public ?string $lastChangeReason = null;
    public bool $otherEarningUpdated = false;
    public bool $otherEarningDeleted = false;
    public int $tripId = 0;
    public int $companyId = 0;
    public int $branchId = 0;
    public int $reattributedToCash = 0;

    public function addFuel(int $tripId, int $companyId, int $branchId, TripFuelLoad $load, int $actorUserId, ?int $legId = null): int
    {
        $this->tripId = $tripId;
        $this->companyId = $companyId;
        $this->branchId = $branchId;
        $this->fuel = $load;

        return 1;
    }

    public function addExpense(int $tripId, int $companyId, int $branchId, TripExpense $expense, int $actorUserId, ?int $legId = null): int
    {
        $this->tripId = $tripId;
        $this->companyId = $companyId;
        $this->branchId = $branchId;
        $this->expense = $expense;

        return 1;
    }

    public function addCashMovement(int $tripId, int $companyId, int $branchId, TripCashMovement $movement, int $actorUserId): int
    {
        $this->tripId = $tripId;
        $this->companyId = $companyId;
        $this->branchId = $branchId;
        $this->cashMovement = $movement;
        $this->cashMovements[] = $movement;

        return count($this->cashMovements);
    }

    public function updateFuel(int $tripId, int $companyId, int $movementId, TripFuelLoad $load, int $actorUserId, ?int $legId = null, ?string $changeReason = null): bool
    {
        $this->fuel = $load;
        $this->lastChangeReason = $changeReason;
        return true;
    }

    public function updateExpense(int $tripId, int $companyId, int $movementId, TripExpense $expense, int $actorUserId, ?int $legId = null, ?string $changeReason = null): bool
    {
        $this->expense = $expense;
        $this->lastChangeReason = $changeReason;
        return true;
    }

    public function updateCashMovement(int $tripId, int $companyId, int $movementId, TripCashMovement $movement, int $actorUserId, ?string $changeReason = null): bool
    {
        $this->cashMovement = $movement;
        $this->lastChangeReason = $changeReason;
        return true;
    }

    public function softDeleteFuel(int $tripId, int $companyId, int $movementId, int $actorUserId): bool { return true; }
    public function softDeleteExpense(int $tripId, int $companyId, int $movementId, int $actorUserId): bool { return true; }
    public function softDeleteCashMovement(int $tripId, int $companyId, int $movementId, int $actorUserId): bool { return true; }

    public function reattributeCompanyExpensesToCash(int $tripId, int $companyId, int $actorUserId): int
    {
        $this->tripId = $tripId;
        $this->companyId = $companyId;

        return $this->reattributedToCash;
    }

    public function addOtherEarning(int $tripId, int $companyId, int $branchId, TripOtherEarning $earning, int $actorUserId, ?int $logbookEntryId = null): int
    {
        $this->tripId = $tripId;
        $this->companyId = $companyId;
        $this->branchId = $branchId;
        $this->otherEarning = $earning;

        return 1;
    }

    public function updateOtherEarning(int $tripId, int $companyId, int $movementId, TripOtherEarning $earning, int $actorUserId, ?int $logbookEntryId = null, ?string $changeReason = null): bool
    {
        $this->tripId = $tripId;
        $this->companyId = $companyId;
        $this->otherEarning = $earning;
        $this->otherEarningUpdated = true;
        $this->lastChangeReason = $changeReason;

        return true;
    }

    public function softDeleteOtherEarning(int $tripId, int $companyId, int $movementId, int $actorUserId): bool
    {
        $this->tripId = $tripId;
        $this->companyId = $companyId;
        $this->otherEarningDeleted = true;

        return true;
    }

    public function logbookEntryIdForEarning(int $tripId, int $companyId, int $movementId): ?int
    {
        return null;
    }

    public function findCashMovement(int $tripId, int $companyId, int $movementId): ?array { return $this->cashMovementRow; }
    public function findFuelLoad(int $tripId, int $companyId, int $movementId): ?array { return $this->fuelRow; }
    public function fuelLoadsForDuplicateCheck(int $tripId, int $companyId): array { return []; }
    public function findExpense(int $tripId, int $companyId, int $movementId): ?array { return $this->expenseRow; }
    public function findOtherEarning(int $tripId, int $companyId, int $movementId): ?array { return $this->otherEarningRow; }
    public function suspiciousHistoricalMovements(int $companyId): array { return []; }
}

final class CostFleetFake implements TripFleetLookup
{
    public function equipment(int $companyId, int $equipmentId): ?array
    {
        return null;
    }

    public function driver(int $companyId, int $employeeId): ?array
    {
        return ['id' => $employeeId, 'label' => 'Chofer', 'active' => true];
    }
}

final class CostDirectoryFake implements TripDirectoryLookup
{
    public bool $categoryExists = true;
    public bool $currencyExistsResult = true;
    public ?array $concept = null;

    public function customerExists(int $companyId, int $customerId): bool { return true; }
    public function loadUnitExists(int $companyId, int $loadUnitId): bool { return true; }
    public function addressBelongsToCustomer(int $companyId, int $customerId, int $addressId): bool { return true; }
    public function expenseCategoryExists(int $companyId, int $categoryId): bool { return $this->categoryExists; }
    public function paymentMethodExists(int $companyId, int $paymentMethodId): bool { return true; }
    public function concept(int $companyId, int $conceptId): ?array { return $this->concept; }
    public function currencyExists(string $code): bool { return $this->currencyExistsResult; }
    /** @var array<string,float> */
    public array $exchangeRates = [];
    public function exchangeRateFor(int $companyId, string $currency): ?float
    {
        $currency = strtoupper(trim($currency));
        if ($currency === 'ARS') {
            return 1.0;
        }
        return $this->exchangeRates[$currency] ?? null;
    }
}

final class CostLegRepositoryFake implements TripLegRepository
{
    public function add(int $companyId, int $branchId, int $tripId, \App\Domain\Trips\TripLeg $leg, int $actorUserId): int
    {
        return 1;
    }

    public function belongsToTrip(int $companyId, int $tripId, int $legId): bool
    {
        return true;
    }

    public function isAnnulled(int $companyId, int $tripId, int $legId): bool
    {
        return false;
    }

    public function update(int $companyId, int $branchId, int $tripId, int $legId, \App\Domain\Trips\TripLeg $leg, int $actorUserId): void
    {
    }

    public function correct(int $companyId, int $branchId, int $tripId, int $legId, \App\Domain\Trips\TripLeg $leg, int $actorUserId, string $reason): void
    {
    }

    public function ordersWithMissingLiquidation(int $companyId, int $tripId): array
    {
        return [];
    }
    public function lastLegEndDate(int $companyId, int $tripId): ?DateTimeImmutable { return null; }
    public function ordersWithMissingEndDate(int $companyId, int $tripId): array { return []; }
    public function completeEndDate(int $companyId, int $branchId, int $tripId, int $legId, DateTimeImmutable $endDate, int $actorUserId, string $reason): bool { return false; }
}

final class CostUnitOfWorkFake implements TripsUnitOfWork
{
    public function transactional(callable $operation): mixed
    {
        return $operation();
    }
}
