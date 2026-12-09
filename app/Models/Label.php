<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Label ou certification de l'entreprise (RGE, Qualibat...), imprimé dans
 * l'en-tête de ses devis (lot P3a). Trois au plus par entreprise.
 *
 * Un label dont la date de fin est passée n'est plus imprimé.
 *
 * @property int $id
 * @property string $nom
 * @property string|null $numero
 * @property \Illuminate\Support\Carbon|null $date_fin
 * @property string|null $visuel Extension du visuel rangé (png ou jpg).
 */
class Label extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    /** Nombre maximal de labels par entreprise. */
    public const MAXIMUM = 3;

    protected $table = 'labels';

    protected $fillable = ['nom', 'numero', 'date_fin'];

    protected $casts = ['date_fin' => 'date'];

    /**
     * @return bool Vrai si la date de fin de validité est passée.
     */
    public function expire(): bool
    {
        return $this->date_fin !== null && $this->date_fin->lt(now()->startOfDay());
    }
}
