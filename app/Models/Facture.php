<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Une facture (tâche 3.14, lot A, règles du 21 décembre 2026).
 *
 * Trois types : la facture d'acompte (le pourcentage d'acompte du devis), la
 * facture de situation (les travaux de la période, moins l'acompte au
 * prorata) et l'avoir (qui annule une facture émise). La dernière facture de
 * situation, à 100 %, est la facture de solde.
 *
 * Un brouillon se modifie et se supprime ; il n'a pas de numéro. La
 * validation donne le numéro, la date et l'échéance, et fige la facture. Une
 * facture émise ne se modifie plus : elle se corrige par un avoir.
 *
 * Rien ne se remplit par formulaire : tout est posé par GestionFactures.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $chantier_id
 * @property int $devis_id Le devis d'origine du chantier.
 * @property int $client_id
 * @property int|null $situation_id
 * @property int|null $facture_origine_id Pour un avoir : la facture annulée.
 * @property string $type acompte, situation ou avoir
 * @property string $statut brouillon, emise, payee ou annulee
 * @property string|null $numero FA2026-0001, ou AV2026-0001 pour un avoir.
 * @property \Illuminate\Support\Carbon|null $date_facture
 * @property \Illuminate\Support\Carbon|null $echeance_le
 * @property string|null $acompte_pct
 * @property string $travaux_ht
 * @property string $travaux_tva
 * @property string $travaux_ttc
 * @property string $acompte_deduit_ht
 * @property string $acompte_deduit_tva
 * @property string $acompte_deduit_ttc
 * @property string $total_ht
 * @property string $total_tva
 * @property string $total_ttc
 * @property array<int, array<string, float>>|null $detail_tva
 * @property array<string, mixed>|null $client_fige
 * @property array<string, mixed>|null $adresse_chantier_figee
 * @property string|null $motif
 * @property string $montant_regle Lot B : la somme des paiements actifs.
 * @property \Illuminate\Support\Carbon|null $payee_le Lot B : la date du paiement qui a soldé la facture.
 * @property bool $litige Lot B : facture contestée ; ses rappels sont suspendus.
 * @property int $rappel_niveau Lot B : le dernier rappel de règlement envoyé, de 0 à 4.
 * @property string|null $notes
 */
class Facture extends Model
{
    use BelongsToTenant;

    public const ACOMPTE = 'acompte';

    public const SITUATION = 'situation';

    public const AVOIR = 'avoir';

    public const TYPES = [
        self::ACOMPTE => 'Facture d\'acompte',
        self::SITUATION => 'Facture de situation',
        self::AVOIR => 'Avoir',
    ];

    public const BROUILLON = 'brouillon';

    public const EMISE = 'emise';

    public const PAYEE = 'payee';

    public const ANNULEE = 'annulee';

    public const STATUTS = [
        self::BROUILLON => 'Brouillon',
        self::EMISE => 'Émise',
        self::PAYEE => 'Payée',
        self::ANNULEE => 'Annulée',
    ];

    protected $table = 'factures';

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'date_facture' => 'date:Y-m-d',
        'echeance_le' => 'date:Y-m-d',
        'detail_tva' => 'array',
        'client_fige' => 'array',
        'adresse_chantier_figee' => 'array',
        'validee_le' => 'datetime',
        'annulee_le' => 'datetime',
        // Lot B : le règlement, le litige et les rappels.
        'payee_le' => 'date:Y-m-d',
        'litige' => 'boolean',
        'litige_le' => 'datetime',
        'rappel_niveau' => 'integer',
        'rappel_le' => 'date:Y-m-d',
    ];

    /**
     * @return BelongsTo<Chantier, $this>
     */
    public function chantier(): BelongsTo
    {
        return $this->belongsTo(Chantier::class, 'chantier_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Devis, $this>
     */
    public function devis(): BelongsTo
    {
        return $this->belongsTo(Devis::class, 'devis_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id')->withTrashed();
    }

    /**
     * @return BelongsTo<SituationTravaux, $this>
     */
    public function situation(): BelongsTo
    {
        return $this->belongsTo(SituationTravaux::class, 'situation_id');
    }

    /**
     * Pour un avoir : la facture qu'il annule.
     *
     * @return BelongsTo<Facture, $this>
     */
    public function factureOrigine(): BelongsTo
    {
        return $this->belongsTo(self::class, 'facture_origine_id');
    }

    /**
     * L'avoir qui annule cette facture, s'il y en a un.
     *
     * @return HasOne<Facture, $this>
     */
    public function avoir(): HasOne
    {
        return $this->hasOne(self::class, 'facture_origine_id');
    }

    /**
     * Tâche 3.14, lot D2 : l'original figé de la facture, s'il existe.
     *
     * @return HasOne<FactureDocument, $this>
     */
    public function documentOriginal(): HasOne
    {
        return $this->hasOne(FactureDocument::class, 'facture_id')->where('type', FactureDocument::ORIGINAL);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cree_par');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function valideePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validee_par');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function annuleePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'annulee_par');
    }

    /**
     * Lot B : les paiements de la facture, annulés compris, du plus ancien au plus récent.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<Paiement, $this>
     */
    public function paiements(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Paiement::class, 'facture_id')->orderBy('date_paiement')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function litigePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'litige_par');
    }
}
