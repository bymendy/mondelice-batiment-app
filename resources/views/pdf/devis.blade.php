{{--
    Devis imprimé pour le client (lot P2). Modèle standard unique.
    Cette page n'affiche que ce que App\Services\Pdf\DocumentDevis lui donne :
    elle ne calcule rien et ne contient aucun texte en dur.
--}}
<!DOCTYPE html>
<html lang="{{ $langue }}">
<head>
<meta charset="utf-8">
<title>{{ $titre }} {{ $numero }}</title>
<style>
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; }
    body { font-family: "Liberation Sans", Arial, Helvetica, sans-serif; font-size: 9.5pt; line-height: 1.35; color: #1c2430; }
    .filigrane { position: fixed; top: 38%; left: 0; width: 100%; text-align: center; font-size: 96pt; font-weight: bold; letter-spacing: 6pt; color: rgba(190, 40, 40, 0.10); transform: rotate(-28deg); z-index: -1; }
    .entete { width: 100%; border-collapse: collapse; margin-bottom: 14pt; }
    .entete td { vertical-align: top; padding: 0; }
    .logo { max-width: 190pt; max-height: 70pt; margin-bottom: 6pt; display: block; }
    .entreprise-nom { font-size: 13pt; font-weight: bold; color: #1f3a5f; }
    .discret { color: #5a6573; }
    .titre { text-align: right; }
    .titre h1 { margin: 0; font-size: 22pt; letter-spacing: 1pt; text-transform: uppercase; color: #1f3a5f; }
    .titre .sous-titre { font-size: 10.5pt; color: #5a6573; margin-bottom: 6pt; }
    .reperes { margin-left: auto; border-collapse: collapse; }
    .reperes td { padding: 1pt 0 1pt 10pt; text-align: right; }
    .reperes td.nom { color: #5a6573; }
    .reperes td.valeur { font-weight: bold; }
    .parties { width: 100%; border-collapse: separate; border-spacing: 0; margin-bottom: 12pt; }
    .parties td { width: 50%; vertical-align: top; padding: 8pt 10pt; border: 0.6pt solid #c9d1dc; }
    .parties td + td { border-left: 0; }
    .etiquette { font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.6pt; color: #5a6573; margin-bottom: 3pt; }
    .partie-nom { font-weight: bold; font-size: 10.5pt; }
    .objet { margin-bottom: 10pt; }
    .objet strong { color: #1f3a5f; }
    .commentaire { margin-bottom: 10pt; white-space: pre-line; }
    .engagements { margin: 0 0 12pt 0; padding: 7pt 10pt; background: #eef2f7; border-left: 2.5pt solid #1f3a5f; break-inside: avoid; page-break-inside: avoid; }
    .engagements.fin { margin-top: 12pt; margin-bottom: 0; }
    .engagements p { margin: 0; white-space: pre-line; }
    .labels { margin-top: 7pt; border-collapse: collapse; }
    .labels td { padding: 0 10pt 0 0; vertical-align: middle; text-align: center; font-size: 7pt; color: #5a6573; }
    .labels img { display: block; max-height: 34pt; max-width: 70pt; margin: 0 auto 1pt auto; }
    .labels .label-nom { font-weight: bold; color: #1c2430; font-size: 7.5pt; }
    table.lignes { width: 100%; border-collapse: collapse; }
    table.lignes thead { display: table-header-group; }
    table.lignes th { background: #1f3a5f; color: #ffffff; font-size: 8pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.4pt; padding: 5pt 6pt; text-align: right; white-space: nowrap; }
    table.lignes th.designation { text-align: left; }
    table.lignes td { padding: 5pt 6pt; vertical-align: top; text-align: right; white-space: nowrap; border-bottom: 0.4pt solid #dde3ea; }
    table.lignes td.designation { text-align: left; white-space: normal; }
    table.lignes tr { break-inside: avoid; page-break-inside: avoid; }
    tr.lot td { background: #eef2f7; font-weight: bold; color: #1f3a5f; text-align: left; border-bottom: 0.6pt solid #c9d1dc; break-after: avoid; page-break-after: avoid; }
    tr.sous-total td { font-weight: bold; border-bottom: 0.6pt solid #c9d1dc; }
    tr.remise-lot td { font-style: italic; }
    .ligne-libelle { font-weight: bold; }
    .ligne-descriptif { white-space: pre-line; color: #3a4350; }
    .ligne-note { font-size: 8pt; color: #5a6573; }
    .vide { padding: 14pt 0; color: #5a6573; font-style: italic; }
    .bas { width: 100%; border-collapse: collapse; margin-top: 12pt; break-inside: avoid; page-break-inside: avoid; }
    .bas > tbody > tr > td { vertical-align: top; padding: 0; }
    table.totaux { width: 100%; border-collapse: collapse; }
    table.totaux td { padding: 3pt 6pt; text-align: right; white-space: nowrap; }
    table.totaux td.nom { text-align: left; white-space: normal; }
    table.totaux tr.ht td { border-top: 0.6pt solid #c9d1dc; font-weight: bold; }
    table.totaux tr.ttc td { background: #1f3a5f; color: #ffffff; font-weight: bold; font-size: 11pt; padding: 6pt; }
    table.totaux tr.acompte td { font-style: italic; }
    .mentions { margin-top: 12pt; }
    .mention { margin-bottom: 7pt; break-inside: avoid; page-break-inside: avoid; }
    .mention p { margin: 0; font-size: 8.5pt; color: #3a4350; white-space: pre-line; }
    /* Texte mis en forme (TexteEnrichi) : liste fermée de balises, palette de quatre couleurs. */
    .riche { white-space: pre-line; }
    .riche p { margin: 0 0 2pt 0; }
    .riche p:last-child { margin-bottom: 0; }
    .riche ul, .riche ol { margin: 1pt 0 2pt 0; padding-left: 13pt; }
    .riche li { margin: 0; }
    .riche strong { font-weight: bold; }
    .riche em { font-style: italic; }
    .riche u { text-decoration: underline; }
    .mention .riche { font-size: 8.5pt; color: #3a4350; }
    [data-couleur="marque"] { color: #1f3a5f; }
    [data-couleur="rouge"] { color: #b42318; }
    [data-couleur="vert"] { color: #1a7f37; }
    [data-couleur="gris"] { color: #6b7280; }
    .accord { margin-top: 12pt; border: 0.6pt solid #1f3a5f; padding: 8pt 10pt; break-inside: avoid; page-break-inside: avoid; }
    .accord-titre { font-weight: bold; color: #1f3a5f; font-size: 10.5pt; }
    .accord-consigne { font-size: 8.5pt; color: #3a4350; margin-bottom: 8pt; }
    .accord table { width: 100%; border-collapse: collapse; }
    .cgv { break-before: page; page-break-before: always; font-size: 8pt; line-height: 1.3; color: #1c2430; }
    .cgv h2 { margin: 0; font-size: 13pt; text-transform: uppercase; letter-spacing: 0.6pt; color: #1f3a5f; }
    .cgv .cgv-version { color: #5a6573; margin-bottom: 8pt; }
    .cgv h3 { margin: 7pt 0 2pt 0; font-size: 8.5pt; color: #1f3a5f; break-after: avoid; page-break-after: avoid; }
    .cgv p { margin: 0 0 3pt 0; white-space: pre-line; text-align: justify; }
    .accord td { width: 33.33%; vertical-align: top; height: 62pt; font-size: 8.5pt; color: #5a6573; }
</style>
</head>
<body>
@if ($brouillon)
<div class="filigrane">{{ $t['brouillon'] }}</div>
@endif

<table class="entete">
    <tr>
        <td style="width: 55%;">
            @if ($logo)
            <img class="logo" src="{{ $logo }}" alt="">
            @endif
            <div class="entreprise-nom">{{ $entreprise['nom'] }}</div>
            @foreach ($entreprise['lignes'] as $texte)
            <div class="discret">{{ $texte }}</div>
            @endforeach
            @if (count($labels) > 0)
            <table class="labels">
                <tr>
                    @foreach ($labels as $label)
                    <td>
                        @if ($label['visuel'])
                        <img src="{{ $label['visuel'] }}" alt="{{ $label['nom'] }}">
                        @else
                        <div class="label-nom">{{ $label['nom'] }}</div>
                        @endif
                        @if ($label['numero'])
                        <div>{{ str_replace(':numero', $label['numero'], $t['label_numero']) }}</div>
                        @endif
                    </td>
                    @endforeach
                </tr>
            </table>
            @endif
        </td>
        <td class="titre">
            <h1>{{ $titre }}</h1>
            @if ($sous_titre)
            <div class="sous-titre">{{ $sous_titre }}</div>
            @endif
            <table class="reperes">
                <tr><td class="nom">{{ $t['numero'] }}</td><td class="valeur">{{ $numero }}</td></tr>
                @if ($date !== '')
                <tr><td class="nom">{{ $t['date'] }}</td><td class="valeur">{{ $date }}</td></tr>
                @endif
                @if ($validite !== '')
                <tr><td class="nom">{{ $t['validite'] }}</td><td class="valeur">{{ $validite }}</td></tr>
                @endif
            </table>
        </td>
    </tr>
</table>

<table class="parties">
    <tr>
        <td>
            <div class="etiquette">{{ $t['client'] }}</div>
            <div class="partie-nom">{{ $client['nom'] }}</div>
            @foreach ($client['lignes'] as $texte)
            <div>{{ $texte }}</div>
            @endforeach
        </td>
        <td>
            <div class="etiquette">{{ $t['chantier'] }}</div>
            @if ($chantier !== null)
            @foreach ($chantier as $texte)
            <div>{{ $texte }}</div>
            @endforeach
            @endif
        </td>
    </tr>
</table>

@if ($objet !== '')
<div class="objet"><span class="discret">{{ $t['objet'] }} :</span> <strong>{{ $objet }}</strong></div>
@endif

@if ($commentaire !== '')
{{-- Les textes écrits avec {!! !!} sont nettoyés par TexteEnrichi::html() dans DocumentDevis. --}}
<div class="commentaire"><div class="riche">{!! $commentaire !!}</div></div>
@endif

@if ($engagements !== null && $engagements['position'] === 'debut')
<div class="engagements">
    <div class="etiquette">{{ $t['engagements'] }}</div>
    <div class="riche">{!! $engagements['texte'] !!}</div>
</div>
@endif

@if (count($groupes) === 0)
<div class="vide">{{ $t['aucune_ligne'] }}</div>
@else
<table class="lignes">
    <thead>
        <tr>
            <th class="designation">{{ $t['colonnes']['designation'] }}</th>
            <th>{{ $t['colonnes']['quantite'] }}</th>
            <th>{{ $t['colonnes']['unite'] }}</th>
            <th>{{ $t['colonnes']['prix_unitaire'] }}</th>
            @if ($avec_remise)
            <th>{{ $t['colonnes']['remise'] }}</th>
            @endif
            <th>{{ $t['colonnes']['tva'] }}</th>
            <th>{{ $t['colonnes']['total'] }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($groupes as $groupe)
        @if ($groupe['libelle'] !== null)
        <tr class="lot"><td colspan="{{ $avec_remise ? 7 : 6 }}">{{ $groupe['libelle'] }}</td></tr>
        @endif
        @foreach ($groupe['lignes'] as $ligne)
        <tr>
            <td class="designation">
                <div class="ligne-libelle">{{ $ligne['libelle'] }}</div>
                @if ($ligne['descriptif'] !== '')
                <div class="ligne-descriptif"><div class="riche">{!! $ligne['descriptif'] !!}</div></div>
                @endif
                @if ($ligne['emplacement'])
                <div class="ligne-note">{{ $ligne['emplacement'] }}</div>
                @endif
                @if ($ligne['dtu'])
                <div class="ligne-note">{{ $ligne['dtu'] }}</div>
                @endif
            </td>
            <td>{{ $ligne['quantite'] }}</td>
            <td>{{ $ligne['unite'] }}</td>
            <td>{{ $ligne['prix_unitaire'] }}</td>
            @if ($avec_remise)
            <td>{{ $ligne['remise'] }}</td>
            @endif
            <td>{{ $ligne['tva'] }}</td>
            <td>{{ $ligne['total'] }}</td>
        </tr>
        @endforeach
        @foreach ($groupe['remises'] as $remise)
        <tr class="remise-lot">
            <td class="designation" colspan="{{ $avec_remise ? 6 : 5 }}">{{ $remise['libelle'] }}</td>
            <td>{{ $remise['montant'] }}</td>
        </tr>
        @endforeach
        @if ($groupe['sous_total'] !== null && count($groupes) > 1)
        <tr class="sous-total">
            <td class="designation" colspan="{{ $avec_remise ? 6 : 5 }}">{{ $groupe['sous_total']['libelle'] }}</td>
            <td>{{ $groupe['sous_total']['montant'] }}</td>
        </tr>
        @endif
        @endforeach
    </tbody>
</table>
@endif

<table class="bas">
    <tr>
        <td style="width: 46%;"></td>
        <td>
            <table class="totaux">
                @foreach ($totaux['avant'] as $total)
                <tr><td class="nom">{{ $total['libelle'] }}</td><td>{{ $total['montant'] }}</td></tr>
                @endforeach
                <tr class="ht"><td class="nom">{{ $totaux['ht']['libelle'] }}</td><td>{{ $totaux['ht']['montant'] }}</td></tr>
                @foreach ($totaux['tva'] as $total)
                <tr><td class="nom">{{ $total['libelle'] }}</td><td>{{ $total['montant'] }}</td></tr>
                @endforeach
                <tr class="ttc"><td class="nom">{{ $totaux['ttc']['libelle'] }}</td><td>{{ $totaux['ttc']['montant'] }}</td></tr>
                @if ($totaux['acompte'] !== null)
                <tr class="acompte"><td class="nom">{{ $totaux['acompte']['libelle'] }}</td><td>{{ $totaux['acompte']['montant'] }}</td></tr>
                @endif
            </table>
        </td>
    </tr>
</table>

@if ($engagements !== null && $engagements['position'] === 'fin')
<div class="engagements fin">
    <div class="etiquette">{{ $t['engagements'] }}</div>
    <div class="riche">{!! $engagements['texte'] !!}</div>
</div>
@endif

@if (count($mentions) > 0)
<div class="mentions">
    @foreach ($mentions as $mention)
    <div class="mention">
        <div class="etiquette">{{ $mention['titre'] }}</div>
        @foreach ($mention['textes'] as $texte)
        @if (! empty($mention['riche']))
        <div class="riche">{!! $texte !!}</div>
        @else
        <p>{{ $texte }}</p>
        @endif
        @endforeach
    </div>
    @endforeach
</div>
@endif

<div class="accord">
    <div class="accord-titre">{{ $t['accord']['titre'] }}</div>
    <div class="accord-consigne">{{ $t['accord']['consigne'] }}</div>
    @if ($cgv !== null)
    <div class="accord-consigne">{{ $cgv['accord'] }}</div>
    @endif
    <table>
        <tr>
            <td>{{ $t['accord']['date'] }}</td>
            <td>{{ $t['accord']['nom'] }}</td>
            <td>{{ $t['accord']['signature'] }}</td>
        </tr>
    </table>
</div>

@if ($cgv !== null)
<div class="cgv">
    <h2>{{ $cgv['titre'] }}</h2>
    <div class="cgv-version">{{ $cgv['version'] }}</div>
    @foreach ($cgv['clauses'] as $clause)
    @if ($clause['titre'])
    <h3>{{ $clause['titre'] }}</h3>
    @endif
    <p>{{ $clause['texte'] }}</p>
    @endforeach
</div>
@endif
</body>
</html>
