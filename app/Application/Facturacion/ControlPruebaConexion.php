<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use InvalidArgumentException;

/**
 * Un punto del diagnóstico de la conexión de facturación, con estado y
 * mensaje en lenguaje común.
 */
final readonly class ControlPruebaConexion
{
    public const OK = 'ok';
    public const ERROR = 'error';
    public const AVISO = 'aviso';
    public const SIN_COMPROBAR = 'sin_comprobar';

    public function __construct(
        public string $clave,
        public string $titulo,
        public string $estado,
        public string $mensaje,
    ) {
        if (! in_array($estado, [self::OK, self::ERROR, self::AVISO, self::SIN_COMPROBAR], true)) {
            throw new InvalidArgumentException('El estado del control de conexión no es válido.');
        }
    }

    /** @return array{clave:string,titulo:string,estado:string,mensaje:string} */
    public function toArray(): array
    {
        return [
            'clave' => $this->clave,
            'titulo' => $this->titulo,
            'estado' => $this->estado,
            'mensaje' => $this->mensaje,
        ];
    }
}
