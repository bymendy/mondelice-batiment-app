<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un passage de statut d'un chantier (lot C2). Une ligne ne change plus.
 *
 * @property int $id
 * @property int $chantier_id
 * @property string $statut_depuis
 * @property string $statut_vers
 * @property string|null $motif
 * @property int|null $auteur_id
 * @property \Illuminate\Support\Carbon $change_le
 */
class ChantierStatut extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'chantier_statuts';

    protected $fillable = [];

    protected $casts = [
        'change_le' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auteur_id');
    }
}
