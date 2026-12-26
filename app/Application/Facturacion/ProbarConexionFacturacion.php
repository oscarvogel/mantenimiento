<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Facturacion\Port\DiagnosticoPortalFacturacion;
use App\Application\Facturacion\Port\EmisorFiscalReader;
use App\Application\Facturacion\Port\FacturacionConnectionSettings;
use App\Application\Facturacion\Port\FacturacionConnectionStore;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\CatalogoFiscal;

/**
 * «Probar conexión» de Configuración de facturación.
 *
 * Comprueba la configuración guardada de la empresa del actor y devuelve un
 * checklist con estado y mensaje en lenguaje común. Solo lee: no usa
 * `authorize()`, no emite, no reserva, no guarda y no escribe en la base.
 * Exige `facturacion.configurar` y resuelve la empresa siempre desde el actor.
 */
final class ProbarConexionFacturacion
{
    private const TITULOS = [
        'conexion' => 'Conexión guardada',
        'portal' => 'Portal Vogel',
        'clave' => 'Clave de API',
        'empresa' => 'Empresa, servicio y ambiente',
        'certificado' => 'Certificado y ARCA',
        'emisor' => 'Datos del emisor',
        'alicuotas' => 'Alícuotas de IVA',
    ];

    private const AMBIENTE_LABELS = [
        'homologacion' => 'Homologación (pruebas)',
        'produccion' => 'Producción (facturas reales)',
    ];

    public function __construct(
        private readonly FacturacionConnectionStore $conexiones,
        private readonly FacturacionConnectionSettings $configuracion,
        private readonly DiagnosticoPortalFacturacion $diagnostico,
        private readonly EmisorFiscalReader $emisores,
        private readonly ComprobanteReadModel $readModel,
    ) {
    }

    public function execute(ActorContext $actor): ResultadoPruebaConexion
    {
        $companyId = FacturacionAccess::configure($actor);

        $vista = $this->configuracion->vista($companyId);
        $conexion = $this->conexiones->forCompany($companyId);
        $emisor = $this->emisores->find($companyId);
        $alicuotas = $this->readModel->alicuotas($companyId);

        $ambiente = $conexion?->ambiente ?? $vista?->ambiente;
        $ambienteLabel = $ambiente === null
            ? 'Sin ambiente configurado'
            : (self::AMBIENTE_LABELS[$ambiente] ?? $ambiente);

        $controles = [];

        $motivoConexion = $this->motivoConexion($vista, $conexion);

        if ($motivoConexion !== null) {
            $controles[] = new ControlPruebaConexion(
                'conexion',
                self::TITULOS['conexion'],
                ControlPruebaConexion::ERROR,
                $motivoConexion,
            );
            foreach (['portal', 'clave', 'empresa', 'certificado'] as $clave) {
                $controles[] = $this->sinComprobar($clave);
            }
        } else {
            $apiKey = $conexion->apiKey;
            $controles[] = new ControlPruebaConexion(
                'conexion',
                self::TITULOS['conexion'],
                ControlPruebaConexion::OK,
                'La conexión está guardada, activa y con la clave de API legible (' . $ambienteLabel . ').',
            );

            $referencia = 'prueba-conexion-' . bin2hex(random_bytes(8));
            $verificacion = $this->diagnostico->verificarReferencia($companyId, $referencia);

            if ($verificacion->estado === ResultadoVerificacionPortal::CLAVE_VALIDA) {
                $controles[] = new ControlPruebaConexion(
                    'portal',
                    self::TITULOS['portal'],
                    ControlPruebaConexion::OK,
                    'El Portal Vogel respondió y reconoce la dirección configurada.',
                );
                $controles[] = new ControlPruebaConexion(
                    'clave',
                    self::TITULOS['clave'],
                    ControlPruebaConexion::OK,
                    'El Portal Vogel aceptó la clave de API.',
                );

                $parametros = $this->diagnostico->parametrosExportacion($companyId);
                [$controlEmpresa, $controlCertificado] = $this->evaluarParametros(
                    $parametros,
                    $conexion,
                    $ambienteLabel,
                    $apiKey,
                );
                $controles[] = $controlEmpresa;
                $controles[] = $controlCertificado;
            } elseif ($verificacion->estado === ResultadoVerificacionPortal::CLAVE_RECHAZADA) {
                $detalle = $this->detalleSeguro($verificacion->detalle, $apiKey);
                $controles[] = new ControlPruebaConexion(
                    'portal',
                    self::TITULOS['portal'],
                    ControlPruebaConexion::OK,
                    'El Portal Vogel respondió y reconoce la dirección configurada.',
                );
                $controles[] = new ControlPruebaConexion(
                    'clave',
                    self::TITULOS['clave'],
                    ControlPruebaConexion::ERROR,
                    'El Portal Vogel rechazó la clave de API' . $this->conDetalle($detalle)
                    . '. Generá o activá una clave vigente en el Portal Vogel (revisá si está inválida, inactiva o vencida) y guardala de nuevo.',
                );
                $controles[] = $this->sinComprobar('empresa');
                $controles[] = $this->sinComprobar('certificado');
            } elseif ($verificacion->estado === ResultadoVerificacionPortal::SIN_RESPUESTA) {
                $detalle = $this->detalleSeguro($verificacion->detalle, $apiKey);
                $controles[] = new ControlPruebaConexion(
                    'portal',
                    self::TITULOS['portal'],
                    ControlPruebaConexion::ERROR,
                    'El Portal Vogel no responde en la dirección configurada' . $this->conDetalle($detalle)
                    . '. Revisá la URL base y que el servidor tenga salida al Portal; después volvé a probar.',
                );
                $controles[] = $this->sinComprobar('clave');
                $controles[] = $this->sinComprobar('empresa');
                $controles[] = $this->sinComprobar('certificado');
            } elseif ($verificacion->estado === ResultadoVerificacionPortal::ERROR_PORTAL) {
                $detalle = $this->detalleSeguro($verificacion->detalle, $apiKey);
                $controles[] = new ControlPruebaConexion(
                    'portal',
                    self::TITULOS['portal'],
                    ControlPruebaConexion::ERROR,
                    'El Portal Vogel respondió con un error' . $this->conDetalle($detalle)
                    . '. Revisá la URL base o intentá de nuevo más tarde.',
                );
                $controles[] = $this->sinComprobar('clave');
                $controles[] = $this->sinComprobar('empresa');
                $controles[] = $this->sinComprobar('certificado');
            } else {
                $controles[] = new ControlPruebaConexion(
                    'portal',
                    self::TITULOS['portal'],
                    ControlPruebaConexion::ERROR,
                    'La dirección no corresponde al Portal Vogel. Revisá la URL base.',
                );
                $controles[] = $this->sinComprobar('clave');
                $controles[] = $this->sinComprobar('empresa');
                $controles[] = $this->sinComprobar('certificado');
            }
        }

        // Emisor y alícuotas son controles locales: se evalúan siempre, aunque
        // falle o se detenga la comprobación remota.
        $controles[] = $this->evaluarEmisor($emisor);
        $controles[] = $this->evaluarAlicuotas($alicuotas);

        return $this->armarResultado($controles, $ambiente, $ambienteLabel);
    }

    /**
     * Motivo por el que la conexión guardada no se puede usar, o `null` si
     * está activa, tiene clave y el almacén pudo leerla.
     */
    private function motivoConexion(?ConexionFacturacionVista $vista, ?FacturacionConnection $conexion): ?string
    {
        if ($vista === null) {
            return 'No hay una conexión guardada. Cargá la URL base, el ambiente y la clave de API, y guardá la conexión.';
        }

        if (! $vista->activo) {
            return 'La conexión guardada está inactiva. Guardala de nuevo desde esta pantalla para activarla y volvé a probar.';
        }

        if (! $vista->tieneApiKey) {
            return 'La conexión guardada no tiene clave de API. Cargá la clave de API y guardá la conexión.';
        }

        if ($conexion === null) {
            return 'La clave guardada no se puede leer. Volvé a cargarla y guardá la conexión.';
        }

        return null;
    }

    /**
     * @return array{0:ControlPruebaConexion,1:ControlPruebaConexion}
     */
    private function evaluarParametros(
        ResultadoParametrosPortal $parametros,
        FacturacionConnection $conexion,
        string $ambienteLabel,
        string $apiKey,
    ): array {
        $detalle = $this->detalleSeguro($parametros->detalle, $apiKey);
        $empresaOk = new ControlPruebaConexion(
            'empresa',
            self::TITULOS['empresa'],
            ControlPruebaConexion::OK,
            'La empresa, el servicio y el ambiente (' . $ambienteLabel . ') están habilitados en el Portal Vogel.',
        );

        return match ($parametros->estado) {
            ResultadoParametrosPortal::OK => [
                $empresaOk,
                $this->evaluarCertificado($conexion, $parametros->cuitDevuelto, $ambienteLabel),
            ],
            ResultadoParametrosPortal::EMPRESA_NO_HABILITADA => [
                new ControlPruebaConexion(
                    'empresa',
                    self::TITULOS['empresa'],
                    ControlPruebaConexion::ERROR,
                    'El Portal Vogel informó que la empresa no está habilitada para facturar en ' . $ambienteLabel
                    . $this->conDetalle($detalle)
                    . '. Revisá que la empresa, el servicio, el ambiente y el perfil estén habilitados en el Portal Vogel.',
                ),
                $this->sinComprobar('certificado'),
            ],
            ResultadoParametrosPortal::SIN_CERTIFICADO => [
                $empresaOk,
                new ControlPruebaConexion(
                    'certificado',
                    self::TITULOS['certificado'],
                    ControlPruebaConexion::ERROR,
                    'El Portal Vogel informó que no hay un certificado fiscal activo'
                    . $this->conDetalle($detalle)
                    . '. Cargá o activá el certificado en el Portal Vogel y volvé a probar.',
                ),
            ],
            ResultadoParametrosPortal::EXPORTACION_NO_PERMITIDA => [
                $empresaOk,
                new ControlPruebaConexion(
                    'certificado',
                    self::TITULOS['certificado'],
                    ControlPruebaConexion::SIN_COMPROBAR,
                    'La clave de API no permite consultar exportación, así que no se pudo comprobar el certificado contra ARCA. No es una falla y no afecta a las facturas A, B y C.',
                ),
            ],
            ResultadoParametrosPortal::CERTIFICADO_INCIERTO => [
                $empresaOk,
                new ControlPruebaConexion(
                    'certificado',
                    self::TITULOS['certificado'],
                    ControlPruebaConexion::AVISO,
                    'El certificado está cargado, pero ARCA no respondió o no está autorizado para exportación'
                    . $this->conDetalle($detalle)
                    . '. No afecta por sí solo a las facturas A, B y C. Reintentá más tarde o revisá la autorización de exportación en el Portal Vogel.',
                ),
            ],
            // La primera consulta ya confirmó que la URL y la clave son
            // correctas: si la segunda no responde, el Portal suele estar
            // esperando a ARCA. No es una URL equivocada.
            ResultadoParametrosPortal::SIN_RESPUESTA => [
                new ControlPruebaConexion(
                    'empresa',
                    self::TITULOS['empresa'],
                    ControlPruebaConexion::SIN_COMPROBAR,
                    'No se comprobó la empresa, el servicio y el ambiente porque la consulta al Portal Vogel no respondió a tiempo.',
                ),
                new ControlPruebaConexion(
                    'certificado',
                    self::TITULOS['certificado'],
                    ControlPruebaConexion::AVISO,
                    'El Portal respondió, pero la consulta a ARCA tardó demasiado. Probá de nuevo en unos minutos.',
                ),
            ],
            ResultadoParametrosPortal::ERROR_PORTAL => [
                new ControlPruebaConexion(
                    'empresa',
                    self::TITULOS['empresa'],
                    ControlPruebaConexion::ERROR,
                    'El Portal Vogel respondió con un error al consultar los parámetros de exportación'
                    . $this->conDetalle($detalle)
                    . '. Reintentá en unos minutos.',
                ),
                $this->sinComprobar('certificado'),
            ],
            ResultadoParametrosPortal::URL_INVALIDA => [
                new ControlPruebaConexion(
                    'empresa',
                    self::TITULOS['empresa'],
                    ControlPruebaConexion::ERROR,
                    'La dirección no corresponde al Portal Vogel. Revisá la URL base.',
                ),
                $this->sinComprobar('certificado'),
            ],
            default => [
                new ControlPruebaConexion(
                    'empresa',
                    self::TITULOS['empresa'],
                    ControlPruebaConexion::ERROR,
                    'El Portal Vogel rechazó la consulta' . $this->conDetalle($detalle)
                    . '. Revisá la configuración de la empresa en el Portal Vogel y volvé a probar.',
                ),
                $this->sinComprobar('certificado'),
            ],
        };
    }

    private function evaluarCertificado(
        FacturacionConnection $conexion,
        ?string $cuitDevuelto,
        string $ambienteLabel,
    ): ControlPruebaConexion {
        $guardado = $conexion->cuitEmisor;

        if ($guardado === null || trim($guardado) === '') {
            return new ControlPruebaConexion(
                'certificado',
                self::TITULOS['certificado'],
                ControlPruebaConexion::AVISO,
                'Hay certificado vigente y ARCA responde en ' . $ambienteLabel
                . ', pero la conexión no tiene guardado el CUIT del certificado emisor. Cargá ese CUIT en la conexión para que el QR fiscal use el CUIT correcto.',
            );
        }

        if ($cuitDevuelto === null || trim($cuitDevuelto) === '') {
            return new ControlPruebaConexion(
                'certificado',
                self::TITULOS['certificado'],
                ControlPruebaConexion::AVISO,
                'Hay certificado vigente y ARCA responde, pero el Portal Vogel no informó el CUIT del certificado. No se pudo comparar con el CUIT guardado (' . $guardado . '). Revisalo en el Portal Vogel.',
            );
        }

        if ($cuitDevuelto !== $guardado) {
            return new ControlPruebaConexion(
                'certificado',
                self::TITULOS['certificado'],
                ControlPruebaConexion::AVISO,
                'Hay certificado vigente y ARCA responde, pero el CUIT que devuelve el Portal Vogel (' . $cuitDevuelto
                . ') no coincide con el CUIT del certificado guardado (' . $guardado
                . '). El QR fiscal usaría otro CUIT. Revisá y corregí el CUIT del certificado emisor en la conexión.',
            );
        }

        return new ControlPruebaConexion(
            'certificado',
            self::TITULOS['certificado'],
            ControlPruebaConexion::OK,
            'Hay certificado vigente y ARCA respondió en ' . $ambienteLabel . '. El CUIT ' . $guardado . ' coincide con el del certificado guardado.',
        );
    }

    private function evaluarEmisor(?EmisorFiscal $emisor): ControlPruebaConexion
    {
        if ($emisor === null) {
            return new ControlPruebaConexion(
                'emisor',
                self::TITULOS['emisor'],
                ControlPruebaConexion::ERROR,
                'No hay datos del emisor fiscal cargados. Completá CUIT, razón social, domicilio, localidad, provincia, código postal y condición de IVA, y guardá el emisor.',
            );
        }

        $faltantes = [];
        if (trim($emisor->razonSocial) === '') {
            $faltantes[] = 'razón social';
        }
        if (trim($emisor->domicilio) === '') {
            $faltantes[] = 'domicilio';
        }
        if (trim($emisor->localidad) === '') {
            $faltantes[] = 'localidad';
        }
        if (trim($emisor->provincia) === '') {
            $faltantes[] = 'provincia';
        }
        if (trim($emisor->codigoPostal) === '') {
            $faltantes[] = 'código postal';
        }
        if (! isset(CatalogoFiscal::CONDICIONES_IVA[$emisor->condicionIvaId])) {
            $faltantes[] = 'condición de IVA';
        }

        if ($faltantes !== []) {
            return new ControlPruebaConexion(
                'emisor',
                self::TITULOS['emisor'],
                ControlPruebaConexion::ERROR,
                'Faltan datos obligatorios del emisor fiscal: ' . implode(', ', $faltantes)
                . '. Completalos y guardá el emisor.',
            );
        }

        return new ControlPruebaConexion(
            'emisor',
            self::TITULOS['emisor'],
            ControlPruebaConexion::OK,
            'Los datos obligatorios del emisor fiscal están cargados.',
        );
    }

    /** @param list<array<string,mixed>> $alicuotas */
    private function evaluarAlicuotas(array $alicuotas): ControlPruebaConexion
    {
        $validas = array_filter(
            $alicuotas,
            static fn (array $alicuota): bool => (int) ($alicuota['codigo_arca'] ?? 0) > 0,
        );

        if ($validas === []) {
            return new ControlPruebaConexion(
                'alicuotas',
                self::TITULOS['alicuotas'],
                ControlPruebaConexion::ERROR,
                'No hay alícuotas de IVA activas con código de ARCA. Cargá las alícuotas estándar de ARCA desde esta pantalla.',
            );
        }

        $cantidad = count($validas);

        return new ControlPruebaConexion(
            'alicuotas',
            self::TITULOS['alicuotas'],
            ControlPruebaConexion::OK,
            'Hay ' . $cantidad . ' ' . ($cantidad === 1 ? 'alícuota activa' : 'alícuotas activas') . ' con código de ARCA.',
        );
    }

    private function sinComprobar(string $clave): ControlPruebaConexion
    {
        return new ControlPruebaConexion(
            $clave,
            self::TITULOS[$clave],
            ControlPruebaConexion::SIN_COMPROBAR,
            'No se comprobó porque falló o se detuvo un control anterior. Corregilo y volvé a probar.',
        );
    }

    /** @param list<ControlPruebaConexion> $controles */
    private function armarResultado(array $controles, ?string $ambiente, string $ambienteLabel): ResultadoPruebaConexion
    {
        $hayError = false;
        $hayObservacion = false;

        foreach ($controles as $control) {
            if ($control->estado === ControlPruebaConexion::ERROR) {
                $hayError = true;
            }
            if (in_array($control->estado, [ControlPruebaConexion::AVISO, ControlPruebaConexion::SIN_COMPROBAR], true)) {
                $hayObservacion = true;
            }
        }

        if ($hayError) {
            return new ResultadoPruebaConexion(
                ResultadoPruebaConexion::TITULO_ERROR,
                ResultadoPruebaConexion::ESTADO_ERROR,
                $ambiente,
                $ambienteLabel,
                $controles,
                null,
            );
        }

        if ($hayObservacion) {
            return new ResultadoPruebaConexion(
                ResultadoPruebaConexion::TITULO_AVISO,
                ResultadoPruebaConexion::ESTADO_AVISO,
                $ambiente,
                $ambienteLabel,
                $controles,
                ResultadoPruebaConexion::NOTA,
            );
        }

        return new ResultadoPruebaConexion(
            ResultadoPruebaConexion::TITULO_OK,
            ResultadoPruebaConexion::ESTADO_OK,
            $ambiente,
            $ambienteLabel,
            $controles,
            ResultadoPruebaConexion::NOTA,
        );
    }

    private function conDetalle(string $detalle): string
    {
        return $detalle === '' ? '' : ' (' . $detalle . ')';
    }

    /** Defensa adicional: aunque el Portal repita la clave en un texto, nunca sale en la respuesta. */
    private function detalleSeguro(string $detalle, string $apiKey): string
    {
        $texto = trim($detalle);
        if ($texto !== '' && $apiKey !== '') {
            $texto = str_replace($apiKey, '***', $texto);
        }

        return mb_substr(trim($texto), 0, 500);
    }
}
