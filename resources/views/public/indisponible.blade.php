<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>{{ $t['titre'] }}</title>
<style>
    body { margin: 0; padding: 24px 16px; background: #f3f4f6; color: #1f2937; font-family: Arial, Helvetica, sans-serif; font-size: 16px; line-height: 1.5; }
    .carte { max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 28px 24px; }
    h1 { font-size: 22px; margin: 0 0 12px; }
    p { margin: 0 0 8px; }
</style>
</head>
<body>
<main class="carte">
    <h1>{{ $t['titre'] }}</h1>
    <p>{{ $t[$etat] ?? $t['indisponible'] }}</p>
@if ($entreprise)
    <p>{{ str_replace(':entreprise', $entreprise, $t['contact']) }}</p>
@endif
</main>
</body>
</html>
