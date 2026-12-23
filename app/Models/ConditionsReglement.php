<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Conditions de règlement de l'entreprise (lot P1). Une seule ligne par
 * entreprise. L'IBAN n'est lisible en entier qu'avec `parametres.gerer`.
 *
 * @property array<int, string>|null $modes
 * @property string|null $iban
 */
class ConditionsReglement extends Model
{
    use BelongsToTenant;

    public const MODES = ['virement', 'cheque', 'carte', 'especes'];

    public const TYPES_DELAI = ['net', 'fin_de_mois'];

    /**
     * @var list<string>
     */
    public const CHAMPS = [
        'modes', 'iban', 'bic', 'ordre_cheque', 'delai_jours', 'type_delai', 'taux_penalites',
        'indemnite_recouvrement', 'mention_escompte', 'acompte_pct',
        // Lot P3b : valeurs lues par les variables des conditions générales.
        'indice_revision', 'delai_paiement_acompte', 'majoration_impaye_pct',
        'indemnite_annulation_pct', 'tribunal_competent', 'tarif_regie',
        // Tâche 3.14, lot C : la retenue de garantie habituelle (0 à 5 % ; vide ou 0 : pas de retenue) et sa base (ht ou ttc).
        'retenue_garantie_pct', 'retenue_garantie_base',
    ];

    protected $table = 'conditions_reglement';

    protected $fillable = self::CHAMPS;

    protected $casts = [
        'modes' => 'array',
        'delai_jours' => 'integer',
        'taux_penalites' => 'decimal:2',
        'indemnite_recouvrement' => 'decimal:2',
        'acompte_pct' => 'decimal:2',
        'retenue_garantie_pct' => 'decimal:2',
        'majoration_impaye_pct' => 'decimal:2',
        'indemnite_annulation_pct' => 'decimal:2',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['type_delai' => 'net'];

    /**
     * IBAN masqué : le pays, puis les quatre derniers caractères.
     *
     * @param string|null $iban
     * @return string|null
     */
    public static function masquer(?string $iban): ?string
    {
        if ($iban === null || $iban === '') {
            return null;
        }

        return substr($iban, 0, 2) . '** **** ' . substr($iban, -4);
    }
}
