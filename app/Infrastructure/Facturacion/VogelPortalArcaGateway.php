<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\ArcaConfigurationException;
use App\Application\Facturacion\ArcaUnavailableException;
use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\ComprobanteParaAutorizar;
use App\Application\Facturacion\ExportacionParaAutorizar;
use App\Application\Facturacion\FacturacionConnection;
use App\Application\Facturacion\ParametrosExportacion;
use App\Application\Facturacion\ResultadoParametrosPortal;
use App\Application\Facturacion\ResultadoVerificacionPortal;
use App\Application\Facturacion\Port\ArcaGateway;
use App\Application\Facturacion\Port\DiagnosticoPortalFacturacion;
use App\Application\Facturacion\Port\ExportacionParametrosReader;
use App\Application\Facturacion\Port\FacturacionConnectionStore;
use CodeIgniter\HTTP\CURLRequest;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Adaptador de `ArcaGateway` sobre la API de facturacion del Portal Vogel
 * (`automatizaciones_arca`), que a su vez habla con ARCA por WSFEv1.
 *
 * Mantenimiento nunca habla con ARCA directamente: el certificado vive en el
 * portal. Este adaptador solo traduce el contrato del puerto al contrato
 * HTTP del portal (`POST /api/v1/facturacion/emitir` y
 * `GET /api/v1/facturacion/por-referencia/{referencia}`) y de vuelta.
 *
 * La API key de la empresa viaja unicamente en el header `X-API-Key`: nunca
 * en el body, nunca en un mensaje de excepcion ni en un resultado.
 */
final class VogelPortalArcaGateway implements ArcaGateway, ExportacionParametrosReader, DiagnosticoPortalFacturacion
{
    public function __construct(
        private readonly FacturacionConnectionStore $connections,
        private readonly ?CURLRequest $httpClient = null,
    ) {
    }

    public function authorize(ComprobanteParaAutorizar $comprobante): AutorizacionResult
    {
        $connection = $this->connectionFor($comprobante->companyId);
        $url = rtrim($connection->baseUrl, '/') . '/api/v1/facturacion/emitir';

        try {
            $response = $this->client()->post($url, [
                'timeout' => max(1, $connection->timeoutSegundos),
                'http_errors' => false,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    'X-API-Key' => $connection->apiKey,
                    'Idempotency-Key' => $comprobante->externalReference,
                ],
                'json' => $this->payload($comprobante, $connection),
            ]);
        } catch (Throwable $exception) {
            throw new ArcaUnavailableException(
                'No se pudo contactar el portal de facturacion. Consultá el estado por la referencia externa antes de reintentar.',
                0,
                $exception,
            );
        }

        $statusCode = $response->getStatusCode();
        $body = $this->decode((string) $response->getBody());

        if ($statusCode === 200) {
            return $this->resultFromOkBody($body, $comprobante->externalReference, $connection->apiKey);
        }

        if ($statusCode === 422) {
            return $this->rechazado($body, $comprobante->externalReference, $connection->apiKey);
        }

        if ($statusCode === 409) {
            return $this->pendiente(
                $body,
                $comprobante->externalReference,
                $connection->apiKey,
                'El portal ya esta procesando un comprobante con esta referencia. Consultá el estado por la referencia externa.',
            );
        }

        if ($statusCode === 404) {
            if ($this->esNoRecibida($body)) {
                return $this->noRecibida($comprobante->externalReference);
            }

            throw new ArcaUnavailableException(
                'El portal respondio 404 sin informar que no hubiera recibido la emision. Revisá la URL o el proxy configurado; no se puede asegurar que ARCA no la haya recibido.'
            );
        }

        if (in_array($statusCode, [400, 401, 403], true)) {
            throw new ArcaConfigurationException($this->configMessage($statusCode, $body, $connection->apiKey));
        }

        throw new ArcaUnavailableException($this->unavailableMessage($statusCode));
    }

    public function statusByReference(int $companyId, string $externalReference): AutorizacionResult
    {
        $connection = $this->connectionFor($companyId);
        $url = rtrim($connection->baseUrl, '/') . '/api/v1/facturacion/por-referencia/' . rawurlencode($externalReference);

        try {
            $response = $this->client()->get($url, [
                'timeout' => max(1, $connection->timeoutSegundos),
                'http_errors' => false,
                'headers' => [
                    'Accept' => 'application/json',
                    'X-API-Key' => $connection->apiKey,
                ],
            ]);
        } catch (Throwable $exception) {
            throw new ArcaUnavailableException(
                'No se pudo contactar el portal de facturacion para consultar el estado.',
                0,
                $exception,
            );
        }

        $statusCode = $response->getStatusCode();
        $body = $this->decode((string) $response->getBody());

        $this->assertAmbienteRespuesta($body, $connection);

        if ($statusCode === 404) {
            if (! $this->esNoRecibida($body)) {
                throw new ArcaUnavailableException(
                    'El portal respondio 404 sin informar que no hubiera recibido la referencia. Revisá la URL o el proxy configurado; no se puede asegurar que ARCA no la haya recibido.'
                );
            }

            // El portal confirma que nunca registro el pedido: es seguro
            // reenviar con la misma referencia.
            return $this->noRecibida($externalReference);
        }

        if ($statusCode === 409) {
            return $this->pendiente(
                $body,
                $externalReference,
                $connection->apiKey,
                'El portal todavia esta procesando el comprobante de esta referencia.',
            );
        }

        if (in_array($statusCode, [400, 401, 403], true)) {
            throw new ArcaConfigurationException($this->configMessage($statusCode, $body, $connection->apiKey));
        }

        if ($statusCode !== 200) {
            throw new ArcaUnavailableException($this->unavailableMessage($statusCode));
        }

        return $this->resultFromOkBody($body, $externalReference, $connection->apiKey);
    }

    public function parameters(int $companyId): ParametrosExportacion
    {
        $connection = $this->connectionFor($companyId);
        $url = rtrim($connection->baseUrl, '/')
            . '/api/v1/facturacion/exportacion/parametros?environment='
            . rawurlencode($connection->ambiente);

        try {
            $response = $this->client()->get($url, [
                'timeout' => max(1, $connection->timeoutSegundos),
                'http_errors' => false,
                'headers' => [
                    'Accept' => 'application/json',
                    'X-API-Key' => $connection->apiKey,
                ],
            ]);
        } catch (Throwable $exception) {
            $detail = $this->sanitize($exception->getMessage(), $connection->apiKey);
            throw new ArcaUnavailableException(
                'No se pudo contactar el portal de facturacion para obtener los parametros de exportacion.'
                . ($detail === '' ? '' : ' Detalle: ' . $detail),
                0,
                $exception,
            );
        }

        $statusCode = $response->getStatusCode();
        $body = $this->decode((string) $response->getBody());

        if ($statusCode === 200) {
            return $this->parametrosFromOkBody($body);
        }

        if (in_array($statusCode, [400, 401, 403], true)) {
            throw new ArcaConfigurationException(
                $this->parametrosConfigMessage($statusCode, $body, $connection->apiKey)
            );
        }

        $detail = $body !== null ? $this->portalMessage($body, $connection->apiKey) : null;
        $mensaje = match ($statusCode) {
            422 => 'El portal rechazo la solicitud de parametros de exportacion.',
            503 => 'El portal de facturacion no pudo comunicarse con ARCA.',
            default => 'El portal de facturacion respondio de forma inesperada al pedir los parametros de exportacion'
                . ' (HTTP ' . $statusCode . ').',
        };

        throw new ArcaUnavailableException(
            $mensaje . ($detail === null || $detail === '' ? '' : ' Detalle: ' . $detail)
        );
    }

    /**
     * Diagnóstico remoto: consulta una referencia inexistente por
     * `GET /api/v1/facturacion/por-referencia/{referencia}`. Solo lee.
     */
    public function verificarReferencia(int $companyId, string $referencia): ResultadoVerificacionPortal
    {
        $connection = $this->connectionFor($companyId);
        $url = rtrim($connection->baseUrl, '/') . '/api/v1/facturacion/por-referencia/' . rawurlencode($referencia);

        try {
            $response = $this->client()->get($url, [
                'timeout' => $this->timeoutDiagnostico($connection),
                'http_errors' => false,
                'headers' => [
                    'Accept' => 'application/json',
                    'X-API-Key' => $connection->apiKey,
                ],
            ]);
        } catch (Throwable $exception) {
            return new ResultadoVerificacionPortal(
                ResultadoVerificacionPortal::SIN_RESPUESTA,
                $this->sanitize($exception->getMessage(), $connection->apiKey),
            );
        }

        $statusCode = $response->getStatusCode();
        $body = $this->decode((string) $response->getBody());

        if ($statusCode === 404 && $body !== null && $this->esNoRecibida($body)) {
            return new ResultadoVerificacionPortal(ResultadoVerificacionPortal::CLAVE_VALIDA);
        }

        if ($statusCode === 401 && $body !== null) {
            $detalle = $this->detallePortalRespuesta($body, $connection->apiKey);
            if ($detalle !== '') {
                return new ResultadoVerificacionPortal(ResultadoVerificacionPortal::CLAVE_RECHAZADA, $detalle);
            }
        }

        if ($statusCode >= 500) {
            $detalle = $body !== null ? $this->detallePortalRespuesta($body, $connection->apiKey) : '';

            return new ResultadoVerificacionPortal(
                ResultadoVerificacionPortal::ERROR_PORTAL,
                trim('HTTP ' . $statusCode . ($detalle === '' ? '' : ': ' . $detalle)),
            );
        }

        // Una URL equivocada puede devolver 200 con HTML y otro 404 puede
        // venir de un proxy: sin el formato esperado no es el Portal Vogel.
        return new ResultadoVerificacionPortal(ResultadoVerificacionPortal::URL_INVALIDA);
    }

    /**
     * Diagnóstico remoto: consulta los parámetros de exportación del ambiente
     * configurado. Solo lee; reutiliza el cliente, el saneado y la lectura de
     * errores del gateway.
     */
    public function parametrosExportacion(int $companyId): ResultadoParametrosPortal
    {
        $connection = $this->connectionFor($companyId);
        $url = rtrim($connection->baseUrl, '/')
            . '/api/v1/facturacion/exportacion/parametros?environment='
            . rawurlencode($connection->ambiente);

        try {
            $response = $this->client()->get($url, [
                'timeout' => $this->timeoutDiagnostico($connection),
                'http_errors' => false,
                'headers' => [
                    'Accept' => 'application/json',
                    'X-API-Key' => $connection->apiKey,
                ],
            ]);
        } catch (Throwable $exception) {
            return new ResultadoParametrosPortal(
                ResultadoParametrosPortal::SIN_RESPUESTA,
                $this->sanitize($exception->getMessage(), $connection->apiKey),
            );
        }

        $statusCode = $response->getStatusCode();
        $body = $this->decode((string) $response->getBody());

        if ($statusCode === 200) {
            if ($body === null) {
                return new ResultadoParametrosPortal(ResultadoParametrosPortal::URL_INVALIDA);
            }

            try {
                $this->parametrosFromOkBody($body);
            } catch (ArcaUnavailableException) {
                return new ResultadoParametrosPortal(ResultadoParametrosPortal::URL_INVALIDA);
            }

            return new ResultadoParametrosPortal(
                ResultadoParametrosPortal::OK,
                '',
                $this->cuitDevuelto($body),
            );
        }

        if ($statusCode === 422 || $statusCode === 503) {
            return new ResultadoParametrosPortal(
                ResultadoParametrosPortal::CERTIFICADO_INCIERTO,
                $body !== null ? $this->detallePortalRespuesta($body, $connection->apiKey) : '',
            );
        }

        if (in_array($statusCode, [400, 403], true)) {
            if ($body === null) {
                return new ResultadoParametrosPortal(ResultadoParametrosPortal::URL_INVALIDA);
            }

            $mensaje = $this->detallePortalRespuesta($body, $connection->apiKey);
            $normalizado = $this->normalizarTexto($mensaje);

            if (
                $statusCode === 400
                && str_contains($normalizado, 'produccion arca no esta habilitada')
            ) {
                return new ResultadoParametrosPortal(ResultadoParametrosPortal::EMPRESA_NO_HABILITADA, $mensaje);
            }

            if (
                $statusCode === 400
                && str_contains($normalizado, 'no existe certificado fiscal activo')
            ) {
                return new ResultadoParametrosPortal(ResultadoParametrosPortal::SIN_CERTIFICADO, $mensaje);
            }

            if (
                $statusCode === 403
                && str_contains($normalizado, 'tipo de comprobante solicitado')
            ) {
                return new ResultadoParametrosPortal(ResultadoParametrosPortal::EXPORTACION_NO_PERMITIDA, $mensaje);
            }

            if (
                $statusCode === 403
                && (
                    str_contains($normalizado, 'entidad')
                    || str_contains($normalizado, 'servicio')
                    || str_contains($normalizado, 'ambiente')
                    || str_contains($normalizado, 'perfil')
                )
            ) {
                return new ResultadoParametrosPortal(ResultadoParametrosPortal::EMPRESA_NO_HABILITADA, $mensaje);
            }

            return new ResultadoParametrosPortal(
                ResultadoParametrosPortal::RECHAZO_DESCONOCIDO,
                $mensaje !== '' ? $mensaje : 'El Portal respondió HTTP ' . $statusCode . '.',
            );
        }

        if ($statusCode === 401) {
            if ($body === null) {
                return new ResultadoParametrosPortal(ResultadoParametrosPortal::URL_INVALIDA);
            }

            $detalle = $this->detallePortalRespuesta($body, $connection->apiKey);

            return new ResultadoParametrosPortal(
                ResultadoParametrosPortal::RECHAZO_DESCONOCIDO,
                $detalle !== '' ? $detalle : 'El Portal respondió HTTP 401.',
            );
        }

        if ($statusCode >= 500) {
            $detalle = $body !== null ? $this->detallePortalRespuesta($body, $connection->apiKey) : '';

            return new ResultadoParametrosPortal(
                ResultadoParametrosPortal::ERROR_PORTAL,
                trim('HTTP ' . $statusCode . ($detalle === '' ? '' : ': ' . $detalle)),
            );
        }

        return new ResultadoParametrosPortal(ResultadoParametrosPortal::URL_INVALIDA);
    }

    /** Tiempo máximo por llamada de diagnóstico: el configurado, sin pasar de 15 segundos. */
    private function timeoutDiagnostico(FacturacionConnection $connection): int
    {
        return max(1, min($connection->timeoutSegundos, 15));
    }

    /** @param array<string, mixed>|null $body */
    private function detallePortalRespuesta(?array $body, string $apiKey): string
    {
        if ($body === null) {
            return '';
        }

        foreach (['error_message', 'mensaje', 'message', 'detail', 'error', 'motivo'] as $key) {
            if (array_key_exists($key, $body)) {
                $texto = $this->textoDetalle($body[$key], $apiKey);
                if ($texto !== '') {
                    return $texto;
                }
            }
        }

        return $this->textoDetalle($body, $apiKey);
    }

    private function textoDetalle(mixed $valor, string $apiKey): string
    {
        if (is_string($valor) || is_int($valor) || is_float($valor)) {
            return $this->sanitize((string) $valor, $apiKey);
        }

        if (! is_array($valor)) {
            return '';
        }

        foreach (['message', 'mensaje', 'error_message', 'error', 'detail', 'detalle', 'descripcion', 'motivo', 'reason', 'status', 'estado'] as $key) {
            if (array_key_exists($key, $valor)) {
                $texto = $this->textoDetalle($valor[$key], $apiKey);
                if ($texto !== '') {
                    return $texto;
                }
            }
        }

        foreach ($valor as $item) {
            $texto = $this->textoDetalle($item, $apiKey);
            if ($texto !== '') {
                return $texto;
            }
        }

        return '';
    }

    private function normalizarTexto(string $texto): string
    {
        return strtr(mb_strtolower($texto), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);
    }

    /**
     * El CUIT del certificado es solo el campo `cuit` de primer nivel de la
     * respuesta, validado a 11 dígitos. Se ignoran los campos anidados (por
     * ejemplo, un CUIT dentro del catálogo de países).
     *
     * @param array<string, mixed> $body
     */
    private function cuitDevuelto(array $body): ?string
    {
        $valor = $body['cuit'] ?? null;
        if (! is_string($valor) && ! is_int($valor)) {
            return null;
        }

        $digitos = preg_replace('/\D+/', '', (string) $valor) ?? '';

        return strlen($digitos) === 11 ? $digitos : null;
    }

    private function client(): CURLRequest
    {
        return $this->httpClient ?? service('curlrequest');
    }

    private function connectionFor(int $companyId): FacturacionConnection
    {
        $connection = $this->connections->forCompany($companyId);

        if ($connection === null) {
            throw new ArcaConfigurationException(
                'La empresa no tiene configurada la conexion de facturacion electronica.'
            );
        }

        return $connection;
    }

    /**
     * Body de emision, segun el contrato del portal. La API key nunca entra
     * aca: viaja solo en el header `X-API-Key`.
     *
     * @return array<string, mixed>
     */
    private function payload(ComprobanteParaAutorizar $comprobante, FacturacionConnection $connection): array
    {
        // La condicion de IVA del receptor es obligatoria en WSFEv1
        // (RG 5616): el DTO la exige y aca viaja siempre.
        $cliente = [
            'nombre' => $comprobante->clienteNombre,
            'condicion_iva_receptor_id' => $comprobante->condicionIvaReceptorId,
        ];

        $esExportacion = $comprobante->tipoComprobante === 19;

        $payload = [
            'environment' => $connection->ambiente,
            'pto_vta' => $comprobante->puntoVenta,
            'cbte_tipo' => $comprobante->tipoComprobante,
            'concepto' => $comprobante->concepto,
            'doc_tipo' => $comprobante->docTipo,
            'doc_nro' => $comprobante->docNro,
            'cbte_fch' => $comprobante->fecha->format('Ymd'),
            'mon_id' => $comprobante->moneda,
            'mon_cotiz' => $comprobante->cotizacion,
            'external_reference' => $comprobante->externalReference,
            'cliente' => $cliente,
            'importes' => [
                'imp_total' => $comprobante->impTotal,
                'imp_tot_conc' => $comprobante->impTotConc,
                'imp_neto' => $comprobante->impNeto,
                'imp_op_ex' => $comprobante->impOpEx,
                'imp_iva' => $comprobante->impIva,
                'imp_trib' => $comprobante->impTrib,
            ],
            'iva' => $this->discriminaIva($comprobante->tipoComprobante)
                ? array_map(
                    static fn (array $alicuota): array => [
                        'id' => (int) $alicuota['id'],
                        'base_imp' => (string) $alicuota['baseImponible'],
                        'importe' => (string) $alicuota['importe'],
                    ],
                    $comprobante->alicuotasIva,
                )
                : [],
            'tributos' => $esExportacion
                ? []
                : array_map(
                    static fn (array $tributo): array => [
                        'id' => (int) $tributo['id'],
                        'desc' => (string) $tributo['descripcion'],
                        'base_imp' => (string) $tributo['baseImponible'],
                        'alic' => (string) $tributo['alicuota'],
                        'importe' => (string) $tributo['importe'],
                    ],
                    $comprobante->tributos,
                ),
            'metadata' => (object) [],
        ];

        if ($esExportacion) {
            if ($comprobante->exportacion === null) {
                throw new InvalidArgumentException('La Factura E necesita los datos de exportacion.');
            }
            $payload['exportacion'] = $this->exportacionPayload($comprobante->exportacion);
        }

        // ARCA exige el período del servicio y el vencimiento del pago con
        // concepto 2 o 3 (rechazo 10049). Con concepto 1 se ignoran y no se
        // envían, tal como indica el contrato del portal. La Factura E
        // tampoco envía fechas de servicio aunque el concepto sea 2 o 3.
        if (in_array($comprobante->concepto, [2, 3], true) && ! $esExportacion) {
            $payload['fch_serv_desde'] = $comprobante->fechaServicioDesde?->format('Ymd');
            $payload['fch_serv_hasta'] = $comprobante->fechaServicioHasta?->format('Ymd');
            $payload['fch_vto_pago'] = $comprobante->fechaVencimientoPago?->format('Ymd');
        }

        if ($comprobante->comprobantesAsociados !== []) {
            $payload['CbtesAsoc'] = array_map(
                static function ($asociado): array {
                    $item = [
                        'Tipo' => $asociado->tipo,
                        'PtoVta' => $asociado->puntoVenta,
                        'Nro' => $asociado->numero,
                    ];

                    if ($asociado->cuit !== null && trim($asociado->cuit) !== '') {
                        $item['Cuit'] = $asociado->cuit;
                    }

                    if ($asociado->fecha !== null) {
                        $item['CbteFch'] = $asociado->fecha->format('Ymd');
                    }

                    return $item;
                },
                $comprobante->comprobantesAsociados,
            );
        }

        return $payload;
    }

    /**
     * Los comprobantes clase C no discriminan IVA: el importe ya esta incluido
     * en el precio. ARCA rechaza el objeto `Iva` con el error 10071, asi que
     * para factura, nota de debito y nota de credito C no se envia.
     */
    private function discriminaIva(int $tipoComprobante): bool
    {
        return ! in_array($tipoComprobante, [11, 12, 13, 19], true);
    }

    /**
     * Bloque `exportacion` del contrato del portal para la Factura E.
     *
     * @return array<string,mixed>
     */
    private function exportacionPayload(ExportacionParaAutorizar $exportacion): array
    {
        $payload = [
            'tipo_expo' => $exportacion->tipoExpo,
            'dst_cmp' => $exportacion->dstCmp,
            'domicilio_cliente' => $exportacion->domicilioCliente,
        ];

        if ($exportacion->cuitPaisCliente !== null && trim($exportacion->cuitPaisCliente) !== '') {
            $payload['cuit_pais_cliente'] = $exportacion->cuitPaisCliente;
        }

        if ($exportacion->idImpositivo !== null && trim($exportacion->idImpositivo) !== '') {
            $payload['id_impositivo'] = $exportacion->idImpositivo;
        }

        $payload['forma_pago'] = $exportacion->formaPago;

        if ($exportacion->incoterms !== null && trim($exportacion->incoterms) !== '') {
            $payload['incoterms'] = $exportacion->incoterms;
        }

        if ($exportacion->incotermsDs !== null && trim($exportacion->incotermsDs) !== '') {
            $payload['incoterms_ds'] = $exportacion->incotermsDs;
        }

        $payload['idioma_cbte'] = $exportacion->idiomaCbte;

        if ($exportacion->fechaPago !== null && trim($exportacion->fechaPago) !== '') {
            $payload['fecha_pago'] = $exportacion->fechaPago;
        }

        $payload['permiso_existente'] = $exportacion->tipoExpo === 1 ? 'N' : '';

        $items = [];
        foreach ($exportacion->items as $item) {
            $fila = [
                'descripcion' => $item['descripcion'],
                'cantidad' => $item['cantidad'],
                'precio_unitario' => $item['precioUnitario'],
                'umed' => $item['umed'],
            ];

            if ($item['codigo'] !== null && trim($item['codigo']) !== '') {
                $fila['codigo'] = $item['codigo'];
            }

            $fila['bonificacion'] = $item['bonificacion'];
            $items[] = $fila;
        }

        $payload['items'] = $items;

        return $payload;
    }

    /** @param array<string,mixed>|null $body */
    private function parametrosFromOkBody(?array $body): ParametrosExportacion
    {
        if ($body === null) {
            throw new ArcaUnavailableException('El portal de facturacion devolvio parametros de exportacion ilegibles.');
        }

        $dol = $body['dol_quotation'] ?? null;
        if ((! is_string($dol) && ! is_int($dol) && ! is_float($dol)) || trim((string) $dol) === '') {
            throw new ArcaUnavailableException('El portal de facturacion devolvio parametros de exportacion ilegibles.');
        }

        return new ParametrosExportacion(
            countries: $this->catalogoParametros($body['countries'] ?? null),
            units: $this->catalogoParametros($body['units'] ?? null),
            incoterms: $this->catalogoParametros($body['incoterms'] ?? null),
            languages: $this->catalogoParametros($body['languages'] ?? null),
            dolQuotation: trim((string) $dol),
        );
    }

    /**
     * @return list<array{codigo:string,descripcion:string}>
     */
    private function catalogoParametros(mixed $valor): array
    {
        if (! is_array($valor) || ! array_is_list($valor)) {
            throw new ArcaUnavailableException('El portal de facturacion devolvio parametros de exportacion ilegibles.');
        }

        $resultado = [];
        foreach ($valor as $item) {
            if (
                ! is_array($item)
                || ! array_key_exists('codigo', $item)
                || ! array_key_exists('descripcion', $item)
                || ! is_scalar($item['codigo'])
                || ! is_scalar($item['descripcion'])
            ) {
                throw new ArcaUnavailableException(
                    'El portal de facturacion devolvio parametros de exportacion ilegibles.'
                );
            }

            $resultado[] = [
                'codigo' => (string) $item['codigo'],
                'descripcion' => (string) $item['descripcion'],
            ];
        }

        return $resultado;
    }

    /** @param array<string,mixed>|null $body */
    private function parametrosConfigMessage(int $statusCode, ?array $body, string $apiKey): string
    {
        if ($statusCode === 401) {
            return 'La clave de facturacion de la empresa fue rechazada por el portal.';
        }

        if ($statusCode === 403) {
            return 'La clave de facturacion de la empresa no tiene permiso para consultar los parametros de exportacion en el portal.';
        }

        $detail = $body !== null ? $this->portalMessage($body, $apiKey) : null;

        return 'El portal rechazo la solicitud de parametros de exportacion por datos invalidos.'
            . ($detail === null || $detail === '' ? '' : ' Detalle: ' . $detail);
    }

    /** @return array<string, mixed>|null */
    private function decode(string $body): ?array
    {
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Mapeo de un HTTP 200 por `body.status`, compartido por `authorize()` y
     * por `statusByReference()`.
     *
     * El portal responde 200 tambien cuando la referencia ya existe con
     * estado `rechazada` o `error` (`ok: false`): eso no es una caida, es el
     * resultado definitivo de esa referencia. Por eso el 200 no se lee por
     * `ok` sino por `status`: `autorizada` exige CAE y numero; `rechazada`,
     * `error`, `pendiente` y `en_proceso` son resultados, no excepciones. Un body
     * ilegible, sin `status` o con un `status` desconocido si es una falla
     * de transporte (`ArcaUnavailableException`).
     *
     * @param array<string, mixed>|null $body
     */
    private function resultFromOkBody(?array $body, string $referenciaExterna, string $apiKey): AutorizacionResult
    {
        if ($body === null) {
            throw new ArcaUnavailableException('El portal de facturacion devolvio una respuesta ilegible.');
        }

        $portalStatus = strtolower(trim((string) ($body['status'] ?? '')));

        return match ($portalStatus) {
            'autorizada' => isset($body['ok']) && ! $body['ok']
                ? throw new ArcaUnavailableException('El portal de facturacion respondio sin una autorizacion valida.')
                : $this->autorizado($body, $referenciaExterna, $apiKey),
            'rechazada' => $this->rechazado($body, $referenciaExterna, $apiKey),
            'pendiente' => $this->pendiente($body, $referenciaExterna, $apiKey),
            'en_proceso' => $this->pendiente(
                $body,
                $referenciaExterna,
                $apiKey,
                'El portal todavia esta procesando el comprobante de esta referencia.',
            ),
            'error' => $this->errorResult($body, $referenciaExterna, $apiKey),
            default => throw new ArcaUnavailableException('El portal de facturacion devolvio un estado desconocido.'),
        };
    }

    /**
     * Respuesta autorizada: exige CAE y numero, porque sin ellos no hay
     * comprobante. Un 200 sin CAE es ilegible, no autorizado.
     *
     * @param array<string, mixed> $body
     */
    private function autorizado(array $body, string $referenciaExterna, string $apiKey): AutorizacionResult
    {
        $cae = isset($body['cae']) ? trim((string) $body['cae']) : '';
        $numero = $body['cbte_nro'] ?? null;

        if ($cae === '' || ! is_numeric($numero)) {
            throw new ArcaUnavailableException('El portal de facturacion respondio sin CAE ni numero de comprobante.');
        }

        return new AutorizacionResult(
            true,
            $cae,
            $this->caeVencimiento($body['cae_vencimiento'] ?? null),
            null,
            null,
            AutorizacionResult::ESTADO_AUTORIZADO,
            (int) $numero,
            isset($body['external_reference']) && trim((string) $body['external_reference']) !== ''
                ? (string) $body['external_reference']
                : $referenciaExterna,
            $this->observaciones($body, $apiKey),
        );
    }

    /** @param array<string, mixed>|null $body */
    private function rechazado(?array $body, string $referenciaExterna, string $apiKey): AutorizacionResult
    {
        $body ??= [];

        return new AutorizacionResult(
            false,
            null,
            null,
            $this->portalCode($body, $apiKey),
            $this->portalMessage($body, $apiKey) ?? 'ARCA rechazo el comprobante.',
            AutorizacionResult::ESTADO_RECHAZADO,
            null,
            $referenciaExterna,
            $this->observaciones($body, $apiKey),
        );
    }

    /** @param array<string, mixed>|null $body */
    private function pendiente(?array $body, string $referenciaExterna, string $apiKey, ?string $mensaje = null): AutorizacionResult
    {
        $body ??= [];

        return new AutorizacionResult(
            false,
            null,
            null,
            $this->codigoPendiente($body, $apiKey),
            $this->portalMessage($body, $apiKey) ?? $mensaje ?? 'El comprobante esta pendiente de procesamiento.',
            AutorizacionResult::ESTADO_PENDIENTE,
            null,
            $referenciaExterna,
            $this->observaciones($body, $apiKey),
        );
    }

    private function noRecibida(string $referenciaExterna): AutorizacionResult
    {
        return new AutorizacionResult(
            false,
            null,
            null,
            AutorizacionResult::CODIGO_NO_RECIBIDA,
            'El portal no tiene un comprobante con esa referencia.',
            AutorizacionResult::ESTADO_PENDIENTE,
            null,
            $referenciaExterna,
            [],
        );
    }

    /** @param array<string,mixed>|null $body */
    private function esNoRecibida(?array $body): bool
    {
        $detail = $body['detail'] ?? null;
        if (! is_array($detail)) {
            return false;
        }

        return strtolower(trim((string) ($detail['status'] ?? ''))) === 'no_recibida';
    }

    /**
     * Error del portal (`status: "error"`, p. ej. `AFIP_NO_DISPONIBLE`).
     *
     * Solo cuando no trae `cbte_nro` es un resultado con certeza de que esa
     * referencia no emitio nada: como `ERROR` definitivo, el caller puede
     * emitir de nuevo con una referencia nueva. Si trae `cbte_nro` numerico,
     * el portal reservo numero y ARCA pudo haber autorizado: se devuelve
     * PENDIENTE con codigo `EMISION_INCIERTA` y no se libera ningun tramo.
     *
     * @param array<string, mixed>|null $body
     */
    private function errorResult(?array $body, string $referenciaExterna, string $apiKey): AutorizacionResult
    {
        $body ??= [];
        $numero = $body['cbte_nro'] ?? null;

        if ($numero !== null && is_numeric($numero)) {
            // El portal reservo un numero antes de fallar: ARCA pudo haber
            // autorizado. No es un ERROR definitivo: el comprobante sigue
            // PENDIENTE y no se libera ningun tramo.
            return new AutorizacionResult(
                false,
                null,
                null,
                AutorizacionResult::CODIGO_EMISION_INCIERTA,
                $this->portalMessage($body, $apiKey)
                    ?? 'El portal informo un error con un numero reservado: ARCA pudo haber autorizado el comprobante.',
                AutorizacionResult::ESTADO_PENDIENTE,
                null,
                $referenciaExterna,
                $this->observaciones($body, $apiKey),
            );
        }

        return new AutorizacionResult(
            false,
            null,
            null,
            $this->portalCode($body, $apiKey),
            $this->portalMessage($body, $apiKey) ?? 'El portal informo un error al procesar el comprobante de esta referencia.',
            AutorizacionResult::ESTADO_ERROR,
            null,
            $referenciaExterna,
            $this->observaciones($body, $apiKey),
        );
    }

    /** @param array<string, mixed>|null $body */
    private function configMessage(int $statusCode, ?array $body, string $apiKey): string
    {
        if ($statusCode === 401) {
            return 'La clave de facturacion de la empresa fue rechazada por el portal.';
        }

        if ($statusCode === 403) {
            return 'La clave de facturacion de la empresa no tiene permiso para emitir comprobantes en el portal.';
        }

        $detail = $body !== null ? $this->portalMessage($body, $apiKey) : null;

        return 'El portal rechazo la solicitud por datos invalidos.'
            . ($detail === null || $detail === '' ? '' : ' Detalle: ' . $detail);
    }

    private function unavailableMessage(int $statusCode): string
    {
        if ($statusCode === 503) {
            return 'El portal de facturacion no pudo comunicarse con ARCA. Intentá de nuevo en unos minutos.';
        }

        return 'El portal de facturacion respondio de forma inesperada (HTTP ' . $statusCode . '). Consultá el estado por la referencia externa antes de reintentar.';
    }

    private function caeVencimiento(mixed $valor): ?DateTimeImmutable
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        $texto = trim((string) $valor);
        $fecha = DateTimeImmutable::createFromFormat('!Ymd', $texto);

        if ($fecha === false || $fecha->format('Ymd') !== $texto) {
            throw new ArcaUnavailableException('El portal de facturacion devolvio una fecha de vencimiento de CAE invalida.');
        }

        return $fecha;
    }

    /** @param array<string, mixed> $body */
    private function portalCode(array $body, string $apiKey): ?string
    {
        foreach (['error_code', 'codigo', 'code'] as $key) {
            if (isset($body[$key]) && trim((string) $body[$key]) !== '') {
                return $this->sanitize((string) $body[$key], $apiKey);
            }
        }

        $detail = $body['detail'] ?? null;
        if (is_array($detail)) {
            foreach (['error_code', 'codigo', 'code', 'status'] as $key) {
                if (isset($detail[$key]) && is_scalar($detail[$key]) && trim((string) $detail[$key]) !== '') {
                    return $this->sanitize((string) $detail[$key], $apiKey);
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $body */
    private function codigoPendiente(array $body, string $apiKey): ?string
    {
        $codigo = $this->portalCode($body, $apiKey);
        if ($codigo === null) {
            return null;
        }

        $codigo = trim($codigo);
        if ($codigo === '') {
            return null;
        }

        if ($codigo === AutorizacionResult::CODIGO_EMISION_ESTADO_INCIERTO) {
            $codigo = AutorizacionResult::CODIGO_EMISION_INCIERTA;
        }

        return mb_substr($codigo, 0, 20);
    }

    /** @param array<string, mixed>|null $body */
    private function assertAmbienteRespuesta(?array $body, FacturacionConnection $connection): void
    {
        if ($body === null || ! isset($body['environment']) || ! is_scalar($body['environment'])) {
            return;
        }

        $ambienteRespuesta = strtolower(trim((string) $body['environment']));
        if ($ambienteRespuesta === '') {
            return;
        }

        if ($ambienteRespuesta !== strtolower(trim($connection->ambiente))) {
            throw new ArcaConfigurationException(
                'El ambiente del comprobante consultado (' . $ambienteRespuesta . ') no coincide con el ambiente configurado en la conexion de la empresa (' . $connection->ambiente . ').'
            );
        }
    }

    /** @param array<string, mixed> $body */
    private function portalMessage(array $body, string $apiKey): ?string
    {
        foreach (['error_message', 'mensaje', 'message', 'detail', 'error'] as $key) {
            if (isset($body[$key]) && is_string($body[$key]) && trim($body[$key]) !== '') {
                return $this->sanitize($body[$key], $apiKey);
            }
        }

        return null;
    }

    /**
     * Observaciones del portal/ARCA como lista de textos: acepta strings
     * sueltos y objetos con codigo/mensaje.
     *
     * @param  array<string, mixed> $body
     * @return list<string>
     */
    private function observaciones(array $body, string $apiKey): array
    {
        $observaciones = [];

        foreach (['observaciones', 'observaciones_arca', 'errors', 'errores'] as $key) {
            if (! isset($body[$key]) || ! is_array($body[$key])) {
                continue;
            }

            foreach ($body[$key] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $observaciones[] = $this->sanitize($item, $apiKey);
                    continue;
                }

                if (is_array($item)) {
                    $mensaje = null;
                    foreach (['mensaje', 'message', 'descripcion', 'detail', 'error'] as $campo) {
                        if (isset($item[$campo]) && is_string($item[$campo]) && trim($item[$campo]) !== '') {
                            $mensaje = trim($item[$campo]);
                            break;
                        }
                    }

                    $codigo = isset($item['codigo']) && trim((string) $item['codigo']) !== ''
                        ? trim((string) $item['codigo'])
                        : (isset($item['code']) ? trim((string) $item['code']) : '');

                    $texto = trim($codigo . ($codigo !== '' && $mensaje !== null ? ': ' : '') . ($mensaje ?? ''));

                    if ($texto !== '') {
                        $observaciones[] = $this->sanitize($texto, $apiKey);
                    }
                }
            }
        }

        return $observaciones;
    }

    /** La API key nunca sale en mensajes: si el portal la repitiera, se tapa. */
    private function sanitize(string $texto, string $apiKey): string
    {
        if ($apiKey !== '') {
            $texto = str_replace($apiKey, '***', $texto);
        }

        return mb_substr(trim($texto), 0, 500);
    }
}
