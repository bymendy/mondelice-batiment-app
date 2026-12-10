<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Client;
use App\Models\Devis;
use App\Models\EnvoiDocument;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Lot P4 : contrôles avant envoi et document figé à l'envoi (règles du
 * 10 décembre 2026). Les contrôles et l'archivage sont les vrais ; seul le
 * moteur de PDF est simulé.
 */
class DevisEnvoiTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private const PDF = '%PDF-1.7 exemple';

    private Tenant $entreprise;

    private User $direction;

    private User $commercial;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake();
        // Les autres tests envoient sans contrôle ni document ; ici, tout est réel.
        $this->envoiReel();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    private function moteurDisponible(): void
    {
        Http::fake(['*/forms/chromium/convert/html' => Http::response(self::PDF, 200, ['Content-Type' => 'application/pdf'])]);
    }

    /** Nombre d'appels au moteur de PDF. */
    private function appelsAuMoteur(): int
    {
        return Http::recorded(fn ($requete): bool => str_ends_with($requete->url(), '/forms/chromium/convert/html'))->count();
    }

    private function profilComplet(): void
    {
        $this->agirEn($this->direction)->putJson('/api/entreprise', [
            'raison_sociale' => 'Dupont Rénovation', 'forme_juridique' => 'SARL', 'capital' => 10000,
            'adresse' => '12 rue des Lilas', 'code_postal' => '75011', 'ville' => 'Paris',
            'telephone' => '01 02 03 04 05', 'identifiant' => '73282932000074', 'code_ape' => '4120A',
        ])->assertOk();
        $this->agirEn($this->direction)->postJson('/api/entreprise/assurances', [
            'type' => 'decennale', 'assureur' => 'Assurances du Bâtiment', 'numero_contrat' => 'DEC-118', 'zone' => 'France métropolitaine',
        ])->assertCreated();
    }

    /**
     * Client avec une adresse de chantier.
     *
     * @return array{0: Client, 1: int} Le client et l'identifiant de l'adresse.
     */
    private function client(): array
    {
        return $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $chantier = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [$client, (int) $chantier->id];
        });
    }

    /**
     * Devis d'une ligne. Sans `$adresseId`, il n'a pas d'adresse de chantier.
     */
    private function devis(Client $client, ?int $adresseId, ?User $auteur = null, string $portee = 'entreprise', float $prix = 1000.5, bool $dechets = true): int
    {
        $auteur ??= $this->commercial;
        $id = (int) $this->agirEn($auteur)->postJson('/api/devis', array_filter([
            'client_id' => $client->id, 'adresse_chantier_id' => $adresseId, 'titre' => 'Rénovation de la cuisine', 'portee' => $portee,
        ]))->assertCreated()->json('id');
        $this->agirEn($auteur)->postJson("/api/devis/{$id}/lignes", [
            'libelle' => 'Pose du plan de travail', 'quantite' => 1, 'prix_unitaire_ht' => $prix, 'prix_revient_unitaire' => 600,
        ])->assertCreated();
        if ($dechets) {
            $this->agirEn($auteur)->putJson("/api/devis/{$id}/textes", ['dechets_quantite' => 2.5, 'dechets_unite' => 'm3'])->assertOk();
        }

        return $id;
    }

    private function statut(int $devisId): string
    {
        return (string) $this->chez(fn () => Devis::query()->findOrFail($devisId)->statut);
    }

    /** @return list<string> */
    private function codes(array $points): array
    {
        return array_column($points, 'code');
    }

    public function test_un_point_bloquant_refuse_l_envoi(): void
    {
        $this->moteurDisponible();
        [$client] = $this->client();
        $devis = $this->devis($client, null);

        // Profil vide et pas d'adresse de chantier : la liste le dit, sans rien écrire.
        $controles = $this->agirEn($this->commercial)->getJson("/api/devis/{$devis}/controles")->assertOk()
            ->assertJsonPath('envoi_possible', false)->assertJsonPath('confirmation_requise', false);
        $codes = $this->codes($controles->json('bloquants'));
        $this->assertContains('profil_incomplet', $codes);
        $this->assertContains('adresse_chantier_absente', $codes);
        $champs = array_column($controles->json('bloquants'), 'champ');
        $this->assertContains('raison_sociale', $champs);
        $this->assertContains('assurance_decennale', $champs);

        $refus = $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/envoyer", ['confirmation' => true])
            ->assertUnprocessable()->assertJsonPath('motif', 'controles_bloquants')->assertJsonValidationErrors('controles');
        $this->assertSame($codes, $this->codes($refus->json('bloquants')));

        // Rien n'a bougé : statut, document, moteur.
        $this->assertSame('en_preparation', $this->statut($devis));
        $this->assertSame(0, $this->chez(fn () => EnvoiDocument::query()->count()));
        $this->assertSame(0, $this->appelsAuMoteur());

        // Le profil complété, il ne reste que l'adresse.
        $this->profilComplet();
        $this->assertSame(['adresse_chantier_absente'], $this->codes(
            $this->agirEn($this->commercial)->getJson("/api/devis/{$devis}/controles")->assertOk()->json('bloquants')
        ));
    }

    public function test_une_validite_depassee_refuse_l_envoi(): void
    {
        $this->moteurDisponible();
        $this->profilComplet();
        [$client, $adresse] = $this->client();
        $devis = $this->devis($client, $adresse);

        // Devis écrit il y a 40 jours : sa validité est passée depuis 10 jours.
        $hier = now()->setTimezone('Europe/Paris')->subDays(10)->toDateString();
        $this->chez(fn () => Devis::query()->findOrFail($devis)->forceFill(['date_expiration' => $hier])->save());

        $controles = $this->agirEn($this->commercial)->getJson("/api/devis/{$devis}/controles")->assertOk()
            ->assertJsonPath('envoi_possible', false);
        $this->assertSame(['validite_depassee'], $this->codes($controles->json('bloquants')));
        $this->assertStringContainsString('est dépassée depuis le', $controles->json('bloquants.0.message'));

        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/envoyer", ['confirmation' => true])
            ->assertUnprocessable()->assertJsonPath('motif', 'controles_bloquants');
        $this->assertSame('en_preparation', $this->statut($devis));
        $this->assertSame(0, $this->appelsAuMoteur());

        // Le dernier jour de validité est encore un jour valable : le devis part.
        $aujourdhui = now()->setTimezone('Europe/Paris')->toDateString();
        $this->chez(fn () => Devis::query()->findOrFail($devis)->forceFill(['date_expiration' => $aujourdhui])->save());
        $this->agirEn($this->commercial)->getJson("/api/devis/{$devis}/controles")->assertOk()->assertJsonPath('bloquants', []);
        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/envoyer")->assertOk()->assertJsonPath('statut', 'envoye');
    }

    public function test_un_avertissement_demande_une_confirmation(): void
    {
        $this->moteurDisponible();
        $this->profilComplet();
        [$client, $adresse] = $this->client();
        $devis = $this->devis($client, $adresse, dechets: false);

        $controles = $this->agirEn($this->commercial)->getJson("/api/devis/{$devis}/controles")->assertOk()
            ->assertJsonPath('envoi_possible', true)->assertJsonPath('confirmation_requise', true)->assertJsonPath('bloquants', []);
        $this->assertSame(['dechets_quantite_absente'], $this->codes($controles->json('avertissements')));

        // Sans confirmation : 409, rien n'est envoyé.
        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/envoyer")
            ->assertStatus(409)->assertJsonPath('motif', 'confirmation_requise')
            ->assertJsonPath('avertissements.0.code', 'dechets_quantite_absente');
        $this->assertSame('en_preparation', $this->statut($devis));
        $this->assertSame(0, $this->appelsAuMoteur());

        // Avec confirmation : envoyé, et l'avertissement confirmé est gardé.
        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/envoyer", ['confirmation' => true])
            ->assertOk()->assertJsonPath('statut', 'envoye')
            ->assertJsonPath('document_envoye.avertissements.0.code', 'dechets_quantite_absente');

        $trace = $this->chez(fn () => Activity::query()->where('event', 'envoi_document')->firstOrFail());
        $this->assertSame(['dechets_quantite_absente'], $trace->properties['avertissements_confirmes']);
        $this->assertSame($this->commercial->id, (int) $trace->causer_id);
    }

    public function test_l_envoi_fige_le_pdf_et_son_empreinte(): void
    {
        $this->moteurDisponible();
        $this->profilComplet();
        [$client, $adresse] = $this->client();
        $devis = $this->devis($client, $adresse);

        // Aucun avertissement : pas de confirmation à donner.
        $this->agirEn($this->commercial)->getJson("/api/devis/{$devis}/controles")->assertOk()
            ->assertJsonPath('avertissements', [])->assertJsonPath('confirmation_requise', false);

        $empreinte = hash('sha256', self::PDF);
        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/envoyer")->assertOk()
            ->assertJsonPath('statut', 'envoye')
            ->assertJsonPath('document_envoye.empreinte', $empreinte)
            ->assertJsonPath('document_envoye.taille', strlen(self::PDF))
            ->assertJsonPath('document_envoye.type', 'devis')
            ->assertJsonPath('document_envoye.cgv_version', null)
            ->assertJsonPath('document_envoye.avertissements', []);

        // Le moteur a reçu la page du devis envoyé : plus de marque « Brouillon ».
        $this->assertSame(1, $this->appelsAuMoteur());
        $page = (string) Http::recorded()->last()[0]->body();
        $this->assertStringContainsString('Dupont Rénovation', $page);
        $this->assertStringNotContainsString('<div class="filigrane">', $page);

        // Le fichier est rangé, avec la même empreinte.
        $envoi = $this->chez(fn () => EnvoiDocument::query()->where('devis_id', $devis)->firstOrFail());
        $this->assertSame($empreinte, $envoi->empreinte);
        $this->assertSame($this->commercial->id, (int) $envoi->envoye_par);
        $this->assertStringStartsWith('entreprises/' . $this->entreprise->getTenantKey() . '/devis/' . $devis . '/', $envoi->chemin);
        Storage::disk()->assertExists($envoi->chemin);
        $this->assertSame(self::PDF, Storage::disk()->get($envoi->chemin));

        // Le profil change après l'envoi : le PDF servi reste le fichier figé, sans nouvel appel au moteur.
        $this->agirEn($this->direction)->putJson('/api/entreprise', ['raison_sociale' => 'Dupont et Fils'])->assertOk();
        $reponse = $this->agirEn($this->commercial)->get("/api/devis/{$devis}/pdf")->assertOk();
        $this->assertSame(self::PDF, $reponse->getContent());
        $this->assertSame('1', $reponse->headers->get('X-Document-Fige'));
        $this->assertSame($empreinte, $reponse->headers->get('X-Document-Empreinte'));
        $this->assertSame('application/pdf', $reponse->headers->get('Content-Type'));
        $this->assertSame(1, $this->appelsAuMoteur());

        // La liste des envois ; un deuxième envoi du même devis est refusé.
        $this->agirEn($this->commercial)->getJson("/api/devis/{$devis}/envois")->assertOk()
            ->assertJsonCount(1, 'envois')->assertJsonPath('envois.0.empreinte', $empreinte);
        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/envoyer")->assertUnprocessable()->assertJsonValidationErrors('statut');
        $this->assertSame(1, $this->chez(fn () => EnvoiDocument::query()->count()));
    }

    public function test_un_moteur_en_panne_refuse_l_envoi(): void
    {
        $this->profilComplet();
        [$client, $adresse] = $this->client();
        $devis = $this->devis($client, $adresse);

        Http::fake(fn () => throw new ConnectionException('Connexion refusée'));
        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/envoyer")
            ->assertStatus(503)->assertJsonPath('code', 'pdf_indisponible');

        // Rien n'a bougé.
        $this->assertSame('en_preparation', $this->statut($devis));
        $this->assertNull($this->chez(fn () => Devis::query()->findOrFail($devis)->envoye_le));
        $this->assertSame(0, $this->chez(fn () => EnvoiDocument::query()->count()));
        $this->assertSame(0, $this->chez(fn () => Activity::query()->whereIn('event', ['statut', 'envoi_document'])->count()));
    }

    public function test_un_document_modifie_ou_absent_n_est_pas_servi(): void
    {
        $this->moteurDisponible();
        $this->profilComplet();
        [$client, $adresse] = $this->client();
        $devis = $this->devis($client, $adresse);
        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/envoyer")->assertOk();
        $envoi = $this->chez(fn () => EnvoiDocument::query()->firstOrFail());

        // Fichier modifié : l'empreinte ne correspond plus.
        Storage::disk()->put($envoi->chemin, '%PDF-1.7 autre contenu');
        $this->agirEn($this->commercial)->getJson("/api/devis/{$devis}/pdf")
            ->assertStatus(500)->assertJsonPath('code', 'document_fige_illisible');

        // Fichier absent : même réponse ; le PDF n'est pas refabriqué.
        Storage::disk()->delete($envoi->chemin);
        $this->agirEn($this->commercial)->getJson("/api/devis/{$devis}/pdf")
            ->assertStatus(500)->assertJsonPath('code', 'document_fige_illisible');
        $this->assertSame(1, $this->appelsAuMoteur());
    }

    public function test_les_conditions_generales_jointes_sont_controlees_et_notees(): void
    {
        $this->moteurDisponible();
        $this->profilComplet();
        [$client, $adresse] = $this->client();
        $this->agirEn($this->direction)->putJson('/api/entreprise/cgv', ['clauses' => [
            ['titre' => 'I. Paiement', 'texte' => 'Acompte de {{acompte_pct}} à la commande.', 'public' => 'tous'],
            ['titre' => null, 'texte' => 'Tribunal compétent : {{tribunal_competent}}.', 'public' => 'professionnel'],
        ]])->assertOk()->assertJsonPath('version', 1);

        // Non validées, et l'acompte n'a pas de valeur. La clause « professionnel » ne compte pas pour un particulier.
        $premier = $this->devis($client, $adresse);
        $avertissements = $this->agirEn($this->commercial)->getJson("/api/devis/{$premier}/controles")->assertOk()->json('avertissements');
        $this->assertSame(['cgv_non_validees', 'cgv_variable_vide'], $this->codes($avertissements));
        $this->assertStringContainsString('Acompte', $avertissements[1]['message']);
        $this->assertStringNotContainsString('Tribunal', $avertissements[1]['message']);

        $this->agirEn($this->commercial)->postJson("/api/devis/{$premier}/envoyer", ['confirmation' => true])->assertOk()
            ->assertJsonPath('document_envoye.cgv_version', 1)->assertJsonPath('document_envoye.cgv_validee', false);

        // Acompte réglé et CGV validées : plus d'avertissement.
        $this->agirEn($this->direction)->putJson('/api/entreprise/conditions-reglement', ['acompte_pct' => 30])->assertOk();
        $this->agirEn($this->direction)->postJson('/api/entreprise/cgv/validation', ['juriste' => 'Maître Leroy'])->assertOk();
        $second = $this->devis($client, $adresse, prix: 2000.5);
        $this->agirEn($this->commercial)->getJson("/api/devis/{$second}/controles")->assertOk()->assertJsonPath('avertissements', []);
        $this->agirEn($this->commercial)->postJson("/api/devis/{$second}/envoyer")->assertOk()
            ->assertJsonPath('document_envoye.cgv_version', 1)->assertJsonPath('document_envoye.cgv_validee', true);

        // CGV non jointes à ce devis : ni contrôle, ni version notée.
        $this->agirEn($this->direction)->deleteJson('/api/entreprise/cgv/validation')->assertOk();
        $troisieme = $this->devis($client, $adresse, prix: 3000.5);
        $this->agirEn($this->commercial)->putJson("/api/devis/{$troisieme}/textes", ['cgv_jointes' => false])->assertOk();
        $this->agirEn($this->commercial)->postJson("/api/devis/{$troisieme}/envoyer")->assertOk()
            ->assertJsonPath('document_envoye.cgv_version', null);
    }

    public function test_un_doublon_probable_est_signale(): void
    {
        $this->moteurDisponible();
        $this->profilComplet();
        [$client, $adresse] = $this->client();

        $premier = $this->devis($client, $adresse);
        $numero = (string) $this->chez(fn () => Devis::query()->findOrFail($premier)->numero);
        // Seul pour l'instant : pas de doublon.
        $this->agirEn($this->commercial)->getJson("/api/devis/{$premier}/controles")->assertOk()->assertJsonPath('avertissements', []);

        // Même client, même chantier, même montant.
        $second = $this->devis($client, $adresse);
        $avertissements = $this->agirEn($this->commercial)->getJson("/api/devis/{$second}/controles")->assertOk()->json('avertissements');
        $this->assertSame(['doublon_probable'], $this->codes($avertissements));
        $this->assertStringContainsString($numero, $avertissements[0]['message']);

        // Un montant différent n'est pas un doublon.
        $autreMontant = $this->devis($client, $adresse, prix: 1200.5);
        $this->agirEn($this->commercial)->getJson("/api/devis/{$autreMontant}/controles")->assertOk()->assertJsonPath('avertissements', []);

        // Le devis privé d'un collègue n'est pas révélé.
        $collegue = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->devis($client, $adresse, $collegue, 'prive', 1200.5);
        $this->agirEn($this->commercial)->getJson("/api/devis/{$autreMontant}/controles")->assertOk()->assertJsonPath('avertissements', []);
    }

    public function test_les_droits_et_la_visibilite(): void
    {
        $this->moteurDisponible();
        $this->profilComplet();
        [$client, $adresse] = $this->client();
        $prive = $this->devis($client, $adresse, $this->commercial, 'prive');
        $commun = $this->devis($client, $adresse, prix: 800.5);

        // Devis privé : introuvable pour un autre commercial.
        $autre = $this->creerUtilisateur($this->entreprise, 'Commercial');
        foreach (['controles', 'envois'] as $route) {
            $this->agirEn($this->commercial)->getJson("/api/devis/{$prive}/{$route}")->assertOk();
            $this->agirEn($autre)->getJson("/api/devis/{$prive}/{$route}")->assertNotFound();
        }

        // Sans devis.voir : refus.
        foreach (['Direction', 'Commercial', 'Conducteur travaux', 'Administratif', 'Salarié terrain', 'Ressources Humaines'] as $role) {
            $utilisateur = $this->creerUtilisateur($this->entreprise, $role);
            $voit = $this->chez(fn (): bool => $utilisateur->can('devis.voir'));
            foreach (['controles', 'envois'] as $route) {
                $reponse = $this->agirEn($utilisateur)->getJson("/api/devis/{$commun}/{$route}");
                $voit ? $reponse->assertOk() : $reponse->assertForbidden();
            }
        }

        // Une autre entreprise ne voit rien, même après l'envoi.
        $this->agirEn($this->commercial)->postJson("/api/devis/{$commun}/envoyer")->assertOk();
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        foreach (['controles', 'envois', 'pdf'] as $route) {
            $this->agirEn($etranger)->getJson("/api/devis/{$commun}/{$route}")->assertNotFound();
        }
        $this->assertSame(0, $this->chez(fn () => EnvoiDocument::query()->count(), $ailleurs));

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/devis/{$commun}/controles")->assertUnauthorized();
        $this->getJson("/api/devis/{$commun}/envois")->assertUnauthorized();
    }

    public function test_sans_reglage_les_autres_tests_envoient_sans_controle_ni_document(): void
    {
        // Ce que font les tests écrits avant le lot P4 : profil vide, pas d'adresse, pas de moteur.
        $this->envoiSansControlesNiDocument();
        Http::fake();
        [$client] = $this->client();
        $devis = $this->devis($client, null, dechets: false);

        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/envoyer")->assertOk()
            ->assertJsonPath('statut', 'envoye')->assertJsonPath('document_envoye', null);
        $this->assertSame(0, $this->appelsAuMoteur());
        $this->assertSame(0, $this->chez(fn () => EnvoiDocument::query()->count()));
    }
}
