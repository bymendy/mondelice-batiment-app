<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une intervention du planning (tâche 3.11, lot PL1, règles du 18 décembre
 * 2026) : une personne, un chantier, un créneau.
 *
 * Pour une équipe, il y a une intervention par personne : chacun a la
 * sienne, et pourra y pointer ses heures (tâche 3.12).
 *
 * Trois statuts : `planifiee`, `realisee`, `annulee`. Seule une intervention
 * planifiée se modifie. Une intervention annulée ne compte plus dans les
 * conflits. Les créneaux sont enregistrés dans le fuseau de l'application.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $chantier_id
 * @property int|null $utilisateur_id La personne affectée.
 * @property string $statut planifiee | realisee | annulee
 * @property \Illuminate\Support\Carbon $debut_le
 * @property \Illuminate\Support\Carbon $fin_le
 * @property string|null $notes
 * @property int|null $cree_par
 * @property \Illuminate\Support\Carbon|null $realisee_le
 * @property \Illuminate\Support\Carbon|null $annulee_le
 * @property int|null $annulee_par
 * @property string|null $annulee_motif
 */
class Intervention extends Model
{
    use BelongsToTenant;

    public const PLANIFIEE = 'planifiee';

    public const REALISEE = 'realisee';

    public const ANNULEE = 'annulee';

    public const STATUTS = [
        self::PLANIFIEE => 'Planifiée',
        self::REALISEE => 'Réalisée',
        self::ANNULEE => 'Annulée',
    ];

    protected $table = 'interventions';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'chantier_id',
        'utilisateur_id',
        'debut_le',
        'fin_le',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $attributes = [
        'statut' => self::PLANIFIEE,
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'debut_le' => 'datetime',
        'fin_le' => 'datetime',
        'realisee_le' => 'datetime',
        'annulee_le' => 'datetime',
    ];

    /**
     * Le chantier (même supprimé).
     *
     * @return BelongsTo<Chantier, $this>
     */
    public function chantier(): BelongsTo
    {
        return $this->belongsTo(Chantier::class)->withTrashed();
    }

    /**
     * La personne affectée.
     *
     * @return BelongsTo<User, $this>
     */
    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'utilisateur_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cree_par');
    }
}
