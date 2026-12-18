# Resolución de referencias del Centro de Operaciones

El Centro consulta `ResolveEntity::availableTypes` para ofrecer los tipos según los permisos del actor. El endpoint valida la habilitación de IA de la empresa y el caso de uso exige `chatbot.usar`, una empresa concreta y el permiso indicado en la tabla. El puerto `EntityLookup` se limita a proyecciones de lectura. La búsqueda no ejecuta acciones ni concede permiso sobre los resultados.

| Tipo | Permiso | Alcance | Referencia adicional al ID |
| --- | --- | --- | --- |
| equipo | equipos.ver | Empresa y sucursal | Código, patente o chasis |
| chofer | empleados.ver | Padrón de empleados de la empresa | Nombre y apellido |
| cliente | viajes.maestros.ver | Padrón de clientes de la empresa | Nombre o identificación fiscal |
| viaje | viajes.ver | Empresa y sucursal | Número de viaje operativo |
| ot | ordenes.ver | Empresa y sucursal | Número de orden |
| lectura | lecturas.ver | Empresa y sucursal actual del equipo | Fecha y hora |
| plan | planes.ver | Empresa y sucursal actual del equipo | Código o patente del equipo para sugerir planes |
| neumatico | neumaticos.ver | Empresa y sucursal | Número de neumático |
| comprobante | facturacion.ver | Empresa | Número, diferenciando tipo y punto de venta al mostrar |

Usar `#123` para consultar un ID o de 2 a 80 caracteres para buscar una referencia sin comodines SQL. El resultado incluye hasta ocho opciones con ID y etiqueta. Si `has_more` es verdadero, conviene pedir una referencia más precisa. La etiqueta del cliente omite la identificación fiscal y la del equipo omite el chasis.

- `none` pide revisar la referencia sin revelar la existencia de registros fuera de alcance.
- `ambiguous` pide aclaración incluso ante una sola coincidencia parcial, un registro inactivo del padrón o una sugerencia de plan por equipo.
- `unique` identifica una coincidencia exacta visible. Cada operación posterior debe volver a comprobar permisos, estado y pertenencia del recurso.

Las pruebas `tests/unit/Application/Chatbot/ResolveEntityTest.php` y `tests/integration/Chatbot/ResolveEntityTest.php` cubren autorización, límites, datos ambiguos y aislamiento de los nueve tipos. Queda pendiente la paridad de colación con MariaDB en staging.
