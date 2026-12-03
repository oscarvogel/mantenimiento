<?php

declare(strict_types=1);

use App\Application\Trips\ConfirmTripFuelConsumption;
use App\Application\Trips\PreviewTripFuelConsumption;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

final class OperationalTripFuelImportHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    public function testServicesAreWired(): void
    {
        self::assertInstanceOf(PreviewTripFuelConsumption::class, service('previewTripFuelConsumption'));
        self::assertInstanceOf(ConfirmTripFuelConsumption::class, service('confirmTripFuelConsumption'));
    }

    public function testAnonymousCannotOpenThePreview(): void
    {
        $this->get('viajes/operativos/1/combustible/importar?token=' . str_repeat('a', 48))->assertRedirect();
    }

    public function testMutationsWithoutCsrfAreRejected(): void
    {
        foreach ([
            'viajes/operativos/1/combustible/importar',
            'viajes/operativos/1/combustible/importar/confirmar',
            'viajes/operativos/1/combustible/importar/descartar',
        ] as $path) {
            try {
                $this->post($path);
                self::fail('El POST sin CSRF tenía que rechazarse: ' . $path);
            } catch (SecurityException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
