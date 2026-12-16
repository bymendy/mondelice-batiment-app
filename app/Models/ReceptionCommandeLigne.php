<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ce qui est reçu d'une ligne de commande lors d'une réception (tâche 3.10,
 * lot A2).
 *
 * `destination` dit où va la marchandise : `chantier` (le chantier de la
 * commande : le montant s'ajoute à son coût réel) ou `stock` (le lot A4
 * créera l'entrée de stock). `montant_ht` est figé : quantité reçue × prix
 * de la commande.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $reception_commande_id
 * @property int $commande_fournisseur_ligne_id
 * @property string $quantite
 * @property string $destination chantier | stock
 * @property string $montant_ht
 */
class ReceptionCommandeLigne extends Model
{
    use BelongsToTenant;

    public const CHANTIER = 'chantier';

    public const STOCK = 'stock';

    protected $table = 'reception_commande_lignes';

    /**
     * @var list<string>
     */
    protected $fillable = ['commande_fournisseur_ligne_id', 'quantite', 'destination'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'quantite' => 'decimal:4',
        'montant_ht' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<ReceptionCommande, $this>
     */
    public function reception(): BelongsTo
    {
        return $this->belongsTo(ReceptionCommande::class, 'reception_commande_id');
    }

    /**
     * @return BelongsTo<CommandeFournisseurLigne, $this>
     */
    public function ligne(): BelongsTo
    {
        return $this->belongsTo(CommandeFournisseurLigne::class, 'commande_fournisseur_ligne_id');
    }
}
