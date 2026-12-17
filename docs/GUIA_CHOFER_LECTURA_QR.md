# Guía del chofer: lectura de kilometraje por QR

1. **Escaneá el QR** del equipo con el teléfono. Se abre la pantalla de lectura sin necesidad de iniciar sesión.
2. **Sacá una foto nítida del tablero** donde se vea el odómetro total (no el viaje parcial o Trip). La foto queda guardada como evidencia.
3. **Revisá los kilómetros propuestos**:
   - Si el sistema leyó un valor, el campo *Kilómetros actuales* se completa solo. Revisalo contra el tablero y corregilo si no coincide.
   - Si el equipo tiene menos de 1.000.000 km, escribí el número tal como aparece en el tablero (por ejemplo `494497`).
   - Si la foto muestra el tablero pero la IA no encuentra el odómetro, el sistema no bloquea la lectura: avisa «No pudimos encontrar el kilometraje en la foto. Escribilo a mano: la foto queda guardada para que la revisen.» Escribí el kilometraje vos y enviá la lectura; la foto queda guardada para que mantenimiento la revise en Control de lecturas.
4. **Confirmá un salto grande**: si el valor supera en más de 5.000 km al último kilometraje registrado, el sistema pide que marques la casilla de confirmación. Revisá el número antes de confirmar.
5. **Tablero de 6 dígitos**: algunos tableros (tacógrafo) muestran solo seis dígitos enteros. Un camión con `1.018.188,9` km muestra `018188.9`. Si escribís `18188`, el sistema no lo guarda y te propone el valor completo:

   > El tablero muestra solo 6 dígitos. El equipo ya pasó el millón: ¿son 1.018.188 km? Revisá el valor y volvé a enviar.

   El formulario vuelve con `1018188` ya cargado. Revisá que coincida con el tablero y volvé a enviar. La lectura de 6 dígitos nunca se guarda sola; siempre tenés que confirmar el valor completo.

6. **Registrá la lectura**. Cuando termines, la pantalla muestra el comprobante y el kilometraje registrado.
