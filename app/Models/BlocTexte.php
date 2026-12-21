<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Bloc de texte de l'entreprise, imprimé sur ses devis (lot P3a) :
 * « Nos engagements », mentions libres, gestion des déchets.
 *
 * Un seul bloc de chaque type par entreprise. « Nos engagements » et les
 * mentions libres acceptent la mise en forme et la couleur (TexteEnrichi,
 * 21 décembre 2026). La gestion des déchets est du texte simple : les retours
 * à la ligne sont gardés, rien d'autre n'est interprété.
 *
 * @property int $id
 * @property string $type engagements | mentions_libres | dechets
 * @property string|null $contenu
 * @property string $position debut | fin (utile pour « Nos engagements »)
 */
class BlocTexte extends Model
{
    use BelongsToTenant;

    public const ENGAGEMENTS = 'engagements';

    public const MENTIONS_LIBRES = 'mentions_libres';

    public const DECHETS = 'dechets';

    public const TYPES = [self::ENGAGEMENTS, self::MENTIONS_LIBRES, self::DECHETS];

    public const POSITIONS = ['debut', 'fin'];

    /** Blocs qui acceptent la mise en forme. La gestion des déchets est une mention à caractère légal : texte simple. */
    public const MISE_EN_FORME = [self::ENGAGEMENTS, self::MENTIONS_LIBRES];

    /** Longueur maximale d'un bloc, en caractères. */
    public const LONGUEUR_MAX = 4000;

    protected $table = 'blocs_texte';

    protected $fillable = ['type', 'contenu', 'position'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['position' => 'fin'];
}
