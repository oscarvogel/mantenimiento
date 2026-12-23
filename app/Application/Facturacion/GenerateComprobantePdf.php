<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobantePdfRenderer;
use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Facturacion\Port\EmisorFiscalReader;
use App\Application\Facturacion\Port\FacturacionConnectionStore;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Comprobante;
use App\Domain\Facturacion\DocumentoFiscal;
use DomainException;

/**
 * Reimpresión de un comprobante autorizado como PDF con QR fiscal.
 *
 * Solo un comprobante AUTORIZADO, con número y CAE, se reimprime: un borrador,
 * un rechazo o un pendiente no son documentos fiscales. El comprobante se lee
 * con el scope de la empresa del actor; uno de otra empresa se comporta como
 * inexistente.
 *
 * El emisor sale del snapshot grabado al emitir. Si el comprobante es anterior
 * a H3b y no tiene snapshot, cae a `facturacion_emisores` y al
 * `cuit_emisor` actual de la conexión. Si el comprobante tiene snapshot pero
 * le faltan datos de presentación (nombre de fantasía, localidad), se completa
 * con el emisor actual sin pisar nunca los datos fiscales congelados.
 */
final class GenerateComprobantePdf
{
    private const CONDICIONES_IVA = [
        1 => 'Responsable Inscripto',
        4 => 'Exento',
        5 => 'Consumidor Final',
        6 => 'Monotributo',
        7 => 'No Categorizado',
        8 => 'Proveedor del Exterior',
        9 => 'Cliente del Exterior',
        10 => 'IVA Liberado',
        11 => 'Monotributista Social',
        13 => 'Monotributo Independiente',
    ];

    public function __construct(
        private readonly ComprobanteReadModel $readModel,
        private readonly ComprobantePdfRenderer $renderer,
        private readonly ?EmisorFiscalReader $emisores = null,
        private readonly ?FacturacionConnectionStore $conexiones = null,
    ) {
    }

    /** @return array{filename:string,content:string} */
    public function execute(ActorContext $actor, int $comprobanteId): array
    {
        $companyId = FacturacionAccess::print($actor);

        if ($comprobanteId <= 0) {
            throw new DomainException('El comprobante indicado no es válido.');
        }

        $ficha = $this->readModel->find($companyId, $comprobanteId);
        if ($ficha === null) {
            throw new DomainException('El comprobante no existe o no pertenece a la empresa.');
        }

        $numero = $ficha['numero'] === null ? null : (int) $ficha['numero'];
        $cae = trim((string) ($ficha['cae'] ?? ''));
        if (($ficha['estado'] ?? '') !== Comprobante::AUTORIZADO || $numero === null || $numero <= 0 || $cae === '') {
            throw new DomainException('Solo se puede reimprimir un comprobante autorizado con número y CAE.');
        }

        $snapshot = is_array($ficha['emisor'] ?? null) ? $ficha['emisor'] : [];
        $actual = $this->emisores?->find($companyId);
        $emisor = $this->resolverEmisor($snapshot, $actual);

        $cuitCertificado = $this->resolverCuitCertificado($snapshot, $companyId);
        if ($cuitCertificado === null) {
            throw new DomainException(
                'El comprobante no tiene el CUIT del certificado del emisor. '
                . 'Configurá la conexión de facturación de la empresa (H4) antes de reimprimirlo.'
            );
        }
        $emisor['cuit_certificado'] = $cuitCertificado;

        $faltantes = $this->faltantes($emisor);
        $homologacion = ($emisor['cuit'] ?? '') !== '' && $emisor['cuit'] !== $cuitCertificado;

        $documentoQrTipo = (int) ($ficha['cliente']['tipo_documento'] ?? 99);
        $documentoQrNumero = (string) ($ficha['cliente']['documento'] ?? '');
        if ((int) $ficha['tipo_comprobante'] === 19) {
            try {
                $documentoQr = DocumentoFiscal::desde(
                    isset($ficha['cliente']['tipo_documento']) ? (int) $ficha['cliente']['tipo_documento'] : null,
                    $ficha['cliente']['documento'] ?? null,
                );
                $documentoQrTipo = $documentoQr->tipo();
                $documentoQrNumero = $documentoQr->numero();
            } catch (DomainException) {
                $documentoQrTipo = 99;
                $documentoQrNumero = '0';
            }
        }

        $qrUrl = QrFiscal::url([
            'fecha' => (string) $ficha['fecha'],
            'cuit' => $cuitCertificado,
            'punto_venta' => (int) $ficha['punto_venta'],
            'tipo_comprobante' => (int) $ficha['tipo_comprobante'],
            'numero' => $numero,
            'importe' => (string) $ficha['imp_total'],
            'moneda' => (string) $ficha['moneda'],
            'cotizacion' => (string) $ficha['cotizacion'],
            'tipo_documento' => $documentoQrTipo,
            'documento' => $documentoQrNumero,
            'cae' => $cae,
        ]);

        $contenido = $this->renderer->render([
            'comprobante' => $ficha,
            'emisor' => $emisor,
            'qr_url' => $qrUrl,
            'homologacion' => $homologacion,
            'faltantes' => $faltantes,
        ]);

        return [
            'filename' => sprintf(
                'comprobante-%02d-%04d-%08d.pdf',
                (int) $ficha['tipo_comprobante'],
                (int) $ficha['punto_venta'],
                $numero,
            ),
            'content' => $contenido,
        ];
    }

    /**
     * @param array<string,mixed> $snapshot
     * @return array<string,mixed>
     */
    private function resolverEmisor(array $snapshot, ?EmisorFiscal $actual): array
    {
        $emisor = [
            'cuit' => '',
            'razon_social' => '',
            'nombre_fantasia' => null,
            'domicilio' => '',
            'localidad' => '',
            'provincia' => '',
            'codigo_postal' => '',
            'condicion_iva_id' => null,
            'condicion_iva_label' => null,
            'ingresos_brutos' => null,
            'inicio_actividades' => null,
            'cuit_certificado' => null,
        ];

        if ($actual !== null) {
            $emisor = [
                'cuit' => $actual->cuit,
                'razon_social' => $actual->razonSocial,
                'nombre_fantasia' => $actual->nombreFantasia,
                'domicilio' => $actual->domicilio,
                'localidad' => $actual->localidad,
                'provincia' => $actual->provincia,
                'codigo_postal' => $actual->codigoPostal,
                'condicion_iva_id' => $actual->condicionIvaId,
                'condicion_iva_label' => self::CONDICIONES_IVA[$actual->condicionIvaId] ?? null,
                'ingresos_brutos' => $actual->ingresosBrutos,
                'inicio_actividades' => $actual->inicioActividades,
                'cuit_certificado' => null,
            ];
        }

        // El snapshot manda: son los datos que tenía el comprobante al emitir.
        foreach ([
            'cuit',
            'razon_social',
            'domicilio',
            'condicion_iva_id',
            'ingresos_brutos',
            'inicio_actividades',
            'cuit_certificado',
        ] as $campo) {
            $valor = $snapshot[$campo] ?? null;
            if ($valor === null || $valor === '') {
                continue;
            }
            $emisor[$campo] = $campo === 'condicion_iva_id' ? (int) $valor : (string) $valor;
        }

        if ($emisor['condicion_iva_id'] !== null) {
            $emisor['condicion_iva_label'] = self::CONDICIONES_IVA[(int) $emisor['condicion_iva_id']] ?? null;
        }

        return $emisor;
    }

    /** @param array<string,mixed> $snapshot */
    private function resolverCuitCertificado(array $snapshot, int $companyId): ?string
    {
        $snapshotCuit = trim((string) ($snapshot['cuit_certificado'] ?? ''));
        if (preg_match('/^\d{11}$/', $snapshotCuit) === 1) {
            return $snapshotCuit;
        }

        $actual = $this->conexiones?->forCompany($companyId)?->cuitEmisor;

        return $actual !== null && preg_match('/^\d{11}$/', $actual) === 1 ? $actual : null;
    }

    /**
     * @param array<string,mixed> $emisor
     * @return list<string>
     */
    private function faltantes(array $emisor): array
    {
        $faltantes = [];

        if (trim((string) ($emisor['cuit'] ?? '')) === '') {
            $faltantes[] = 'CUIT';
        }
        if (trim((string) ($emisor['razon_social'] ?? '')) === '') {
            $faltantes[] = 'razón social';
        }
        if (trim((string) ($emisor['domicilio'] ?? '')) === '') {
            $faltantes[] = 'domicilio fiscal';
        }
        if (($emisor['condicion_iva_id'] ?? null) === null) {
            $faltantes[] = 'condición de IVA';
        }

        return $faltantes;
    }
}
