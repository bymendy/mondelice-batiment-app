<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Un mouvement de stock (tâche 3.10, lot A4).
 *
 * Quatre types : `entree`, `sortie` (vers un chantier), `retour` (d'un
 * chantier), `correction` (inventaire). `quantite` est signée : positive
 * quand le stock augmente, négative quand il baisse. `montant_ht` suit le
 * même signe. `origine` dit d'où vient le mouvement : saisi à la main, né
 * d'une réception, ou né de l'annulation d'une réception.
 *
 * Un mouvement ne se modifie pas et ne s'efface pas : une erreur se rattrape
 * par le mouvement inverse.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $fourniture_id
 * @property string $type entree | sortie | retour | correction
 * @property string $origine manuelle | reception | annulation_reception
 * @property string $quantite Signée.
 * @property string $cout_unitaire_ht
 * @property string $montant_ht Signé.
 * @property \Illuminate\Support\Carbon $date_mouvement
 * @property int|null $chantier_id
 * @property int|null $reception_commande_ligne_id
 * @property string|null $motif
 * @property string $quantite_apres Quantité en stock après ce mouvement.
 * @property string $cout_moyen_apres Coût moyen après ce mouvement.
 * @property int|null $cree_par
 */
class MouvementStock extends Model
{
    use BelongsToTenant;

    public const ENTREE = 'entree';

    public const SORTIE = 'sortie';

    public const RETOUR = 'retour';

    public const CORRECTION = 'correction';

    public const LIBELLES = [
        self::ENTREE => 'Entrée',
        self::SORTIE => 'Sortie vers un chantier',
        self::RETOUR => 'Retour d\'un chantier',
        self::CORRECTION => 'Correction d\'inventaire',
    ];

    protected $table = 'stock_mouvements';

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'quantite' => 'decimal:4',
        'cout_unitaire_ht' => 'decimal:6',
        'montant_ht' => 'decimal:2',
        'date_mouvement' => 'date:Y-m-d',
        'quantite_apres' => 'decimal:4',
        'cout_moyen_apres' => 'decimal:6',
    ];

    /**
     * @return void
     */
    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Un mouvement de stock ne se modifie pas.');
        });
        static::deleting(function (): never {
            throw new LogicException('Un mouvement de stock ne s\'efface pas.');
        });
    }

    /**
     * @return BelongsTo<Fourniture, $this>
     */
    public function fourniture(): BelongsTo
    {
        return $this->belongsTo(Fourniture::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Chantier, $this>
     */
    public function chantier(): BelongsTo
    {
        return $this->belongsTo(Chantier::class)->withTrashed();
    }

    /**
     * @return BelongsTo<ReceptionCommandeLigne, $this>
     */
    public function ligneRecue(): BelongsTo
    {
        return $this->belongsTo(ReceptionCommandeLigne::class, 'reception_commande_ligne_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cree_par');
    }
}
