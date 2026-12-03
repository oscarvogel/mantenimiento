<?php

declare(strict_types=1);

use App\Application\Trips\GetClosedTripResults;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

final class GerencialTripsHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    public function testServiceIsWired(): void
    {
        self::assertInstanceOf(GetClosedTripResults::class, service('getClosedTripResults'));
    }

    public function testAnonymousCannotOpenTheResult(): void
    {
        $this->get('gerencial/viajes')->assertRedirect();
    }
}
