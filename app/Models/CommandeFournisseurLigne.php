<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une ligne de commande fournisseur (tâche 3.10, lot A1).
 *
 * Une ligne vient de la Base de fournitures (`fourniture_id`) ou se saisit à
 * la main. Dans les deux cas elle porte sa propre copie de la désignation,
 * de la référence, de l'unité et du prix : elle ne bouge plus si la Base
 * change ensuite, comme une ligne de devis. Le prix est un prix net (pas de
 * remise par ligne). `total_ht` est calculé : quantité × prix unitaire.
 *
 * Lot A2 : `quantite_recue` est la somme des réceptions non annulées ;
 * `quantite_abandonnee` est le reliquat soldé. Leur somme ne dépasse jamais
 * la quantité commandée. Elles sont posées par CycleCommande.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $commande_fournisseur_id
 * @property int|null $fourniture_id
 * @property string $designation
 * @property string|null $reference
 * @property string $unite
 * @property string $quantite
 * @property string $prix_unitaire_ht
 * @property string $taux_tva
 * @property string $total_ht
 * @property int $ordre
 * @property string $quantite_recue
 * @property string $quantite_abandonnee
 */
class CommandeFournisseurLigne extends Model
{
    use BelongsToTenant;

    protected $table = 'commande_fournisseur_lignes';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'fourniture_id',
        'designation',
        'reference',
        'unite',
        'quantite',
        'prix_unitaire_ht',
        'taux_tva',
        'ordre',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'quantite' => 'decimal:4',
        'prix_unitaire_ht' => 'decimal:4',
        'taux_tva' => 'decimal:2',
        'total_ht' => 'decimal:2',
        'quantite_recue' => 'decimal:4',
        'quantite_abandonnee' => 'decimal:4',
        'ordre' => 'integer',
    ];

    /**
     * @return BelongsTo<CommandeFournisseur, $this>
     */
    public function commande(): BelongsTo
    {
        return $this->belongsTo(CommandeFournisseur::class, 'commande_fournisseur_id');
    }

    /**
     * @return BelongsTo<Fourniture, $this>
     */
    public function fourniture(): BelongsTo
    {
        return $this->belongsTo(Fourniture::class)->withTrashed();
    }

    /**
     * Ce qui reste à recevoir : commandé, moins reçu, moins abandonné.
     *
     * @return float
     */
    public function restant(): float
    {
        return round(((float) $this->quantite) - ((float) $this->quantite_recue) - ((float) $this->quantite_abandonnee), 4);
    }

    /**
     * Pose le total de la ligne : quantité × prix unitaire, arrondi au centime.
     *
     * @return $this
     */
    public function calculerTotal(): static
    {
        return $this->forceFill(['total_ht' => round(((float) $this->quantite) * ((float) $this->prix_unitaire_ht), 2)]);
    }
}
