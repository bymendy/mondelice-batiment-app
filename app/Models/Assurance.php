<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Assurance de l'entreprise (lot P1) : décennale ou responsabilité civile.
 * La suppression est un archivage.
 *
 * @property string $type
 * @property \Illuminate\Support\Carbon|null $date_fin
 */
class Assurance extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    public const DECENNALE = 'decennale';

    public const RESPONSABILITE_CIVILE = 'responsabilite_civile';

    public const TYPES = [self::DECENNALE, self::RESPONSABILITE_CIVILE];

    protected $table = 'assurances';

    protected $fillable = ['type', 'assureur', 'numero_contrat', 'activites', 'zone', 'date_fin'];

    protected $casts = ['date_fin' => 'date'];

    /**
     * @return bool Vrai si la date de fin est dépassée.
     */
    public function expiree(): bool
    {
        return $this->date_fin !== null && $this->date_fin->lt(now()->startOfDay());
    }
}
