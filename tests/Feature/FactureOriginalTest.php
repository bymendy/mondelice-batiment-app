<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Activity;
use App\Models\Devis;
use App\Models\FactureDocument;
use App\Models\LigneDevis;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Devis\AutomatisationsDevis;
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
 * Tâche 3.14, lot D2 : l'original figé d'une facture et l'état des règlements
 * (règles du 27 décembre 2026). Le moteur de PDF est simulé.
 */
class FactureOriginalTest extends TestCase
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

    /** Le contenu que le moteur simulé rend. */
    private const PDF = '%PDF-1.7 exemple';

    /** Le moteur simulé est en panne tant que ce marqueur est vrai. */
    private bool $panne = false;

    /** Le moteur de PDF répond comme Gotenberg, sauf pendant une panne. */
    private function moteur(): void
    {
        Http::fake(function () {
            if ($this->panne) {
                throw new ConnectionException('Connexion refusée');
            }

            return Http::response(self::PDF, 200, ['Content-Type' => 'application/pdf']);
        });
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

    /** L'original figé d'une facture, s'il existe. */
    private function original(int $facture): ?FactureDocument
    {
        return $this->chez(fn () => FactureDocument::query()->where('facture_id', $facture)->first());
    }

    private function etat(int $facture, ?User $lecteur = null): TestResponse
    {
        return $this->agirEn($lecteur ?? $this->administratif)->getJson("/api/factures/{$facture}/etat-reglements/pdf");
    }

    private function payer(int $facture, array $corps): TestResponse
    {
        return $this->agirEn($this->administratif)->postJson("/api/factures/{$facture}/paiements", $corps);
    }

    public function test_l_original_est_fige_a_la_premiere_impression_et_ne_change_plus(): void
    {
        $this->moteur();
        $this->profilComplet();
        [$chantier] = $this->marche(30);

        // Un brouillon n'est jamais figé : il est refait à chaque demande.
        $id = $this->brouillon($chantier, ['type' => 'acompte']);
        $this->pdf($id)->assertOk()->assertHeaderMissing('X-Document-Fige');
        $this->pdf($id)->assertOk();
        Http::assertSentCount(2);
        $this->assertNull($this->original($id));

        // La validation ne fige rien et n'appelle pas le moteur.
        $facture = $this->agirEn($this->administratif)->postJson("/api/factures/{$id}/valider")->assertOk()->assertJsonPath('original', null)->json();
        Http::assertSentCount(2);
        $this->assertNull($this->original($id));

        // La première impression fige l'original : le fichier est rangé, son empreinte est enregistrée.
        $empreinte = hash('sha256', self::PDF);
        $reponse = $this->pdf($id)->assertOk()->assertHeader('X-Document-Fige', '1')->assertHeader('X-Document-Empreinte', $empreinte);
        $this->assertSame(self::PDF, $reponse->getContent());
        $this->assertStringContainsString('Facture-' . $facture['numero'] . '.pdf', (string) $reponse->headers->get('Content-Disposition'));
        Http::assertSentCount(3);
        $original = $this->original($id);
        $this->assertNotNull($original);
        $this->assertSame($empreinte, $original->empreinte);
        $this->assertSame(strlen(self::PDF), $original->taille);
        $this->assertSame((int) $this->administratif->id, (int) $original->fige_par);
        $this->assertStringStartsWith('entreprises/' . $this->entreprise->getTenantKey() . '/factures/' . $id . '/', $original->chemin);
        Storage::disk()->assertExists($original->chemin);

        // Les demandes suivantes servent ce fichier : le moteur n'est plus appelé, même si l'entreprise change de nom.
        $this->agirEn($this->direction)->putJson('/api/entreprise', ['raison_sociale' => 'Nouveau Nom'])->assertOk();
        $encore = $this->pdf($id, $this->direction)->assertOk()->assertHeader('X-Document-Empreinte', $empreinte);
        $this->assertSame(self::PDF, $encore->getContent());
        Http::assertSentCount(3);
        $this->assertSame(1, $this->chez(fn () => FactureDocument::query()->count()));

        // La fiche de la facture dit que l'original est figé ; le journal aussi, une seule fois.
        $this->agirEn($this->administratif)->getJson("/api/factures/{$id}")->assertOk()
            ->assertJsonPath('original.empreinte', $empreinte)->assertJsonPath('original.nom_fichier', 'Facture-' . $facture['numero'] . '.pdf')
            ->assertJsonPath('original.taille', strlen(self::PDF))->assertJsonPath('original.fige_par', (int) $this->administratif->id);
        $entrees = $this->chez(fn () => Activity::query()->where('event', 'facture_figee')->get());
        $this->assertCount(1, $entrees);
        $this->assertSame($empreinte, $entrees[0]->properties['empreinte']);
        $this->assertSame($chantier, $entrees[0]->properties['chantier_id']);

        // L'avoir a son propre original ; la facture annulée garde le sien.
        $avoir = $this->agirEn($this->administratif)->postJson("/api/factures/{$id}/avoir", ['motif' => 'Erreur de métré'])->assertCreated()->json();
        $this->pdf((int) $avoir['id'])->assertOk()->assertHeader('X-Document-Fige', '1');
        Http::assertSentCount(4);
        $this->assertSame('Avoir-' . $avoir['numero'] . '.pdf', $this->original((int) $avoir['id'])->nom_fichier);
        $this->pdf($id)->assertOk()->assertHeader('X-Document-Empreinte', $empreinte);
        Http::assertSentCount(4);
    }

    public function test_une_panne_ne_fige_rien_et_un_fichier_modifie_n_est_pas_servi(): void
    {
        $this->moteur();
        [$chantier] = $this->marche(30);
        $id = (int) $this->emettre($chantier, ['type' => 'acompte'])['id'];

        // Le moteur ne répond pas : erreur claire, rien n'est figé.
        $this->panne = true;
        $this->agirEn($this->administratif)->getJson("/api/factures/{$id}/pdf")->assertStatus(503)->assertJsonPath('code', 'pdf_indisponible');
        $this->assertNull($this->original($id));
        $this->assertSame(0, $this->chez(fn () => Activity::query()->where('event', 'facture_figee')->count()));

        // Le moteur repart : la demande suivante fige l'original.
        $this->panne = false;
        $this->pdf($id)->assertOk()->assertHeader('X-Document-Fige', '1');
        $original = $this->original($id);
        $this->assertNotNull($original);

        // Une fois figé, l'original se lit même si le moteur retombe en panne.
        $this->panne = true;
        $this->pdf($id)->assertOk();

        // Le fichier a été modifié : il n'est pas servi.
        Storage::disk()->put($original->chemin, '%PDF-1.7 falsifié');
        $this->agirEn($this->administratif)->getJson("/api/factures/{$id}/pdf")->assertStatus(500)->assertJsonPath('code', 'document_fige_illisible');

        // Le fichier a disparu : même réponse, et l'original n'est pas refait en silence.
        Storage::disk()->delete($original->chemin);
        $this->panne = false;
        $this->agirEn($this->administratif)->getJson("/api/factures/{$id}/pdf")->assertStatus(500)->assertJsonPath('code', 'document_fige_illisible');
        $this->assertSame(1, $this->chez(fn () => FactureDocument::query()->count()));
    }

    public function test_le_rattrapage_fige_les_factures_emises_jamais_imprimees(): void
    {
        $this->moteur();
        // Pas d'acompte : une facture de situation, annulée par un avoir, puis refaite en brouillon.
        [$chantier, , $carrelage] = $this->marche(null);
        $situation = $this->situationValidee($chantier, [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]);
        $annulee = (int) $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $situation])['id'];
        $avoir = (int) $this->agirEn($this->administratif)->postJson("/api/factures/{$annulee}/avoir", ['motif' => 'Erreur de métré'])->assertCreated()->json('id');
        $brouillon = $this->brouillon($chantier, ['type' => 'situation', 'situation_id' => $situation]);
        Http::assertSentCount(0);

        // Le moteur ne répond pas : la commande s'arrête, rien n'est figé.
        $this->panne = true;
        $this->artisan('factures:figer')->assertFailed();
        $this->assertSame(0, $this->chez(fn () => FactureDocument::query()->count()));

        // Le moteur répond : la facture annulée et l'avoir sont figés, pas le brouillon.
        $this->panne = false;
        $this->artisan('factures:figer')->expectsOutputToContain('Originaux figés : 2.')->assertSuccessful();
        $this->assertNotNull($this->original($annulee));
        $this->assertNotNull($this->original($avoir));
        $this->assertNull($this->original($brouillon));
        // Figé par l'application : pas d'auteur.
        $this->assertNull($this->original($annulee)->fige_par);
        $this->assertSame(2, $this->chez(fn () => Activity::query()->where('event', 'facture_figee')->whereNull('causer_id')->count()));

        // Un second passage ne refait rien.
        $appels = Http::recorded()->count();
        $this->artisan('factures:figer')->expectsOutputToContain('Originaux figés : 0.')->assertSuccessful();
        $this->assertSame($appels, Http::recorded()->count());
        $this->assertSame(2, $this->chez(fn () => FactureDocument::query()->count()));

        // L'impression sert ensuite l'original du rattrapage, sans appeler le moteur.
        $this->pdf($annulee)->assertOk()->assertHeader('X-Document-Fige', '1');
        $this->assertSame($appels, Http::recorded()->count());
    }

    public function test_l_etat_des_reglements(): void
    {
        $this->moteur();
        $this->profilComplet();
        // Pas d'acompte ; une retenue de garantie de 5 %. La facture : 2 000 € HT, 2 200 € TTC, 110 € retenus.
        [$chantier, , $carrelage] = $this->marche(null, 5);
        $situation = $this->situationValidee($chantier, [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]);
        $brouillon = $this->brouillon($chantier, ['type' => 'situation', 'situation_id' => $situation]);

        // Refusé pour un brouillon.
        $this->etat($brouillon)->assertUnprocessable()->assertJsonValidationErrors('facture');
        $facture = $this->agirEn($this->administratif)->postJson("/api/factures/{$brouillon}/valider")->assertOk()->json();
        $id = (int) $facture['id'];
        $aujourdhui = $this->format->date(AutomatisationsDevis::aujourdhui());

        // Sans paiement : rien de réglé, la retenue à part, le reste exigible.
        $reponse = $this->agirEn($this->administratif)->get("/api/factures/{$id}/etat-reglements/pdf")->assertOk()->assertHeaderMissing('X-Document-Fige');
        $this->assertSame('application/pdf', $reponse->headers->get('Content-Type'));
        $this->assertStringContainsString('Etat-reglements-' . $facture['numero'] . '.pdf', (string) $reponse->headers->get('Content-Disposition'));
        $page = $this->pageEnvoyee();
        foreach ([
            'État des règlements', 'au ' . $aujourdhui, $facture['numero'], 'Dupont Rénovation', 'MARTIN Claire', '24 chemin des Vignes',
            'Aucun règlement enregistré à ce jour.', 'Total TTC de la facture', $this->format->montant(2200),
            'Retenue de garantie, payable à sa libération', $this->format->montant(110), 'Reste à payer', $this->format->montant(2090),
            'Il ne remplace pas la facture n° ' . $facture['numero'], self::SIRET,
        ] as $attendu) {
            $this->assertStringContainsString($attendu, $page, "Absent de l'état des règlements : {$attendu}");
        }
        foreach (['Facture acquittée', 'Pose de carrelage', 'Note interne', 'class="filigrane"'] as $absent) {
            $this->assertStringNotContainsString($absent, $page, "Présent à tort sur l'état des règlements : {$absent}");
        }
        // L'état des règlements n'est jamais figé.
        $this->assertNull($this->original($id));

        // Un paiement annulé n'y figure pas ; un paiement actif, si.
        $erreur = $this->payer($id, ['montant' => 500, 'mode' => 'cheque', 'reference' => 'CHQ-ERREUR'])->assertCreated()->json('paiements.0.id');
        $this->agirEn($this->administratif)->postJson("/api/paiements/{$erreur}/annuler", ['motif' => 'Chèque refusé'])->assertSuccessful();
        $this->payer($id, ['montant' => 1000, 'mode' => 'virement', 'reference' => 'VIR-778'])->assertCreated();
        $this->etat($id)->assertOk();
        $page = $this->pageEnvoyee();
        foreach (['Virement', 'VIR-778', $this->format->montant(1000), 'Déjà réglé', $this->format->montant(1090), $this->format->montant(110)] as $attendu) {
            $this->assertStringContainsString($attendu, $page, "Absent après un paiement partiel : {$attendu}");
        }
        foreach (['CHQ-ERREUR', 'Chèque refusé', 'Facture acquittée', 'Aucun règlement'] as $absent) {
            $this->assertStringNotContainsString($absent, $page, "Présent à tort après un paiement partiel : {$absent}");
        }

        // Tout est payé : la facture est acquittée, plus rien à payer, plus de retenue en attente.
        $this->payer($id, ['montant' => 1200, 'mode' => 'cheque', 'reference' => 'CHQ-4521'])->assertCreated()->assertJsonPath('statut', 'payee');
        $this->etat($id)->assertOk();
        $page = $this->pageEnvoyee();
        foreach (['Facture acquittée le ' . $aujourdhui, 'Chèque', 'CHQ-4521', $this->format->montant(1200), $this->format->montant(0)] as $attendu) {
            $this->assertStringContainsString($attendu, $page, "Absent d'une facture acquittée : {$attendu}");
        }
        $this->assertStringNotContainsString('Retenue de garantie, payable à sa libération', $page);

        // Les droits : le Conducteur voit les factures, le Commercial non ; une autre entreprise ne trouve rien.
        $this->etat($id, $this->conducteur)->assertOk();
        $this->etat($id, $this->commercial)->assertForbidden();
        $ailleurs = $this->creerEntreprise();
        $this->etat($id, $this->creerUtilisateur($ailleurs, 'Direction'))->assertNotFound();

        // Le moteur ne répond pas : erreur claire.
        $this->panne = true;
        $this->etat($id)->assertStatus(503)->assertJsonPath('code', 'pdf_indisponible');
    }

    public function test_l_etat_des_reglements_est_refuse_pour_un_avoir_et_une_facture_annulee(): void
    {
        $this->moteur();
        [$chantier] = $this->marche(30);
        $id = (int) $this->emettre($chantier, ['type' => 'acompte'])['id'];
        $avoir = $this->agirEn($this->administratif)->postJson("/api/factures/{$id}/avoir", ['motif' => 'Erreur de métré'])->assertCreated()->json();

        $this->etat((int) $avoir['id'])->assertUnprocessable()->assertJsonValidationErrors('facture');
        $refus = $this->etat($id)->assertUnprocessable()->assertJsonValidationErrors('facture');
        $this->assertStringContainsString($avoir['numero'], (string) $refus->json('errors.facture.0'));
        Http::assertSentCount(0);

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/factures/{$id}/etat-reglements/pdf")->assertUnauthorized();
    }
}
