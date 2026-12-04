<?php

declare(strict_types=1);

use App\Application\Gerencial\GetTripsResultWithMaintenance;
use App\Application\Gerencial\ListMaintenanceObservations;
use App\Application\Trips\GetClosedTripResults;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

final class GerencialTripsHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    public function testServiceIsWired(): void
    {
        self::assertInstanceOf(GetClosedTripResults::class, service('getClosedTripResults'));
        self::assertInstanceOf(GetTripsResultWithMaintenance::class, service('getTripsResultWithMaintenance'));
        self::assertInstanceOf(ListMaintenanceObservations::class, service('listMaintenanceObservations'));
    }

    public function testAnonymousCannotOpenTheResult(): void
    {
        $this->get('gerencial/viajes')->assertRedirect();
    }

    public function testAnonymousCannotOpenTheMissingAmountList(): void
    {
        $this->get('gerencial/viajes/ordenes-sin-monto')->assertRedirect();
    }
}
