<?php

declare(strict_types=1);

/**
 * Sonda de SOLO LECTURA para inspeccionar un viaje puntual y entender por que
 * su cuenta corriente no cierra.
 *
 * No escribe nada: todas las consultas son SELECT. No ejecuta migraciones ni
 * comandos del framework.
 *
 * Uso en CLI (dentro del contenedor o del release):
 *   php sonda-viaje-detalle.php --viaje=25 [--empresa_id=4] [--modelo=ambos]
 *
 * Uso en produccion Ferozo (sin SSH), con el helper HTTP temporal:
 *   1. Subir este archivo a la raiz del release por FTPS.
 *   2. curl -H "X-Migrate-Token: <MIGRATE_TOKEN>" \
 *           "https://vogelconsultoria.com.ar/mantenimiento/sonda-viaje-detalle.php?viaje=25"
 *   3. Borrar el archivo por FTPS inmediatamente despues.
 *
 * Parametros:
 *   viaje=N            Numero de viaje (obligatorio).
 *   modelo=operativo|historico|ambos   Default: ambos.
 *   empresa_id=N       Opcional. Sin valor, busca en todas las empresas.
 *   format=json|text   Default: json.
 *
 * Los dos modelos conviven y NO comparten numeracion:
 *   - viajes_operativos.numero      -> viaje cargado en el sistema nuevo.
 *   - viajes.numero_viaje           -> viaje importado del ERP (mismo numero
 *                                      puede repetirse por dominio y fecha).
 */

$isCli = PHP_SAPI === 'cli';

if ($isCli) {
    foreach ($argv as $argument) {
        if (str_starts_with($argument, '--')) {
            [$key, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, '1');
            $_GET[$key] = $value;
        }
    }
}

// 1. Bootstrap minimo (mismo criterio que sonda-viajes-operativos.php).
$base = __DIR__;
for ($nivel = 0; $nivel < 5; $nivel++) {
    if (is_file($base . DIRECTORY_SEPARATOR . 'index.php')) {
        break;
    }
    $padre = dirname($base);
    if ($padre === $base) {
        $base = __DIR__;
        break;
    }
    $base = $padre;
}
define('FCPATH', $base . DIRECTORY_SEPARATOR);
chdir(FCPATH);

require FCPATH . 'app/Config/Paths.php';
$paths = new \Config\Paths();

$envFile = FCPATH . '.env';
if (! is_file($envFile) || ! is_readable($envFile)) {
    if ($isCli) {
        fwrite(STDERR, "ERROR: no se encontro .env legible en la raiz del release.\n");
        exit(1);
    }
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "ERROR: no se encontro .env legible en la raiz del release.\n";
    exit(1);
}

$env = [];
foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#')) {
        continue;
    }
    if (! preg_match('/^([A-Za-z0-9_.\-]+)\s*=\s*(.*)$/', $line, $m)) {
        continue;
    }
    $value = trim($m[2]);
    if (
        (str_starts_with($value, "'") && str_ends_with($value, "'"))
        || (str_starts_with($value, '"') && str_ends_with($value, '"'))
    ) {
        $value = substr($value, 1, -1);
    }
    $env[$m[1]] = $value;
}

$environment = $env['CI_ENVIRONMENT'] ?? 'production';

if (! $isCli) {
    $expectedToken = $env['MIGRATE_TOKEN'] ?? '';
    $providedToken = $_SERVER['HTTP_X_MIGRATE_TOKEN'] ?? '';
    if ($expectedToken === '' || strlen($expectedToken) < 32) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo "ERROR: MIGRATE_TOKEN no esta definido en .env.\n";
        exit(1);
    }
    if (! is_string($providedToken) || ! hash_equals($expectedToken, $providedToken)) {
        http_response_code(401);
        header('Content-Type: text/plain; charset=utf-8');
        echo "ERROR: token invalido o ausente (header X-Migrate-Token).\n";
        exit(1);
    }
}

defined('ENVIRONMENT') || define('ENVIRONMENT', $environment);

// La sonda necesita mostrar el error real para poder depurar.
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        if (! headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok' => false,
            'fatal' => $error['message'],
            'file' => $error['file'],
            'line' => $error['line'],
        ], JSON_UNESCAPED_UNICODE);
    }
});

require $paths->systemDirectory . '/Boot.php';
(new class extends \CodeIgniter\Boot {
    public static function bootForMigrations(\Config\Paths $paths): void
    {
        static::definePathConstants($paths);
        if (! defined('APP_NAMESPACE')) {
            static::loadConstants();
        }
        static::checkMissingExtensions();
        static::loadDotEnv($paths);
        static::defineEnvironment();
        static::loadEnvironmentBootstrap($paths);
        static::loadCommonFunctions();
        static::loadAutoloader();
        static::setExceptionHandler();
        static::initializeKint();
        static::autoloadHelpers();
    }
})::bootForMigrations($paths);

$format = strtolower((string) ($_GET['format'] ?? 'json'));
$format = in_array($format, ['json', 'text'], true) ? $format : 'json';
header('Content-Type: ' . ($format === 'json' ? 'application/json' : 'text/plain') . '; charset=utf-8');
header('Cache-Control: no-store');
date_default_timezone_set('America/Argentina/Buenos_Aires');

/** Salida uniforme, con o sin navegador. */
function responder(string $format, array $salida, int $estado = 200): void
{
    if (! headers_sent()) {
        http_response_code($estado);
    }
    echo $format === 'json'
        ? json_encode($salida, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR)
        : print_r($salida, true);
    exit($estado === 200 ? 0 : 1);
}

$numero = (int) ($_GET['viaje'] ?? 0);
$modelo = strtolower((string) ($_GET['modelo'] ?? 'ambos'));
$modelo = in_array($modelo, ['operativo', 'historico', 'ambos'], true) ? $modelo : 'ambos';
$empresaId = isset($_GET['empresa_id']) && $_GET['empresa_id'] !== '' ? (int) $_GET['empresa_id'] : null;

if ($numero <= 0) {
    responder($format, ['ok' => false, 'error' => 'Falta el parametro viaje (numero de viaje).'], 400);
}

try {
    $db = db_connect();
} catch (Throwable $error) {
    responder($format, ['ok' => false, 'error' => 'No se pudo conectar a la base: ' . $error->getMessage()], 500);
}

/**
 * Filtra columnas contra el esquema real: la sonda tiene que sobrevivir a
 * diferencias entre la migracion y la base desplegada.
 *
 * @param list<string> $fields
 * @return list<string>
 */
function columnas($db, string $table, array $fields): array
{
    static $cache = [];
    if (! isset($cache[$table])) {
        try {
            $cache[$table] = $db->getFieldNames($table);
        } catch (Throwable) {
            $cache[$table] = [];
        }
    }
    if ($cache[$table] === []) {
        return $fields;
    }

    return array_values(array_filter($fields, static fn (string $field): bool => in_array($field, $cache[$table], true)));
}

/** Todas las columnas de una tabla, sin depender del esquema. */
function crudo($db, string $table, array $where): array
{
    $q = $db->table($table);
    foreach ($where as $campo => $valor) {
        $q->where($campo, $valor);
    }

    return $q->get()->getResultArray();
}

/** Totales de la cuenta corriente: las tres lecturas posibles del legacy. */
function totalesCuentaCorriente(array $filas): array
{
    $debitos = 0.0;
    $creditos = 0.0;
    $debitosMoneda = 0.0;
    $creditosMoneda = 0.0;
    $porMoneda = [];

    foreach ($filas as $fila) {
        $debito = (float) ($fila['debitos'] ?? 0);
        $credito = (float) ($fila['creditos'] ?? 0);
        $debitoMoneda = (float) ($fila['debitos_moneda'] ?? 0);
        $creditoMoneda = (float) ($fila['creditos_moneda'] ?? 0);
        $debitos += $debito;
        $creditos += $credito;
        $debitosMoneda += $debitoMoneda;
        $creditosMoneda += $creditoMoneda;

        $moneda = (int) ($fila['id_moneda'] ?? 0);
        $porMoneda[$moneda] ??= [
            'id_moneda' => $moneda,
            'filas' => 0,
            'debitos' => 0.0,
            'creditos' => 0.0,
            'debitos_moneda' => 0.0,
            'creditos_moneda' => 0.0,
            'cotizaciones' => [],
        ];
        $porMoneda[$moneda]['filas']++;
        $porMoneda[$moneda]['debitos'] += $debito;
        $porMoneda[$moneda]['creditos'] += $credito;
        $porMoneda[$moneda]['debitos_moneda'] += $debitoMoneda;
        $porMoneda[$moneda]['creditos_moneda'] += $creditoMoneda;
        if ($fila['cotizacion'] !== null && (float) $fila['cotizacion'] > 0) {
            $porMoneda[$moneda]['cotizaciones'][] = (float) $fila['cotizacion'];
        }
    }

    foreach ($porMoneda as $moneda => $fila) {
        $cotizaciones = array_values(array_unique($fila['cotizaciones']));
        sort($cotizaciones);
        $porMoneda[$moneda]['cotizaciones'] = $cotizaciones;
        $porMoneda[$moneda]['saldo'] = round($fila['creditos'] - $fila['debitos'], 2);
        $porMoneda[$moneda]['saldo_moneda'] = round($fila['creditos_moneda'] - $fila['debitos_moneda'], 2);
    }

    ksort($porMoneda);

    return [
        'filas' => count($filas),
        'debitos' => round($debitos, 2),
        'creditos' => round($creditos, 2),
        'saldo_creditos_menos_debitos' => round($creditos - $debitos, 2),
        'debitos_moneda' => round($debitosMoneda, 2),
        'creditos_moneda' => round($creditosMoneda, 2),
        'saldo_moneda' => round($creditosMoneda - $debitosMoneda, 2),
        'por_moneda' => array_values($porMoneda),
    ];
}

$salida = [
    'ok' => true,
    'ambiente' => $environment,
    'base_datos' => $db->getDatabase(),
    'fecha_consulta' => date('c'),
    'numero_buscado' => $numero,
    'modelo' => $modelo,
    'empresa_id' => $empresaId,
    'empresas' => $db->table('empresas')->select('id, razon_social, nombre_fantasia')->get()->getResultArray(),
    'operativos' => [],
    'historicos' => [],
];

// ---------------------------------------------------------------------------
// 1. Viajes operativos (sistema nuevo).
// ---------------------------------------------------------------------------
if (in_array($modelo, ['ambos', 'operativo'], true)) {
    $consulta = $db->table('viajes_operativos')->where('numero', $numero);
    if ($empresaId !== null) {
        $consulta->where('empresa_id', $empresaId);
    }
    $viajes = $consulta->orderBy('id', 'ASC')->get()->getResultArray();

    foreach ($viajes as $viaje) {
        $viajeId = (int) $viaje['id'];
        $empresa = (int) $viaje['empresa_id'];

        $asignaciones = $db->table('viaje_operativo_asignaciones a')
            ->select(implode(', ', array_map(
                static fn (string $campo): string => 'a.' . $campo,
                columnas($db, 'viaje_operativo_asignaciones', [
                    'id', 'rol', 'desde', 'hasta', 'equipo_id', 'empleado_id', 'porcentaje_liquidacion', 'motivo',
                ]),
            )))
            ->select('e.patente AS equipo_patente, e.codigo AS equipo_codigo, emp.nombre AS empleado_nombre, emp.apellido AS empleado_apellido')
            ->join('equipos e', 'e.id = a.equipo_id AND e.empresa_id = a.empresa_id', 'left')
            ->join('empleados emp', 'emp.id = a.empleado_id AND emp.empresa_id = a.empresa_id', 'left')
            ->where('a.viaje_id', $viajeId)
            ->where('a.empresa_id', $empresa)
            ->orderBy('a.id', 'ASC')
            ->get()->getResultArray();

        $tramos = $db->table('viaje_operativo_tramos t')
            ->select('t.*')
            ->select('cl.nombre AS cliente')
            ->join('clientes cl', 'cl.id = t.cliente_id AND cl.empresa_id = t.empresa_id', 'left')
            ->where('t.viaje_id', $viajeId)
            ->where('t.empresa_id', $empresa)
            ->orderBy('t.orden', 'ASC')
            ->get()->getResultArray();

        $detalle = [
            'viaje' => $viaje,
            'asignaciones' => $asignaciones,
            'tramos' => $tramos,
            'combustible' => crudo($db, 'viaje_operativo_combustible', ['viaje_id' => $viajeId, 'empresa_id' => $empresa]),
            'gastos' => crudo($db, 'viaje_operativo_gastos', ['viaje_id' => $viajeId, 'empresa_id' => $empresa]),
            'caja' => crudo($db, 'viaje_operativo_caja_movimientos', ['viaje_id' => $viajeId, 'empresa_id' => $empresa]),
            'otros_haberes' => crudo($db, 'viaje_operativo_otros_haberes', ['viaje_id' => $viajeId, 'empresa_id' => $empresa]),
            'liquidacion' => null,
        ];

        // La liquidacion se pide al caso de uso real, no se recalcula aca: es la
        // unica forma de que la sonda muestre el mismo numero que la pantalla.
        try {
            $actor = new \App\Application\Identity\ActorContext(
                1,
                $empresa,
                false,
                true,
                ['ADMINISTRADOR'],
                ['viajes.ver'],
                [],
            );
            $completo = service('getOperationalTrip')->execute($actor, $viajeId);
            $liquidacion = [
                'totals' => $completo['totals'] ?? null,
                'settlement' => $completo['settlement'] ?? null,
                'tramos_calculados' => array_map(static fn (array $leg): array => [
                    'orden' => $leg['orden'] ?? null,
                    'origen' => $leg['origen'] ?? null,
                    'destino' => $leg['destino'] ?? null,
                    'modo_liquidacion' => $leg['modo_liquidacion'] ?? null,
                    'moneda_liquidacion' => $leg['moneda_liquidacion'] ?? null,
                    'cotizacion_liquidacion' => $leg['cotizacion_liquidacion'] ?? null,
                    'flete_facturacion' => $leg['flete_facturacion'] ?? null,
                    'flete_facturacion_ars' => $leg['flete_facturacion_ars'] ?? null,
                    'flete_liquidacion' => $leg['flete_liquidacion'] ?? null,
                    'flete_liquidacion_ars' => $leg['flete_liquidacion_ars'] ?? null,
                    'commission_ars' => $leg['commission_ars'] ?? null,
                    'anulado_at' => $leg['anulado_at'] ?? null,
                ], $completo['legs'] ?? []),
                'cashMovements' => array_map(static fn (array $row): array => [
                    'fecha' => $row['fecha'] ?? null,
                    'tipo' => $row['tipo'] ?? null,
                    'moneda' => $row['moneda'] ?? null,
                    'importe' => $row['importe'] ?? null,
                    'cotizacion' => $row['cotizacion'] ?? null,
                    'importe_ars' => $row['importe_ars'] ?? null,
                    'observaciones' => $row['observaciones'] ?? null,
                ], $completo['cashMovements'] ?? []),
                'otherEarnings' => $completo['otherEarnings'] ?? [],
                'expenses' => $completo['expenses'] ?? [],
            ];
            try {
                $liquidacion['statement'] = \App\Application\Trips\DriverSettlementStatement::fromOperationalTrip($completo);
            } catch (Throwable $error) {
                $liquidacion['statement_error'] = $error->getMessage();
            }
            $detalle['liquidacion'] = $liquidacion;
        } catch (Throwable $error) {
            $detalle['liquidacion'] = ['error' => $error->getMessage()];
        }

        $salida['operativos'][] = $detalle;
    }
}

// ---------------------------------------------------------------------------
// 2. Viajes historicos importados del ERP (solo lectura, no es libro operativo).
// ---------------------------------------------------------------------------
if (in_array($modelo, ['ambos', 'historico'], true)) {
    $consulta = $db->table('viajes')->where('numero_viaje', $numero);
    if ($empresaId !== null) {
        $consulta->where('empresa_id', $empresaId);
    }
    $historicos = $consulta->orderBy('fecha_salida', 'ASC')->orderBy('id', 'ASC')->get()->getResultArray();

    foreach ($historicos as $viaje) {
        $viajeId = (int) $viaje['id'];
        $empresa = (int) $viaje['empresa_id'];

        $filtro = ['viaje_id' => $viajeId, 'empresa_id' => $empresa];
        $cuentaCorriente = crudo($db, 'viaje_cuenta_corriente', $filtro);
        $combustible = crudo($db, 'viaje_combustible', $filtro);
        $gastos = crudo($db, 'viaje_gastos', $filtro);

        $salida['historicos'][] = [
            'viaje' => $viaje,
            'tramos' => crudo($db, 'viaje_tramos', $filtro),
            'combustible' => $combustible,
            'gastos' => $gastos,
            'cuenta_corriente' => $cuentaCorriente,
            'cuenta_corriente_tramos' => crudo($db, 'viaje_cuenta_corriente_tramos', $filtro),
            'otros_haberes' => crudo($db, 'viaje_otros_haberes', $filtro),
            'totales' => [
                'cuenta_corriente' => totalesCuentaCorriente($cuentaCorriente),
                'combustible_importe' => round(array_sum(array_map(
                    static fn (array $fila): float => (float) ($fila['importe'] ?? 0),
                    $combustible,
                )), 2),
                'gastos_importe' => round(array_sum(array_map(
                    static fn (array $fila): float => (float) ($fila['importe'] ?? 0),
                    $gastos,
                )), 2),
                'otros_haberes_importe' => round(array_sum(array_map(
                    static fn (array $fila): float => (float) ($fila['importe'] ?? 0),
                    crudo($db, 'viaje_otros_haberes', $filtro),
                )), 2),
            ],
        ];
    }
}

$salida['resumen'] = [
    'operativos_encontrados' => count($salida['operativos']),
    'historicos_encontrados' => count($salida['historicos']),
];

responder($format, $salida);
