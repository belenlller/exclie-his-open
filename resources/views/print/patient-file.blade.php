<!DOCTYPE html>
{{--
    «IMPRIMIR FICHA» (21-oct-2026): los impresos que la clínica eligió en Configuración, uno tras
    otro, en una sola impresión. Esta página NO pinta PHI: pide cada impreso a su ruta de siempre
    (`proc.print.*`) con la sesión del usuario, así que cada uno conserva su guardia de pestaña,
    su asiento en audit_log y su folio de verificación. Lo que el usuario no puede ver no sale, y
    la barra lo dice.

    Cada impreso es una tabla con thead/tfoot (print/layout): Chrome repite SU membrete y SU pie
    en cada hoja, así que al juntarlos cada documento sigue saliendo con los suyos. El estilo base
    del membrete es el mismo para todos y entra una vez; el propio de cada formato (`extra_styles`)
    entra acotado a su documento con `@scope`, para que dos formatos no se pisen las clases.
--}}
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ficha del procedimiento #{{ $study->id }}</title>
    <style>
        .pf-toolbar {
            position:sticky; top:0; z-index:60; display:flex; flex-wrap:wrap; gap:10px; align-items:center;
            justify-content:space-between; padding:12px 18px; background:#fff; border-bottom:1px solid #d7deea;
            font-family:'Figtree','Segoe UI',system-ui,-apple-system,Arial,sans-serif; font-size:13px; color:#1b3556;
        }
        .pf-toolbar .pf-actions { display:flex; gap:10px; }
        .pf-toolbar button { font:inherit; font-weight:600; border-radius:9px; padding:9px 16px; cursor:pointer; border:1px solid #d7deea; background:#fff; color:#1b3556; }
        .pf-toolbar button.pf-primary { background:#138473; color:#fff; border-color:#138473; }
        .pf-toolbar button:disabled { opacity:.5; cursor:default; }
        .pf-skipped { flex-basis:100%; font-size:12px; color:#8a5a00; }
        .pf-empty { max-width:640px; margin:60px auto; padding:24px; background:#fff; border:1px solid #d7deea; border-radius:12px;
            font-family:'Figtree','Segoe UI',system-ui,-apple-system,Arial,sans-serif; color:#1b3556; line-height:1.55; }
        body { margin:0; background:#e9edf2; }
        .pf-doc + .pf-doc { break-before:page; }
        @media print {
            .pf-toolbar { display:none !important; }
            body { background:#fff; }
        }
    </style>
</head>
<body>
    <div class="pf-toolbar">
        <div>
            <strong>Ficha del procedimiento #{{ $study->id }}</strong>
            <span id="pf-status">· {{ count($documents) }} impreso(s)</span>
        </div>
        <div class="pf-actions">
            <button type="button" data-print-action="close">Cerrar</button>
            <button type="button" id="pf-print" class="pf-primary" disabled data-print-action="print">Imprimir</button>
        </div>
        <div id="pf-skipped" class="pf-skipped" hidden></div>
    </div>

    @if (empty($documents))
        <div class="pf-empty">
            <strong>La ficha todavía no está definida.</strong><br>
            La clínica debe elegir qué impresos la forman en <em>Configuración › Empresa › Ficha del paciente</em>.
        </div>
    @endif

    <div id="pf-docs"></div>

    @include('print.partials.csp-actions')
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    (async () => {
        const documents = @json($documents);
        const autoPrint = @json((bool) request('print'));
        if (!documents.length) return;

        const host = document.getElementById('pf-docs');
        const status = document.getElementById('pf-status');
        const skipped = [];
        const scopeSupported = typeof CSSScopeRule !== 'undefined';
        let baseStyleAdded = false;
        let included = 0;

        for (const [i, d] of documents.entries()) {
            status.textContent = `· preparando ${i + 1} de ${documents.length}: ${d.label}`;
            let res;
            try {
                res = await fetch(d.url, { credentials: 'same-origin', headers: { Accept: 'text/html' } });
            } catch (e) {
                skipped.push(`${d.label} (sin conexión)`);
                continue;
            }
            if (!res.ok) {
                // 403/404: el perfil no ve esa pestaña o el formato no aplica (p. ej. sin
                // documento legal configurado). Se omite y se avisa; no se inventa la hoja.
                skipped.push(`${d.label} (${res.status === 404 || res.status === 403 ? 'sin acceso o no disponible' : 'error ' + res.status})`);
                continue;
            }

            const parsed = new DOMParser().parseFromString(await res.text(), 'text/html');
            const sheet = parsed.querySelector('.sheet');
            if (!sheet) {
                skipped.push(`${d.label} (no es un impreso)`);
                continue;
            }

            const styles = [...parsed.head.querySelectorAll('style')];
            if (!baseStyleAdded && styles[0]) {
                document.head.appendChild(document.importNode(styles[0], true));
                baseStyleAdded = true;
            }
            const scopeClass = `pf-doc-${i}`;
            for (const st of styles.slice(1)) {
                const el = document.createElement('style');
                el.textContent = scopeSupported ? `@scope (.${scopeClass}) {\n${st.textContent}\n}` : st.textContent;
                document.head.appendChild(el);
            }

            const wrap = document.createElement('div');
            wrap.className = `pf-doc ${scopeClass}`;
            wrap.dataset.slug = d.slug;
            wrap.appendChild(document.importNode(sheet, true));
            host.appendChild(wrap);
            included++;
        }

        // Logos y QR: imprimir antes de que carguen deja huecos en el membrete.
        await Promise.all([...host.querySelectorAll('img')].map((img) =>
            img.complete ? null : new Promise((ok) => { img.onload = img.onerror = ok; })));

        status.textContent = `· ${included} de ${documents.length} impreso(s)`;
        if (skipped.length) {
            const box = document.getElementById('pf-skipped');
            box.hidden = false;
            box.textContent = 'No se incluyeron: ' + skipped.join(' · ');
        }
        const btn = document.getElementById('pf-print');
        btn.disabled = included === 0;
        if (autoPrint && included > 0) setTimeout(() => window.print(), 350);
    })();
    </script>
</body>
</html>
