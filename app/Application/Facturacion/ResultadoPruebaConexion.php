<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

/**
 * Resultado tipado de «Probar conexión» en Configuración de facturación.
 *
 * La nota fija solo viaja cuando el resultado no tiene errores: la prueba
 * nunca emite una factura y no existe una consulta que confirme la
 * habilitación de cada punto de venta y tipo de comprobante.
 */
final readonly class ResultadoPruebaConexion
{
    public const ESTADO_OK = 'ok';
    public const ESTADO_AVISO = 'aviso';
    public const ESTADO_ERROR = 'error';

    public const TITULO_ERROR = 'Hay algo que corregir';
    public const TITULO_AVISO = 'La conexión funciona, con observaciones';
    public const TITULO_OK = 'Todo listo para facturar';
    public const NOTA = 'No se emitió ninguna factura. La habilitación de cada punto de venta y tipo de comprobante la confirma ARCA al emitir.';

    /**
     * @param list<ControlPruebaConexion> $controles
     */
    public function __construct(
        public string $titulo,
        public string $estado,
        public ?string $ambiente,
        public string $ambienteLabel,
        public array $controles,
        public ?string $nota,
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'titulo' => $this->titulo,
            'estado' => $this->estado,
            'ambiente' => $this->ambiente,
            'ambiente_label' => $this->ambienteLabel,
            'controles' => array_map(
                static fn (ControlPruebaConexion $control): array => $control->toArray(),
                $this->controles,
            ),
            'nota' => $this->nota,
        ];
    }
}
