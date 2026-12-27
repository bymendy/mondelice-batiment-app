{{--
    Facture imprimée pour le client (tâche 3.14, lot D1). Même présentation
    que le devis (pdf.devis) : mêmes styles, même pied de page.
    Cette page n'affiche que ce que App\Services\Pdf\DocumentFacture lui donne :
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
    .titre h1 { font-size: 19pt; white-space: nowrap; }
    /* Le descriptif d'une ligne de situation est écrit sous la ligne, sur toute la largeur. Les deux restent sur la même page. */
    table.lignes tbody.ligne { break-inside: avoid; page-break-inside: avoid; }
    tr.avec-descriptif td { border-bottom: 0; padding-bottom: 1pt; }
    tr.descriptif td { text-align: left; white-space: normal; padding-top: 0; color: #3a4350; }
    table.lignes th { width: 1%; }
    table.lignes th.designation { width: auto; }
    table.lignes th, table.lignes td { padding-left: 4pt; padding-right: 4pt; }
    /* Les mentions restent ensemble : si elles ne tiennent pas en bas d'une page, elles passent en entier à la suivante. */
    .mentions { break-inside: avoid; page-break-inside: avoid; }
    table.totaux tr.net td { border-top: 0.6pt solid #c9d1dc; font-weight: bold; font-size: 10.5pt; }
    table.detail-tva { width: 100%; border-collapse: collapse; margin-top: 10pt; font-size: 8pt; }
    table.detail-tva th { text-align: right; font-weight: bold; color: #5a6573; padding: 2pt 4pt; border-bottom: 0.6pt solid #c9d1dc; white-space: nowrap; }
    table.detail-tva td { text-align: right; padding: 2pt 4pt; white-space: nowrap; }
    table.detail-tva th:first-child, table.detail-tva td:first-child { text-align: left; }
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
                @foreach ($reperes as $repere)
                <tr><td class="nom">{{ $repere['nom'] }}</td><td class="valeur">{{ $repere['valeur'] }}</td></tr>
                @endforeach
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
            @foreach ($chantier as $texte)
            <div>{{ $texte }}</div>
            @endforeach
        </td>
    </tr>
</table>

@if ($objet !== '')
<div class="objet"><span class="discret">{{ $t['objet'] }} :</span> <strong>{{ $objet }}</strong></div>
@endif

@if (count($groupes) > 0)
<table class="lignes">
    <thead>
        <tr>
            <th class="designation">{{ $t['colonnes']['designation'] }}</th>
            @if ($situation)
            <th>{{ $t['colonnes']['quantite'] }}</th>
            <th>{{ $t['colonnes']['unite'] }}</th>
            <th>{{ $t['colonnes']['prix_unitaire'] }}</th>
            <th>{{ $t['facture']['colonnes']['marche'] }}</th>
            <th>{{ $t['facture']['colonnes']['avancement'] }}</th>
            <th>{{ $t['colonnes']['tva'] }}</th>
            <th>{{ $t['facture']['colonnes']['periode'] }}</th>
            @else
            <th>{{ $t['colonnes']['total'] }}</th>
            @endif
        </tr>
    </thead>
    @foreach ($groupes as $groupe)
    @if ($groupe['libelle'] !== null)
    <tbody>
        <tr class="lot"><td colspan="{{ $situation ? 8 : 2 }}">{{ $groupe['libelle'] }}</td></tr>
    </tbody>
    @endif
    @foreach ($groupe['lignes'] as $ligne)
    <tbody class="ligne">
        <tr @if ($ligne['descriptif'] !== '') class="avec-descriptif" @endif>
            <td class="designation">
                <div class="ligne-libelle">{{ $ligne['libelle'] }}</div>
            </td>
            @if ($situation)
            <td>{{ $ligne['quantite'] }}</td>
            <td>{{ $ligne['unite'] }}</td>
            <td>{{ $ligne['prix_unitaire'] }}</td>
            <td>{{ $ligne['marche'] }}</td>
            <td>{{ $ligne['avancement'] }}</td>
            <td>{{ $ligne['tva'] }}</td>
            @endif
            <td>{{ $ligne['total'] }}</td>
        </tr>
        @if ($ligne['descriptif'] !== '')
        <tr class="descriptif">
            {{-- Texte nettoyé par TexteEnrichi::html() dans DocumentFacture. --}}
            <td colspan="{{ $situation ? 8 : 2 }}"><div class="ligne-descriptif"><div class="riche">{!! $ligne['descriptif'] !!}</div></div></td>
        </tr>
        @endif
    </tbody>
    @endforeach
    @if ($groupe['sous_total'] !== null && count($groupes) > 1)
    <tbody>
        <tr class="sous-total">
            <td class="designation" colspan="{{ $situation ? 7 : 1 }}">{{ $groupe['sous_total']['libelle'] }}</td>
            <td>{{ $groupe['sous_total']['montant'] }}</td>
        </tr>
    </tbody>
    @endif
    @endforeach
</table>
@endif

<table class="bas">
    <tr>
        <td style="width: 40%;"></td>
        <td>
            <table class="totaux">
                @foreach ($totaux as $total)
                <tr @if ($total['classe'] !== '') class="{{ $total['classe'] }}" @endif><td class="nom">{{ $total['libelle'] }}</td><td>{{ $total['montant'] }}</td></tr>
                @endforeach
            </table>
            @if (count($detail_tva) > 0)
            <table class="detail-tva">
                <thead>
                    <tr>
                        <th>{{ $t['facture']['detail_tva']['taux'] }}</th>
                        <th>{{ $t['facture']['detail_tva']['travaux_ht'] }}</th>
                        <th>{{ $t['facture']['detail_tva']['acompte_ht'] }}</th>
                        <th>{{ $t['facture']['detail_tva']['base_ht'] }}</th>
                        <th>{{ $t['facture']['detail_tva']['tva'] }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($detail_tva as $taux)
                    <tr>
                        <td>{{ $taux['taux'] }}</td>
                        <td>{{ $taux['travaux_ht'] }}</td>
                        <td>{{ $taux['acompte_ht'] }}</td>
                        <td>{{ $taux['base_ht'] }}</td>
                        <td>{{ $taux['tva'] }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
            @endif
        </td>
    </tr>
</table>

@if (count($mentions) > 0)
<div class="mentions">
    @foreach ($mentions as $mention)
    <div class="mention">
        <div class="etiquette">{{ $mention['titre'] }}</div>
        @foreach ($mention['textes'] as $texte)
        <p>{{ $texte }}</p>
        @endforeach
    </div>
    @endforeach
</div>
@endif
</body>
</html>
