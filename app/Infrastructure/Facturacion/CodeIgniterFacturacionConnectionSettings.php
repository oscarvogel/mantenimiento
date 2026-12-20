<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\ConexionFacturacionInput;
use App\Application\Facturacion\ConexionFacturacionVista;
use App\Application\Facturacion\Port\FacturacionConnectionSettings;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;
use Throwable;

/**
 * Configuración de la conexión de facturación: lectura enmascarada y guardado
 * cifrado de `facturacion_conexiones`, siempre por `empresa_id`.
 *
 * La vista nunca descifra: selecciona los datos de contacto y un booleano de
 * "hay clave guardada". El guardado cifra con el mismo `encrypter` que
 * `CodeIgniterFacturacionConnectionStore::decrypt` espera
 * (`base64_encode($encrypter->encrypt($key))`).
 */
final class CodeIgniterFacturacionConnectionSettings implements FacturacionConnectionSettings
{
    private readonly BaseConnection $db;

    private ?bool $tablaExiste = null;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    public function vista(int $companyId): ?ConexionFacturacionVista
    {
        if ($companyId <= 0 || ! $this->hasTable()) {
            return null;
        }

        $row = $this->db->table('facturacion_conexiones')
            ->select('id, base_url, ambiente, timeout_segundos, cuit_emisor, activo, api_key_cifrada, updated_at')
            ->where('empresa_id', $companyId)
            ->get()
            ->getRowArray();

        if ($row === null) {
            return null;
        }

        $actualizadoEn = $row['updated_at'] ?? null;

        return new ConexionFacturacionVista(
            id: isset($row['id']) ? (int) $row['id'] : null,
            baseUrl: (string) ($row['base_url'] ?? ''),
            ambiente: (string) ($row['ambiente'] ?? ''),
            timeoutSegundos: max(1, (int) ($row['timeout_segundos'] ?? 60)),
            cuitEmisor: isset($row['cuit_emisor']) && trim((string) $row['cuit_emisor']) !== ''
                ? (string) $row['cuit_emisor']
                : null,
            activo: (int) ($row['activo'] ?? 0) === 1,
            tieneApiKey: trim((string) ($row['api_key_cifrada'] ?? '')) !== '',
            actualizadoEn: $actualizadoEn === null ? null : (string) $actualizadoEn,
        );
    }

    public function guardar(int $companyId, ConexionFacturacionInput $input): void
    {
        $existente = $this->db->table('facturacion_conexiones')
            ->select('id, api_key_cifrada')
            ->where('empresa_id', $companyId)
            ->get()
            ->getRowArray();

        $apiKeyNueva = $input->apiKey === null ? '' : trim($input->apiKey);
        if ($existente === null && $apiKeyNueva === '') {
            throw new DomainException('Indicá la clave de API del Portal Vogel para guardar la conexión.');
        }

        $payload = [
            'base_url' => $input->baseUrl,
            'ambiente' => $input->ambiente,
            'api_key_cifrada' => $apiKeyNueva === ''
                ? (string) ($existente['api_key_cifrada'] ?? '')
                : $this->encrypt($apiKeyNueva),
            'timeout_segundos' => $input->timeoutSegundos,
            'cuit_emisor' => $input->cuitEmisor,
            'activo' => 1,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($existente !== null) {
            $this->db->table('facturacion_conexiones')
                ->where('id', (int) $existente['id'])
                ->update($payload);

            return;
        }

        $this->db->table('facturacion_conexiones')->insert($payload + [
            'empresa_id' => $companyId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function hasTable(): bool
    {
        $this->tablaExiste ??= $this->db->tableExists('facturacion_conexiones');

        return $this->tablaExiste;
    }

    private function encrypt(string $value): string
    {
        try {
            return base64_encode(service('encrypter')->encrypt($value));
        } catch (Throwable) {
            throw new DomainException('No se pudo cifrar la clave. Verificá encryption.key del entorno.');
        }
    }
}
