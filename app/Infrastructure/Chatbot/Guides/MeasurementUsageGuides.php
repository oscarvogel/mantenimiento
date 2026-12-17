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
            $this->qrAiOdometerNotFoundGuide(),
        ];
    }

    private function qrAiOdometerNotFoundGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'medicion.qr_ia_sin_odometro',
            module: 'maintenance',
            title: 'Qué pasa si la IA no encuentra el odómetro en la foto del QR',
            whenToUse: 'Cuando el chofer o quien revisa lecturas pregunta qué hacer si la IA ve el tablero pero no encuentra el odómetro total en la lectura por QR, o si aparece el aviso de que no pudo encontrar el kilometraje en la foto.',
            summary: 'Si la IA ve el tablero pero no encuentra el odómetro total (ODOMETER_NOT_VISIBLE), la lectura no se bloquea: el chofer escribe el kilometraje a mano y la foto queda guardada como evidencia dudosa para revisar en Control de lecturas.',
            steps: [
                'El chofer escanea el QR público del equipo y saca una foto del tablero; la pantalla abre sin sesión y analiza la imagen con IA.',
                'Si la IA responde ODOMETER_NOT_VISIBLE, la pantalla avisa «No pudimos encontrar el kilometraje en la foto. Escribilo a mano: la foto queda guardada para que la revisen.» sin bloquear el envío.',
                'El chofer escribe el kilometraje que ve en el tablero y envía la lectura. El sistema valida el km como siempre y guarda la evidencia con método FOTO_EVIDENCIA_DUDOSA y estado EVIDENCIA_DUDOSA.',
                'La evidencia queda pendiente de revisión en Control de lecturas de kilometraje (lecturas/control), donde se puede marcar como revisada con permiso lecturas.cargar.',
            ],
            requiredData: [
                'La foto del tablero donde la IA reconoció el tablero pero no el odómetro total.',
                'El kilometraje actual que el chofer lee manualmente en el tablero.',
            ],
            preconditions: [
                'El motivo informado por la IA debe ser ODOMETER_NOT_VISIBLE: otros motivos (NOT_DASHBOARD, TRIP_ONLY, TOO_BLURRY u OTHER) siguen bloqueando la lectura y piden otra foto.',
                'El kilometraje tipeado debe ser válido y cumplir las mismas reglas de siempre (obligatorio si el equipo controla km, no menor al actual, sin saltos imposibles).',
            ],
            commonBlocks: [
                'Si la lectura no trae el kilometraje tipeado, el sistema rechaza igual que siempre con «Ingresá los kilómetros actuales.» (km_required).',
                'El método FOTO_EVIDENCIA_DUDOSA se trata como carga manual en el comprobante: no se afirma que la IA haya validado el valor.',
                'La evidencia dudosa se revisa desde Control de lecturas; una evidencia FOTO_MANUAL o FOTO_IA_CONFIRMADA no requiere revisión.',
            ],
            menuPath: 'Mantenimiento → Lecturas → Control de lecturas de kilometraje',
            routePath: 'lecturas/control',
            routeLabel: 'Ir a control de lecturas de kilometraje',
            permission: 'equipos.ver',
            relatedKeys: ['medicion.qr_sin_millon'],
            actionPermission: 'lecturas.cargar',
        );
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
            routePath: 'lecturas/control',
            routeLabel: 'Ir a control de lecturas de kilometraje',
            permission: 'equipos.ver',
            relatedKeys: [],
            actionPermission: 'lecturas.cargar',
        );
    }
}
