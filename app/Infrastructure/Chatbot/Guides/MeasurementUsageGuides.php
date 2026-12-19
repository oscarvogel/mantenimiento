<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas del contexto de Medición de uso.
 *
 * El contenido sale del controlador de lecturas por QR público
 * (`PublicEquipmentReadings`), de la regla pura `OdometroSinMillon` y de las
 * rutas declaradas en `app/Config/Routes.php`. Si un mensaje o una ruta cambia,
 * se actualiza acá y queda cubierto por el test de consistencia de rutas.
 */
final class MeasurementUsageGuides implements UsageGuideProvider
{
    public function module(): string
    {
        return 'maintenance';
    }

    /**
     * @return list<UsageGuide>
     */
    public function guides(): array
    {
        return [
            $this->qrSixDigitsGuide(),
        ];
    }

    private function qrSixDigitsGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'medicion.qr_sin_millon',
            module: 'maintenance',
            title: 'Por qué el chofer no puede cargar 018188 en la lectura por QR',
            whenToUse: 'Cuando quien revisa lecturas pregunta por qué el chofer no pudo cargar un kilometraje de 6 dígitos como 018188 o 18188 en la lectura por QR de un equipo que ya pasó 1.000.000 km, o quiere entender que el sistema reconstruye el valor completo con el millón. No es para registrar lecturas manuales ni para corregir lecturas ya guardadas.',
            summary: 'En tableros de 6 dígitos la lectura visible omite la cifra de millones. Si el equipo ya pasó el millón y el valor reconstruido está a no más de 5.000 km del actual, el sistema propone el kilometraje completo (por ejemplo 1.018.188) y pide que el chofer lo confirme; nunca guarda el valor de 6 dígitos en silencio.',
            steps: [
                'El chofer escanea el QR público del equipo y saca una foto del tablero; la pantalla abre sin sesión y analiza la imagen con IA.',
                'Si el tablero muestra 018188.9 en un equipo con 1.015.000 km, la IA lee 18.188. Como el equipo ya pasó el millón, el sistema reconstruye 1.018.188 y completa el campo Kilómetros actuales con 1.018.188.',
                'La pantalla avisa «El tablero muestra 18.188. Como el equipo ya pasó el millón, propusimos 1.018.188 km. Revisalo antes de enviar.» El chofer revisa el valor propuesto y lo confirma enviando la lectura.',
                'Si el chofer tipea 18188 a mano en vez de 1018188, el servidor no guarda nada: rechaza con «El tablero muestra solo 6 dígitos. El equipo ya pasó el millón: ¿son 1.018.188 km? Revisá el valor y volvé a enviar.» y devuelve el formulario con 1018188 precargado para confirmar en un solo reenvío.',
                'Para revisar el caso o la evidencia desde el sistema, abrí Control de lecturas de kilometraje en lecturas/control (requiere permiso equipos.ver). La evidencia de una lectura se consulta en lecturas/{id}/evidencia y se revisa con permiso lecturas.cargar.',
            ],
            requiredData: [
                'El kilometraje actual del equipo registrado en el sistema (mayor o igual a 1.000.000 km para que aplique la reconstrucción).',
                'La lectura visible de 6 dígitos del tablero (por ejemplo 018188 u 18188).',
                'La confirmación del chofer del valor completo propuesto antes de registrar la lectura.',
            ],
            preconditions: [
                'El equipo debe tener 1.000.000 km o más: los equipos con menos de 1.000.000 km se comportan como siempre.',
                'El valor leído debe tener entre 0 y 999.999 km y ser menor al kilometraje actual.',
                'La diferencia entre el valor reconstruido y el kilometraje actual debe ser de hasta 5.000 km; si es mayor, la reconstrucción no se propone.',
                'El chofer debe confirmar reenviando la lectura con el valor completo: el valor de 6 dígitos nunca se guarda ni se acepta en silencio.',
            ],
            commonBlocks: [
                'Si la lectura de 6 dígitos reconstruye un valor completo, el formulario vuelve con «El tablero muestra solo 6 dígitos. El equipo ya pasó el millón: ¿son 1.018.188 km? Revisá el valor y volvé a enviar.» (km_six_digits) y el campo Kilómetros actuales precargado con el valor completo.',
                'Si la diferencia supera 5.000 km (por ejemplo 500 km con 1.015.000 km actuales), o el equipo no pasó el millón, el rechazo sigue siendo «La lectura no puede ser menor que el kilometraje actual.» (km_lower).',
                'Si la IA lee un valor menor al actual pero no se puede reconstruir como tablero de 6 dígitos, la pantalla informa «La IA leyó un valor menor al kilometraje actual. Ingresá el kilometraje manualmente.» (ai_lower).',
                'Si el chofer no confirma el valor propuesto, la lectura no se registra: el sistema no acepta el número de 6 dígitos.',
                'La foto del tablero debe ser JPG o PNG de hasta 8 MB y mostrar el odómetro total; no sirve una foto borrosa ni solo el viaje parcial (Trip).',
            ],
            menuPath: 'Mantenimiento → Lecturas → Control de lecturas de kilometraje',
            routePath: 'mantenimiento/lecturas/control',
            routeLabel: 'Ir a control de lecturas de kilometraje',
            permission: 'equipos.ver',
            relatedKeys: [],
            actionPermission: 'lecturas.cargar',
        );
    }
}
