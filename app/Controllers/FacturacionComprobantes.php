<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Application\Facturacion\ArcaConfigurationException;
use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\ComprobanteEmisionInput;
use App\Application\Facturacion\ComprobanteEmitido;
use App\Application\Facturacion\ComprobanteFilters;
use App\Application\Facturacion\ComprobanteLineaInput;
use App\Application\Facturacion\ExportacionInput;
use App\Application\Identity\ActorContext;
use App\Infrastructure\Identity\SessionActorContext;
use App\Presentation\PageSize;
use App\Presentation\TripClosingReturn;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use DateTimeImmutable;
use DomainException;
use Throwable;

/**
 * Facturación → Comprobantes (H3a): listado, emisión y ficha.
 *
 * El controlador no consulta tablas de facturación: el listado, la ficha y el
 * autocomplete pasan por casos de uso con read model. La emisión delega en el
 * caso de uso `EmitirComprobante`; un rechazo o un pendiente de ARCA son
 * resultados que se muestran, nunca errores 500.
 */
final class FacturacionComprobantes extends BaseController
{
    private const LIST = '/mantenimiento/facturacion';
    private const CREATE = '/mantenimiento/facturacion/emitir';

    public function index(): string|RedirectResponse
    {
        try {
            $actor = $this->actor();
            $filters = new ComprobanteFilters(
                search: $this->get('q'),
                tipo: $this->getInt('tipo'),
                estado: $this->get('estado'),
                from: $this->get('desde'),
                to: $this->get('hasta'),
                page: max(1, (int) ($this->request->getGet('page') ?? 1)),
                perPage: PageSize::normalize($this->request->getGet('por_pagina')),
            );
            $payload = service('listFacturacionComprobantes')->execute($actor, $filters);
            $payload['links'] = $this->links();
            $payload['returnTo'] = self::LIST . '?' . http_build_query(array_filter(
                $filters->toQuery(),
                static fn ($value): bool => $value !== null,
            ));
            $payload['pagination'] = $this->pagination($payload['pagination'], $filters);

            return $this->renderApp(
                $actor,
                'facturacion-comprobantes',
                'facturacion-comprobantes',
                'Comprobantes de venta',
                $payload,
            );
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudieron cargar los comprobantes de venta.', '/inicio');
        }
    }

    public function create(): string|RedirectResponse
    {
        try {
            $actor = $this->actor();
            $payload = service('getFacturacionComprobanteForm')->execute($actor);
            $payload['links'] = $this->links();
            $old = $this->oldFormInput();

            // Volver al resultado del viaje para la empresa, desde donde se
            // factura, o al panel de cierre si el enlace es anterior.
            $back = TripClosingReturn::sanitize($this->request->getGet('volver'));
            if ($back !== null) {
                $payload['back'] = [
                    'href' => base_url(ltrim($back, '/')),
                    'label' => str_ends_with($back, '/resultado-empresa')
                        ? 'Volver al resultado para la empresa'
                        : 'Volver al cierre del viaje',
                ];
            }

            // Emisión desde un viaje: el prellenado revalida los tramos y
            // arma los renglones. Sin viaje/tramos, es el formulario manual.
            $viajeId = $this->getInt('viaje') ?? ((int) ($old['viaje'] ?? 0) ?: null);
            $tramos = $this->request->getGet('tramos');
            if (! is_array($tramos) || $tramos === []) {
                $tramos = $old['tramos'] ?? [];
            }
            if ($viajeId !== null && $viajeId > 0 && $tramos !== []) {
                $payload['prefill'] = service('prepararFacturaDeViajeForm')->execute($actor, $viajeId, $tramos);
            }

            $payload['old'] = $old;
            if (($payload['old']['referencia_externa'] ?? '') === '') {
                $payload['old']['referencia_externa'] = $payload['referenciaExterna'];
            }

            return $this->renderApp(
                $actor,
                'facturacion-comprobante-form',
                'facturacion-comprobante-form',
                'Emitir comprobante',
                $payload,
            );
        } catch (Throwable $exception) {
            $viajeId = $this->getInt('viaje') ?? (int) (old('viaje', null, 'raw') ?? 0);
            $location = $viajeId > 0 ? '/viajes/operativos/' . $viajeId : '/inicio';

            return $this->failure($exception, 'No se pudo preparar la emisión del comprobante.', $location);
        }
    }

    public function store(): RedirectResponse
    {
        try {
            // Sin `trim`: el HTML del editor debe llegar tal cual al caso de
            // uso, que lo sanea y valida.
            $observacionesPost = $this->request->getPost('observaciones');
            $observaciones = is_string($observacionesPost) ? $observacionesPost : null;

            $tipoComprobante = (int) $this->request->getPost('tipo_comprobante');

            $input = new ComprobanteEmisionInput(
                clienteId: (int) $this->request->getPost('cliente_id'),
                tipoComprobante: $tipoComprobante,
                puntoVenta: (int) $this->request->getPost('punto_venta'),
                fecha: $this->requiredDate('fecha', 'La fecha del comprobante'),
                referenciaExterna: trim((string) $this->request->getPost('referencia_externa')),
                renglones: $this->renglones(),
                concepto: (int) ($this->request->getPost('concepto') ?? 1),
                moneda: (string) ($this->request->getPost('moneda') ?? 'PES'),
                cotizacion: (string) ($this->request->getPost('cotizacion') ?? ''),
                fechaServicioDesde: $this->optionalDate('fecha_servicio_desde'),
                fechaServicioHasta: $this->optionalDate('fecha_servicio_hasta'),
                fechaVencimientoPago: $this->optionalDate('fecha_vencimiento_pago'),
                observaciones: $observaciones,
                exportacion: $this->exportacionInput($tipoComprobante),
                confirmaDiferencia: $this->request->getPost('confirma_diferencia') === '1',
            );
            $actor = $this->actor();

            $viajeId = (int) ($this->request->getPost('viaje') ?? 0);
            $tramos = $this->request->getPost('tramos');
            $tramos = is_array($tramos) ? array_values($tramos) : [];

            if ($viajeId > 0 && $tramos !== []) {
                // El formulario es editable, pero los tramos se revalidan en
                // el servidor antes de autorizar contra ARCA.
                $resultado = service('emitirFacturaDeViaje')->execute($actor, $input, $viajeId, $tramos);
            } else {
                $command = service('prepararEmisionComprobante')->execute($actor, $input);
                $resultado = service('emitirComprobante')->execute($actor, $command);
            }

            [$level, $message] = $this->emissionMessage($resultado);

            return redirect()->to(self::LIST . '/' . $resultado->comprobanteId)->with($level, $message);
        } catch (Throwable $exception) {
            return $this->failureWithInput($exception, 'No se pudo emitir el comprobante.', self::CREATE);
        }
    }

    /**
     * Consulta el estado de un comprobante pendiente o incierto.
     *
     * @return array<string,mixed>
     */
    public function refresh(int $comprobanteId): RedirectResponse
    {
        try {
            $resultado = service('consultarEstadoComprobante')->execute($this->actor(), $comprobanteId);
            [$level, $message] = $this->emissionMessage($resultado);

            return redirect()->to(self::LIST . '/' . $comprobanteId)->with($level, $message);
        } catch (Throwable $exception) {
            return $this->failure(
                $exception,
                'No se pudo consultar el estado del comprobante.',
                self::LIST . '/' . $comprobanteId,
            );
        }
    }

    /**
     * Reintenta la emisión de un comprobante pendiente con su misma
     * referencia. El caso de uso valida permiso, empresa, estado y consulta
     * el portal antes de reenviar; el controlador solo traduce la respuesta.
     */
    public function retry(int $comprobanteId): RedirectResponse
    {
        try {
            $resultado = service('reintentarEmisionComprobante')->execute($this->actor(), $comprobanteId);
            [$level, $message] = $this->emissionMessage($resultado);

            return redirect()->to(self::LIST . '/' . $comprobanteId)->with($level, $message);
        } catch (Throwable $exception) {
            return $this->failure(
                $exception,
                'No se pudo reintentar la emisión del comprobante.',
                self::LIST . '/' . $comprobanteId,
            );
        }
    }

    /**
     * Descarta un comprobante pendiente que el portal confirma como no
     * recibido. El motivo viaja en el POST y se valida en el caso de uso.
     */
    public function discard(int $comprobanteId): RedirectResponse
    {
        try {
            $motivo = (string) ($this->request->getPost('motivo') ?? '');
            $resultado = service('descartarComprobantePendiente')
                ->execute($this->actor(), $comprobanteId, $motivo);
            [$level, $message] = $this->emissionMessage($resultado);

            return redirect()->to(self::LIST . '/' . $comprobanteId)->with($level, $message);
        } catch (Throwable $exception) {
            return $this->failure(
                $exception,
                'No se pudo descartar el comprobante.',
                self::LIST . '/' . $comprobanteId,
            );
        }
    }

    public function show(int $comprobanteId): string|RedirectResponse
    {
        try {
            $actor = $this->actor();
            $payload = service('getFacturacionComprobanteFicha')->execute($actor, $comprobanteId);
            $payload['links'] = $this->links();

            return $this->renderApp(
                $actor,
                'facturacion-comprobante-ficha',
                'facturacion-comprobante-ficha',
                'Comprobante · ' . $payload['numero_visible'],
                $payload,
            );
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo cargar el comprobante.', self::LIST);
        }
    }

    /**
     * Reimpresión del comprobante autorizado como PDF con QR fiscal.
     *
     * El caso de uso vuelve a exigir el permiso y el scope de empresa: la ruta
     * no es la única barrera. Un comprobante de otra empresa o no autorizado
     * vuelve a la ficha con un mensaje, nunca como un PDF vacío.
     */
    public function printPdf(int $comprobanteId): ResponseInterface|RedirectResponse
    {
        try {
            $pdf = service('generateComprobantePdf')->execute($this->actor(), $comprobanteId);

            return $this->response
                ->setHeader('Content-Type', 'application/pdf')
                ->setHeader('Content-Disposition', 'inline; filename="' . $pdf['filename'] . '"')
                ->setHeader('Content-Length', (string) strlen($pdf['content']))
                ->setHeader('Cache-Control', 'private, no-store')
                ->setHeader('X-Content-Type-Options', 'nosniff')
                ->setBody($pdf['content']);
        } catch (Throwable $exception) {
            return $this->failure(
                $exception,
                'No se pudo generar el comprobante imprimible.',
                self::LIST . '/' . $comprobanteId,
            );
        }
    }

    /**
     * Autocomplete de clientes. Con menos de dos caracteres devuelve una lista
     * vacía; el mínimo y el máximo los aplica el caso de uso.
     */
    public function clients(): ResponseInterface
    {
        try {
            $clientes = service('buscarClientesFacturacion')->execute($this->actor(), $this->get('q'));

            return $this->response->setJSON(['clientes' => $clientes]);
        } catch (DomainException $exception) {
            return $this->response
                ->setStatusCode(403)
                ->setJSON(['clientes' => [], 'message' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            log_message('error', 'Falló el autocomplete de clientes de facturación: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return $this->response
                ->setStatusCode(422)
                ->setJSON([
                    'clientes' => [],
                    'message' => ENVIRONMENT === 'development'
                        ? 'No se pudo buscar clientes. ' . $exception->getMessage()
                        : 'No se pudo buscar clientes.',
                ]);
        }
    }

    /**
     * Parámetros de exportación del portal para la Factura E. Devuelve el
     * catálogo tal como lo entrega el caso de uso; un permiso faltante es 403
     * y una falla del portal o de configuración es 422 con mensaje humano.
     */
    public function exportParameters(): ResponseInterface
    {
        try {
            return $this->response->setJSON(
                service('obtenerParametrosExportacion')->execute($this->actor())
            );
        } catch (DomainException $exception) {
            return $this->response
                ->setStatusCode(403)
                ->setJSON(['message' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            log_message('error', 'Falló la consulta de parámetros de exportación: {message}', [
                'message' => $exception->getMessage(),
            ]);

            $message = in_array($exception::class, [
                ArcaConfigurationException::class,
                \App\Application\Facturacion\ArcaUnavailableException::class,
            ], true)
                ? $exception->getMessage()
                : (ENVIRONMENT === 'development'
                    ? 'No se pudieron obtener los parámetros de exportación. ' . $exception->getMessage()
                    : 'No se pudieron obtener los parámetros de exportación.');

            return $this->response
                ->setStatusCode(422)
                ->setJSON(['message' => $message]);
        }
    }

    /** @return list<ComprobanteLineaInput> */
    private function renglones(): array
    {
        $raw = $this->request->getPost('renglones');
        if (! is_array($raw) || $raw === []) {
            throw new DomainException('Agregá al menos un renglón al comprobante.');
        }

        $renglones = [];
        foreach (array_values($raw) as $row) {
            if (! is_array($row)) {
                throw new DomainException('El formulario tiene un renglón con un formato inválido.');
            }

            $umedRaw = trim((string) ($row['umed'] ?? ''));
            $codigoRaw = trim((string) ($row['codigo_exportacion'] ?? ''));
            $bonificacionRaw = trim((string) ($row['bonificacion'] ?? ''));

            $renglones[] = new ComprobanteLineaInput(
                descripcion: (string) ($row['descripcion'] ?? ''),
                cantidad: trim((string) ($row['cantidad'] ?? '')),
                precioUnitario: trim((string) ($row['precio_unitario'] ?? '')),
                alicuotaIvaId: (int) ($row['alicuota_iva_id'] ?? 0),
                umed: $umedRaw === '' ? null : (int) $umedRaw,
                codigoExportacion: $codigoRaw === '' ? null : $codigoRaw,
                bonificacion: $bonificacionRaw === '' ? null : $bonificacionRaw,
            );
        }

        return $renglones;
    }

    private function exportacionInput(int $tipoComprobante): ?ExportacionInput
    {
        $raw = $this->request->getPost('exportacion');
        $raw = is_array($raw) ? $raw : [];

        $tieneDatos = false;
        foreach ([
            'tipo_expo', 'forma_pago', 'incoterms', 'incoterms_ds',
            'idioma_cbte', 'fecha_pago', 'permiso_existente',
        ] as $campo) {
            $valor = $raw[$campo] ?? null;
            if ($valor !== null && trim((string) $valor) !== '') {
                $tieneDatos = true;
                break;
            }
        }

        if ($tipoComprobante !== 19 && ! $tieneDatos) {
            return null;
        }

        if ($tipoComprobante === 19 && ! $tieneDatos) {
            throw new DomainException('La Factura E necesita los datos de exportación.');
        }

        $incoterms = trim((string) ($raw['incoterms'] ?? ''));
        $incotermsDs = trim((string) ($raw['incoterms_ds'] ?? ''));
        $permiso = trim((string) ($raw['permiso_existente'] ?? ''));
        $idiomaRaw = trim((string) ($raw['idioma_cbte'] ?? ''));

        return new ExportacionInput(
            tipoExpo: (int) ($raw['tipo_expo'] ?? 0),
            formaPago: trim((string) ($raw['forma_pago'] ?? '')),
            incoterms: $incoterms === '' ? null : $incoterms,
            incotermsDs: $incotermsDs === '' ? null : $incotermsDs,
            idiomaCbte: $idiomaRaw === '' ? 1 : (int) $idiomaRaw,
            fechaPago: $this->optionalDateValue(
                $raw['fecha_pago'] ?? null,
                'La fecha de pago de la exportación',
            ),
            permisoExistente: $permiso === '' ? null : $permiso,
        );
    }

    /** @return array{0:string,1:string} */
    private function emissionMessage(ComprobanteEmitido $resultado): array
    {
        if ($resultado->estado === 'ERROR' && $resultado->codigo === AutorizacionResult::CODIGO_DESCARTADO) {
            return ['success', 'Comprobante descartado. Si era de un viaje, ya podés volver a facturarlo.'];
        }

        $mensaje = $resultado->mensaje === null ? '' : ' ' . mb_substr($resultado->mensaje, 0, 600);
        $codigo = $resultado->codigo === null ? '' : ' (código ' . $resultado->codigo . ')';
        $existente = $resultado->existente ? 'Ese comprobante ya estaba emitido con la misma referencia. ' : '';

        return match ($resultado->estado) {
            'AUTORIZADO' => [
                'success',
                $existente
                    . 'Comprobante autorizado. CAE ' . ($resultado->cae ?? '')
                    . ($resultado->caeVencimiento === null ? '.' : ', vence el ' . $resultado->caeVencimiento->format('d/m/Y') . '.'),
            ],
            'RECHAZADO' => [
                'warning',
                $existente . 'ARCA rechazó el comprobante' . $codigo . ':' . ($mensaje === '' ? ' consultá el detalle en la ficha.' : $mensaje),
            ],
            'PENDIENTE' => [
                'warning',
                $existente . 'La emisión quedó pendiente' . $codigo . ':' . ($mensaje === '' ? '' : $mensaje)
                    . ' ' . $this->mensajePendiente($resultado->codigo) . ' No reemitas con otra referencia.',
            ],
            default => [
                'warning',
                $existente . 'La emisión quedó con error' . $codigo . ':' . ($mensaje === '' ? ' consultá el detalle en la ficha.' : $mensaje),
            ],
        };
    }

    private function mensajePendiente(?string $codigo): string
    {
        return match ($codigo) {
            AutorizacionResult::CODIGO_NO_RECIBIDA => 'La factura no llegó a ARCA. Podés reintentarla o descartarla.',
            AutorizacionResult::CODIGO_EMISION_INCIERTA => 'ARCA pudo haberla autorizado. No hagas otra factura por este viaje. Reintentá: el sistema comprueba antes de emitir. Si sigue igual, verificá el comprobante en ARCA.',
            default => 'Todavía se está procesando. Consultá el estado en unos minutos; si sigue igual después de 10, reintentá la emisión.',
        };
    }

    /** @return array<string,string> */
    private function links(): array
    {
        return [
            'list' => base_url('mantenimiento/facturacion'),
            'create' => base_url('mantenimiento/facturacion/emitir'),
            'store' => base_url('mantenimiento/facturacion'),
            'clientsSearch' => base_url('mantenimiento/facturacion/clientes'),
            'clientesMaestros' => base_url('viajes/maestros'),
            'exportParameters' => base_url('mantenimiento/facturacion/exportacion/parametros'),
            'base' => base_url('mantenimiento/facturacion/'),
            'trips' => base_url('viajes/operativos/'),
            'portal' => base_url('inicio'),
        ];
    }

    /** @param array<string,mixed> $pagination @return array<string,mixed> */
    private function pagination(array $pagination, ComprobanteFilters $filters): array
    {
        $query = array_filter($filters->toQuery(), static fn ($value): bool => $value !== null);
        $query['por_pagina'] = $filters->perPage;
        $url = static fn (int $page): string => self::LIST . '?' . http_build_query([...$query, 'page' => $page]);
        $page = (int) ($pagination['page'] ?? 1);
        $totalPages = (int) ($pagination['totalPages'] ?? 1);

        return $pagination + [
            'pageKey' => 'page',
            'perPageKey' => 'por_pagina',
            'previousUrl' => $page > 1 ? $url($page - 1) : null,
            'nextUrl' => $page < $totalPages ? $url($page + 1) : null,
        ];
    }

    /** @return array<string,mixed> */
    private function oldFormInput(): array
    {
        $renglones = old('renglones', [], 'raw');
        $renglones = is_array($renglones) ? array_values(array_map(static function (mixed $row): array {
            if (! is_array($row)) {
                return [
                    'descripcion' => '',
                    'cantidad' => '',
                    'precio_unitario' => '',
                    'alicuota_iva_id' => '',
                    'umed' => '',
                    'codigo_exportacion' => '',
                    'bonificacion' => '',
                ];
            }

            return [
                'descripcion' => (string) ($row['descripcion'] ?? ''),
                'cantidad' => (string) ($row['cantidad'] ?? ''),
                'precio_unitario' => (string) ($row['precio_unitario'] ?? ''),
                'alicuota_iva_id' => (string) ($row['alicuota_iva_id'] ?? ''),
                'umed' => (string) ($row['umed'] ?? ''),
                'codigo_exportacion' => (string) ($row['codigo_exportacion'] ?? ''),
                'bonificacion' => (string) ($row['bonificacion'] ?? ''),
            ];
        }, $renglones)) : [];

        $exportOld = old('exportacion', [], 'raw');
        $exportOld = is_array($exportOld) ? $exportOld : [];

        return [
            'cliente_id' => (string) (old('cliente_id', null, 'raw') ?? ''),
            'cliente_nombre' => (string) (old('cliente_nombre', null, 'raw') ?? ''),
            'cliente_documento' => (string) (old('cliente_documento', null, 'raw') ?? ''),
            'tipo_comprobante' => (string) (old('tipo_comprobante', null, 'raw') ?? ''),
            'punto_venta' => (string) (old('punto_venta', null, 'raw') ?? ''),
            'concepto' => (string) (old('concepto', null, 'raw') ?? ''),
            'fecha' => (string) (old('fecha', null, 'raw') ?? ''),
            'fecha_servicio_desde' => (string) (old('fecha_servicio_desde', null, 'raw') ?? ''),
            'fecha_servicio_hasta' => (string) (old('fecha_servicio_hasta', null, 'raw') ?? ''),
            'fecha_vencimiento_pago' => (string) (old('fecha_vencimiento_pago', null, 'raw') ?? ''),
            'moneda' => (string) (old('moneda', null, 'raw') ?? ''),
            'cotizacion' => (string) (old('cotizacion', null, 'raw') ?? ''),
            'observaciones' => (string) (old('observaciones', null, 'raw') ?? ''),
            'referencia_externa' => (string) (old('referencia_externa', null, 'raw') ?? ''),
            'viaje' => (string) (old('viaje', null, 'raw') ?? ''),
            'tramos' => array_values(array_map(
                static fn (mixed $id): string => (string) $id,
                is_array(old('tramos', [], 'raw')) ? old('tramos', [], 'raw') : [],
            )),
            'confirma_diferencia' => (string) (old('confirma_diferencia', null, 'raw') ?? ''),
            'exportacion' => [
                'tipo_expo' => (string) ($exportOld['tipo_expo'] ?? ''),
                'forma_pago' => (string) ($exportOld['forma_pago'] ?? ''),
                'incoterms' => (string) ($exportOld['incoterms'] ?? ''),
                'incoterms_ds' => (string) ($exportOld['incoterms_ds'] ?? ''),
                'idioma_cbte' => (string) ($exportOld['idioma_cbte'] ?? ''),
                'fecha_pago' => (string) ($exportOld['fecha_pago'] ?? ''),
                'permiso_existente' => (string) ($exportOld['permiso_existente'] ?? ''),
            ],
            'renglones' => $renglones,
        ];
    }

    private function get(string $key): ?string
    {
        $value = $this->request->getGet($key);

        return $value === null || trim((string) $value) === '' ? null : (string) $value;
    }

    private function getInt(string $key): ?int
    {
        $value = $this->get($key);

        return $value === null ? null : (int) $value;
    }

    private function requiredDate(string $key, string $label): DateTimeImmutable
    {
        $raw = trim((string) $this->request->getPost($key));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new DomainException($label . ' no es válida.');
        }

        return $date;
    }

    /**
     * Fecha opcional del formulario. Vacía es `null`: con concepto 1 no se
     * envía y con concepto 2 o 3 el dominio exige las tres.
     */
    private function optionalDate(string $key): ?DateTimeImmutable
    {
        $raw = $this->request->getPost($key);
        $fecha = $this->optionalDateValue($raw, 'Una de las fechas del servicio');
        if ($fecha === null) {
            return null;
        }

        return $fecha;
    }

    private function optionalDateValue(mixed $raw, string $label): ?DateTimeImmutable
    {
        $raw = trim((string) ($raw ?? ''));
        if ($raw === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new DomainException($label . ' no es válida.');
        }

        return $date;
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
            log_message('error', 'Falló una operación de facturación: {message}', ['message' => $exception->getMessage()]);
        }

        $message = match (true) {
            $exception instanceof DomainException => $exception->getMessage(),
            $exception instanceof ArcaConfigurationException => $exception->getMessage()
                . ' Revisá la conexión de facturación de la empresa; se configura desde el sistema (H4).',
            default => ENVIRONMENT === 'development' ? $fallback . ' ' . $exception->getMessage() : $fallback,
        };

        return redirect()->to($location)->with('error', $message);
    }

    private function failureWithInput(Throwable $exception, string $fallback, string $location): RedirectResponse
    {
        return $this->failure($exception, $fallback, $location)->withInput();
    }
}
