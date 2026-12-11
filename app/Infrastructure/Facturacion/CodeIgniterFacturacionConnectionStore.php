<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\FacturacionConnection;
use App\Application\Facturacion\Port\FacturacionConnectionStore;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Throwable;

/**
 * Conexion de facturacion por empresa: lee `facturacion_conexiones`, filtra
 * siempre por `empresa_id` y por `activo = 1`, y descifra la API key con el
 * mismo `encrypter` que usan SMTP, WhatsApp y Telemetria.
 *
 * La clave descifrada solo sale dentro del DTO hacia el gateway: nunca se
 * loguea ni se devuelve fuera de esta capa.
 */
final class CodeIgniterFacturacionConnectionStore implements FacturacionConnectionStore
{
    private readonly BaseConnection $db;

    private ?bool $tablaExiste = null;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    public function forCompany(int $companyId): ?FacturacionConnection
    {
        if (! $this->hasTable()) {
            return null;
        }

        $row = $this->db->table('facturacion_conexiones')
            ->select('base_url, ambiente, api_key_cifrada, timeout_segundos, cuit_emisor')
            ->where('empresa_id', $companyId)
            ->where('activo', 1)
            ->get()
            ->getRowArray();

        if ($row === null) {
            return null;
        }

        $apiKey = $this->decrypt((string) ($row['api_key_cifrada'] ?? ''));
        $baseUrl = trim((string) ($row['base_url'] ?? ''));

        if ($apiKey === '' || $baseUrl === '') {
            return null;
        }

        $ambiente = trim((string) ($row['ambiente'] ?? ''));
        $cuitEmisor = trim((string) ($row['cuit_emisor'] ?? ''));

        try {
            return new FacturacionConnection(
                $baseUrl,
                $ambiente,
                $apiKey,
                max(1, (int) ($row['timeout_segundos'] ?? 60)),
                $cuitEmisor === '' ? null : $cuitEmisor,
            );
        } catch (Throwable) {
            // Ambiente invalido en base: se trata como conexion inexistente,
            // nunca como una conexion a medio usar.
            return null;
        }
    }

    private function hasTable(): bool
    {
        $this->tablaExiste ??= $this->db->tableExists('facturacion_conexiones');

        return $this->tablaExiste;
    }

    private function decrypt(string $encrypted): string
    {
        if ($encrypted === '') {
            return '';
        }

        $raw = base64_decode($encrypted, true);
        if ($raw === false || $raw === '') {
            return '';
        }

        try {
            return service('encrypter')->decrypt($raw);
        } catch (Throwable) {
            return '';
        }
    }
}
