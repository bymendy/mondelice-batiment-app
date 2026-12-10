<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un document figé à l'envoi (lot P4).
 *
 * La ligne dit quel fichier a été envoyé et garde son empreinte SHA-256 :
 * on peut prouver plus tard que le fichier n'a pas changé. Elle ne se
 * modifie pas.
 *
 * @property int $id
 * @property int $devis_id
 * @property string $type devis ou avenant.
 * @property string $chemin
 * @property string $nom_fichier
 * @property string $empreinte
 * @property int $taille
 * @property int|null $cgv_version
 * @property bool $cgv_validee
 * @property array<int, array{code: string, message: string}>|null $avertissements
 * @property int|null $envoye_par
 */
class EnvoiDocument extends Model
{
    use BelongsToTenant;

    protected $table = 'envois_documents';

    protected $fillable = [];

    protected $casts = [
        'taille' => 'integer',
        'cgv_version' => 'integer',
        'cgv_validee' => 'boolean',
        'avertissements' => 'array',
    ];

    /**
     * @return BelongsTo<Devis, $this>
     */
    public function devis(): BelongsTo
    {
        return $this->belongsTo(Devis::class, 'devis_id')->withTrashed();
    }
}
