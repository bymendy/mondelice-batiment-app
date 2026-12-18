<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * L'avancement d'une ligne de devis dans une situation de travaux (tâche 3.13).
 *
 * @property int $id
 * @property int $situation_id
 * @property int $devis_id Le devis d'origine, ou l'avenant, de la ligne.
 * @property int $ligne_devis_id
 * @property string $taux_tva
 * @property string $montant_ligne Le montant de la ligne au devis, remises comprises.
 * @property string $pourcentage_precedent Le cumul de la situation validée précédente.
 * @property string $pourcentage Le cumul à la date de cette situation.
 * @property string $montant_precedent
 * @property string $montant_cumul
 */
class SituationLigne extends Model
{
    use BelongsToTenant;

    protected $table = 'situation_lignes';

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @return BelongsTo<SituationTravaux, $this>
     */
    public function situation(): BelongsTo
    {
        return $this->belongsTo(SituationTravaux::class, 'situation_id');
    }
}
