<?php

declare(strict_types=1);

use App\Application\Trips\AddTripLeg;
use App\Application\Trips\CreateTripConcept;
use App\Application\Trips\CreateTripLocality;
use App\Application\Trips\FinishTrip;
use App\Application\Trips\GenerateDriverSettlementPdf;
use App\Application\Trips\GetDriverSettlement;
use App\Application\Trips\GetTripCompanyResult;
use App\Application\Trips\GenerateOperationalTripSummaryPdf;
use App\Application\Trips\ListTripLocalityProvinces;
use App\Application\Trips\RegisterTripExpense;
use App\Application\Trips\RegisterTripFuel;
use App\Application\Trips\RegisterTripOtherEarning;
use App\Application\Trips\SaveTripLogbookEntry;
use App\Application\Trips\DeleteTripLogbookEntry;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

final class OperationalTripsHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    public function testTripServicesAreWired(): void
    {
        self::assertInstanceOf(AddTripLeg::class, service('addTripLeg'));
        self::assertInstanceOf(FinishTrip::class, service('finishTrip'));
        self::assertInstanceOf(RegisterTripFuel::class, service('registerTripFuel'));
        self::assertInstanceOf(RegisterTripExpense::class, service('registerTripExpense'));
        self::assertInstanceOf(RegisterTripOtherEarning::class, service('registerTripOtherEarning'));
        self::assertInstanceOf(SaveTripLogbookEntry::class, service('saveTripLogbookEntry'));
        self::assertInstanceOf(DeleteTripLogbookEntry::class, service('deleteTripLogbookEntry'));
        self::assertInstanceOf(GenerateOperationalTripSummaryPdf::class, service('generateOperationalTripSummaryPdf'));
        self::assertInstanceOf(CreateTripLocality::class, service('createTripLocality'));
        self::assertInstanceOf(ListTripLocalityProvinces::class, service('listTripLocalityProvinces'));
        self::assertInstanceOf(GetDriverSettlement::class, service('getDriverSettlement'));
        self::assertInstanceOf(GenerateDriverSettlementPdf::class, service('generateDriverSettlementPdf'));
        self::assertInstanceOf(GetTripCompanyResult::class, service('getTripCompanyResult'));
    }

    public function testAnonymousCannotOpenTheCompanyResult(): void
    {
        $this->get('viajes/operativos/42/resultado-empresa')->assertRedirect();
    }

    public function testCompanyResultAndSummaryPdfRequireTheEconomicsPermission(): void
    {
        // Con la pantalla del viaje se liquida al chofer: el margen y el resumen
        // interno quedan detrás del permiso económico.
        $routes = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        foreach (['resultado-empresa', 'resumen.pdf'] as $path) {
            self::assertMatchesRegularExpression(
                "#'viajes/operativos/\(:num\)/" . preg_quote($path, '#') . "',[^\n]*'auth', 'permission:viajes\.economico\.ver'#",
                $routes,
                $path,
            );
        }
    }

    public function testAnonymousCannotOpenTheDriverSettlement(): void
    {
        $this->get('viajes/operativos/42/liquidacion-chofer')->assertRedirect();
    }

    public function testAnonymousCannotDownloadTheDriverSettlementPdf(): void
    {
        $this->get('viajes/operativos/42/liquidacion-chofer.pdf')->assertRedirect();
    }

    public function testDriverSettlementRoutesRequireTheirOwnPermission(): void
    {
        $routes = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        foreach (['liquidacion-chofer', 'liquidacion-chofer.pdf'] as $path) {
            self::assertMatchesRegularExpression(
                "#'viajes/operativos/\\(:num\\)/" . preg_quote($path, '#') . "',[^\\n]*'auth', 'permission:viajes\\.liquidacion_chofer\\.ver'#",
                $routes,
                $path,
            );
        }
    }

    public function testAnonymousCannotOpenOperationalTripsList(): void
    {
        $this->get('viajes/operativos')->assertRedirect();
    }

    public function testAnonymousCannotOpenOperationalTripDetail(): void
    {
        $this->get('viajes/operativos/42')->assertRedirect();
    }

    public function testAnonymousCannotDownloadOperationalTripPdf(): void
    {
        $this->get('viajes/operativos/42/resumen.pdf')->assertRedirect();
    }

    public function testAnonymousCannotOpenCreateForm(): void
    {
        $this->get('viajes/operativos/nuevo')->assertRedirect();
    }

    public function testAnonymousCannotListProvincesForLocalityCreation(): void
    {
        $this->get('viajes/operativos/localidades/provincias')->assertRedirect();
    }

    public function testCreateTripConceptServiceIsWired(): void
    {
        self::assertInstanceOf(CreateTripConcept::class, service('createTripConcept'));
    }

    public function testCreatingAConceptWithoutCsrfIsRejected(): void
    {
        // El alta de un concepto es una mutacion: sin token CSRF no se crea nada.
        $this->expectException(\CodeIgniter\Security\Exceptions\SecurityException::class);

        $this->post('viajes/operativos/42/conceptos', ['nombre' => 'Viático cena']);
    }

    public function testConceptCreationRequiresTripOperationPermission(): void
    {
        $routes = (string) file_get_contents(APPPATH . 'Config/Routes.php');

        self::assertMatchesRegularExpression(
            "#'viajes/operativos/\\(:num\\)/conceptos',[^\\n]*'auth', 'permission:viajes\\.operar'#",
            $routes,
        );
    }

}
