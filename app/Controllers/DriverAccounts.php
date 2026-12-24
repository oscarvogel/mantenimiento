<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Application\Identity\ActorContext;
use App\Infrastructure\Identity\SessionActorContext;
use CodeIgniter\HTTP\RedirectResponse;
use DomainException;
use Throwable;

/**
 * Cuenta corriente de choferes, etapa 1 (solo consulta).
 *
 * Traduce la petición a los casos de uso; la autorización, el alcance por
 * empresa y sucursal y el permiso se validan en Application.
 */
final class DriverAccounts extends BaseController
{
    private const ACCOUNTS = '/viajes/cuentas-choferes';

    public function index(): string|RedirectResponse
    {
        try {
            $actor = $this->actor();
            $payload = service('listDriverAccounts')->execute(
                $actor,
                $this->request->getGet('q') === null ? null : (string) $this->request->getGet('q'),
                $this->request->getGet('saldo') === null ? null : (string) $this->request->getGet('saldo'),
                $this->page(),
            );
            $payload['links'] = $this->links();
            $payload['returnTo'] = self::ACCOUNTS;

            return $this->renderApp($actor, 'driver-accounts', 'driver-accounts', 'Cuentas de choferes', $payload);
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudieron cargar las cuentas de choferes.', '/viajes/operativos');
        }
    }

    public function show(int $driverId): string|RedirectResponse
    {
        try {
            $actor = $this->actor();
            $payload = service('getDriverAccount')->execute(
                $actor,
                $driverId,
                $this->request->getGet('desde') === null ? null : (string) $this->request->getGet('desde'),
                $this->request->getGet('hasta') === null ? null : (string) $this->request->getGet('hasta'),
            );
            $payload['links'] = $this->links();
            $payload['returnTo'] = self::ACCOUNTS . '/' . $driverId;

            return $this->renderApp(
                $actor,
                'driver-account-detail',
                'driver-account-detail',
                'Cuenta del chofer · ' . $payload['driver']['nombre_completo'],
                $payload,
            );
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo cargar la cuenta del chofer.', self::ACCOUNTS);
        }
    }

    /** @return array<string,string> */
    private function links(): array
    {
        return [
            'accounts' => base_url('viajes/cuentas-choferes'),
            'tripsBase' => base_url('viajes/operativos'),
        ];
    }

    private function page(): int
    {
        $page = (int) ($this->request->getGet('pagina') ?? 1);

        return $page > 0 ? $page : 1;
    }

    private function actor(): ActorContext
    {
        $actor = (new SessionActorContext())->current();
        if ($actor === null) {
            throw new DomainException('Tu sesión no está disponible.');
        }

        return $actor;
    }

    private function failure(Throwable $exception, string $fallback, string $location): RedirectResponse
    {
        if (! $exception instanceof DomainException) {
            log_message('error', 'Falló la consulta de cuentas de choferes: {message}', ['message' => $exception->getMessage()]);
        }
        $message = $exception instanceof DomainException
            ? $exception->getMessage()
            : (ENVIRONMENT === 'development' ? $fallback . ' ' . $exception->getMessage() : $fallback);

        return redirect()->to($location)->withInput()->with('error', $message);
    }
}
