<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Une commande fournisseur, ou bon de commande (tâche 3.10, lot A1, règles du
 * 15 décembre 2026). Remplace le modèle `PurchaseOrder` de la Phase 1.
 *
 *  - Le fournisseur est obligatoire ; le chantier est facultatif (outillage,
 *    consommables d'atelier). Une commande concerne un seul chantier au plus.
 *  - Les totaux (HT, TVA, TTC) ne se saisissent pas : ils se calculent à
 *    partir des lignes (`recalculerTotaux()`).
 *  - Une commande est visible de toute l'entreprise, selon les droits : il
 *    n'y a pas de commande privée.
 *  - Le numéro (BC2026-0001) est attribué à la création et n'est jamais
 *    réutilisé. La suppression est douce.
 *
 * `tenant_id`, `numero`, `statut`, les totaux et `cree_par` ne se remplissent
 * pas par formulaire : ils sont posés par l'application.
 *
 * Lot A2 : le statut change par CycleCommande (commander, rouvrir, annuler,
 * recevoir, solder le reliquat). Une commande passée est figée.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string|null $numero
 * @property string $statut
 * @property int $fournisseur_id
 * @property int|null $chantier_id
 * @property \Illuminate\Support\Carbon|null $commandee_le
 * @property \Illuminate\Support\Carbon|null $livraison_prevue_le
 * @property \Illuminate\Support\Carbon|null $recue_le
 * @property string|null $lieu_livraison
 * @property string|null $reference_fournisseur Numéro de la commande chez le fournisseur.
 * @property string $total_ht
 * @property string $total_tva
 * @property string $total_ttc
 * @property string|null $notes
 * @property int|null $cree_par
 * @property \Illuminate\Support\Carbon|null $statut_change_le
 * @property string|null $annulee_motif
 * @property \Illuminate\Support\Carbon|null $reliquat_solde_le
 * @property string|null $reliquat_motif
 */
class CommandeFournisseur extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'commandes_fournisseur';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'fournisseur_id',
        'chantier_id',
        'commandee_le',
        'livraison_prevue_le',
        'lieu_livraison',
        'reference_fournisseur',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $attributes = ['statut' => 'brouillon'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'commandee_le' => 'date:Y-m-d',
        'livraison_prevue_le' => 'date:Y-m-d',
        'recue_le' => 'datetime',
        'statut_change_le' => 'datetime',
        'reliquat_solde_le' => 'datetime',
        'total_ht' => 'decimal:2',
        'total_tva' => 'decimal:2',
        'total_ttc' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<Fournisseur, $this>
     */
    public function fournisseur(): BelongsTo
    {
        return $this->belongsTo(Fournisseur::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Chantier, $this>
     */
    public function chantier(): BelongsTo
    {
        return $this->belongsTo(Chantier::class)->withTrashed();
    }

    /**
     * @return HasMany<CommandeFournisseurLigne, $this>
     */
    public function lignes(): HasMany
    {
        return $this->hasMany(CommandeFournisseurLigne::class, 'commande_fournisseur_id')->orderBy('ordre')->orderBy('id');
    }

    /**
     * Les réceptions, de la plus ancienne à la plus récente (annulées comprises).
     *
     * @return HasMany<ReceptionCommande, $this>
     */
    public function receptions(): HasMany
    {
        return $this->hasMany(ReceptionCommande::class, 'commande_fournisseur_id')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cree_par');
    }

    /**
     * Recalcule et enregistre les totaux à partir des lignes. La TVA se
     * calcule par taux, sur le total HT des lignes de ce taux.
     *
     * @return void
     */
    public function recalculerTotaux(): void
    {
        $parTaux = [];
        foreach ($this->lignes()->get(['total_ht', 'taux_tva']) as $ligne) {
            $taux = number_format((float) $ligne->taux_tva, 2, '.', '');
            $parTaux[$taux] = ($parTaux[$taux] ?? 0.0) + (float) $ligne->total_ht;
        }

        $ht = 0.0;
        $tva = 0.0;
        foreach ($parTaux as $taux => $base) {
            $ht += $base;
            $tva += round($base * ((float) $taux) / 100, 2);
        }

        $this->forceFill([
            'total_ht' => round($ht, 2),
            'total_tva' => round($tva, 2),
            'total_ttc' => round($ht + $tva, 2),
        ])->save();
    }
}
