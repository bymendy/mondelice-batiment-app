{{--
    Pied de page répété sur chaque page (lot P2) : mentions légales de
    l'entreprise et numéro de page. Les deux « span » vides sont remplis par
    le moteur de PDF. La taille du texte doit être écrite ici : le moteur
    n'applique pas le style de la page principale.
--}}
<!DOCTYPE html>
<html lang="{{ $langue }}">
<head>
<meta charset="utf-8">
<style>
    html, body { margin: 0; padding: 0; }
    .pied { box-sizing: border-box; width: 100%; padding: 0 0.5in; font-family: "Liberation Sans", Arial, Helvetica, sans-serif; font-size: 7pt; line-height: 1.3; color: #5a6573; text-align: center; -webkit-print-color-adjust: exact; }
    .trait { border-top: 0.5pt solid #c9d1dc; padding-top: 4pt; }
    .page { margin-top: 2pt; color: #1c2430; }
</style>
</head>
<body>
<div class="pied">
    <div class="trait">{{ implode(' · ', $pied) }}</div>
    <div class="page">{{ $t['page'] }} <span class="pageNumber"></span> / <span class="totalPages"></span></div>
</div>
</body>
</html>
