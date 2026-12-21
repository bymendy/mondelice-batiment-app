<?php

namespace App\Console\Commands;

use App\Models\Adresse;
use App\Models\Assurance;
use App\Models\Client;
use App\Models\ConditionsReglement;
use App\Models\DeductionDevis;
use App\Models\Devis;
use App\Models\Entreprise;
use App\Models\LigneDevis;
use App\Models\LotDevis;
use App\Services\Pdf\DocumentDevis;
use App\Services\Pdf\MoteurGotenberg;
use App\Services\Pdf\MoteurPdf;
use App\Services\Pdf\MoteurPdfIndisponible;
use Illuminate\Console\Command;

/**
 * Produit un devis d'exemple en PDF (lot P2) : sert à vérifier que le moteur
 * de PDF répond et à regarder la mise en page.
 *
 * Rien n'est lu ni écrit en base : l'entreprise, le client et les lignes
 * sont inventés ici.
 */
class PdfExempleCommand extends Command
{
    protected $signature = 'pdf:exemple {--sortie=storage/app/exemple-devis.pdf : Fichier à écrire} {--lignes=12 : Nombre de lignes du lot principal}';

    protected $description = 'Produit un devis d\'exemple en PDF, pour vérifier le moteur de PDF et la mise en page';

    /**
     * @return int
     */
    public function handle(): int
    {
        $document = new DocumentDevis($this->entreprise(), $this->conditions(), collect([$this->assurance()]), $this->logo(), [
            'engagements' => ['contenu' => "Un interlocuteur unique du premier rendez-vous à la réception des travaux.\nUn chantier nettoyé chaque soir.\nDes délais annoncés et tenus.", 'position' => 'fin'],
            'mentions_libres' => ['contenu' => 'Les travaux commencent dans les quatre semaines qui suivent la réception de l\'acompte.', 'position' => 'fin'],
            'dechets' => ['contenu' => 'Les déchets sont triés sur le chantier, puis déposés à la déchetterie professionnelle de Lyon 9e.', 'position' => 'fin'],
        ], [
            ['nom' => 'Qualibat', 'numero' => 'E-123456', 'visuel' => null],
            ['nom' => 'RGE', 'numero' => null, 'visuel' => $this->logo()],
        ], ['version' => 3, 'clauses' => \App\Services\Entreprise\Cgv::modele('fr')]);
        $pages = $document->pages($this->devis(max(1, (int) $this->option('lignes'))));

        $moteur = app()->bound(MoteurPdf::class) ? app(MoteurPdf::class) : new MoteurGotenberg();
        try {
            $pdf = $moteur->rendre($pages['corps'], $pages['pied']);
        } catch (MoteurPdfIndisponible $erreur) {
            $this->error('Le moteur de PDF ne répond pas : ' . $erreur->getMessage());
            if ($erreur->getPrevious() !== null) {
                $this->line($erreur->getPrevious()->getMessage());
            }

            return self::FAILURE;
        }

        $sortie = base_path((string) $this->option('sortie'));
        file_put_contents($sortie, $pdf);
        $this->info(sprintf('PDF écrit : %s (%d Ko).', $sortie, (int) ceil(strlen($pdf) / 1024)));

        return self::SUCCESS;
    }

    private function entreprise(): Entreprise
    {
        return (new Entreprise())->forceFill([
            'raison_sociale' => 'Dupont Rénovation', 'forme_juridique' => 'SARL', 'capital' => 10000,
            'adresse' => '12 rue des Lilas', 'code_postal' => '75011', 'ville' => 'Paris',
            'telephone' => '01 02 03 04 05', 'email' => 'contact@dupont-renovation.test',
            'mediateur_nom' => 'Médiateur du Bâtiment (exemple)', 'mediateur_site' => 'mediateur.exemple.test',
            'identifiant' => '73282932000074', 'registre' => 'RCS Paris 732 829 320', 'code_ape' => '4120A',
            'tva_intracom' => 'FR44732829320',
        ]);
    }

    private function conditions(): ConditionsReglement
    {
        return (new ConditionsReglement())->forceFill([
            'modes' => ['virement', 'cheque'], 'ordre_cheque' => 'Dupont Rénovation', 'delai_jours' => 30,
            'iban' => 'FR7630006000011234567890189', 'bic' => 'DEMOFRPPXXX',
            'type_delai' => 'net', 'taux_penalites' => 12, 'indemnite_recouvrement' => 40, 'acompte_pct' => 30,
            'indice_revision' => 'l\'indice BT01', 'delai_paiement_acompte' => 'comptant', 'majoration_impaye_pct' => 10,
            'indemnite_annulation_pct' => 10, 'tarif_regie' => '55,00 € HT de l\'heure',
        ]);
    }

    private function assurance(): Assurance
    {
        return (new Assurance())->forceFill([
            'type' => Assurance::DECENNALE, 'assureur' => 'Assurances du Bâtiment',
            'numero_contrat' => 'DEC-2026-118', 'zone' => 'France métropolitaine',
        ]);
    }

    /**
     * @return string Petit logo dessiné ici, pour l'exemple.
     */
    private function logo(): string
    {
        $image = imagecreatetruecolor(140, 140);
        imagefill($image, 0, 0, imagecolorallocate($image, 31, 58, 95));
        imagefilledpolygon($image, [30, 100, 70, 35, 110, 100], imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }

    /**
     * @param int $nombre Nombre de lignes du lot principal.
     * @return Devis
     */
    private function devis(int $nombre): Devis
    {
        $adresse = fn (array $champs): Adresse => (new Adresse())->forceFill($champs);
        $client = (new Client())->forceFill(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
        $client->setRelation('adresses', collect([
            $adresse(['type' => 'facturation', 'ligne1' => '8 avenue de la République', 'code_postal' => '69003', 'ville' => 'Lyon', 'pays' => 'France']),
        ]));

        $lot = fn (int $id, string $libelle): LotDevis => (new LotDevis())->forceFill(['id' => $id, 'type' => 'lot', 'libelle' => $libelle, 'ordre' => $id]);
        $ligne = fn (int $ordre, ?int $lotId, array $champs): LigneDevis => (new LigneDevis())->forceFill(array_merge([
            'id' => $ordre, 'lot_id' => $lotId, 'ordre' => $ordre, 'unite' => 'u', 'taux_tva' => 10, 'remise_pct' => 0,
        ], $champs));

        $lignes = collect([
            $ligne(1, null, ['libelle' => 'Installation de chantier', 'quantite' => 1, 'unite' => 'forfait', 'prix_unitaire_ht' => 350, 'taux_tva' => 20]),
            $ligne(2, 1, ['libelle' => 'Dépose de la baignoire et de la faïence', 'descriptif' => 'Y compris évacuation des gravats en déchetterie.', 'quantite' => 1, 'unite' => 'forfait', 'prix_unitaire_ht' => 480]),
            $ligne(3, 2, ['libelle' => 'Pose d\'une douche à l\'italienne', 'descriptif' => 'Receveur extra-plat 90 x 120 cm, <strong>paroi fixe en verre 8 mm</strong>, mitigeur thermostatique. <span data-couleur="rouge">Délai de fabrication : 4 semaines.</span>', 'quantite' => 1, 'prix_unitaire_ht' => 2450, 'remise_pct' => 5]),
        ]);
        for ($i = 0; $i < $nombre; $i++) {
            $lignes->push($ligne(4 + $i, 2, [
                'libelle' => 'Fourniture et pose de faïence murale',
                'descriptif' => 'Faïence 20 x 60 cm, pose droite, joints fins. Y compris profilés d\'angle et découpes.',
                'dtu_reference' => 'DTU 52.2', 'quantite' => 18.5, 'unite' => 'm²', 'prix_unitaire_ht' => 62,
            ]));
        }

        $devis = (new Devis())->forceFill([
            'numero' => 'D-2026-0042', 'titre' => 'Rénovation de la salle de bain', 'statut' => 'en_preparation',
            'date_devis' => now()->toDateString(), 'date_expiration' => now()->addDays(30)->toDateString(), 'rang_version' => 2, 'validite_jours' => 30,
            'commentaire_client' => "Madame Martin,\nvoici notre proposition pour votre salle de bain, <span data-couleur=\"marque\">comme convenu lors de notre visite</span>.",
            'dechets_quantite' => 2.5, 'dechets_unite' => 'm3', 'dechets_cout_ht' => 180,
        ]);
        $devis->setRelation('client', $client);
        $devis->setRelation('adresseChantier', $adresse(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'ligne2' => 'Bâtiment B', 'code_postal' => '69009', 'ville' => 'Lyon', 'pays' => 'France']));
        $devis->setRelation('parent', null);
        $devis->setRelation('lots', collect([$lot(1, 'Démolition'), $lot(2, 'Plomberie et carrelage')]));
        $devis->setRelation('lignes', $lignes);
        $devis->setRelation('deductions', collect([
            (new DeductionDevis())->forceFill(['id' => 1, 'lot_id' => 2, 'libelle' => 'Remise fidélité', 'type' => 'pourcentage', 'valeur' => 5, 'ordre' => 1]),
            (new DeductionDevis())->forceFill(['id' => 2, 'lot_id' => null, 'libelle' => 'Geste commercial', 'type' => 'pourcentage', 'valeur' => 2, 'ordre' => 2]),
        ]));

        return $devis;
    }
}
