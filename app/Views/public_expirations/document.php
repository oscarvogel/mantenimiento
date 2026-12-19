<?php
// Página pública del enlace de 72 h de vencimientos (sin sesión): el chofer
// sube la foto del comprobante, la IA propone los datos y él los revisa antes
// de enviar. Las clases se repiten a mano: Tailwind escanea esta carpeta.
$fieldClass = 'min-h-12 w-full [&:not(textarea)]:rounded-pill border border-transparent bg-surface-muted px-4 py-2 text-lg text-ink placeholder:text-ink-subtle focus:border-border-focus focus:outline-none focus:ring-2 focus:ring-primary/15 aria-[invalid=true]:border-danger';
$fileClass  = 'w-full rounded-2xl bg-surface-muted p-2 text-sm text-ink file:mr-3 file:rounded-pill file:border-0 file:bg-action file:px-4 file:py-2 file:text-sm file:font-semibold file:text-action-foreground';
$labelClass = 'mb-1.5 mt-6 block text-sm font-semibold text-ink';
$helpClass  = 'mt-1.5 text-sm leading-snug text-ink-muted';
$selectedExpirationId = old('vencimiento_id') !== null && old('vencimiento_id') !== ''
    ? (int) old('vencimiento_id')
    : (isset($items[0]) ? (int) $items[0]['expiration_id'] : 0);
?>
<?= view('partials/public_page_head', ['locale' => 'ES', 'title' => 'Foto del comprobante de vencimiento']) ?>
<style>
    .ai-status.error { background: rgb(var(--warning-subtle)); color: rgb(var(--warning-foreground)); }
</style>
<main class="mx-auto max-w-lg px-4 py-6">
    <section class="rounded-card bg-surface-raised p-5 shadow-card sm:p-6">
        <p class="text-xs font-bold uppercase tracking-wide text-primary">Vencimientos</p>
        <h1 class="mt-1 text-2xl font-bold text-ink-strong">Foto del comprobante</h1>
        <?php if (! empty($driverFirstName)): ?>
            <p class="mt-0.5 text-sm text-ink-muted">Hola, <?= esc($driverFirstName) ?>. Subí la foto del comprobante y revisá los datos antes de enviar.</p>
        <?php endif ?>

        <?php if (! empty($success)): ?><div class="mt-4 rounded-2xl bg-success-subtle px-4 py-3 text-sm font-medium text-success-strong" role="status"><?= esc($success) ?></div><?php endif ?>
        <?php if (! empty($error)): ?><div class="mt-4 rounded-2xl bg-danger-subtle px-4 py-3 text-sm font-medium text-danger-strong" role="alert"><?= esc($error) ?></div><?php endif ?>

        <?php if (! empty($submitted)): ?>
            <div class="pt-6 text-center" role="status">
                <h2 class="text-xl font-bold text-success-strong">Propuesta enviada</h2>
                <p class="mt-2 text-sm leading-relaxed text-ink-muted">Recibimos la foto y la nueva fecha propuesta. El responsable de mantenimiento la va a revisar; si está todo bien, la aplica. Ya podés cerrar esta ventana.</p>
            </div>
        <?php elseif ($items === []): ?>
            <p class="mt-4 rounded-2xl bg-surface-muted px-4 py-3 text-sm leading-relaxed text-ink">No tenés vencimientos para regularizar desde este enlace. Si creés que es un error, avisale al responsable de mantenimiento.</p>
        <?php else: ?>
        <form method="post" id="expiration-doc-form" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" id="evidence_ref" name="evidence_ref" value="<?= esc(old('evidence_ref')) ?>">

            <fieldset>
                <legend class="<?= $labelClass ?>">Vencimiento a regularizar</legend>
                <div class="space-y-2">
                    <?php foreach ($items as $item): ?>
                        <?php
                        $itemDays = (int) $item['days'];
                        $itemStatus = $itemDays < 0
                            ? 'venció hace ' . abs($itemDays) . ' día' . (abs($itemDays) === 1 ? '' : 's')
                            : ($itemDays === 0 ? 'vence hoy' : 'faltan ' . $itemDays . ' día' . ($itemDays === 1 ? '' : 's'));
                        ?>
                        <label class="flex items-start gap-3 rounded-2xl bg-surface-muted px-4 py-3 text-sm text-ink">
                            <input type="radio" name="vencimiento_id" value="<?= esc($item['expiration_id'], 'attr') ?>" class="mt-1 size-5 shrink-0" <?= (int) $item['expiration_id'] === $selectedExpirationId ? 'checked' : '' ?>>
                            <span>
                                <strong class="block"><?= esc($item['equipment']) ?></strong>
                                <?= esc($item['type']) ?> — vence <?= esc($item['expires_at']->format('d/m/Y')) ?> (<?= esc($itemStatus) ?>)
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>

            <label for="comprobante" class="<?= $labelClass ?>">Foto del comprobante (obligatoria)</label>
            <input id="comprobante" name="comprobante" type="file" accept="image/jpeg,image/png,application/pdf" required class="<?= $fileClass ?>">
            <p class="<?= $helpClass ?>">Sacá una foto nítida del comprobante (VTV/RTO, póliza, CRVL, etc.), o un PDF. Máximo 8 MB. La foto queda guardada para que la revise el responsable.</p>
            <div id="evidence-ready" class="mt-3 rounded-2xl bg-success-subtle px-4 py-3 text-sm font-semibold text-success-strong" hidden>Foto guardada ✓</div>
            <img id="evidence-preview" class="mt-3 max-h-56 w-full rounded-2xl bg-surface-muted object-contain" hidden alt="Vista previa de la foto del comprobante">
            <div id="ai-status" class="ai-status mt-3 rounded-2xl bg-info-subtle px-4 py-3 text-sm leading-snug text-info-strong" hidden role="status" aria-live="polite"></div>
            <ul id="ai-warnings" class="mt-3 space-y-2 rounded-2xl bg-warning-subtle px-4 py-3 text-sm leading-snug text-warning-foreground" hidden></ul>
            <p id="conditional-info" class="mt-3 rounded-2xl bg-warning-subtle px-4 py-3 text-sm leading-snug text-warning-foreground" hidden></p>
            <p id="ai-detected" class="mt-3 text-sm leading-snug text-ink-muted" hidden></p>

            <button type="button" id="analyze-btn" class="ui-interactive mt-4 inline-flex min-h-12 w-full items-center justify-center rounded-pill bg-secondary-900 px-5 py-3 text-base font-semibold text-white hover:bg-secondary-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-secondary-800 focus-visible:ring-offset-2 disabled:cursor-wait disabled:opacity-60">Leer la foto con IA</button>

            <label for="fecha_emision" class="<?= $labelClass ?>">Fecha de emisión del comprobante</label>
            <input id="fecha_emision" name="fecha_emision" type="text" inputmode="numeric" placeholder="DD/MM/AAAA" pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" value="<?= esc(old('fecha_emision')) ?>" class="<?= $fieldClass ?> tabular-nums">

            <label for="fecha_vencimiento" class="<?= $labelClass ?>">Nuevo vencimiento</label>
            <input id="fecha_vencimiento" name="fecha_vencimiento" type="text" inputmode="numeric" placeholder="DD/MM/AAAA" pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" required value="<?= esc(old('fecha_vencimiento')) ?>" class="<?= $fieldClass ?> tabular-nums">
            <p class="<?= $helpClass ?>">Día/mes/año (DD/MM/AAAA). Debe ser posterior al vencimiento actual. Si el comprobante muestra más de una fecha, elegí la que corresponde.</p>

            <label for="numero_documento" class="<?= $labelClass ?>">Número del comprobante (si tiene)</label>
            <input id="numero_documento" name="numero_documento" maxlength="100" value="<?= esc(old('numero_documento')) ?>" class="<?= $fieldClass ?>">

            <label for="observaciones" class="<?= $labelClass ?>">Observación (opcional)</label>
            <textarea id="observaciones" name="observaciones" rows="3" maxlength="2000" class="<?= $fieldClass ?> rounded-2xl py-3 text-base"><?= esc(old('observaciones')) ?></textarea>

            <button type="submit" id="submit-btn" class="ui-interactive mt-7 inline-flex min-h-12 w-full items-center justify-center rounded-pill bg-action px-5 py-3 text-base font-semibold text-action-foreground hover:bg-action/90 active:bg-action/80 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-border-focus focus-visible:ring-offset-2 disabled:cursor-wait disabled:opacity-60" data-saving-label="Enviando...">Enviar propuesta</button>
            <p class="<?= $helpClass ?>">Al enviar, la propuesta queda pendiente de revisión del responsable de mantenimiento. No se carga nada en el sistema sin su aprobación.</p>
        </form>
        <?php endif; ?>
    </section>
</main>
<script>
(function () {
    var form = document.getElementById('expiration-doc-form');
    if (!form) { return; }
    var fileInput = document.getElementById('comprobante');
    var evidenceRefInput = document.getElementById('evidence_ref');
    var evidenceReady = document.getElementById('evidence-ready');
    var preview = document.getElementById('evidence-preview');
    var statusBox = document.getElementById('ai-status');
    var warningsBox = document.getElementById('ai-warnings');
    var conditionalInfo = document.getElementById('conditional-info');
    var detectedInfo = document.getElementById('ai-detected');
    var analyzeBtn = document.getElementById('analyze-btn');
    var analyzeUrl = <?= json_encode(base_url('mantenimiento/publico/vencimientos/' . $token . '/analizar')) ?>;

    function showStatus(text, isError) {
        statusBox.textContent = text;
        statusBox.hidden = false;
        statusBox.classList.toggle('error', Boolean(isError));
    }

    function csrfInput() {
        return form.querySelector('input[type="hidden"]:not([name="evidence_ref"]):not([name="vencimiento_id"])');
    }

    function rotateCsrf(payload) {
        var input = csrfInput();
        if (input && payload.csrfToken && payload.csrfHash) {
            input.value = payload.csrfHash;
        }
    }

    if (evidenceRefInput.value !== '') {
        evidenceReady.hidden = false;
        fileInput.required = false;
    }

    fileInput.addEventListener('change', function () {
        evidenceRefInput.value = '';
        evidenceReady.hidden = true;
        fileInput.required = true;
        var file = fileInput.files && fileInput.files[0];
        if (file && file.type.indexOf('image/') === 0) {
            preview.src = URL.createObjectURL(file);
            preview.hidden = false;
        } else {
            preview.hidden = true;
        }
    });

    analyzeBtn.addEventListener('click', function () {
        var file = fileInput.files && fileInput.files[0];
        if (!file && evidenceRefInput.value === '') {
            showStatus('Primero elegí la foto del comprobante.', true);
            return;
        }
        if (!file && evidenceRefInput.value !== '') {
            showStatus('La foto ya quedó guardada. Podés revisar los datos y enviar la propuesta.');
            return;
        }

        var data = new FormData();
        data.append('comprobante', file);
        var selected = form.querySelector('input[name="vencimiento_id"]:checked');
        if (selected) { data.append('vencimiento_id', selected.value); }
        var csrf = csrfInput();
        if (csrf) { data.append(csrf.name, csrf.value); }

        analyzeBtn.disabled = true;
        var originalLabel = analyzeBtn.textContent;
        analyzeBtn.textContent = 'Leyendo la foto...';
        showStatus('Leyendo la foto...');

        fetch(analyzeUrl, {
            method: 'POST',
            body: data,
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        }).then(function (response) {
            return response.json();
        }).then(function (payload) {
            rotateCsrf(payload);
            if (!payload.ok) {
                showStatus(payload.error || 'No pudimos procesar la foto. Probá de nuevo.', true);
                return;
            }

            if (payload.issuedDate) { document.getElementById('fecha_emision').value = payload.issuedDate; }
            if (payload.expiresDate) { document.getElementById('fecha_vencimiento').value = payload.expiresDate; }
            if (payload.documentNumber) { document.getElementById('numero_documento').value = payload.documentNumber; }

            if (payload.selectedExpirationId) {
                var radio = form.querySelector('input[name="vencimiento_id"][value="' + payload.selectedExpirationId + '"]');
                if (radio) { radio.checked = true; }
            }

            warningsBox.innerHTML = '';
            (payload.warnings || []).forEach(function (warning) {
                var li = document.createElement('li');
                li.textContent = '⚠️ ' + warning;
                warningsBox.appendChild(li);
            });
            warningsBox.hidden = (payload.warnings || []).length === 0;

            if (payload.conditionalDeadline) {
                conditionalInfo.textContent = 'El comprobante muestra también este plazo al pie: ' + payload.conditionalDeadline
                    + '. Si corresponde ese plazo, escribilo como nuevo vencimiento.';
                conditionalInfo.hidden = false;
            } else {
                conditionalInfo.hidden = true;
            }

            var detected = [];
            if (payload.plate) { detected.push('Patente: ' + payload.plate); }
            if (payload.documentTypeText) { detected.push('Documento: ' + payload.documentTypeText); }
            if (payload.issuer) { detected.push('Ente: ' + payload.issuer); }
            if (payload.result) { detected.push('Resultado: ' + payload.result); }
            detectedInfo.textContent = detected.join(' · ');
            detectedInfo.hidden = detected.length === 0;

            if (payload.evidenceRef) {
                evidenceRefInput.value = payload.evidenceRef;
                evidenceReady.hidden = false;
                fileInput.required = false;
                fileInput.value = '';
                preview.hidden = true;
            }

            if (payload.aiAvailable) {
                showStatus('Listo: revisá los datos leídos y corregilos si hace falta antes de enviar.');
            } else {
                showStatus(payload.analysisError || 'No pudimos leer la foto automáticamente. Completá los datos a mano.', true);
            }
        }).catch(function () {
            showStatus('No pudimos leer la foto. Podés completar los datos a mano y enviar igual.', true);
        }).finally(function () {
            analyzeBtn.disabled = false;
            analyzeBtn.textContent = originalLabel;
        });
    });

    form.addEventListener('submit', function (event) {
        var hasFile = fileInput.files && fileInput.files.length > 0;
        if (!hasFile && evidenceRefInput.value === '') {
            event.preventDefault();
            showStatus('La foto del comprobante es obligatoria. Elegila antes de enviar.', true);
            fileInput.focus();
            return;
        }
        var button = document.getElementById('submit-btn');
        button.disabled = true;
        button.textContent = button.getAttribute('data-saving-label') || 'Enviando...';
    });
})();
</script>
</body>
</html>
