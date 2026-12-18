<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Une situation de travaux (tâche 3.13, règles du 18 décembre 2026).
 *
 * À une date donnée, elle constate l'avancement de chaque ligne du devis et
 * des avenants acceptés, en pourcentage cumulé depuis le début du chantier.
 * Elle en déduit les travaux de la période : le cumul, moins ce qui était
 * déjà constaté. Elle ne dit pas ce que le client doit payer : la retenue de
 * garantie et l'acompte se traitent sur la facture.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $chantier_id
 * @property int|null $numero Attribué à la validation, par chantier, jamais réutilisé.
 * @property string $statut en_preparation, validee ou annulee
 * @property \Illuminate\Support\Carbon $date_situation
 * @property string|null $notes
 * @property string $marche_ht Le devis accepté et ses avenants acceptés.
 * @property string $cumul_ht Les travaux constatés depuis le début.
 * @property string $precedent_ht Ce qui était déjà constaté à la situation précédente.
 * @property string $periode_ht
 * @property string $periode_tva
 * @property string $periode_ttc
 * @property string $avancement_pct
 * @property array<int, array<string, float>>|null $detail_tva
 * @property int|null $cree_par
 * @property \Illuminate\Support\Carbon|null $validee_le
 * @property int|null $validee_par
 * @property \Illuminate\Support\Carbon|null $annulee_le
 * @property int|null $annulee_par
 * @property string|null $annulee_motif
 */
class SituationTravaux extends Model
{
    use BelongsToTenant;

    public const EN_PREPARATION = 'en_preparation';

    public const VALIDEE = 'validee';

    public const ANNULEE = 'annulee';

    public const STATUTS = [
        self::EN_PREPARATION => 'En préparation',
        self::VALIDEE => 'Validée',
        self::ANNULEE => 'Annulée',
    ];

    protected $table = 'situations_travaux';

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'numero' => 'integer',
        'date_situation' => 'date:Y-m-d',
        'detail_tva' => 'array',
        'validee_le' => 'datetime',
        'annulee_le' => 'datetime',
    ];

    /**
     * @return BelongsTo<Chantier, $this>
     */
    public function chantier(): BelongsTo
    {
        return $this->belongsTo(Chantier::class, 'chantier_id')->withTrashed();
    }

    /**
     * @return HasMany<SituationLigne, $this>
     */
    public function lignes(): HasMany
    {
        return $this->hasMany(SituationLigne::class, 'situation_id')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cree_par');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function valideePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validee_par');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function annuleePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'annulee_par');
    }
}
