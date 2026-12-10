<!DOCTYPE html>
<html lang="{{ $langue }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>{{ $t[$type]['titre'] }} {{ $numero }} — {{ $entreprise }}</title>
<style>
    * { box-sizing: border-box; }
    body { margin: 0; padding: 24px 16px; background: #f3f4f6; color: #1f2937; font-family: Arial, Helvetica, sans-serif; font-size: 16px; line-height: 1.5; }
    .carte { max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 28px 24px; }
    .logo { max-height: 72px; max-width: 220px; margin-bottom: 12px; }
    .entreprise { font-size: 18px; font-weight: bold; margin: 0 0 20px; }
    h1 { font-size: 22px; margin: 0 0 16px; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 24px; }
    th, td { text-align: left; padding: 8px 0; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
    th { width: 40%; font-weight: normal; color: #6b7280; }
    .total td, .total th { font-weight: bold; color: #1f2937; border-bottom: none; }
    button { display: block; width: 100%; padding: 14px 16px; border: none; border-radius: 6px; background: #1d4ed8; color: #ffffff; font-size: 17px; font-weight: bold; cursor: pointer; }
    button:hover, button:focus { background: #1e40af; }
    .aide { margin: 10px 0 0; font-size: 14px; color: #6b7280; text-align: center; }
    .pied { max-width: 560px; margin: 16px auto 0; font-size: 13px; color: #6b7280; text-align: center; }
</style>
</head>
<body>
<main class="carte">
@if ($logo)
    <img class="logo" src="{{ $logo }}" alt="{{ $entreprise }}">
@endif
    <p class="entreprise">{{ $entreprise }}</p>
    <h1>{{ $t[$type]['titre'] }} n° {{ $numero }}</h1>
    <table>
@if ($objet !== '')
        <tr><th>{{ $t['page']['objet'] }}</th><td>{{ $objet }}</td></tr>
@endif
@if ($client !== '')
        <tr><th>{{ $t['page']['client'] }}</th><td>{{ $client }}</td></tr>
@endif
@if ($date !== '')
        <tr><th>{{ $t['page']['date'] }}</th><td>{{ $date }}</td></tr>
@endif
@if ($validite !== '')
        <tr><th>{{ $t['page']['valable'] }}</th><td>{{ $validite }}</td></tr>
@endif
        <tr class="total"><th>{{ $t['page']['total'] }}</th><td>{{ $montant }}</td></tr>
    </table>
    <form method="POST" action="{{ $action }}">
        @csrf
        <button type="submit">{{ $t[$type]['bouton_page'] }}</button>
    </form>
    <p class="aide">{{ $t['page']['aide'] }}</p>
</main>
<p class="pied">
    {{ str_replace(':entreprise', $entreprise, $t['transparence']) }}
@if ($entreprise_telephone || $entreprise_email)
    <br>{{ str_replace(':entreprise', $entreprise, $t['page']['contact']) }} :
    {{ implode(' · ', array_filter([$entreprise_telephone, $entreprise_email])) }}
@endif
</p>
</body>
</html>
