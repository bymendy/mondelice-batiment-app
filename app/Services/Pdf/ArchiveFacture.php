<?php

namespace App\Services\Pdf;

use App\Models\Facture;
use App\Models\FactureDocument;
use App\Models\User;
use App\Support\OrigineAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * L'original figé d'une facture (tâche 3.14, lot D2, règles du 27 décembre 2026).
 *
 *  - Une facture émise, ou un avoir, a un seul original : le PDF est fabriqué
 *    une fois, rangé, et son empreinte SHA-256 est enregistrée. C'est ce
 *    fichier qui est servi ensuite : il ne change plus, même si le profil de
 *    l'entreprise, les textes ou la mise en page changent.
 *  - Il est figé à la première demande de PDF réussie après la validation,
 *    ou par le rattrapage automatique (commande factures:figer).
 *  - La validation d'une facture n'attend jamais le moteur de PDF : s'il ne
 *    répond pas, rien n'est figé et la demande suivante réessaie.
 *  - À chaque lecture, l'empreinte du fichier est recalculée et comparée.
 *  - Un brouillon n'est jamais figé.
 */
class ArchiveFacture
{
    /** Nom de la règle dans le journal, quand l'original est figé par le rattrapage automatique. */
    public const REGLE = 'facture_original';

    /**
     * @param Facture $facture
     * @return FactureDocument|null L'original figé de la facture, s'il existe.
     */
    public static function original(Facture $facture): ?FactureDocument
    {
        return FactureDocument::query()
            ->where('facture_id', $facture->getKey())
            ->where('type', FactureDocument::ORIGINAL)
            ->first();
    }

    /**
     * Fige l'original d'une facture émise, s'il ne l'est pas déjà.
     *
     * @param Facture $facture Une facture qui n'est pas un brouillon.
     * @param User|null $auteur Rien : l'application (rattrapage automatique).
     * @return FactureDocument L'original, qu'il vienne d'être figé ou qu'il l'ait été avant.
     *
     * @throws MoteurPdfIndisponible Si le moteur de PDF ne répond pas : rien n'est figé.
     * @throws RuntimeException Si la facture est un brouillon, ou si le fichier ne peut pas être rangé.
     */
    public function figer(Facture $facture, ?User $auteur): FactureDocument
    {
        if ((string) $facture->statut === Facture::BROUILLON) {
            throw new RuntimeException('Un brouillon de facture ne se fige pas.');
        }
        $existant = self::original($facture);
        if ($existant !== null) {
            return $existant;
        }

        // Le PDF est fabriqué avant toute écriture : si le moteur ne répond pas, rien n'est modifié.
        $modele = Facture::query()
            ->with(['chantier.adresseChantier', 'devis', 'client.adresses', 'situation', 'factureOrigine'])
            ->findOrFail($facture->getKey());
        $document = DocumentFacture::courant();
        $pages = $document->pages($modele);
        $moteur = app()->bound(MoteurPdf::class) ? app(MoteurPdf::class) : new MoteurGotenberg();
        $contenu = $moteur->rendre($pages['corps'], $pages['pied']);
        $nom = $document->nomDeFichier($modele);
        $empreinte = hash('sha256', $contenu);

        return DB::transaction(function () use ($modele, $auteur, $contenu, $nom, $empreinte): FactureDocument {
            // Deux demandes en même temps : la seconde attend ici, puis trouve l'original de la première.
            Facture::query()->whereKey($modele->getKey())->lockForUpdate()->first();
            $existant = self::original($modele);
            if ($existant !== null) {
                return $existant;
            }

            $chemin = sprintf(
                'entreprises/%s/factures/%d/%s-%s-%s.pdf',
                $modele->tenant_id,
                $modele->getKey(),
                preg_replace('/\.pdf$/', '', $nom),
                now()->format('Ymd-His'),
                substr($empreinte, 0, 8)
            );
            if (! Storage::disk()->put($chemin, $contenu)) {
                throw new RuntimeException('L\'original de la facture ' . $modele->numero . ' n\'a pas pu être rangé.');
            }

            $original = new FactureDocument();
            $original->forceFill([
                'facture_id' => $modele->getKey(),
                'type' => FactureDocument::ORIGINAL,
                'chemin' => $chemin,
                'nom_fichier' => $nom,
                'empreinte' => $empreinte,
                'taille' => strlen($contenu),
                'fige_par' => $auteur?->getKey(),
            ])->save();

            // Figé par le rattrapage automatique : l'entrée du journal est marquée « système », sans auteur.
            $ecrire = fn () => activity()
                ->performedOn($modele)
                ->causedBy($auteur)
                ->event('facture_figee')
                ->withProperties([
                    'chantier_id' => (int) $modele->chantier_id,
                    'type' => (string) $modele->type,
                    'numero' => $modele->numero,
                    'statut' => (string) $modele->statut,
                    'document_id' => $original->getKey(),
                    'empreinte' => $empreinte,
                    'taille' => $original->taille,
                ])
                ->log(sprintf('Facture %s : original figé (empreinte %s…).', $modele->numero, substr($empreinte, 0, 12)));
            $auteur === null ? OrigineAction::systeme(self::REGLE, $ecrire) : $ecrire();

            return $original;
        });
    }

    /**
     * @param FactureDocument $original
     * @return string|null Le fichier, ou rien s'il manque ou si son empreinte n'est plus celle enregistrée.
     */
    public static function lire(FactureDocument $original): ?string
    {
        $contenu = Storage::disk()->get($original->chemin);

        return is_string($contenu) && hash_equals($original->empreinte, hash('sha256', $contenu)) ? $contenu : null;
    }

    /**
     * @param FactureDocument|null $original
     * @return array<string, mixed>|null Ce que l'API dit d'un original figé.
     */
    public static function resume(?FactureDocument $original): ?array
    {
        return $original === null ? null : [
            'id' => $original->getKey(),
            'nom_fichier' => $original->nom_fichier,
            'empreinte' => $original->empreinte,
            'taille' => $original->taille,
            'fige_par' => $original->fige_par,
            'fige_le' => $original->created_at?->toIso8601String(),
        ];
    }
}
