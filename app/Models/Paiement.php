<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un paiement reçu pour une facture (tâche 3.14, lot B, règles du 23 décembre 2026).
 *
 * Un paiement ne s'efface pas : il s'annule, avec un motif, et reste visible.
 * Rien ne se remplit par formulaire : tout est posé par GestionReglements.
 *
 * @property int $id
 * @property int $facture_id
 * @property \Illuminate\Support\Carbon $date_paiement
 * @property string $montant
 * @property string $mode virement, cheque, carte ou especes
 * @property string|null $reference
 * @property string|null $notes
 * @property string $statut actif ou annule
 * @property string|null $annule_motif
 */
class Paiement extends Model
{
    use BelongsToTenant;

    public const ACTIF = 'actif';

    public const ANNULE = 'annule';

    public const MODES = [
        'virement' => 'Virement',
        'cheque' => 'Chèque',
        'carte' => 'Carte bancaire',
        'especes' => 'Espèces',
    ];

    protected $table = 'paiements';

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'date_paiement' => 'date:Y-m-d',
        'annule_le' => 'datetime',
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
    public function saisiPar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saisi_par');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function annulePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'annule_par');
    }
}
