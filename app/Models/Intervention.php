<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une intervention planifiée : un salarié, un créneau, un chantier.
 */
class Intervention extends Model
{
    use BelongsToTenant;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'construction_site_id',
        'assigned_user_id',
        'status',
        'scheduled_start_at',
        'scheduled_end_at',
        'notes',
    ];

    /**
     * Le chantier (tâche 3.8 : le modèle Chantier remplace ConstructionSite ;
     * la colonne garde son ancien nom jusqu'à la reprise de cette table).
     *
     * @return BelongsTo<Chantier, Intervention>
     */
    public function constructionSite(): BelongsTo
    {
        return $this->belongsTo(Chantier::class, 'construction_site_id');
    }

    /**
     * Le salarié assigné à cette intervention.
     *
     * @return BelongsTo<User, Intervention>
     */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }
}
