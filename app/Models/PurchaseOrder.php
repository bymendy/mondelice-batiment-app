<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une commande fournisseur, rattachée à un fournisseur et à un chantier.
 */
class PurchaseOrder extends Model
{
    use BelongsToTenant;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'supplier_id',
        'construction_site_id',
        'order_number',
        'status',
        'amount_ht',
        'ordered_at',
        'expected_delivery_at',
        'delivered_at',
        'notes',
    ];

    /**
     * @return BelongsTo<Fournisseur, PurchaseOrder>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Fournisseur::class, 'supplier_id');
    }

    /**
     * Le chantier (tâche 3.8 : le modèle Chantier remplace ConstructionSite ;
     * la colonne garde son ancien nom jusqu'à la reprise de cette table).
     *
     * @return BelongsTo<Chantier, PurchaseOrder>
     */
    public function constructionSite(): BelongsTo
    {
        return $this->belongsTo(Chantier::class, 'construction_site_id');
    }
}
