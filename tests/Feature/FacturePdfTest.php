<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Devis;
use App\Models\LigneDevis;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Entreprise\ProfilEntreprise;
use App\Support\FormatDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.14, lot D1 : le PDF de la facture (règles du 27 décembre 2026).
 * Facture d'acompte, facture de situation, facture de solde, avoir,
 * brouillon, mentions et réglage des descriptifs. Le moteur de PDF est
 * simulé : les tests regardent la page HTML qui lui est envoyée.
 */
class FacturePdfTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private const SIRET = '73282932000074';

    private const IBAN = 'FR7630006000011234567890189';

    private Tenant $entreprise;

    private User $direction;

    private User $conducteur;

    private User $administratif;

    private User $commercial;

    private FormatDocument $format;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->conducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $this->administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $this->commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->format = new FormatDocument();
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    /** Le moteur de PDF répond comme Gotenberg : un fichier PDF. */
    private function moteurDisponible(): void
    {
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 exemple', 200, ['Content-Type' => 'application/pdf'])]);
    }

    /** Tout ce qui a été envoyé au moteur lors du dernier appel : page et pied de page. */
    private function pageEnvoyee(): string
    {
        $appels = Http::recorded();
        $this->assertNotEmpty($appels, 'Le moteur de PDF n\'a pas été appelé.');

        return (string) $appels->last()[0]->body();
    }

    private function profilComplet(): void
    {
        $this->agirEn($this->direction)->putJson('/api/entreprise', [
            'raison_sociale' => 'Dupont Rénovation', 'forme_juridique' => 'SARL', 'capital' => 10000,
            'adresse' => '12 rue des Lilas', 'code_postal' => '75011', 'ville' => 'Paris',
            'telephone' => '01 02 03 04 05', 'identifiant' => self::SIRET, 'code_ape' => '4120A',
        ])->assertOk();
        $this->agirEn($this->direction)->postJson('/api/entreprise/assurances', [
            'type' => 'decennale', 'assureur' => 'Assurances du Bâtiment', 'numero_contrat' => 'DEC-118', 'zone' => 'France métropolitaine',
        ])->assertCreated();
        $this->agirEn($this->direction)->putJson('/api/entreprise/conditions-reglement', [
            'modes' => ['virement', 'cheque'], 'iban' => self::IBAN, 'delai_jours' => 30, 'taux_penalites' => 12,
        ])->assertOk();
        $this->chez(fn () => ProfilEntreprise::conditions()->forceFill(['indemnite_recouvrement' => 40])->save());
    }

    /**
     * Le marché : carrelage 4 000 € à 10 % (avec un descriptif), peinture 6 000 € à 20 %.
     *
     * @return array{0: int, 1: string, 2: int, 3: int} Le chantier, le numéro du devis, la ligne de carrelage, la ligne de peinture.
     */
    private function marche(?float $acompte, float $retenue = 0): array
    {
        [$client, $adresse] = $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $client->adresses()->create(['type' => 'facturation', 'ligne1' => '8 avenue de la République', 'code_postal' => '69003', 'ville' => 'Villeurbanne']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });
        $reponse = $this->agirEn($this->commercial)->postJson('/api/devis', [
            'client_id' => $client, 'adresse_chantier_id' => $adresse, 'titre' => 'Rénovation complète', 'portee' => 'entreprise',
        ])->assertCreated();
        $devis = (int) $reponse->json('id');

        $ligne = fn (string $libelle, float $quantite, float $prix, float $tva, ?string $descriptif): int => (int) $this->chez(fn () => LigneDevis::create([
            'devis_id' => $devis, 'lot_id' => null, 'libelle' => $libelle, 'descriptif' => $descriptif, 'quantite' => $quantite, 'unite' => 'u',
            'prix_unitaire_ht' => $prix, 'prix_revient_unitaire' => 1, 'taux_tva' => $tva, 'remise_pct' => 0,
            'ordre' => ((int) LigneDevis::query()->where('devis_id', $devis)->max('ordre')) + 1,
        ])->id);
        $carrelage = $ligne('Pose de carrelage', 10, 400, 10, 'Carreaux de grès cérame 60 x 60');
        $peinture = $ligne('Peinture des murs', 1, 6000, 20, null);

        $this->chez(function () use ($devis, $acompte, $retenue): void {
            $trouve = Devis::query()->findOrFail($devis);
            $trouve->recalculerTotaux();
            $trouve->forceFill(['statut' => 'accepte', 'acompte_pct' => $acompte, 'retenue_garantie_pct' => $retenue, 'notes' => 'Note interne à ne pas imprimer'])->save();
        });
        $chantier = (int) $this->agirEn($this->direction)->postJson('/api/chantiers', ['devis_id' => $devis])->assertCreated()->json('id');
        $this->chez(fn () => DB::table('chantiers')->where('id', $chantier)->update(['statut' => 'en_cours']));

        return [$chantier, (string) $reponse->json('numero'), $carrelage, $peinture];
    }

    /** Ouvre une situation, saisit, valide, et rend son identifiant. */
    private function situationValidee(int $chantier, array $lignes): int
    {
        $id = (int) $this->agirEn($this->conducteur)->postJson("/api/chantiers/{$chantier}/situations")->assertCreated()->json('id');
        $this->agirEn($this->conducteur)->putJson("/api/situations/{$id}", ['lignes' => $lignes])->assertOk();
        $this->agirEn($this->conducteur)->postJson("/api/situations/{$id}/valider")->assertOk();

        return $id;
    }

    /** Prépare une facture en brouillon et rend son identifiant. */
    private function brouillon(int $chantier, array $corps): int
    {
        return (int) $this->agirEn($this->administratif)->postJson("/api/chantiers/{$chantier}/factures", $corps)->assertCreated()->json('id');
    }

    /** Prépare une facture, la valide, et rend sa fiche. */
    private function emettre(int $chantier, array $corps): array
    {
        return $this->agirEn($this->administratif)->postJson("/api/factures/{$this->brouillon($chantier, $corps)}/valider")->assertOk()->json();
    }

    private function pdf(int $facture, ?User $lecteur = null): TestResponse
    {
        return $this->agirEn($lecteur ?? $this->administratif)->get("/api/factures/{$facture}/pdf");
    }

    /** Demande le PDF et rend la page envoyée au moteur. */
    private function page(int $facture): string
    {
        $this->pdf($facture)->assertOk();

        return $this->pageEnvoyee();
    }

    public function test_la_facture_d_acompte_la_situation_et_le_solde_s_impriment(): void
    {
        $this->moteurDisponible();
        $this->profilComplet();
        [$chantier, $devis, $carrelage, $peinture] = $this->marche(30);

        // La facture d'acompte : 30 % du marché, soit 3 000 € HT et 3 480 € TTC.
        $acompte = $this->emettre($chantier, ['type' => 'acompte']);
        $reponse = $this->pdf((int) $acompte['id'])->assertOk();
        $this->assertSame('application/pdf', $reponse->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $reponse->getContent());
        $this->assertStringContainsString('Facture-' . $acompte['numero'] . '.pdf', (string) $reponse->headers->get('Content-Disposition'));
        Http::assertSent(fn ($requete): bool => str_ends_with($requete->url(), '/forms/chromium/convert/html'));
        $page = $this->pageEnvoyee();

        foreach ([
            // L'en-tête, le client et le chantier figés à la validation.
            'Dupont Rénovation', '12 rue des Lilas', '75011 Paris', 'MARTIN Claire', '8 avenue de la République', '69003 Villeurbanne', '24 chemin des Vignes',
            // Le titre, le numéro, le devis.
            e('Facture d\'acompte'), $acompte['numero'], 'sur devis n° ' . $devis, 'Acompte de ' . $this->format->pourcentage(30) . ' sur le devis n° ' . $devis,
            // Les montants.
            $this->format->montant(3000), $this->format->montant(3480),
            // Les mentions : assurance et sa zone, règlement, pénalités, pied de page.
            'Assurances du Bâtiment', 'DEC-118', 'France métropolitaine', 'FR76 3000 6000 0112 3456 7890 189', 'Facture payable au plus tard le',
            'taux annuel de ' . $this->format->pourcentage(12), self::SIRET, 'SARL',
        ] as $attendu) {
            $this->assertStringContainsString($attendu, $page, "Absent de la facture d'acompte : {$attendu}");
        }
        // Une facture émise ne porte pas la marque « Brouillon » ; jamais de notes internes ;
        // l'indemnité forfaitaire ne s'imprime pas pour un particulier.
        foreach (['class="filigrane"', 'Note interne', 'indemnité forfaitaire', 'Avancement'] as $absent) {
            $this->assertStringNotContainsString($absent, $page, "Présent à tort sur la facture d'acompte : {$absent}");
        }

        // Situation n° 1 : la moitié du carrelage. 2 000 € HT, moins 600 € d'acompte : 1 400 € HT, 1 540 € TTC.
        $premiere = $this->situationValidee($chantier, [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]);
        $facture = $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $premiere]);
        $page = $this->page((int) $facture['id']);
        foreach ([
            '<h1>Facture</h1>', $facture['numero'], 'Situation n° 1 sur devis n° ' . $devis, 'Travaux constatés au',
            // Chaque ligne du marché, son descriptif, son avancement et le montant de la période.
            'Pose de carrelage', 'Carreaux de grès cérame 60 x 60', 'Peinture des murs', 'Avancement', $this->format->pourcentage(50),
            $this->format->montant(4000), $this->format->montant(6000), $this->format->montant(2000),
            // Les totaux.
            'Montant du marché HT', $this->format->montant(10000), 'Travaux de la période HT', 'Acompte déduit HT', $this->format->montant(600),
            $this->format->montant(1400), $this->format->montant(1540),
        ] as $attendu) {
            $this->assertStringContainsString($attendu, $page, "Absent de la facture de situation : {$attendu}");
        }
        $this->assertStringNotContainsString('Facture de solde', $page);
        // Correctif du 27 décembre 2026 : un taux sans travaux n'est pas imprimé, un zéro ne porte pas de signe moins,
        // et le descriptif a sa propre ligne, sous la ligne du marché.
        $this->assertStringNotContainsString('TVA ' . $this->format->pourcentage(20) . ' sur', $page);
        $this->assertStringNotContainsString('-' . $this->format->montant(0), $page);
        $this->assertStringContainsString('<tr class="descriptif">', $page);

        // Tout est fait : la dernière situation est la facture de solde.
        $seconde = $this->situationValidee($chantier, [['ligne_devis_id' => $carrelage, 'pourcentage' => 100], ['ligne_devis_id' => $peinture, 'pourcentage' => 100]]);
        $solde = $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $seconde]);
        $page = $this->page((int) $solde['id']);
        foreach (['Facture de solde', $solde['numero'], 'sur devis n° ' . $devis, $this->format->pourcentage(100), 'Travaux déjà constatés HT', $this->format->montant(6580),
            // Une ligne déjà avancée montre d'où elle vient.
            $this->format->pourcentage(50) . ' → ' . $this->format->pourcentage(100)] as $attendu) {
            $this->assertStringContainsString($attendu, $page, "Absent de la facture de solde : {$attendu}");
        }
        $this->assertStringNotContainsString('Situation n° 2', $page);
    }

    public function test_le_brouillon_les_titres_seuls_la_retenue_et_l_avoir(): void
    {
        $this->moteurDisponible();
        $this->profilComplet();
        // Pas d'acompte ; une retenue de garantie de 5 %.
        [$chantier, , $carrelage] = $this->marche(null, 5);
        $situation = $this->situationValidee($chantier, [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]);
        $id = $this->brouillon($chantier, ['type' => 'situation', 'situation_id' => $situation]);

        // Le brouillon : la marque « Brouillon », pas de numéro, le client du jour.
        $reponse = $this->pdf($id)->assertOk();
        $this->assertStringContainsString('Facture-Brouillon.pdf', (string) $reponse->headers->get('Content-Disposition'));
        $page = $this->pageEnvoyee();
        foreach (['class="filigrane"', 'non numéroté', 'MARTIN Claire', 'Carreaux de grès cérame 60 x 60', 'Retenue de garantie (' . $this->format->pourcentage(5) . ')', 'Net à payer', 'Elle est libérée un an après la réception des travaux'] as $attendu) {
            $this->assertStringContainsString($attendu, $page, "Absent du brouillon : {$attendu}");
        }
        // Sans acompte, rien n'est déduit ; un particulier ne voit pas l'indemnité forfaitaire.
        foreach (['Acompte déduit HT', 'indemnité forfaitaire'] as $absent) {
            $this->assertStringNotContainsString($absent, $page, "Présent à tort sur le brouillon : {$absent}");
        }

        // Le réglage : les titres seuls. L'avancement reste imprimé.
        $this->agirEn($this->direction)->putJson('/api/parametres/factures_descriptifs', ['valeur' => false])->assertOk();
        $page = $this->page($id);
        $this->assertStringNotContainsString('Carreaux de grès cérame 60 x 60', $page);
        foreach (['Pose de carrelage', 'Avancement', $this->format->pourcentage(50)] as $attendu) {
            $this->assertStringContainsString($attendu, $page, "Absent avec les titres seuls : {$attendu}");
        }
        $this->agirEn($this->direction)->putJson('/api/parametres/factures_descriptifs', ['valeur' => true])->assertOk();
        $this->assertStringContainsString('Carreaux de grès cérame 60 x 60', $this->page($id));

        // Un client professionnel : l'indemnité forfaitaire est imprimée. Le brouillon suit la fiche du jour.
        $this->chez(fn () => Client::query()->update(['type' => 'professionnel', 'raison_sociale' => 'Atelier Martin']));
        $page = $this->page($id);
        foreach (['Atelier Martin', 'indemnité forfaitaire de ' . $this->format->montant(40)] as $attendu) {
            $this->assertStringContainsString($attendu, $page, "Absent pour un client professionnel : {$attendu}");
        }
        $this->chez(fn () => Client::query()->update(['type' => 'particulier']));

        // L'avoir : son titre, la facture qu'il annule, son motif ; pas de conditions de règlement.
        $facture = $this->agirEn($this->administratif)->postJson("/api/factures/{$id}/valider")->assertOk()->json();
        $avoir = $this->agirEn($this->administratif)->postJson("/api/factures/{$id}/avoir", ['motif' => 'Erreur de métré'])->assertCreated()->json();
        $reponse = $this->pdf((int) $avoir['id'])->assertOk();
        $this->assertStringContainsString('Avoir-' . $avoir['numero'] . '.pdf', (string) $reponse->headers->get('Content-Disposition'));
        $page = $this->pageEnvoyee();
        foreach (['<h1>Avoir</h1>', $avoir['numero'], 'sur la facture n° ' . $facture['numero'], 'Annulation de la facture n° ' . $facture['numero'], 'Erreur de métré', 'MARTIN Claire'] as $attendu) {
            $this->assertStringContainsString($attendu, $page, "Absent de l'avoir : {$attendu}");
        }
        foreach (['class="filigrane"', 'Facture payable au plus tard le', 'FR76 3000'] as $absent) {
            $this->assertStringNotContainsString($absent, $page, "Présent à tort sur l'avoir : {$absent}");
        }
    }

    public function test_un_moteur_en_panne_donne_une_erreur_claire(): void
    {
        [$chantier] = $this->marche(30);
        $id = $this->brouillon($chantier, ['type' => 'acompte']);

        Http::fake(fn () => throw new ConnectionException('Connexion refusée'));
        $this->agirEn($this->administratif)->getJson("/api/factures/{$id}/pdf")->assertStatus(503)->assertJsonPath('code', 'pdf_indisponible');
    }

    public function test_les_droits_et_le_cloisonnement(): void
    {
        $this->moteurDisponible();
        [$chantier] = $this->marche(30);
        $id = $this->brouillon($chantier, ['type' => 'acompte']);

        // Ceux qui voient les factures les impriment : Direction, Administratif, Conducteur de travaux.
        foreach ([$this->direction, $this->administratif, $this->conducteur] as $lecteur) {
            $this->pdf($id, $lecteur)->assertOk();
        }
        // Le Commercial ne voit pas les factures.
        $this->pdf($id, $this->commercial)->assertForbidden();

        // La facture d'une autre entreprise est introuvable.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->pdf($id, $etranger)->assertNotFound();

        // Un visiteur non connecté est refusé.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/factures/{$id}/pdf")->assertUnauthorized();
    }
}
