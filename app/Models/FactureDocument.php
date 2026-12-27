<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * L'original figé d'une facture ou d'un avoir (tâche 3.14, lot D2).
 *
 * La ligne dit quel fichier fait foi et garde son empreinte SHA-256 : on peut
 * prouver plus tard que le fichier n'a pas changé. Rien ne se modifie.
 *
 * @property int $id
 * @property int $facture_id
 * @property string $type original.
 * @property string $chemin
 * @property string $nom_fichier
 * @property string $empreinte
 * @property int $taille
 * @property int|null $fige_par Vide : figé par l'application.
 */
class FactureDocument extends Model
{
    use BelongsToTenant;

    public const ORIGINAL = 'original';

    protected $table = 'factures_documents';

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var list<string>
     */
    protected $hidden = ['chemin'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'taille' => 'integer',
        'fige_par' => 'integer',
    ];

    /**
     * @return BelongsTo<Facture, $this>
     */
    public function facture(): BelongsTo
    {
        return $this->belongsTo(Facture::class, 'facture_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function figePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fige_par');
    }
}
