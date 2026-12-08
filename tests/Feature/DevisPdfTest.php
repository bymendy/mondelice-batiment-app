<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Client;
use App\Models\DeductionDevis;
use App\Models\Devis;
use App\Models\LigneDevis;
use App\Models\Tenant;
use App\Models\User;
use App\Support\FormatDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Lot P2 : PDF du devis (moteur Gotenberg) et logo de l'entreprise
 * (règles du 6 décembre 2026). Le moteur de PDF est simulé : les tests
 * regardent la page HTML qui lui est envoyée.
 */
class DevisPdfTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private const SIRET = '73282932000074';

    private const IBAN = 'FR7630006000011234567890189';

    private Tenant $entreprise;

    private User $direction;

    private User $commercial;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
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
            'modes' => ['virement', 'cheque'], 'iban' => self::IBAN, 'delai_jours' => 30, 'taux_penalites' => 12, 'acompte_pct' => 30,
        ])->assertOk();
    }

    /**
     * Devis d'entreprise avec un lot, deux lignes, une remise et des notes internes.
     *
     * @return array{id: int, numero: string}
     */
    private function devisComplet(?User $auteur = null, string $portee = 'entreprise'): array
    {
        $auteur ??= $this->commercial;
        [$client, $chantier] = $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $client->adresses()->create(['type' => 'facturation', 'ligne1' => '8 avenue de la République', 'code_postal' => '69003', 'ville' => 'Lyon']);
            $chantier = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [$client, $chantier];
        });

        $reponse = $this->agirEn($auteur)->postJson('/api/devis', [
            'client_id' => $client->id, 'adresse_chantier_id' => $chantier->id, 'titre' => 'Rénovation de la salle de bain',
            'portee' => $portee, 'notes' => 'Note interne à ne pas imprimer',
        ])->assertCreated();
        $id = (int) $reponse->json('id');

        $lotId = (int) $this->agirEn($auteur)->postJson("/api/devis/{$id}/lots", ['type' => 'lot', 'libelle' => 'Plomberie'])->assertCreated()->json('id');
        $this->agirEn($auteur)->postJson("/api/devis/{$id}/lignes", [
            'libelle' => 'Pose de la douche', 'quantite' => 1, 'prix_unitaire_ht' => 480, 'prix_revient_unitaire' => 312.34, 'lot_id' => $lotId,
        ])->assertCreated();
        $this->agirEn($auteur)->postJson("/api/devis/{$id}/lignes", [
            'libelle' => 'Installation de chantier', 'quantite' => 2, 'prix_unitaire_ht' => 75, 'prix_revient_unitaire' => 41.17,
        ])->assertCreated();

        $this->chez(function () use ($id): void {
            LigneDevis::query()->where('devis_id', $id)->where('libelle', 'Pose de la douche')->firstOrFail()
                ->forceFill(['taux_tva' => 10, 'descriptif' => 'Receveur extra-plat', 'dtu_reference' => 'DTU 60.1'])->save();
            LigneDevis::query()->where('devis_id', $id)->where('libelle', 'Installation de chantier')->firstOrFail()
                ->forceFill(['taux_tva' => 20, 'remise_pct' => 10])->save();
            DeductionDevis::create(['devis_id' => $id, 'libelle' => 'Geste commercial', 'type' => 'montant', 'valeur' => 15, 'ordre' => 1]);
            Devis::query()->findOrFail($id)->recalculerTotaux();
        });

        return ['id' => $id, 'numero' => (string) $reponse->json('numero')];
    }

    private function passerA(int $devisId, string $statut): void
    {
        $this->chez(fn () => Devis::query()->findOrFail($devisId)->forceFill(['statut' => $statut])->save());
    }

    public function test_le_pdf_reprend_le_devis_et_le_profil_de_l_entreprise(): void
    {
        $this->moteurDisponible();
        $this->profilComplet();
        $devis = $this->devisComplet();

        $reponse = $this->agirEn($this->commercial)->get("/api/devis/{$devis['id']}/pdf")->assertOk();
        $this->assertSame('application/pdf', $reponse->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $reponse->getContent());
        $this->assertStringContainsString('.pdf', (string) $reponse->headers->get('Content-Disposition'));

        Http::assertSent(fn ($requete): bool => str_ends_with($requete->url(), '/forms/chromium/convert/html'));
        $page = $this->pageEnvoyee();

        // En-tête, client, chantier.
        foreach (['Dupont Rénovation', '12 rue des Lilas', '75011 Paris', $devis['numero'], 'MARTIN Claire',
            '8 avenue de la République', '24 chemin des Vignes', 'Rénovation de la salle de bain'] as $attendu) {
            $this->assertStringContainsString($attendu, $page);
        }
        // Lignes, lot, remises, totaux : 480 + (150 - 10 %) - 15 = 600 HT.
        foreach (['Plomberie', 'Pose de la douche', 'Receveur extra-plat', 'DTU 60.1', 'Installation de chantier',
            '480,00', '135,00', 'Geste commercial', '600,00', 'Total TTC', 'Acompte'] as $attendu) {
            $this->assertStringContainsString($attendu, $page);
        }
        // Mentions, accord, pied de page.
        foreach (['Taux réduit de TVA', 'Assurances du Bâtiment', 'DEC-118', 'France métropolitaine', 'virement, chèque',
            'Bon pour accord', 'SIRET ' . self::SIRET, 'APE 4120A', 'pageNumber', 'totalPages'] as $attendu) {
            $this->assertStringContainsString($attendu, $page);
        }
        // Brouillon : la marque est imprimée.
        $this->assertStringContainsString('<div class="filigrane">', $page);
    }

    public function test_le_pdf_n_imprime_ni_revient_ni_notes(): void
    {
        $this->moteurDisponible();
        $this->profilComplet();
        $devis = $this->devisComplet();

        // Même la Direction, qui voit les marges à l'écran, obtient le document du client.
        $this->agirEn($this->direction)->get("/api/devis/{$devis['id']}/pdf")->assertOk();
        $page = $this->pageEnvoyee();

        foreach (['312,34', '41,17', '312.34', '41.17', 'Note interne', 'marge', 'Marge', 'revient'] as $interdit) {
            $this->assertStringNotContainsString($interdit, $page);
        }
    }

    public function test_l_iban_s_imprime_pour_un_acompte_par_virement_seulement(): void
    {
        $this->moteurDisponible();
        $this->profilComplet();
        $devis = $this->devisComplet();
        $iban = 'FR76 3000 6000 0112 3456 7890 189';
        $regler = fn (array $champs) => $this->chez(fn () => \App\Models\ConditionsReglement::query()->firstOrFail()->forceFill($champs)->save());

        // Virement accepté et acompte demandé : l'IBAN est imprimé, par groupes de quatre.
        $this->agirEn($this->commercial)->get("/api/devis/{$devis['id']}/pdf")->assertOk();
        $this->assertStringContainsString('IBAN ' . $iban . '.', $this->pageEnvoyee());

        // Avec un BIC.
        $regler(['bic' => 'DEMOFRPPXXX']);
        $this->agirEn($this->commercial)->get("/api/devis/{$devis['id']}/pdf")->assertOk();
        $this->assertStringContainsString('IBAN ' . $iban . ', BIC DEMOFRPPXXX.', $this->pageEnvoyee());

        // Sans acompte : pas d'IBAN.
        $regler(['acompte_pct' => null]);
        $this->agirEn($this->commercial)->get("/api/devis/{$devis['id']}/pdf")->assertOk();
        $this->assertStringNotContainsString('IBAN', $this->pageEnvoyee());

        // Acompte, mais virement non accepté : pas d'IBAN.
        $regler(['acompte_pct' => 30, 'modes' => ['cheque']]);
        $this->agirEn($this->commercial)->get("/api/devis/{$devis['id']}/pdf")->assertOk();
        $this->assertStringNotContainsString('IBAN', $this->pageEnvoyee());
    }

    public function test_un_devis_envoye_ne_porte_plus_la_marque_brouillon(): void
    {
        $this->moteurDisponible();
        $devis = $this->devisComplet();
        $this->passerA($devis['id'], 'envoye');

        $this->agirEn($this->commercial)->get("/api/devis/{$devis['id']}/pdf")->assertOk();
        $this->assertStringNotContainsString('<div class="filigrane">', $this->pageEnvoyee());
    }

    public function test_un_avenant_porte_son_rang_et_le_numero_du_devis_d_origine(): void
    {
        $this->moteurDisponible();
        $devis = $this->devisComplet();
        $this->passerA($devis['id'], 'accepte');
        $avenantId = (int) $this->agirEn($this->commercial)->postJson("/api/devis/{$devis['id']}/avenants", [])->assertCreated()->json('id');

        $reponse = $this->agirEn($this->commercial)->get("/api/devis/{$avenantId}/pdf")->assertOk();
        $page = $this->pageEnvoyee();
        $this->assertStringContainsString('Avenant n° 1', $page);
        $this->assertStringContainsString('au devis n° ' . $devis['numero'], $page);
        $this->assertStringContainsString('Avenant-', (string) $reponse->headers->get('Content-Disposition'));
    }

    public function test_un_profil_incomplet_n_empeche_pas_le_pdf(): void
    {
        $this->moteurDisponible();
        $devis = $this->devisComplet();

        $this->agirEn($this->commercial)->get("/api/devis/{$devis['id']}/pdf")->assertOk();
        $page = $this->pageEnvoyee();
        $this->assertStringContainsString('MARTIN Claire', $page);
        $this->assertStringNotContainsString('Assurance décennale', $page);
    }

    public function test_les_droits_et_la_visibilite(): void
    {
        $this->moteurDisponible();
        $prive = $this->devisComplet($this->commercial, 'prive');
        $commun = $this->devisComplet();

        // Devis privé : son auteur et la Direction seulement ; introuvable pour un autre.
        $autre = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->agirEn($this->commercial)->get("/api/devis/{$prive['id']}/pdf")->assertOk();
        $this->agirEn($this->direction)->get("/api/devis/{$prive['id']}/pdf")->assertOk();
        $this->agirEn($autre)->getJson("/api/devis/{$prive['id']}/pdf")->assertNotFound();
        $this->agirEn($autre)->get("/api/devis/{$commun['id']}/pdf")->assertOk();

        // Sans devis.voir : refus.
        foreach (['Direction', 'Commercial', 'Conducteur travaux', 'Administratif', 'Salarié terrain', 'Ressources Humaines'] as $role) {
            $utilisateur = $this->creerUtilisateur($this->entreprise, $role);
            $voit = $this->chez(fn (): bool => $utilisateur->can('devis.voir'));
            $reponse = $this->agirEn($utilisateur)->getJson("/api/devis/{$commun['id']}/pdf");
            $voit ? $reponse->assertOk() : $reponse->assertForbidden();
        }

        // Une autre entreprise ne voit rien.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->agirEn($etranger)->getJson("/api/devis/{$commun['id']}/pdf")->assertNotFound();

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/devis/{$commun['id']}/pdf")->assertUnauthorized();
    }

    public function test_un_moteur_en_panne_donne_une_erreur_claire(): void
    {
        $devis = $this->devisComplet();

        Http::fake(fn () => throw new ConnectionException('Connexion refusée'));
        $this->agirEn($this->commercial)->getJson("/api/devis/{$devis['id']}/pdf")
            ->assertStatus(503)->assertJsonPath('code', 'pdf_indisponible');
    }

    public function test_une_reponse_qui_n_est_pas_un_pdf_donne_la_meme_erreur(): void
    {
        $devis = $this->devisComplet();

        Http::fake(['*' => Http::response('Erreur interne', 500)]);
        $this->agirEn($this->commercial)->getJson("/api/devis/{$devis['id']}/pdf")
            ->assertStatus(503)->assertJsonPath('code', 'pdf_indisponible');
    }

    public function test_le_logo_s_envoie_se_lit_et_s_imprime(): void
    {
        $this->moteurDisponible();
        $administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');

        $this->agirEn($this->commercial)->getJson('/api/entreprise/logo')->assertNotFound();

        // Seul parametres.gerer envoie un logo.
        $this->agirEn($this->commercial)->post('/api/entreprise/logo', ['logo' => UploadedFile::fake()->image('logo.png', 300, 120)], ['Accept' => 'application/json'])
            ->assertForbidden();
        $this->agirEn($administratif)->post('/api/entreprise/logo', ['logo' => UploadedFile::fake()->image('logo.png', 300, 120)], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('mime', 'image/png')->assertJsonPath('largeur', 300)->assertJsonPath('hauteur', 120);

        // Tout utilisateur de l'entreprise le lit.
        $lecture = $this->agirEn($this->commercial)->get('/api/entreprise/logo')->assertOk();
        $this->assertSame('image/png', $lecture->headers->get('Content-Type'));
        $this->assertSame("\x89PNG", substr((string) $lecture->getContent(), 0, 4));

        // Il est imprimé sur le devis.
        $devis = $this->devisComplet();
        $this->agirEn($this->commercial)->get("/api/devis/{$devis['id']}/pdf")->assertOk();
        $this->assertStringContainsString('data:image/png;base64,', $this->pageEnvoyee());

        // Un JPEG remplace le PNG ; une grande image est réduite.
        $this->agirEn($this->direction)->post('/api/entreprise/logo', ['logo' => UploadedFile::fake()->image('logo.jpg', 2400, 600)], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('mime', 'image/jpeg')->assertJsonPath('largeur', 1200)->assertJsonPath('hauteur', 300);
        $this->assertSame('image/jpeg', $this->agirEn($this->commercial)->get('/api/entreprise/logo')->assertOk()->headers->get('Content-Type'));

        // Une autre entreprise n'a pas ce logo.
        $ailleurs = $this->creerEntreprise();
        $this->agirEn($this->creerUtilisateur($ailleurs, 'Direction'))->getJson('/api/entreprise/logo')->assertNotFound();

        // Suppression : parametres.gerer seulement.
        $this->agirEn($this->commercial)->deleteJson('/api/entreprise/logo')->assertForbidden();
        $this->agirEn($this->direction)->deleteJson('/api/entreprise/logo')->assertNoContent();
        $this->agirEn($this->commercial)->getJson('/api/entreprise/logo')->assertNotFound();

        // Deux envois et une suppression : trois lignes au journal.
        $entrees = $this->chez(fn () => Activity::query()->where('event', 'logo_entreprise')->orderBy('id')->get());
        $this->assertCount(3, $entrees);
        $this->assertEquals($administratif->id, $entrees[0]->causer_id);
    }

    public function test_un_logo_refuse(): void
    {
        $envoi = fn (UploadedFile $fichier) => $this->agirEn($this->direction)
            ->post('/api/entreprise/logo', ['logo' => $fichier], ['Accept' => 'application/json']);

        // SVG : refusé, même avec une extension d'image.
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $envoi(UploadedFile::fake()->createWithContent('logo.svg', $svg))->assertUnprocessable()->assertJsonValidationErrors('logo');
        $envoi(UploadedFile::fake()->createWithContent('logo.png', $svg))->assertUnprocessable()->assertJsonValidationErrors('logo');
        // Un fichier qui n'est pas une image.
        $envoi(UploadedFile::fake()->createWithContent('logo.jpg', 'ceci n\'est pas une image'))->assertUnprocessable()->assertJsonValidationErrors('logo');
        // Trop lourd : plus de 2 Mo.
        $envoi(UploadedFile::fake()->image('logo.png', 100, 100)->size(3000))->assertUnprocessable()->assertJsonValidationErrors('logo');
        // Aucun fichier.
        $this->agirEn($this->direction)->postJson('/api/entreprise/logo', [])->assertUnprocessable()->assertJsonValidationErrors('logo');

        $this->agirEn($this->direction)->getJson('/api/entreprise/logo')->assertNotFound();
    }

    public function test_les_montants_et_les_dates_suivent_la_langue_et_la_monnaie(): void
    {
        $espaces = fn (string $texte): string => (string) preg_replace('/\s/u', ' ', $texte);

        $francais = new FormatDocument('fr', 'FR', 'EUR');
        $this->assertSame('1 234,50 €', $espaces($francais->montant(1234.5)));
        $this->assertSame('-200,00 €', $espaces($francais->montant('-200.00')));
        $this->assertSame('12,5', $francais->quantite('12.5000'));
        $this->assertSame('5,5 %', $espaces($francais->pourcentage(5.5)));
        $this->assertSame('06/12/2026', $francais->date(new \DateTimeImmutable('2026-12-06')));
        $this->assertSame('', $francais->date(null));

        // Une autre monnaie et une autre langue : rien à changer dans le code.
        $polonais = new FormatDocument('pl', 'PL', 'PLN');
        $this->assertStringContainsString('zł', $polonais->montant(1234.5));
    }

    public function test_la_commande_d_exemple_ecrit_un_pdf(): void
    {
        $this->moteurDisponible();
        $sortie = 'storage/framework/testing/exemple-devis-test.pdf';
        @mkdir(dirname(base_path($sortie)), 0777, true);

        $this->artisan('pdf:exemple', ['--sortie' => $sortie, '--lignes' => 3])->assertSuccessful();
        $this->assertStringStartsWith('%PDF', (string) file_get_contents(base_path($sortie)));
        @unlink(base_path($sortie));

        $page = $this->pageEnvoyee();
        foreach (['Dupont Rénovation', 'MARTIN Claire', 'Version 2', 'Remise fidélité', 'Sous-total Plomberie et carrelage', 'Brouillon'] as $attendu) {
            $this->assertStringContainsString($attendu, $page);
        }

        Http::fake(fn () => throw new ConnectionException('Connexion refusée'));
        $this->artisan('pdf:exemple', ['--sortie' => $sortie])->assertFailed();
    }
}
