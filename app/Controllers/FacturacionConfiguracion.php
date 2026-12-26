<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Application\Identity\ActorContext;
use App\Infrastructure\Identity\SessionActorContext;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;
use Throwable;

/**
 * Facturación → Configuración: conexión con el Portal Vogel, emisor fiscal y
 * alícuotas de IVA de la empresa.
 *
 * Reemplaza en producción (Ferozo, sin CLI) al comando `facturacion:conexion`
 * y al seeder de alícuotas. El controlador no consulta tablas: toda la lectura
 * y la escritura pasan por casos de uso con `facturacion.configurar` y la
 * empresa del actor. La clave de API nunca vuelve en la respuesta ni queda en
 * el input recordado tras un error.
 */
final class FacturacionConfiguracion extends BaseController
{
    private const PAGE = '/mantenimiento/facturacion/configuracion';

    public function index(): string|RedirectResponse
    {
        try {
            $actor = $this->actor();
            $payload = service('getConfiguracionFacturacion')->execute($actor);
            $payload['urls'] = [
                'conexion' => base_url('mantenimiento/facturacion/configuracion/conexion'),
                'probar' => base_url('mantenimiento/facturacion/configuracion/probar'),
                'emisor' => base_url('mantenimiento/facturacion/configuracion/emisor'),
                'alicuotas' => base_url('mantenimiento/facturacion/configuracion/alicuotas'),
                'list' => base_url('mantenimiento/facturacion'),
                'portal' => base_url('inicio'),
            ];
            // Alias con el nombre que usan las demas paginas del modulo.
            $payload['links'] = $payload['urls'];
            $payload['permissions'] = [
                'configurar' => $actor->hasPermission('facturacion.configurar'),
                'ver' => $actor->hasPermission('facturacion.ver'),
                'emitir' => $actor->hasPermission('facturacion.emitir'),
            ];
            $payload['old'] = [
                'conexion' => $this->oldSection(['base_url', 'ambiente', 'timeout_segundos', 'cuit_emisor']),
                'emisor' => $this->oldSection([
                    'cuit', 'razon_social', 'nombre_fantasia', 'domicilio', 'localidad', 'provincia',
                    'codigo_postal', 'condicion_iva_id', 'ingresos_brutos', 'inicio_actividades',
                ]),
            ];

            return $this->renderApp(
                $actor,
                'facturacion-configuracion',
                'facturacion-configuracion',
                'Configuración de facturación',
                $payload,
            );
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo cargar la configuración de facturación.', '/inicio');
        }
    }


    /**
     * Prueba la configuración guardada contra el Portal Vogel y responde JSON.
     *
     * Un resultado con errores de configuración es HTTP 200: la prueba se
     * hizo y el cuerpo explica qué corregir. Sin permiso, 403; falla
     * inesperada, 500 con mensaje genérico y registro sin secretos.
     */
    public function testConnection(): ResponseInterface
    {
        try {
            $actor = $this->actor();
            $resultado = service('probarConexionFacturacion')->execute($actor);

            return $this->response
                ->setHeader('Cache-Control', 'no-store')
                ->setJSON($resultado->toArray());
        } catch (DomainException $exception) {
            return $this->response
                ->setStatusCode(403)
                ->setHeader('Cache-Control', 'no-store')
                ->setJSON(['error' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            log_message('error', 'Falló la prueba de conexión de facturación ({clase}).', [
                'clase' => $exception::class,
            ]);

            return $this->response
                ->setStatusCode(500)
                ->setHeader('Cache-Control', 'no-store')
                ->setJSON(['error' => 'No se pudo completar la prueba de conexión. Intentá de nuevo y, si sigue fallando, revisá el registro del servidor.']);
        }
    }

    public function saveConnection(): RedirectResponse
    {
        try {
            $actor = $this->actor();
            service('guardarConexionFacturacion')->execute($actor, [
                'base_url' => $this->request->getPost('base_url'),
                'ambiente' => $this->request->getPost('ambiente'),
                'api_key' => $this->request->getPost('api_key'),
                'timeout_segundos' => $this->request->getPost('timeout_segundos'),
                'cuit_emisor' => $this->request->getPost('cuit_emisor'),
            ]);

            return redirect()->to(self::PAGE . '#conexion')
                ->with('success', 'La conexión con el Portal Vogel quedó guardada.');
        } catch (Throwable $exception) {
            return $this->failureWithFilteredInput(
                $exception,
                'No se pudo guardar la conexión de facturación.',
                self::PAGE . '#conexion',
                ['api_key'],
            );
        }
    }

    public function saveIssuer(): RedirectResponse
    {
        try {
            $actor = $this->actor();
            service('guardarEmisorFiscal')->execute($actor, [
                'cuit' => $this->request->getPost('cuit'),
                'razon_social' => $this->request->getPost('razon_social'),
                'nombre_fantasia' => $this->request->getPost('nombre_fantasia'),
                'domicilio' => $this->request->getPost('domicilio'),
                'localidad' => $this->request->getPost('localidad'),
                'provincia' => $this->request->getPost('provincia'),
                'codigo_postal' => $this->request->getPost('codigo_postal'),
                'condicion_iva_id' => $this->request->getPost('condicion_iva_id'),
                'ingresos_brutos' => $this->request->getPost('ingresos_brutos'),
                'inicio_actividades' => $this->request->getPost('inicio_actividades'),
            ]);

            return redirect()->to(self::PAGE . '#emisor')
                ->with('success', 'Los datos del emisor fiscal quedaron guardados.');
        } catch (Throwable $exception) {
            return $this->failureWithInput($exception, 'No se pudieron guardar los datos del emisor fiscal.', self::PAGE . '#emisor');
        }
    }

    public function seedRates(): RedirectResponse
    {
        try {
            $actor = $this->actor();
            $insertadas = service('cargarAlicuotasIvaEstandar')->execute($actor);

            $mensaje = $insertadas > 0
                ? 'Se cargaron ' . $insertadas . ($insertadas === 1 ? ' alícuota' : ' alícuotas') . ' estándar de ARCA.'
                : 'Las alícuotas estándar de ARCA ya estaban cargadas.';

            return redirect()->to(self::PAGE . '#alicuotas')->with('success', $mensaje);
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudieron cargar las alícuotas estándar de ARCA.', self::PAGE . '#alicuotas');
        }
    }

    /**
     * Valores recordados tras un error, solo los campos indicados y solo si el
     * formulario los envió. Si el campo no viene en el input recordado no se
     * incluye la clave: la pantalla cae al valor guardado en lugar de quedar
     * vacía. La API key no está entre ellos a propósito: nunca se rellena con
     * lo que el operador escribió ni con lo guardado.
     *
     * @param list<string> $campos
     * @return array<string,string>
     */
    private function oldSection(array $campos): array
    {
        $valores = [];
        foreach ($campos as $campo) {
            $valor = old($campo, null, 'raw');
            if ($valor === null) {
                continue;
            }

            $valores[$campo] = (string) $valor;
        }

        return $valores;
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
            log_message('error', 'Falló la configuración de facturación: {message}', ['message' => $exception->getMessage()]);
        }

        $message = $exception instanceof DomainException
            ? $exception->getMessage()
            : (ENVIRONMENT === 'development' ? $fallback . ' ' . $exception->getMessage() : $fallback);

        return redirect()->to($location)->with('error', $message);
    }

    private function failureWithInput(Throwable $exception, string $fallback, string $location): RedirectResponse
    {
        return $this->failure($exception, $fallback, $location)->withInput();
    }

    /**
     * Como `withInput()`, pero sin dejar los campos indicados en la sesión: la
     * API key tipeada no debe sobrevivir a un error de validación.
     *
     * @param list<string> $except
     */
    private function failureWithFilteredInput(Throwable $exception, string $fallback, string $location, array $except): RedirectResponse
    {
        $post = $this->request->getPost();
        foreach ($except as $campo) {
            unset($post[$campo]);
        }

        session()->setFlashdata('_ci_old_input', [
            'get' => $this->request->getGet(),
            'post' => $post,
        ]);

        return $this->failure($exception, $fallback, $location);
    }
}
