<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un document figé à l'envoi (lot P4), avec le lien personnel du client
 * (lot 3.7-B1).
 *
 * La ligne dit quel fichier a été envoyé et garde son empreinte SHA-256 :
 * on peut prouver plus tard que le fichier n'a pas changé. Le fichier et son
 * empreinte ne se modifient pas. Seules les dates du suivi bougent : e-mail
 * envoyé, première consultation, lien annulé.
 *
 * Le jeton du lien n'est jamais enregistré : la ligne ne garde que son
 * empreinte, et elle n'est jamais renvoyée par l'API.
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
 * @property string|null $jeton_hash
 * @property \Illuminate\Support\Carbon|null $expire_le
 * @property \Illuminate\Support\Carbon|null $revoque_le
 * @property string|null $destinataire_email
 * @property \Illuminate\Support\Carbon|null $email_envoye_le
 * @property \Illuminate\Support\Carbon|null $premiere_consultation_le
 */
class EnvoiDocument extends Model
{
    use BelongsToTenant;

    protected $table = 'envois_documents';

    protected $fillable = [];

    protected $hidden = ['jeton_hash', 'chemin'];

    protected $casts = [
        'taille' => 'integer',
        'cgv_version' => 'integer',
        'cgv_validee' => 'boolean',
        'avertissements' => 'array',
        'expire_le' => 'datetime',
        'revoque_le' => 'datetime',
        'email_envoye_le' => 'datetime',
        'premiere_consultation_le' => 'datetime',
    ];

    /**
     * @return BelongsTo<Devis, $this>
     */
    public function devis(): BelongsTo
    {
        return $this->belongsTo(Devis::class, 'devis_id')->withTrashed();
    }

    /**
     * @return HasMany<DocumentEvenement, $this>
     */
    public function evenements(): HasMany
    {
        return $this->hasMany(DocumentEvenement::class, 'envoi_id')->orderBy('id');
    }
}
