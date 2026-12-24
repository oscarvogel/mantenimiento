<?php

declare(strict_types=1);

namespace Tests\Support\Facturacion;

use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\ComprobanteParaAutorizar;
use App\Application\Facturacion\Port\ArcaGateway;
use Closure;
use RuntimeException;
use Throwable;

/**
 * Gateway de ARCA con guion: cada llamada consume la próxima respuesta de la
 * cola. Un `Throwable` en la cola se lanza; un `AutorizacionResult` se
 * devuelve. Sin guion falla, para que un test no llame de más por accidente.
 */
final class GuionArcaGateway implements ArcaGateway
{
    /** @var list<AutorizacionResult|Throwable> */
    private array $autorizaciones = [];

    /** @var list<AutorizacionResult|Throwable> */
    private array $consultas = [];

    /** @var list<ComprobanteParaAutorizar> */
    public array $authorizeCalls = [];

    /** @var list<array{0:int,1:string}> */
    public array $statusCalls = [];

    /** @var (Closure(ComprobanteParaAutorizar): void)|null */
    public ?Closure $onAuthorize = null;

    public function encolarAutorizacion(AutorizacionResult|Throwable $respuesta): void
    {
        $this->autorizaciones[] = $respuesta;
    }

    public function encolarConsulta(AutorizacionResult|Throwable $respuesta): void
    {
        $this->consultas[] = $respuesta;
    }

    public function authorize(ComprobanteParaAutorizar $comprobante): AutorizacionResult
    {
        $this->authorizeCalls[] = $comprobante;

        if ($this->onAuthorize !== null) {
            ($this->onAuthorize)($comprobante);
        }

        return $this->siguiente($this->autorizaciones, 'autorización');
    }

    public function statusByReference(int $companyId, string $externalReference): AutorizacionResult
    {
        $this->statusCalls[] = [$companyId, $externalReference];

        return $this->siguiente($this->consultas, 'consulta de estado');
    }

    /** @param list<AutorizacionResult|Throwable> $cola */
    private function siguiente(array &$cola, string $operacion): AutorizacionResult
    {
        if ($cola === []) {
            throw new RuntimeException('El guion no tiene respuesta para la ' . $operacion . '.');
        }

        $respuesta = array_shift($cola);

        if ($respuesta instanceof Throwable) {
            throw $respuesta;
        }

        return $respuesta;
    }
}
