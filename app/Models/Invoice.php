<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une facture (acompte, situation ou finale), rattachée à un chantier.
 *
 * Module volontairement distinct du suivi de chantier (écran séparé,
 * conducteur de travaux ≠ administratif).
 */
class Invoice extends Model
{
    use BelongsToTenant;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'construction_site_id',
        'situation_travaux_id',
        'invoice_number',
        'type',
        'status',
        'amount_ht',
        'amount_vat',
        'amount_ttc',
        'issued_at',
        'due_at',
        'paid_at',
        'notes',
    ];

    /**
     * Le chantier (tâche 3.8 : le modèle Chantier remplace ConstructionSite ;
     * la colonne garde son ancien nom jusqu'à la reprise de cette table).
     *
     * @return BelongsTo<Chantier, Invoice>
     */
    public function constructionSite(): BelongsTo
    {
        return $this->belongsTo(Chantier::class, 'construction_site_id');
    }

    /**
     * La situation de travaux facturée (tâche 3.13 : la table `situations_travaux`
     * remplace `work_progress_statements` ; cette table-ci sera reprise à la tâche 3.14).
     *
     * @return BelongsTo<SituationTravaux, Invoice>
     */
    public function situationTravaux(): BelongsTo
    {
        return $this->belongsTo(SituationTravaux::class, 'situation_travaux_id');
    }
}
