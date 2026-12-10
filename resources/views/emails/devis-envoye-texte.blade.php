{!! $t['bonjour'] !!}

{!! str_replace([':entreprise', ':numero'], [$entreprise, $numero], $t[$type]['intro']) !!}
@if ($objet !== '')
{!! str_replace(':objet', $objet, $t['objet']) !!}
@endif
{!! str_replace(':montant', $montant, $t['montant']) !!}

{!! $t[$type]['bouton_email'] !!} :
{!! $lien !!}
@if ($fin_lien)

{!! str_replace(':date', $fin_lien, $t['validite_lien']) !!}
@endif

{!! $t['repondre'] !!}

{!! $t['cordialement'] !!}
{!! $entreprise !!}

{!! str_replace(':entreprise', $entreprise, $t['transparence']) !!}
