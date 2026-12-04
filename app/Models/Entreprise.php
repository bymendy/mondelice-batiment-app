<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Profil de l'entreprise (lot P1) : coordonnées et mentions légales
 * imprimées sur ses documents. Une seule ligne par entreprise.
 *
 * Pays, monnaie, fuseau et langue préparent l'international (décision du
 * 4 décembre 2026) : France, euro, Europe/Paris et français par défaut.
 *
 * @property string|null $raison_sociale
 * @property string $pays Code ISO à deux lettres.
 * @property string $monnaie Code ISO à trois lettres.
 * @property string $regime_tva
 */
class Entreprise extends Model
{
    use BelongsToTenant;

    public const REGIMES_TVA = ['normal', 'franchise', 'autoliquidation', 'association'];

    /**
     * Champs modifiables par l'API.
     *
     * @var list<string>
     */
    public const CHAMPS = [
        'raison_sociale', 'forme_juridique', 'capital', 'adresse', 'code_postal', 'ville', 'pays',
        'telephone', 'telephone_2', 'email', 'site_web', 'identifiant', 'registre', 'code_ape',
        'tva_intracom', 'regime_tva', 'monnaie', 'fuseau', 'langue',
        'mediateur_nom', 'mediateur_site', 'mediateur_adresse',
    ];

    protected $table = 'entreprises';

    protected $fillable = self::CHAMPS;

    protected $casts = ['capital' => 'decimal:2'];

    /**
     * Valeurs d'une entreprise qui n'a encore rien saisi.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'pays' => 'FR',
        'regime_tva' => 'normal',
        'monnaie' => 'EUR',
        'fuseau' => 'Europe/Paris',
        'langue' => 'fr',
    ];
}
