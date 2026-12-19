# Bitácora — Validación del Centro de Operaciones IA con proveedor real en staging

**Fecha:** 19/12/2026
**Entorno:** `fasa_189` / Docker / Coolify, stack `mantenimiento-staging` (`bdqictyu4q5xkfuh6aoh7sr8`), imagen `b475ddac`
**Producción:** sin cambios (el Centro sigue apagado por defecto)

## Configuración aplicada (solo staging)

Vía API de Coolify (PAT temporal dentro del contenedor `coolify`, revocado al
terminar) se agregaron env vars de runtime y se redisplegó:

- `ai.workspaceEnabled=true`
- `ai.currency=USD`
- `ai.costPerMillion=0.30` — **tarifa de prueba** para validar el cálculo de
  costo estimado; reemplazar por la tarifa real de MiniMax antes de usar los
  valores con fines económicos (el sistema no factura automáticamente).

El proveedor ya estaba configurado globalmente en staging (`ai.enabled=true`,
`ai.provider=minimax`, `ai.model=MiniMax-M3`, API key presente; sin override
por empresa).

## Evidencia HTTP (usuario demo, empresa 7)

| Chequeo | Resultado |
|---|---|
| `GET /mantenimiento/chatbot` (página) | **200**, título «Centro de Operaciones IA» |
| `GET espacio` | **200** (conversaciones + borradores del usuario) |
| `GET consumo` | **200**: `provider=minimax`, `model=MiniMax-M3`, `own_key=false`, `currency=USD` |
| `POST borradores` (crear) | **200**, fila en `chatbot_borradores` |
| `POST borradores` (editar a `pendiente`, revisión optimista) | **200**, revisión 2 en DB |
| `POST resolver` equipo `QA598` | **200** `ambiguous` con 3 candidatos de la empresa demo |
| `POST mensajes` «¿Cuántos equipos hay en total?» (proveedor real) | **200** en 11,5 s, respuesta con datos («9 equipos activos… Base Operativa Central») |
| Medición del turno | `chatbot_consumo`: status `ok`, **tokens 19611**, calls 3, 11367 ms, prompt 72148 bytes, **costo USD 0,0058833 = 19611/1e6 × 0,30** ✓ |
| `POST confirmar` id inexistente | **404** (sigue bloqueado) |
| Log del día | sin errores nuevos |

## Evidencia visual (browser in-app, usuario demo)

- Página del Centro: secciones Conversaciones / Borradores / Pendientes /
  Consumo y proveedor; la conversación de la prueba HTTP aparece en el listado.
- Solapa **Consumo y proveedor**: muestra «minimax · MiniMax-M3» y la conexión
  de plataforma.
- Solapa **Pendientes**: muestra el borrador creado/editado por HTTP
  («Texto actualizado del borrador», Retomar/Archivar).
- Sin overflow horizontal a 785 px de ancho. El browser no permite emular
  viewport mobile: la verificación a 390 px queda pendiente de dispositivo
  real (los tests de frontend del Centro pasan en CI).
- Capturas locales (no versionadas): `dist/centro-ia-validacion/`.

Nota: la consola muestra un error de MIME de script en `/login` e `/inicio`
(previo a esta validación, ajeno al Centro; la app funciona).

## Límites de esta validación

- Una sola consulta con proveedor real, por la conexión global (sin clave
  propia por empresa): el camino `ai.company.{id}.*` no se ejercitó.
- Sin casos de error del proveedor (timeout/red): `status=error` y costo
  «Sin calcular» quedan cubiertos por tests, no por esta corrida.
- La tarifa configurada es de prueba; tokens y llamadas sí son reales.
