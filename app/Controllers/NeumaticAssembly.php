<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Application\Identity\ActorContext;
use App\Domain\Neumaticos\NeumaticAxleLayout;
use App\Infrastructure\Identity\SessionActorContext;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;
use Throwable;

/**
 * Armado de neumáticos del camión y sus semirremolques vigentes.
 *
 * Traduce la request a los casos de uso del contexto:
 * - GET con `camion` (id del tractor) → `GetNeumaticAssembly`.
 * - POST `asignar` con `camion_id`, `equipo_id`, `neumatico_id`, `eje`, `lado`,
 *   `lugar` y `km` → `AssignNeumaticOnTruck` (sin `fecha` ni `boton`: la fecha
 *   la toma el reloj y el botón no se pide en esta pantalla).
 * - POST `configuracion` con `camion_id`, `equipo_id`, `cantidad_ejes` y
 *   `tipo_eje_1..tipo_eje_N` (SIMPLE|DOBLE) → `SaveNeumaticAxleConfiguration`.
 *
 * Las URLs de ficha de cada ocupante se arman acá; el Vue no concatena rutas.
 */
final class NeumaticAssembly extends BaseController
{
    private const BASE = 'neumaticos/armado';

    public function index(): string|ResponseInterface|RedirectResponse
    {
        try {
            $actor = $this->actor();
            $raw = trim((string) $this->request->getGet('camion'));
            $tractorId = $raw === '' ? null : (ctype_digit($raw) ? (int) $raw : 0);
            $payload = service('getNeumaticAssembly')->execute($actor, $tractorId);

            foreach ($payload['unidades'] as &$unit) {
                foreach ($unit['positions'] as &$position) {
                    if (($position['occupied'] ?? false) && isset($position['tire']['id'])) {
                        $position['tire']['url'] = base_url('neumaticos/' . (int) $position['tire']['id']);
                    }
                }
                unset($position);
            }
            unset($unit);

            $payload['urls'] = [
                'index' => base_url(self::BASE),
                'assign' => base_url(self::BASE . '/asignar'),
                'configure' => base_url(self::BASE . '/configuracion'),
                'registry' => base_url('neumaticos'),
                'masters' => base_url('neumaticos/maestros'),
            ];
            $payload['oldInput'] = [];
            if ($tractorId !== null && $tractorId > 0) {
                $payload['oldInput']['camion_id'] = (string) $tractorId;
            }
            foreach (['equipo_id', 'neumatico_id', 'km', 'eje', 'lado', 'lugar', 'cantidad_ejes'] as $field) {
                $value = old($field);
                if (is_string($value) && $value !== '') {
                    $payload['oldInput'][$field] = $value;
                }
            }
            for ($axle = 1; $axle <= NeumaticAxleLayout::MAX_AXLES; $axle++) {
                $field = 'tipo_eje_' . $axle;
                $value = old($field);
                if (is_string($value) && $value !== '') {
                    $payload['oldInput'][$field] = $value;
                }
            }

            return $this->renderApp($actor, 'tire-assembly', 'tire-assembly', 'Armado del camión', $payload);
        } catch (Throwable $exception) {
            return $this->failure($exception, base_url(self::BASE), 'No se pudo abrir el armado del camión.');
        }
    }

    public function assign(): RedirectResponse
    {
        $camionRaw = trim((string) $this->request->getPost('camion_id'));
        $camionId = ctype_digit($camionRaw) ? (int) $camionRaw : 0;
        $back = base_url(self::BASE) . ($camionId > 0 ? '?camion=' . $camionId : '');
        try {
            if ($camionId <= 0) {
                throw new DomainException('Elegí el camión para asignar el neumático.');
            }
            $equipmentId = $this->requiredPositiveInt('equipo_id', 'Elegí la unidad del camión donde asignar el neumático.');
            $neumaticId = $this->requiredPositiveInt('neumatico_id', 'Elegí el neumático a asignar.');
            $axle = $this->requiredPositiveInt('eje', 'Elegí el eje de la posición.');
            $side = trim((string) $this->request->getPost('lado'));
            $slot = trim((string) $this->request->getPost('lugar'));
            $kilometers = $this->requiredNonNegativeInt('km', 'Indicá los km de la unidad para asignar el neumático.');

            $result = service('assignNeumaticOnTruck')->execute(
                $this->actor(),
                $camionId,
                $equipmentId,
                $neumaticId,
                $axle,
                $side,
                $slot,
                $kilometers,
            );

            $message = sprintf('Quedó colocado en %s, %s.', $result['equipment'], $result['position']);
            if ($result['movedToBranch']) {
                $message .= ' Pasó a la sucursal del equipo.';
            }
            if ($result['depositExits'] > 0) {
                $message .= ' Se registró su salida del depósito.';
            }

            return redirect()->to($back)->with('success', $message);
        } catch (Throwable $exception) {
            return $this->failure($exception, $back, 'No se pudo asignar el neumático en el armado.');
        }
    }

    public function configure(): RedirectResponse
    {
        $camionRaw = trim((string) $this->request->getPost('camion_id'));
        $camionId = ctype_digit($camionRaw) ? (int) $camionRaw : 0;
        $back = base_url(self::BASE) . ($camionId > 0 ? '?camion=' . $camionId : '');
        try {
            $equipmentId = $this->requiredPositiveInt('equipo_id', 'Elegí la unidad del camión para configurar sus ejes.');
            $countRaw = trim((string) $this->request->getPost('cantidad_ejes'));
            if (! ctype_digit($countRaw)) {
                throw new DomainException('Indicá la cantidad de ejes como un número entero.');
            }
            $count = (int) $countRaw;
            $types = [];
            if ($count >= 1 && $count <= NeumaticAxleLayout::MAX_AXLES) {
                for ($axle = 1; $axle <= $count; $axle++) {
                    $types[$axle] = trim((string) $this->request->getPost('tipo_eje_' . $axle));
                }
            }
            $layout = NeumaticAxleLayout::fromCount($count, $types);

            $result = service('saveNeumaticAxleConfiguration')->execute($this->actor(), $equipmentId, $layout);

            return redirect()->to($back)->with('success', sprintf(
                'La configuración de %d ejes de %s quedó guardada.',
                $result['axleCount'],
                $result['equipment'],
            ));
        } catch (Throwable $exception) {
            return $this->failure($exception, $back, 'No se pudo guardar la configuración de ejes del armado.');
        }
    }

    private function requiredPositiveInt(string $field, string $message): int
    {
        $value = $this->requiredNonNegativeInt($field, $message);
        if ($value <= 0) {
            throw new DomainException($message);
        }

        return $value;
    }

    private function requiredNonNegativeInt(string $field, string $message): int
    {
        $value = trim((string) $this->request->getPost($field));
        if ($value === '' || preg_match('/^\d+$/', $value) !== 1) {
            throw new DomainException($message);
        }

        return (int) $value;
    }

    private function actor(): ActorContext
    {
        $actor = (new SessionActorContext())->current();
        if ($actor === null || $actor->isSuperAdmin() || $actor->companyId() === null) {
            throw new DomainException('El armado de neumáticos requiere una cuenta de empresa.');
        }

        return $actor;
    }

    private function failure(Throwable $exception, string $back, string $fallback): RedirectResponse
    {
        if (! $exception instanceof DomainException) {
            log_message('error', 'Falló una operación del armado de neumáticos: {message}', ['message' => $exception->getMessage()]);
        }

        return redirect()->to($back)->withInput()->with('error', $exception instanceof DomainException
            ? $exception->getMessage()
            : $fallback);
    }
}
