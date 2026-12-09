<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Une version des conditions générales d'une entreprise (lot P3b).
 *
 * Une version ne change plus : modifier les CGV crée la version suivante.
 * Seule la marque « validée par un juriste » peut être posée ou retirée.
 *
 * @property int $id
 * @property int $version
 * @property array<int, array{titre: string|null, texte: string, public: string}> $clauses
 * @property int|null $cree_par
 * @property string|null $valide_par Nom du juriste.
 * @property \Illuminate\Support\Carbon|null $valide_le
 * @property int|null $validation_notee_par
 */
class CgvVersion extends Model
{
    use BelongsToTenant;

    public const PUBLICS = ['tous', 'particulier', 'professionnel'];

    protected $table = 'cgv_versions';

    protected $fillable = ['version', 'clauses', 'cree_par'];

    protected $casts = [
        'version' => 'integer',
        'clauses' => 'array',
        'valide_le' => 'date',
    ];
}
