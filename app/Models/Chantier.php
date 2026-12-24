<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Un chantier (tâche 3.8, lots C1 et C2, règles du 11 décembre 2026).
 *
 * Dossier central de l'application : les commandes, le planning, les
 * situations, les factures et le service après-vente s'y rattachent.
 *
 *  - Le client et l'adresse du chantier sont obligatoires ; le devis est
 *    facultatif (dépannage, chantier commencé avant l'application).
 *  - Un seul chantier par devis d'origine ; les avenants du devis
 *    appartiennent au même chantier.
 *  - Le montant du marché n'est pas enregistré ici : il se calcule à partir
 *    du devis accepté et de ses avenants acceptés (MarcheDevis).
 *  - Un chantier est visible de toute l'entreprise, selon les droits : il
 *    n'y a pas de chantier privé.
 *  - Le numéro (CH2026-0001) est attribué à la création et n'est jamais
 *    réutilisé. La suppression est douce.
 *
 *  - Le statut ne se modifie pas directement : il change par
 *    ChangementStatutChantier, qui contrôle le passage, pose les dates et
 *    écrit l'historique (lot C2).
 *
 * `tenant_id`, `numero`, `statut`, `cree_par` et les données de la réception
 * ne se remplissent pas par formulaire : ils sont posés par l'application.
 *
 * @property int $id
 * @property string|null $numero
 * @property string $statut
 * @property string $titre
 * @property int $client_id
 * @property int|null $adresse_chantier_id
 * @property int|null $opportunite_id
 * @property int|null $devis_id
 * @property int|null $responsable_id
 * @property int|null $cree_par
 * @property \Illuminate\Support\Carbon|null $debut_prevu_le
 * @property \Illuminate\Support\Carbon|null $fin_prevue_le
 * @property \Illuminate\Support\Carbon|null $debut_reel_le
 * @property \Illuminate\Support\Carbon|null $fin_reelle_le
 * @property \Illuminate\Support\Carbon|null $receptionne_le
 * @property \Illuminate\Support\Carbon|null $solde_le
 * @property \Illuminate\Support\Carbon|null $statut_change_le
 * @property bool|null $reception_avec_reserves
 * @property string|null $reserves
 * @property \Illuminate\Support\Carbon|null $reserves_levees_le
 * @property string|null $notes
 */
class Chantier extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'chantiers';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'titre',
        'client_id',
        'adresse_chantier_id',
        'opportunite_id',
        'devis_id',
        'responsable_id',
        'debut_prevu_le',
        'fin_prevue_le',
        'debut_reel_le',
        'fin_reelle_le',
        'notes',
    ];

    protected $attributes = [
        'statut' => 'cree',
    ];

    protected $casts = [
        'debut_prevu_le' => 'date:Y-m-d',
        'fin_prevue_le' => 'date:Y-m-d',
        'debut_reel_le' => 'date:Y-m-d',
        'fin_reelle_le' => 'date:Y-m-d',
        // La réception est un jour, pas une heure.
        'receptionne_le' => 'date:Y-m-d',
        'solde_le' => 'datetime',
        'statut_change_le' => 'datetime',
        'reception_avec_reserves' => 'boolean',
        'reserves_levees_le' => 'date:Y-m-d',
        // Tâche 3.15, lot A : la libération de la retenue de garantie.
        'retenue_liberee_le' => 'date:Y-m-d',
        'retenue_opposition' => 'boolean',
        'retenue_opposition_le' => 'datetime',
        'retenue_opposition_levee_le' => 'date:Y-m-d',
        // Tâche 3.15, lot B : la fin de parfait achèvement pour laquelle l'alerte est déjà partie.
        'garantie_alerte_pour' => 'date:Y-m-d',
    ];

    /**
     * Le client du chantier (même archivé).
     *
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    /**
     * L'adresse du chantier (même archivée).
     *
     * @return BelongsTo<Adresse, $this>
     */
    public function adresseChantier(): BelongsTo
    {
        return $this->belongsTo(Adresse::class, 'adresse_chantier_id')->withTrashed();
    }

    /**
     * L'affaire du pipeline commercial.
     *
     * @return BelongsTo<Opportunite, $this>
     */
    public function opportunite(): BelongsTo
    {
        return $this->belongsTo(Opportunite::class, 'opportunite_id')->withTrashed();
    }

    /**
     * Le devis d'origine, s'il y en a un.
     *
     * @return BelongsTo<Devis, $this>
     */
    public function devis(): BelongsTo
    {
        return $this->belongsTo(Devis::class, 'devis_id')->withTrashed();
    }

    /**
     * Le conducteur de travaux responsable.
     *
     * @return BelongsTo<User, $this>
     */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cree_par');
    }

    /**
     * L'historique des statuts, du plus ancien au plus récent.
     *
     * @return HasMany<ChantierStatut, $this>
     */
    public function historiqueStatuts(): HasMany
    {
        return $this->hasMany(ChantierStatut::class, 'chantier_id')->orderBy('id');
    }
}
