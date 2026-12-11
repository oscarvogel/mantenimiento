<?php

declare(strict_types=1);

namespace App\Commands;

use App\Application\Facturacion\FacturacionConnection;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use DomainException;
use Throwable;

/**
 * Alta o actualizacion de la conexion de facturacion de una empresa.
 *
 * La API key viaja cifrada con la clave de ESTA instalacion: un valor cifrado
 * en otra maquina no descifra aca, y el sintoma seria una factura que nunca
 * sale. Por eso el alta es un comando y no un INSERT.
 *
 * La key se lee de la variable de entorno FACTURACION_API_KEY o de un prompt
 * oculto; nunca como argumento visible ni se imprime.
 *
 * Solo existe en entornos con CLI (staging `fasa_189`): en produccion Ferozo
 * no hay CLI, y la pantalla de configuracion queda fuera de esta tarea.
 */
final class FacturacionConexion extends BaseCommand
{
    protected $group       = 'Mantenimiento';
    protected $name        = 'facturacion:conexion';
    protected $description = 'Registra o actualiza la conexion de facturacion de una empresa.';
    protected $usage       = 'facturacion:conexion --empresa 4 --url https://portal.example.test [--ambiente homologacion] [--timeout 60] [--cuit-emisor 20233472035]';
    protected $arguments   = [];
    protected $options     = [
        '--empresa'     => 'Id de la empresa propietaria de la conexion. Obligatorio.',
        '--url'         => 'URL base del portal de facturacion (https). Obligatoria.',
        '--ambiente'    => 'Ambiente: homologacion (por defecto) o produccion.',
        '--timeout'     => 'Timeout en segundos de cada llamada. Por defecto 60.',
        '--cuit-emisor' => 'CUIT de 11 digitos del certificado del emisor. Es el que usa el QR fiscal.',
    ];

    public function run(array $params): int
    {
        try {
            $empresaId = $this->int($params, 'empresa');
            if ($empresaId === null || $empresaId <= 0) {
                CLI::error('Falta --empresa con un id valido.');

                return EXIT_ERROR;
            }

            $url = $this->text($params, 'url');
            if ($url === null || ! str_starts_with(strtolower($url), 'https://')) {
                CLI::error('Falta --url con una URL https explicita del portal de facturacion.');

                return EXIT_ERROR;
            }

            $ambiente = $this->text($params, 'ambiente') ?? 'homologacion';
            if (! in_array($ambiente, FacturacionConnection::AMBIENTES, true)) {
                CLI::error('El ambiente debe ser homologacion o produccion.');

                return EXIT_ERROR;
            }

            $timeout = $this->int($params, 'timeout') ?? 60;
            if ($timeout < 1) {
                CLI::error('El timeout debe ser un numero positivo de segundos.');

                return EXIT_ERROR;
            }

            $cuitEmisor = $this->text($params, 'cuit-emisor');
            if ($cuitEmisor !== null && preg_match('/^\d{11}$/', $cuitEmisor) !== 1) {
                CLI::error('--cuit-emisor debe tener 11 digitos (CUIT del certificado).');

                return EXIT_ERROR;
            }

            if (! $this->empresaExiste($empresaId)) {
                CLI::error('La empresa ' . $empresaId . ' no existe.');

                return EXIT_ERROR;
            }

            $apiKey = $this->apiKey();
            if ($apiKey === '') {
                CLI::error('No hay clave de API. Definí la variable de entorno FACTURACION_API_KEY o cargala en el prompt.');

                return EXIT_ERROR;
            }

            $this->guardar($empresaId, $url, $ambiente, $apiKey, $timeout, $cuitEmisor);

            CLI::write('Conexion de facturacion registrada', 'green');
            CLI::write('  empresa   : ' . $empresaId);
            CLI::write('  url       : ' . $url);
            CLI::write('  ambiente  : ' . $ambiente);
            CLI::write('  timeout   : ' . $timeout . ' segundos');
            CLI::write('  cuit emisor: ' . ($cuitEmisor ?? 'sin informar (se conserva el actual)'));
            CLI::write('  clave     : cifrada, ' . strlen($apiKey) . ' caracteres (no se muestra)');

            return EXIT_SUCCESS;
        } catch (Throwable $exception) {
            CLI::error($exception->getMessage());

            return EXIT_ERROR;
        }
    }

    private function guardar(int $empresaId, string $url, string $ambiente, string $apiKey, int $timeout, ?string $cuitEmisor = null): void
    {
        $db = db_connect();
        $now = date('Y-m-d H:i:s');

        $payload = [
            'base_url' => $url,
            'ambiente' => $ambiente,
            'api_key_cifrada' => $this->encrypt($apiKey),
            'timeout_segundos' => $timeout,
            'activo' => 1,
            'updated_at' => $now,
        ];

        // Sin --cuit-emisor se conserva el valor actual: actualizar la clave no
        // puede borrar el CUIT del certificado que usa el QR.
        if ($cuitEmisor !== null) {
            $payload['cuit_emisor'] = $cuitEmisor;
        }

        $existente = $db->table('facturacion_conexiones')
            ->select('id')
            ->where('empresa_id', $empresaId)
            ->get()
            ->getRowArray();

        if ($existente !== null) {
            $db->table('facturacion_conexiones')->where('id', (int) $existente['id'])->update($payload);

            return;
        }

        $db->table('facturacion_conexiones')->insert($payload + [
            'empresa_id' => $empresaId,
            'created_at' => $now,
        ]);
    }

    private function apiKey(): string
    {
        $fromEnv = trim((string) env('FACTURACION_API_KEY', ''));
        if ($fromEnv !== '') {
            return $fromEnv;
        }

        return $this->promptHidden('Clave de API del portal de facturacion');
    }

    /** Prompt sin eco cuando el terminal lo permite (POSIX); la key nunca se imprime. */
    private function promptHidden(string $field): string
    {
        if (! defined('STDIN')) {
            return '';
        }

        CLI::write($field . ': ');

        $ocultar = DIRECTORY_SEPARATOR === '/';
        if ($ocultar) {
            shell_exec('stty -echo 2>/dev/null');
        }

        $line = fgets(STDIN);

        if ($ocultar) {
            shell_exec('stty echo 2>/dev/null');
            CLI::write('');
        }

        return $line === false ? '' : trim($line);
    }

    private function empresaExiste(int $empresaId): bool
    {
        return db_connect()->table('empresas')
            ->where('id', $empresaId)
            ->countAllResults() > 0;
    }

    private function encrypt(string $value): string
    {
        try {
            return base64_encode(service('encrypter')->encrypt($value));
        } catch (Throwable) {
            throw new DomainException('No se pudo cifrar la clave. Verificá encryption.key antes de guardar.');
        }
    }

    private function text(array $params, string $name): ?string
    {
        $value = $params[$name] ?? CLI::getOption($name);
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function int(array $params, string $name): ?int
    {
        $value = $params[$name] ?? CLI::getOption($name);

        return is_numeric($value) ? (int) $value : null;
    }
}
