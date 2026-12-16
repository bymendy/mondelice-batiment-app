<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Une réception : une livraison d'une commande fournisseur (tâche 3.10,
 * lot A2). Une commande peut en avoir plusieurs.
 *
 * Une réception ne se modifie pas et ne s'efface pas. Pour corriger une
 * erreur de pointage, on l'annule avec un motif : elle reste visible,
 * marquée annulée, et ne compte plus dans les quantités reçues.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $commande_fournisseur_id
 * @property \Illuminate\Support\Carbon $recue_le
 * @property string|null $bon_livraison Numéro du bon de livraison du fournisseur.
 * @property string|null $notes
 * @property int|null $cree_par
 * @property \Illuminate\Support\Carbon|null $annulee_le
 * @property int|null $annulee_par
 * @property string|null $annulee_motif
 */
class ReceptionCommande extends Model
{
    use BelongsToTenant;

    protected $table = 'receptions_commande';

    /**
     * @var list<string>
     */
    protected $fillable = ['recue_le', 'bon_livraison', 'notes'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'recue_le' => 'date:Y-m-d',
        'annulee_le' => 'datetime',
    ];

    /**
     * @return BelongsTo<CommandeFournisseur, $this>
     */
    public function commande(): BelongsTo
    {
        return $this->belongsTo(CommandeFournisseur::class, 'commande_fournisseur_id');
    }

    /**
     * @return HasMany<ReceptionCommandeLigne, $this>
     */
    public function lignes(): HasMany
    {
        return $this->hasMany(ReceptionCommandeLigne::class, 'reception_commande_id')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cree_par');
    }

    /**
     * @return bool Vrai si la réception a été annulée.
     */
    public function estAnnulee(): bool
    {
        return $this->annulee_le !== null;
    }
}
