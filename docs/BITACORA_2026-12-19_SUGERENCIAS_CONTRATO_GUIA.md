# Bitácora — La derivación de guías leía el contrato equivocado

**Fecha:** 19/12/2026
**Pedido:** Oscar probó en producción #688 («¿cómo registro un neumático?») y los botones de abajo no cambiaron.
**PR:** [#689](https://github.com/oscarvogel/mantenimiento/pull/689) (merge `62555333`, fix `93715836`)
**Alcance:** solo `FollowUpSuggestions.php` + su test. Sin frontend, sin migraciones.

## Causa raíz

`GetUsageGuide::execute()` devuelve la guía **anidada**: `['status' => 'found', 'guide' => ['key' => …, 'related_keys' => […]]]`. La derivación de #688 buscaba `key`/`related_keys` en el nivel superior del resultado, así que nunca encontraba relacionadas en producción. Los tests de #688 alimentaban una forma plana inventada: pasaban, pero no representaban el contrato real.

## Cambio

`guideChips()` ahora lee `$result['guide']` (con fallback a la forma plana) y los tests usan la forma real que devuelve `GetUsageGuide`. Verificación focalizada: `FollowUpSuggestionsTest` + `ProcessMessageHandlerTest` en verde (22 tests); CI del PR en verde.

## Despliegue y verificación

- **Staging** (`fasa_189_ts` / Coolify, PAT temporal revocado): `main@62555333`, contenedor `bdqictyu4q5xkfuh6aoh7sr8-20261220T015900` healthy; la lectura anidada (`result['guide']`) está en el `FollowUpSuggestions.php` del contenedor; `/login` 200, `/.env` 403.
- **Producción:** solo `FollowUpSuggestions.php` por el quirúrgico (respaldo `.deploy/assets-20261219-231001-62555333/`), subido y verificado; re-verificación por FTPS: el archivo remoto es byte a byte el de `main` (5388 bytes, con `guideChips`); `/login` 200.
- **Pendiente:** confirmación visual autenticada — tras «¿cómo registro un neumático?» debe aparecer «¿Cómo colocar, extraer un neumático y enviarlo a gomería?» (Ctrl+F5; la conversación de la captura es anterior al fix, hay que preguntar de nuevo).

## Lección

Al derivar de resultados de herramientas, el test debe usar la forma exacta que devuelve el caso de uso real (en este caso, anidada bajo `guide`), no una simplificación propia.
