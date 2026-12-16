<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * L'état du stock d'une fourniture de la Base (tâche 3.10, lot A4).
 *
 * Une ligne par fourniture. `quantite` ne passe jamais sous zéro.
 * `cout_moyen_ht` est le coût moyen pondéré : il est recalculé à chaque
 * entrée, et gardé quand le stock retombe à zéro. La valeur du stock est
 * quantité × coût moyen.
 *
 * Cette ligne n'est écrite que par GestionStock, avec le mouvement qui
 * l'explique.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $fourniture_id
 * @property string $quantite
 * @property string $cout_moyen_ht
 */
class Stock extends Model
{
    use BelongsToTenant;

    protected $table = 'stocks';

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'quantite' => 'decimal:4',
        'cout_moyen_ht' => 'decimal:6',
    ];

    /**
     * @return BelongsTo<Fourniture, $this>
     */
    public function fourniture(): BelongsTo
    {
        return $this->belongsTo(Fourniture::class)->withTrashed();
    }

    /**
     * @return HasMany<MouvementStock, $this>
     */
    public function mouvements(): HasMany
    {
        return $this->hasMany(MouvementStock::class, 'fourniture_id', 'fourniture_id');
    }

    /**
     * @return float Valeur du stock : quantité × coût moyen, au centime.
     */
    public function valeur(): float
    {
        return round(((float) $this->quantite) * ((float) $this->cout_moyen_ht), 2);
    }
}
