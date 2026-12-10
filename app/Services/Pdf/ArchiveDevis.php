<?php

namespace App\Services\Pdf;

use App\Models\Devis;
use App\Models\EnvoiDocument;
use App\Models\User;
use App\Services\Entreprise\Cgv;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Document figé à l'envoi d'un devis (lot P4, règles du 10 décembre 2026).
 *
 *  - À l'envoi, le PDF est produit une fois, rangé, et son empreinte SHA-256
 *    est enregistrée (`envois_documents`). C'est ce fichier qui est servi
 *    ensuite : il ne change plus, même si le profil de l'entreprise, les
 *    conditions générales ou la mise en page changent.
 *  - Le PDF est produit avant tout changement : si le moteur ne répond pas,
 *    l'envoi est refusé et rien n'est modifié.
 *  - À chaque lecture, l'empreinte du fichier est recalculée et comparée.
 */
class ArchiveDevis
{
    /**
     * Produit le PDF du devis tel qu'il sera une fois envoyé (sans la marque
     * « Brouillon »). Rien n'est écrit.
     *
     * @param Devis $devis
     * @return array{contenu: string, nom: string, type: string, cgv_version: int|null, cgv_validee: bool}|null
     *
     * @throws MoteurPdfIndisponible Si le moteur de PDF ne répond pas.
     */
    public function preparer(Devis $devis): ?array
    {
        $copie = Devis::query()
            ->with(['client.adresses', 'adresseChantier', 'parent', 'lots', 'lignes', 'deductions'])
            ->findOrFail($devis->getKey());
        // En mémoire seulement : la copie n'est jamais enregistrée.
        $copie->setAttribute('statut', 'envoye');

        $document = DocumentDevis::courant();
        $pages = $document->pages($copie);
        $moteur = app()->bound(MoteurPdf::class) ? app(MoteurPdf::class) : new MoteurGotenberg();
        $contenu = $moteur->rendre($pages['corps'], $pages['pied']);

        // Version des conditions générales réellement imprimée en annexe.
        $cgv = $document->donnees($copie)['cgv'] === null ? null : Cgv::courante();

        return [
            'contenu' => $contenu,
            'nom' => $document->nomDeFichier($copie),
            'type' => $copie->devis_parent_id === null ? 'devis' : 'avenant',
            'cgv_version' => $cgv?->version,
            'cgv_validee' => $cgv !== null && $cgv->valide_par !== null,
        ];
    }

    /**
     * Range le fichier et enregistre son empreinte. À appeler dans la même
     * transaction que le changement de statut.
     *
     * @param Devis $devis
     * @param array{contenu: string, nom: string, type: string, cgv_version: int|null, cgv_validee: bool} $document
     * @param User|null $auteur
     * @param list<array<string, string>> $avertissements Avertissements confirmés par l'auteur.
     * @return EnvoiDocument
     *
     * @throws RuntimeException Si le fichier ne peut pas être rangé.
     */
    public function enregistrer(Devis $devis, array $document, ?User $auteur, array $avertissements): EnvoiDocument
    {
        $empreinte = hash('sha256', $document['contenu']);
        $chemin = sprintf(
            'entreprises/%s/devis/%d/%s-%s-%s.pdf',
            $devis->tenant_id,
            $devis->getKey(),
            preg_replace('/\.pdf$/', '', $document['nom']),
            now()->format('Ymd-His'),
            substr($empreinte, 0, 8)
        );

        if (! Storage::disk()->put($chemin, $document['contenu'])) {
            throw new RuntimeException('Le document du devis ' . $devis->numero . ' n\'a pas pu être rangé.');
        }

        $envoi = new EnvoiDocument();
        $envoi->forceFill([
            'devis_id' => $devis->getKey(),
            'type' => $document['type'],
            'chemin' => $chemin,
            'nom_fichier' => $document['nom'],
            'empreinte' => $empreinte,
            'taille' => strlen($document['contenu']),
            'cgv_version' => $document['cgv_version'],
            'cgv_validee' => $document['cgv_validee'],
            'avertissements' => $avertissements === [] ? null : $avertissements,
            'envoye_par' => $auteur?->getKey(),
        ])->save();

        activity()
            ->performedOn($devis)
            ->causedBy($auteur)
            ->event('envoi_document')
            ->withProperties([
                'envoi_id' => $envoi->getKey(),
                'empreinte' => $empreinte,
                'taille' => $envoi->taille,
                'cgv_version' => $envoi->cgv_version,
                'avertissements_confirmes' => array_column($avertissements, 'code'),
            ])
            ->log(sprintf('Devis %s : document figé à l\'envoi (empreinte %s…).', $devis->numero, substr($empreinte, 0, 12)));

        return $envoi;
    }

    /**
     * @param Devis $devis
     * @return EnvoiDocument|null Le dernier document figé du devis, s'il y en a un.
     */
    public static function dernier(Devis $devis): ?EnvoiDocument
    {
        return EnvoiDocument::query()->where('devis_id', $devis->getKey())->orderByDesc('id')->first();
    }

    /**
     * @param EnvoiDocument $envoi
     * @return string|null Le fichier, ou rien s'il manque ou si son empreinte n'est plus celle enregistrée.
     */
    public static function lire(EnvoiDocument $envoi): ?string
    {
        $contenu = Storage::disk()->get($envoi->chemin);

        return is_string($contenu) && hash_equals($envoi->empreinte, hash('sha256', $contenu)) ? $contenu : null;
    }

    /**
     * @param EnvoiDocument|null $envoi
     * @return array<string, mixed>|null Ce que l'API dit d'un document figé.
     */
    public static function resume(?EnvoiDocument $envoi): ?array
    {
        return $envoi === null ? null : [
            'id' => $envoi->getKey(),
            'type' => $envoi->type,
            'nom_fichier' => $envoi->nom_fichier,
            'empreinte' => $envoi->empreinte,
            'taille' => $envoi->taille,
            'cgv_version' => $envoi->cgv_version,
            'cgv_validee' => $envoi->cgv_validee,
            'avertissements' => $envoi->avertissements ?? [],
            'envoye_par' => $envoi->envoye_par,
            'envoye_le' => $envoi->created_at?->toIso8601String(),
        ];
    }
}
