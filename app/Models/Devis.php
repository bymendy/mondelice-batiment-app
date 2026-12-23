<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Services\Devis\CalculTotauxDevis;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Un devis, rattache a un client et, le cas echeant, a une affaire.
 *
 * Table `devis` (anciennement `quotes`). Les totaux sont calcules a partir
 * des lignes (voir recalculerTotaux) et gardes dans la fiche ; ils seront
 * figes a l'envoi (lots suivants).
 *
 * Le statut est une simple colonne texte pour l'instant (« en_preparation ») ;
 * la machine a etats (App\States\Devis) y sera branchee au lot D2.
 * Le numero est attribue par un service de numerotation (lot D1) : unique
 * dans l'entreprise, absent tant qu'il n'est pas attribue.
 *
 * Avenants : `devis_parent_id` et `rang_avenant` (logique au lot D5).
 *
 * Versions (lot V1) : `version_origine_id` (premier devis du groupe, vide
 * pour lui) et `rang_version` (2, 3... ; vide pour le premier). Voir
 * App\Services\Devis\VersionsDevis.
 *
 * @property int $id
 * @property int $client_id
 * @property int|null $opportunite_id
 * @property int|null $adresse_chantier_id
 * @property int|null $devis_parent_id
 * @property int|null $rang_avenant
 * @property int|null $version_origine_id
 * @property int|null $rang_version
 * @property string|null $non_retenu_motif remplace | autre_version_acceptee
 * @property int|null $non_retenu_par_id
 * @property \Illuminate\Support\Carbon|null $non_retenu_le
 * @property string|null $numero
 * @property string|null $titre
 * @property string $statut
 * @property string $portee prive | entreprise
 * @property int|null $auteur_id
 * @property \Illuminate\Support\Carbon|null $date_devis
 * @property int $validite_jours
 * @property \Illuminate\Support\Carbon|null $date_expiration
 * @property string $total_ht
 * @property string $total_tva
 * @property string $total_ttc
 * @property \Illuminate\Support\Carbon|null $envoye_le
 * @property \Illuminate\Support\Carbon|null $accepte_le
 * @property string|null $preuve_acceptation
 * @property string|null $notes
 */
class Devis extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'devis';

    /**
     * Les totaux, le statut et les dates d'envoi et d'acceptation ne se
     * remplissent pas en masse : ils sont poses par les services.
     *
     * @var list<string>
     */
    protected $fillable = [
        'client_id',
        'opportunite_id',
        'adresse_chantier_id',
        'numero',
        'titre',
        'portee',
        'auteur_id',
        'date_devis',
        'validite_jours',
        'date_expiration',
        'notes',
    ];

    protected $casts = [
        'date_devis' => 'date',
        'date_expiration' => 'date',
        'validite_jours' => 'integer',
        'engagements_visible' => 'boolean',
        'mentions_libres_visible' => 'boolean',
        'dechets_quantite' => 'decimal:2',
        'dechets_cout_ht' => 'decimal:2',
        'acompte_pct' => 'decimal:2',
        'retenue_garantie_pct' => 'decimal:2',
        'cgv_jointes' => 'boolean',
        'rang_avenant' => 'integer',
        'rang_version' => 'integer',
        'non_retenu_le' => 'datetime',
        'total_ht' => 'decimal:2',
        'total_tva' => 'decimal:2',
        'total_ttc' => 'decimal:2',
        'envoye_le' => 'datetime',
        'accepte_le' => 'datetime',
    ];

    /**
     * Le client destinataire (meme archive).
     *
     * @return BelongsTo<Client, Devis>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    /**
     * L'affaire dont le devis decoule.
     *
     * @return BelongsTo<Opportunite, Devis>
     */
    public function opportunite(): BelongsTo
    {
        return $this->belongsTo(Opportunite::class, 'opportunite_id');
    }

    /**
     * L'adresse du chantier.
     *
     * @return BelongsTo<Adresse, Devis>
     */
    public function adresseChantier(): BelongsTo
    {
        return $this->belongsTo(Adresse::class, 'adresse_chantier_id')->withTrashed();
    }

    /**
     * L'auteur du devis.
     *
     * @return BelongsTo<User, Devis>
     */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auteur_id');
    }

    /**
     * Le devis d'origine d'un avenant.
     *
     * @return BelongsTo<Devis, Devis>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'devis_parent_id');
    }

    /**
     * Les avenants de ce devis.
     *
     * @return HasMany<Devis>
     */
    public function avenants(): HasMany
    {
        return $this->hasMany(self::class, 'devis_parent_id')->orderBy('rang_avenant');
    }

    /**
     * @return HasMany<LotDevis>
     */
    public function lots(): HasMany
    {
        return $this->hasMany(LotDevis::class)->orderBy('ordre')->orderBy('id');
    }

    /**
     * @return HasMany<LigneDevis>
     */
    public function lignes(): HasMany
    {
        return $this->hasMany(LigneDevis::class)->orderBy('ordre')->orderBy('id');
    }

    /**
     * Remises du devis : par lot (lot_id renseigne) ou globales (lot_id vide).
     *
     * @return HasMany<DeductionDevis>
     */
    public function deductions(): HasMany
    {
        return $this->hasMany(DeductionDevis::class)->orderBy('ordre')->orderBy('id');
    }

    /**
     * Recalcule les totaux depuis les lignes et les enregistre.
     *
     * @return array<string, mixed> Le detail du calcul (voir CalculTotauxDevis).
     */
    public function recalculerTotaux(): array
    {
        $resultat = (new CalculTotauxDevis())->calculer($this->lignes()->get(), $this->deductions()->get());

        $this->forceFill([
            'total_ht' => $resultat['total_ht'],
            'total_tva' => $resultat['total_tva'],
            'total_ttc' => $resultat['total_ttc'],
        ])->save();

        return $resultat;
    }

    /**
     * Tâche 3.14, lot C : un nouveau devis reprend la retenue de garantie
     * habituelle de l'entreprise ; un avenant reprend celle de son devis
     * d'origine, avec son type de marché. Une valeur déjà posée est gardée.
     * Changer le réglage de l'entreprise ne touche jamais un devis déjà créé.
     *
     * @return void
     */
    protected static function booted(): void
    {
        static::creating(function (self $devis): void {
            if (array_key_exists('retenue_garantie_pct', $devis->getAttributes()) || ! tenant_id()) {
                return;
            }
            if ($devis->devis_parent_id !== null) {
                $origine = self::withTrashed()->find($devis->devis_parent_id);
                if ($origine !== null) {
                    $devis->retenue_garantie_pct = $origine->retenue_garantie_pct ?? 0;
                    $devis->type_marche = $origine->type_marche ?? 'prive';
                }

                return;
            }
            $taux = \App\Services\Entreprise\ProfilEntreprise::conditions()->retenue_garantie_pct;
            if ($taux !== null && (float) $taux > 0) {
                $devis->retenue_garantie_pct = $taux;
            }
        });
    }
}
