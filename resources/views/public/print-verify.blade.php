<!DOCTYPE html>
{{-- Verificación pública de un impreso. Sin PHI: ver PrintVerificationController. --}}
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Verificación de documento @if($org->name)· {{ $org->name }}@endif</title>
    <style>
        body { margin:0; font-family:'Segoe UI',system-ui,-apple-system,Arial,sans-serif; background:#eef2f5; color:#1b3556; }
        .card { max-width:460px; margin:48px auto; background:#fff; border-radius:12px; box-shadow:0 6px 24px rgba(20,42,74,.12); overflow:hidden; }
        .head { background:#142a4a; color:#fff; padding:18px 22px; font-weight:700; }
        .body { padding:20px 22px; font-size:14px; line-height:1.6; }
        .ok { color:#138473; font-weight:700; font-size:16px; }
        .bad { color:#b42318; font-weight:700; font-size:16px; }
        dl { display:grid; grid-template-columns:auto 1fr; gap:6px 14px; margin:16px 0 0; }
        dt { color:#5b6472; font-size:12px; text-transform:uppercase; letter-spacing:.4px; }
        dd { margin:0; font-weight:600; word-break:break-all; }
        .note { margin-top:18px; font-size:12px; color:#5b6472; }
    </style>
</head>
<body>
<div class="card">
    <div class="head">{{ $org->name ?: 'Verificación de documento' }}</div>
    <div class="body">
        @if ($doc)
            <div class="ok">Documento emitido por el sistema</div>
            <dl>
                <dt>Folio</dt><dd>{{ $doc->displayCode() }}</dd>
                <dt>Documento</dt><dd>{{ $doc->document_type }}</dd>
                <dt>Emitido</dt><dd>{{ $doc->issued_at->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</dd>
                <dt>Huella</dt><dd>{{ substr($doc->content_hash, 0, 16) }}</dd>
            </dl>
            <p class="note">Esta página confirma que el folio existe y cuándo se emitió. Por privacidad no muestra
                datos del paciente; para cotejar el contenido, solicite el documento al establecimiento.</p>
        @else
            <div class="bad">Folio no encontrado</div>
            <p class="note">El código no corresponde a ningún documento emitido por este establecimiento.
                Revise que lo haya tecleado completo o comuníquese con el establecimiento.</p>
        @endif
    </div>
</div>
</body>
</html>
