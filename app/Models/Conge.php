<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une demande de congé (tâche 3.11, lot PL2, règles du 18 décembre 2026).
 *
 * Elle couvre une période, du premier au dernier jour, avec une demi-journée
 * possible au début (`debut_apres_midi` : le premier jour, l'après-midi
 * seulement) et à la fin (`fin_matin` : le dernier jour, le matin seulement).
 * `debut_le` et `fin_le` sont les instants correspondants.
 *
 * Quatre types, sans type « maladie ». Les collègues ne voient qu'« absent » :
 * ni le type, ni le commentaire.
 *
 * Cinq statuts : en attente, validée, refusée, annulée (par le demandeur,
 * avant décision), annulée après validation.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $utilisateur_id La personne qui sera absente.
 * @property string $type conge_paye | sans_solde | recuperation | autre
 * @property \Illuminate\Support\Carbon $premier_jour
 * @property \Illuminate\Support\Carbon $dernier_jour
 * @property bool $debut_apres_midi
 * @property bool $fin_matin
 * @property \Illuminate\Support\Carbon $debut_le
 * @property \Illuminate\Support\Carbon $fin_le
 * @property string|null $commentaire
 * @property string $statut
 * @property int|null $saisi_par Celui qui a saisi la demande (le demandeur, ou un valideur pour lui).
 * @property int|null $decide_par
 * @property \Illuminate\Support\Carbon|null $decide_le
 * @property bool $validation_directe Validée sans valideur : seule personne de la Direction.
 * @property string|null $refus_motif
 * @property \Illuminate\Support\Carbon|null $annulation_demandee_le
 * @property \Illuminate\Support\Carbon|null $annulee_le
 * @property int|null $annulee_par
 * @property string|null $annulee_motif
 */
class Conge extends Model
{
    use BelongsToTenant;

    public const TYPES = [
        'conge_paye' => 'Congé payé',
        'sans_solde' => 'Congé sans solde',
        'recuperation' => 'Récupération',
        'autre' => 'Autre',
    ];

    public const EN_ATTENTE = 'en_attente';

    public const VALIDEE = 'validee';

    public const REFUSEE = 'refusee';

    public const ANNULEE = 'annulee';

    public const ANNULEE_APRES_VALIDATION = 'annulee_apres_validation';

    public const STATUTS = [
        self::EN_ATTENTE => 'En attente',
        self::VALIDEE => 'Validée',
        self::REFUSEE => 'Refusée',
        self::ANNULEE => 'Annulée',
        self::ANNULEE_APRES_VALIDATION => 'Annulée après validation',
    ];

    /** Les demandes qui comptent encore : elles ne se chevauchent pas pour une même personne. */
    public const ACTIVES = [self::EN_ATTENTE, self::VALIDEE];

    protected $table = 'conges';

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'premier_jour' => 'date:Y-m-d',
        'dernier_jour' => 'date:Y-m-d',
        'debut_apres_midi' => 'boolean',
        'fin_matin' => 'boolean',
        'debut_le' => 'datetime',
        'fin_le' => 'datetime',
        'decide_le' => 'datetime',
        'validation_directe' => 'boolean',
        'annulation_demandee_le' => 'datetime',
        'annulee_le' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'utilisateur_id');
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
    public function decidePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decide_par');
    }

    /**
     * @return float Nombre de jours de calendrier couverts, demi-journées comprises.
     */
    public function jours(): float
    {
        // Compté en jours de calendrier, sans effet du changement d'heure.
        $jours = round(\Illuminate\Support\Carbon::parse($this->premier_jour->toDateString(), 'UTC')
            ->diffInDays(\Illuminate\Support\Carbon::parse($this->dernier_jour->toDateString(), 'UTC'))) + 1.0;

        return $jours - ($this->debut_apres_midi ? 0.5 : 0.0) - ($this->fin_matin ? 0.5 : 0.0);
    }
}
