<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Application\Gerencial\MaintenanceObservationFilters;
use App\Application\Identity\ActorContext;
use App\Application\Trips\ClosedTripResultFilters;
use App\Infrastructure\Identity\SessionActorContext;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;
use Throwable;

/**
 * Resultado de viajes cerrados de Gerencial. Solo lectura: traduce los filtros
 * del GET y delega en el caso de uso. El permiso económico se valida en el
 * caso de uso, no solo en la ruta.
 */
final class GerencialTrips extends BaseController
{
    private const BASE = 'gerencial/viajes';

    public function index(): string|ResponseInterface|RedirectResponse
    {
        try {
            $actor = $this->actor();
            $filters = ClosedTripResultFilters::fromQuery($this->request->getGet());
            $requestedPage = filter_var($this->request->getGet('pagina'), FILTER_VALIDATE_INT);
            $page = $requestedPage === false || $requestedPage === null ? 1 : (int) $requestedPage;
            $payload = service('getTripsResultWithMaintenance')->execute($actor, $filters, $page);

            return $this->renderApp($actor, 'trips-result', 'trips-result', 'Resultado de viajes', $payload);
        } catch (Throwable $exception) {
            return $this->failure($exception);
        }
    }

    /**
     * Listado que abren los contadores de OT sin monto o sin conversión.
     * Conserva el período y el equipo, y valida en el caso de uso que el actor
     * pueda ver el resultado económico.
     */
    public function withoutAmount(): string|ResponseInterface|RedirectResponse
    {
        try {
            $actor = $this->actor();
            $filters = MaintenanceObservationFilters::fromQuery($this->request->getGet());
            $payload = service('listMaintenanceObservations')->execute($actor, $filters);

            return $this->renderApp(
                $actor,
                'trips-result',
                'trips-result-missing-amount',
                'OT sin monto del resultado de viajes',
                $payload,
            );
        } catch (Throwable $exception) {
            return $this->failure($exception);
        }
    }

    private function actor(): ActorContext
    {
        $actor = (new SessionActorContext())->current();
        if ($actor === null) {
            throw new DomainException('Tu sesión no está disponible.');
        }

        return $actor;
    }

    /**
     * Con filtros, el error vuelve a la pantalla sin filtros. Sin filtros no
     * hay a dónde volver: se responde 403 para no entrar en un bucle.
     */
    private function failure(Throwable $exception): ResponseInterface|RedirectResponse
    {
        if (! $exception instanceof DomainException) {
            log_message('error', 'Falló el resultado de viajes: {message}', ['message' => $exception->getMessage()]);
        }

        $message = $exception instanceof DomainException
            ? $exception->getMessage()
            : 'No se pudo armar el resultado de los viajes.';
        if ($this->request->getGet() !== []) {
            return redirect()->to(base_url(self::BASE))->with('error', $message);
        }

        return $this->response->setStatusCode(403)->setBody(esc($message));
    }
}
