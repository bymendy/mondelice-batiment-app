<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Un pointage d'heures (tâche 3.12, règles du 18 décembre 2026).
 *
 * Un pointage = une personne, un chantier, un jour, des heures : une heure
 * de début, une heure de fin et une pause ; la durée est calculée.
 *
 * Un pointage n'est jamais modifié ni effacé. Une erreur se corrige par un
 * nouveau pointage : l'ancien passe à « corrigé » et pointe vers lui
 * (`remplace_par_id`). Sinon, il est annulé, et reste visible.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $utilisateur_id La personne qui a travaillé.
 * @property int $chantier_id
 * @property int|null $intervention_id L'intervention du planning, si le pointage en vient.
 * @property string $statut actif, corrige ou annule
 * @property \Illuminate\Support\Carbon $jour
 * @property \Illuminate\Support\Carbon $debut_le
 * @property \Illuminate\Support\Carbon $fin_le
 * @property int $pause_minutes
 * @property int $duree_minutes Temps travaillé : la fin moins le début, moins la pause.
 * @property string|null $note
 * @property int|null $saisi_par Celui qui a saisi : la personne elle-même, ou quelqu'un qui régularise.
 * @property bool $signale_longue_journee Plus de 10 heures pointées ce jour-là.
 * @property bool $pendant_conge Pointé pendant un congé validé.
 * @property int|null $remplace_par_id
 * @property \Illuminate\Support\Carbon|null $clos_le Quand il a été corrigé ou annulé.
 * @property int|null $clos_par
 * @property string|null $clos_motif
 */
class Pointage extends Model
{
    use BelongsToTenant;

    public const ACTIF = 'actif';

    public const CORRIGE = 'corrige';

    public const ANNULE = 'annule';

    public const STATUTS = [
        self::ACTIF => 'Actif',
        self::CORRIGE => 'Corrigé',
        self::ANNULE => 'Annulé',
    ];

    protected $table = 'pointages';

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'jour' => 'date:Y-m-d',
        'debut_le' => 'datetime',
        'fin_le' => 'datetime',
        'pause_minutes' => 'integer',
        'duree_minutes' => 'integer',
        'signale_longue_journee' => 'boolean',
        'pendant_conge' => 'boolean',
        'clos_le' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'utilisateur_id');
    }

    /**
     * @return BelongsTo<Chantier, $this>
     */
    public function chantier(): BelongsTo
    {
        return $this->belongsTo(Chantier::class, 'chantier_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Intervention, $this>
     */
    public function intervention(): BelongsTo
    {
        return $this->belongsTo(Intervention::class, 'intervention_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function saisiPar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saisi_par');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closPar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'clos_par');
    }

    /**
     * Le pointage corrigé que celui-ci remplace.
     *
     * @return HasOne<Pointage, $this>
     */
    public function remplace(): HasOne
    {
        return $this->hasOne(self::class, 'remplace_par_id');
    }
}
