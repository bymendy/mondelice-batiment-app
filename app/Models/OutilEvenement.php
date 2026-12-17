<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Un événement dans la vie d'un outil (tâche 3.10, lot A5) : un mouvement
 * (sortie, retour, envoi en réparation), un changement d'état (panne, remise
 * en service, perte, outil retrouvé, mise au rebut) ou un contrôle.
 *
 * Chaque événement garde l'état et la place avant et après. Il ne se modifie
 * pas et ne s'efface pas.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $outil_id
 * @property string $type
 * @property \Illuminate\Support\Carbon $date_evenement
 * @property string $etat_avant
 * @property string $etat_apres
 * @property string $place_avant
 * @property string $place_apres
 * @property int|null $chantier_id Chantier de destination d'une sortie.
 * @property int|null $detenteur_id Personne à qui l'outil est confié.
 * @property string|null $reparateur
 * @property string|null $resultat Résultat d'un contrôle.
 * @property string|null $note
 * @property int|null $cree_par
 */
class OutilEvenement extends Model
{
    use BelongsToTenant;

    public const TYPES = [
        'sortie' => 'Sortie',
        'retour' => 'Retour au dépôt',
        'reparation' => 'Envoi en réparation',
        'panne' => 'Panne déclarée',
        'remise_en_service' => 'Remise en service',
        'perte' => 'Perte ou vol',
        'retrouve' => 'Outil retrouvé',
        'rebut' => 'Mise au rebut',
        'controle' => 'Contrôle',
    ];

    public const RESULTATS = [
        'conforme' => 'Conforme',
        'a_surveiller' => 'À surveiller',
        'non_conforme' => 'Non conforme',
    ];

    protected $table = 'outil_evenements';

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'date_evenement' => 'date:Y-m-d',
    ];

    /**
     * @return void
     */
    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Un événement de l\'historique d\'un outil ne se modifie pas.');
        });
        static::deleting(function (): never {
            throw new LogicException('Un événement de l\'historique d\'un outil ne s\'efface pas.');
        });
    }

    /**
     * @return BelongsTo<Outil, $this>
     */
    public function outil(): BelongsTo
    {
        return $this->belongsTo(Outil::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Chantier, $this>
     */
    public function chantier(): BelongsTo
    {
        return $this->belongsTo(Chantier::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function detenteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'detenteur_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cree_par');
    }
}
