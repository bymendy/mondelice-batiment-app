<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Un outil, suivi à l'unité (tâche 3.10, lot A5, règles du 16 décembre 2026).
 *
 * Une fourniture se compte et se consomme ; un outil se suit un par un : où
 * il est, qui l'a, dans quel état. Le petit outillage ne se suit pas ici :
 * s'il faut le compter, il passe par le stock.
 *
 * `etat` et `place` ne se changent pas par la modification de la fiche : ils
 * changent par un événement (GestionOutils), qui garde l'historique.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string|null $numero Numéro interne, OU-0001.
 * @property string $designation
 * @property string|null $marque
 * @property string|null $modele
 * @property string|null $numero_serie Unique dans l'entreprise.
 * @property string|null $categorie
 * @property \Illuminate\Support\Carbon|null $date_achat
 * @property string|null $prix_achat_ht
 * @property int|null $fournisseur_id
 * @property int|null $commande_fournisseur_ligne_id Ligne de commande d'où vient la fiche.
 * @property string|null $notes
 * @property string $etat en_service | en_panne | en_reparation | perdu | rebut
 * @property string $place depot | chantier | personne | reparation
 * @property int|null $chantier_id
 * @property int|null $detenteur_id
 * @property string|null $reparateur
 * @property int|null $controle_periodicite_mois
 * @property \Illuminate\Support\Carbon|null $prochain_controle_le
 * @property int|null $cree_par
 */
class Outil extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    public const EN_SERVICE = 'en_service';

    public const EN_PANNE = 'en_panne';

    public const EN_REPARATION = 'en_reparation';

    public const PERDU = 'perdu';

    public const REBUT = 'rebut';

    public const ETATS = [
        self::EN_SERVICE => 'En service',
        self::EN_PANNE => 'En panne',
        self::EN_REPARATION => 'En réparation',
        self::PERDU => 'Perdu ou volé',
        self::REBUT => 'Mis au rebut',
    ];

    public const DEPOT = 'depot';

    public const CHANTIER = 'chantier';

    public const PERSONNE = 'personne';

    public const REPARATION = 'reparation';

    public const PLACES = [
        self::DEPOT => 'Au dépôt',
        self::CHANTIER => 'Sur un chantier',
        self::PERSONNE => 'Chez une personne',
        self::REPARATION => 'En réparation',
    ];

    /** Un outil perdu ou mis au rebut n'est plus à l'inventaire ; sa fiche reste. */
    public const HORS_INVENTAIRE = [self::PERDU, self::REBUT];

    protected $table = 'outils';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'designation',
        'marque',
        'modele',
        'numero_serie',
        'categorie',
        'date_achat',
        'prix_achat_ht',
        'fournisseur_id',
        'notes',
        'controle_periodicite_mois',
        'prochain_controle_le',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'date_achat' => 'date:Y-m-d',
        'prix_achat_ht' => 'decimal:2',
        'prochain_controle_le' => 'date:Y-m-d',
        'controle_periodicite_mois' => 'integer',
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
     * @return BelongsTo<User, $this>
     */
    public function detenteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'detenteur_id');
    }

    /**
     * @return BelongsTo<CommandeFournisseurLigne, $this>
     */
    public function ligneCommande(): BelongsTo
    {
        return $this->belongsTo(CommandeFournisseurLigne::class, 'commande_fournisseur_ligne_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cree_par');
    }

    /**
     * L'historique de l'outil, du plus ancien au plus récent.
     *
     * @return HasMany<OutilEvenement, $this>
     */
    public function evenements(): HasMany
    {
        return $this->hasMany(OutilEvenement::class, 'outil_id')->orderBy('id');
    }

    /**
     * @return bool L'outil compte-t-il dans l'inventaire ?
     */
    public function aLInventaire(): bool
    {
        return ! in_array((string) $this->etat, self::HORS_INVENTAIRE, true);
    }
}
