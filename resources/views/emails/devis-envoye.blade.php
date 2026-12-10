<!DOCTYPE html>
<html lang="{{ $langue }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $t[$type]['titre'] }} {{ $numero }}</title>
</head>
<body style="margin:0;padding:24px 16px;background:#f3f4f6;color:#1f2937;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;">
<div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:8px;padding:28px 24px;">
    <p style="margin:0 0 16px;">{{ $t['bonjour'] }}</p>
    <p style="margin:0 0 12px;">{{ str_replace([':entreprise', ':numero'], [$entreprise, $numero], $t[$type]['intro']) }}</p>
@if ($objet !== '')
    <p style="margin:0 0 4px;">{{ str_replace(':objet', $objet, $t['objet']) }}</p>
@endif
    <p style="margin:0 0 20px;">{{ str_replace(':montant', $montant, $t['montant']) }}</p>
    <p style="margin:0 0 20px;text-align:center;">
        <a href="{{ $lien }}" style="display:inline-block;padding:14px 22px;border-radius:6px;background:#1d4ed8;color:#ffffff;font-weight:bold;text-decoration:none;">{{ $t[$type]['bouton_email'] }}</a>
    </p>
@if ($fin_lien)
    <p style="margin:0 0 12px;">{{ str_replace(':date', $fin_lien, $t['validite_lien']) }}</p>
@endif
    <p style="margin:0 0 4px;font-size:14px;color:#6b7280;">{{ $t['lien_texte'] }}</p>
    <p style="margin:0 0 20px;font-size:14px;word-break:break-all;"><a href="{{ $lien }}" style="color:#1d4ed8;">{{ $lien }}</a></p>
    <p style="margin:0 0 16px;">{{ $t['repondre'] }}</p>
    <p style="margin:0;">{{ $t['cordialement'] }}<br>{{ $entreprise }}</p>
</div>
<p style="max-width:560px;margin:16px auto 0;font-size:13px;color:#6b7280;text-align:center;">{{ str_replace(':entreprise', $entreprise, $t['transparence']) }}</p>
</body>
</html>
