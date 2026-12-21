<?php

namespace Tests\Feature;

use App\Enums\TypeClient;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Devis;
use App\Models\Label;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Entreprise\ProfilEntreprise;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Lot P3a : blocs de texte de l'entreprise, textes du devis, médiateur et
 * labels (règles du 8 décembre 2026). Le moteur de PDF est simulé : les
 * tests regardent la page HTML qui lui est envoyée.
 */
class DevisTextesTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $commercial;

    private User $administratif;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake();
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 exemple', 200, ['Content-Type' => 'application/pdf'])]);
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    /** La page envoyée au moteur pour ce devis. */
    private function page(int $devisId, ?User $utilisateur = null): string
    {
        $this->agirEn($utilisateur ?? $this->commercial)->get("/api/devis/{$devisId}/pdf")->assertOk();

        return (string) Http::recorded()->last()[0]->body();
    }

    /**
     * Devis d'entreprise avec une ligne.
     *
     * @return array{id: int, client_id: int}
     */
    private function devis(?Client $client = null, string $portee = 'entreprise', ?User $auteur = null): array
    {
        $auteur ??= $this->commercial;
        $client ??= $this->chez(fn () => Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']));
        $id = (int) $this->agirEn($auteur)->postJson('/api/devis', [
            'client_id' => $client->id, 'titre' => 'Rénovation de la cuisine', 'portee' => $portee,
        ])->assertCreated()->json('id');
        $this->agirEn($auteur)->postJson("/api/devis/{$id}/lignes", [
            'libelle' => 'Pose du plan de travail', 'quantite' => 1, 'prix_unitaire_ht' => 500, 'prix_revient_unitaire' => 300,
        ])->assertCreated();

        return ['id' => $id, 'client_id' => (int) $client->id];
    }

    private function blocs(array $blocs): void
    {
        $this->agirEn($this->direction)->putJson('/api/entreprise/blocs-texte', $blocs)->assertOk();
    }

    public function test_les_blocs_de_texte_se_lisent_et_se_reglent(): void
    {
        // Vides au départ, lisibles par tous.
        $this->agirEn($this->commercial)->getJson('/api/entreprise/blocs-texte')->assertOk()
            ->assertJsonPath('engagements.contenu', '')->assertJsonPath('engagements.position', 'fin')
            ->assertJsonPath('mentions_libres.contenu', '')->assertJsonPath('dechets.contenu', '')
            ->assertJsonPath('modifiable', false);

        // Seul parametres.gerer les modifie.
        $this->agirEn($this->commercial)->putJson('/api/entreprise/blocs-texte', ['engagements' => ['contenu' => 'x']])->assertForbidden();
        $this->agirEn($this->administratif)->putJson('/api/entreprise/blocs-texte', [
            'engagements' => ['contenu' => "Un chantier propre.\r\nDes délais tenus.  ", 'position' => 'debut'],
            'dechets' => ['contenu' => 'Tri sur le chantier.'],
        ])->assertOk()
            ->assertJsonPath('engagements.contenu', "Un chantier propre.\nDes délais tenus.")
            ->assertJsonPath('engagements.position', 'debut')
            ->assertJsonPath('dechets.contenu', 'Tri sur le chantier.')
            ->assertJsonPath('mentions_libres.contenu', '')
            ->assertJsonPath('modifiable', true);

        // Mentions libres : mise en forme gardée, script retiré avec son contenu (21 décembre 2026).
        $this->agirEn($this->direction)->putJson('/api/entreprise/blocs-texte', ['mentions_libres' => ['contenu' => 'Devis <b>gratuit</b><script>alert(1)</script>.']])
            ->assertOk()->assertJsonPath('mentions_libres.contenu', 'Devis <strong>gratuit</strong>.');

        // Refus : trop long, position inconnue.
        $this->agirEn($this->direction)->putJson('/api/entreprise/blocs-texte', ['engagements' => ['contenu' => str_repeat('a', 4001)]])
            ->assertUnprocessable()->assertJsonValidationErrors('engagements.contenu');
        $this->agirEn($this->direction)->putJson('/api/entreprise/blocs-texte', ['engagements' => ['position' => 'milieu']])
            ->assertUnprocessable()->assertJsonValidationErrors('engagements.position');

        // Renvoyer le même texte n'écrit rien au journal : deux modifications réelles, deux lignes.
        $this->agirEn($this->direction)->putJson('/api/entreprise/blocs-texte', ['dechets' => ['contenu' => 'Tri sur le chantier.']])->assertOk();
        $journal = $this->chez(fn () => Activity::query()->where('event', 'blocs_texte')->orderBy('id')->get());
        $this->assertCount(2, $journal);
        $this->assertEquals($this->administratif->id, $journal[0]->causer_id);
        $this->assertSame('', data_get($journal[0]->properties, 'blocs.dechets.avant.contenu'));
        $this->assertSame('Tri sur le chantier.', data_get($journal[0]->properties, 'blocs.dechets.apres.contenu'));

        // Une autre entreprise a ses propres blocs.
        $ailleurs = $this->creerEntreprise();
        $this->agirEn($this->creerUtilisateur($ailleurs, 'Direction'))->getJson('/api/entreprise/blocs-texte')
            ->assertOk()->assertJsonPath('engagements.contenu', '');

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/entreprise/blocs-texte')->assertUnauthorized();
    }

    public function test_les_textes_d_un_devis_se_reglent(): void
    {
        $devis = $this->devis();

        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis['id']}/textes", [
            'commentaire_client' => "Bonjour,\nvoici notre proposition.",
            'engagements_visible' => false,
            'dechets_quantite' => 2.5, 'dechets_unite' => 'm3', 'dechets_cout_ht' => 180.5,
            'dechets_texte' => 'Benne posée dans la cour.',
        ])->assertOk()
            ->assertJsonPath('commentaire_client', "Bonjour,\nvoici notre proposition.")
            ->assertJsonPath('engagements_visible', false)
            ->assertJsonPath('mentions_libres_visible', true)
            ->assertJsonPath('dechets_quantite', 2.5)
            ->assertJsonPath('dechets_unite', 'm3')
            ->assertJsonPath('dechets_cout_ht', 180.5)
            ->assertJsonPath('dechets_texte', 'Benne posée dans la cour.');

        // La fiche du devis les donne ; les totaux ne bougent pas (le coût des déchets est une information).
        $this->agirEn($this->commercial)->getJson("/api/devis/{$devis['id']}")->assertOk()
            ->assertJsonPath('commentaire_client', "Bonjour,\nvoici notre proposition.")
            ->assertJsonPath('engagements_visible', false)
            ->assertJsonPath('dechets_unite', 'm3')
            ->assertJsonPath('total_ht', '500.00');

        // Seuls les champs envoyés changent ; un texte vidé redevient vide.
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis['id']}/textes", ['dechets_texte' => '  '])->assertOk()
            ->assertJsonPath('dechets_texte', null)->assertJsonPath('dechets_quantite', 2.5);
        // Retirer la quantité retire l'unité.
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis['id']}/textes", ['dechets_quantite' => null])->assertOk()
            ->assertJsonPath('dechets_quantite', null)->assertJsonPath('dechets_unite', null);

        // Refus.
        $refus = fn (array $corps, string $champ) => $this->agirEn($this->commercial)
            ->putJson("/api/devis/{$devis['id']}/textes", $corps)->assertUnprocessable()->assertJsonValidationErrors($champ);
        $refus(['dechets_quantite' => 3], 'dechets_unite');
        $refus(['dechets_quantite' => 3, 'dechets_unite' => 'litre'], 'dechets_unite');
        $refus(['dechets_quantite' => -1, 'dechets_unite' => 'kg'], 'dechets_quantite');
        $refus(['dechets_cout_ht' => -5], 'dechets_cout_ht');
        $refus(['commentaire_client' => str_repeat('a', 2001)], 'commentaire_client');

        // Journal : trois modifications réelles.
        $journal = $this->chez(fn () => Activity::query()->where('event', 'textes_devis')->orderBy('id')->get());
        $this->assertCount(3, $journal);
        $this->assertContains('commentaire_client', data_get($journal[0]->properties, 'champs'));
    }

    public function test_les_droits_sur_les_textes_d_un_devis(): void
    {
        $devis = $this->devis();
        $prive = $this->devis(null, 'prive');
        $corps = ['commentaire_client' => 'Bonjour.'];

        // Sans devis.modifier : refus.
        foreach (['Direction', 'Commercial', 'Conducteur travaux', 'Administratif', 'Salarié terrain', 'Ressources Humaines'] as $role) {
            $utilisateur = $this->creerUtilisateur($this->entreprise, $role);
            $peut = $this->chez(fn (): bool => $utilisateur->can('devis.modifier'));
            $reponse = $this->agirEn($utilisateur)->putJson("/api/devis/{$devis['id']}/textes", $corps);
            $peut ? $reponse->assertOk() : $reponse->assertForbidden();
        }

        // Le devis privé d'un autre est introuvable ; une autre entreprise ne voit rien.
        $this->agirEn($this->creerUtilisateur($this->entreprise, 'Commercial'))->putJson("/api/devis/{$prive['id']}/textes", $corps)->assertNotFound();
        $ailleurs = $this->creerEntreprise();
        $this->agirEn($this->creerUtilisateur($ailleurs, 'Direction'))->putJson("/api/devis/{$devis['id']}/textes", $corps)->assertNotFound();

        // Un devis envoyé ne se règle plus.
        $this->chez(fn () => Devis::query()->findOrFail($devis['id'])->forceFill(['statut' => 'envoye'])->save());
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis['id']}/textes", $corps)->assertUnprocessable()->assertJsonValidationErrors('devis');

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->putJson("/api/devis/{$devis['id']}/textes", $corps)->assertUnauthorized();
    }

    public function test_le_pdf_imprime_les_blocs_et_les_textes_du_devis(): void
    {
        $devis = $this->devis();

        // Rien de réglé : aucun de ces blocs n'est imprimé.
        $page = $this->page($devis['id']);
        foreach (['Nos engagements', 'Gestion des déchets', 'Informations complémentaires', 'class="commentaire"'] as $absent) {
            $this->assertStringNotContainsString($absent, $page);
        }

        $this->blocs([
            'engagements' => ['contenu' => 'Un chantier nettoyé chaque soir.'],
            'mentions_libres' => ['contenu' => 'Travaux sous quatre semaines.'],
            'dechets' => ['contenu' => 'Tri sur le chantier puis déchetterie.'],
        ]);
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis['id']}/textes", [
            'commentaire_client' => 'Voici notre proposition.',
            'dechets_quantite' => 2.5, 'dechets_unite' => 'm3', 'dechets_cout_ht' => 180.5,
        ])->assertOk();

        $page = $this->page($devis['id']);
        foreach (['Voici notre proposition.', 'Nos engagements', 'Un chantier nettoyé chaque soir.', 'class="engagements fin"',
            'Informations complémentaires', 'Travaux sous quatre semaines.',
            'Gestion des déchets', '2,5 m³', '180,50', 'Tri sur le chantier puis déchetterie.'] as $attendu) {
            $this->assertStringContainsString($attendu, $page);
        }

        // « Nos engagements » au début ; texte des déchets propre au devis ; blocs masqués sur ce devis.
        $this->blocs(['engagements' => ['position' => 'debut']]);
        $this->assertStringContainsString('class="engagements"', $this->page($devis['id']));

        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis['id']}/textes", [
            'dechets_texte' => 'Benne posée dans la cour.', 'engagements_visible' => false, 'mentions_libres_visible' => false,
        ])->assertOk();
        $page = $this->page($devis['id']);
        $this->assertStringContainsString('Benne posée dans la cour.', $page);
        foreach (['Tri sur le chantier puis déchetterie.', 'Nos engagements', 'Informations complémentaires', 'Travaux sous quatre semaines.'] as $absent) {
            $this->assertStringNotContainsString($absent, $page);
        }

        // Un autre devis de l'entreprise garde les blocs : le réglage est propre à chaque devis.
        $autre = $this->devis();
        $page = $this->page($autre['id']);
        $this->assertStringContainsString('Nos engagements', $page);
        $this->assertStringContainsString('Tri sur le chantier puis déchetterie.', $page);
    }

    public function test_le_mediateur_s_imprime_pour_un_particulier_seulement(): void
    {
        $particulier = $this->devis();
        $this->assertStringNotContainsString('Médiation de la consommation', $this->page($particulier['id']));

        $this->chez(function (): void {
            $entreprise = ProfilEntreprise::entreprise();
            $entreprise->forceFill(['mediateur_nom' => 'Médiateur du Bâtiment', 'mediateur_site' => 'mediateur.exemple.test'])->save();
        });
        $page = $this->page($particulier['id']);
        $this->assertStringContainsString('Médiation de la consommation', $page);
        $this->assertStringContainsString('Médiateur du Bâtiment, mediateur.exemple.test', $page);

        // Client qui n'est pas un particulier : pas de médiateur.
        $autreType = collect(TypeClient::cases())->first(fn (TypeClient $type): bool => $type !== TypeClient::Particulier);
        $societe = $this->chez(fn () => Client::create(['type' => $autreType->value, 'raison_sociale' => 'Atelier Durand']));
        $professionnel = $this->devis($societe);
        $this->assertStringNotContainsString('Médiation de la consommation', $this->page($professionnel['id']));
    }

    public function test_les_labels_se_gerent_et_s_impriment(): void
    {
        $envoi = fn (User $utilisateur, array $corps) => $this->agirEn($utilisateur)->post('/api/entreprise/labels', $corps, ['Accept' => 'application/json']);

        $this->agirEn($this->commercial)->getJson('/api/entreprise/labels')->assertOk()
            ->assertJsonCount(0, 'labels')->assertJsonPath('maximum', 3)->assertJsonPath('modifiable', false);
        $envoi($this->commercial, ['nom' => 'Qualibat'])->assertForbidden();

        // Création, avec ou sans visuel.
        $qualibat = (int) $envoi($this->administratif, ['nom' => 'Qualibat', 'numero' => 'E-123456', 'date_fin' => now()->addYear()->toDateString(),
            'visuel' => UploadedFile::fake()->image('qualibat.png', 800, 400)])
            ->assertCreated()->assertJsonPath('visuel', true)->assertJsonPath('expire', false)->json('id');
        $rge = (int) $envoi($this->direction, ['nom' => 'RGE Eco Artisan'])->assertCreated()->assertJsonPath('visuel', false)->json('id');
        $ancien = (int) $envoi($this->direction, ['nom' => 'Ancien label', 'numero' => 'OLD-1'])->assertCreated()->json('id');

        // Trois au plus ; un nom est obligatoire ; le SVG est refusé.
        $envoi($this->direction, ['nom' => 'Quatrième'])->assertUnprocessable()->assertJsonValidationErrors('nom');
        $svg = UploadedFile::fake()->createWithContent('label.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $this->agirEn($this->direction)->post("/api/entreprise/labels/{$rge}/visuel", ['visuel' => $svg], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('visuel');

        // Le visuel se lit (réduit à 400 points de large) et se remplace.
        $lecture = $this->agirEn($this->commercial)->get("/api/entreprise/labels/{$qualibat}/visuel")->assertOk();
        $this->assertSame('image/png', $lecture->headers->get('Content-Type'));
        $this->assertSame([400, 200], array_slice((array) getimagesizefromstring((string) $lecture->getContent()), 0, 2));
        $this->agirEn($this->commercial)->getJson("/api/entreprise/labels/{$rge}/visuel")->assertNotFound();
        $this->agirEn($this->commercial)->post("/api/entreprise/labels/{$rge}/visuel", ['visuel' => UploadedFile::fake()->image('rge.jpg', 100, 100)], ['Accept' => 'application/json'])->assertForbidden();
        $this->agirEn($this->direction)->post("/api/entreprise/labels/{$rge}/visuel", ['visuel' => UploadedFile::fake()->image('rge.jpg', 100, 100)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('visuel', true);

        // Un label expiré est signalé dans le profil et n'est plus imprimé.
        $this->agirEn($this->commercial)->putJson("/api/entreprise/labels/{$ancien}", ['date_fin' => '2020-01-01'])->assertForbidden();
        $this->agirEn($this->direction)->putJson("/api/entreprise/labels/{$ancien}", ['date_fin' => '2020-01-01'])
            ->assertOk()->assertJsonPath('expire', true);
        $profil = $this->agirEn($this->direction)->getJson('/api/entreprise')->assertOk();
        $this->assertContains('label_expire', collect($profil->json('avertissements'))->pluck('code')->all());

        $devis = $this->devis();
        $page = $this->page($devis['id']);
        $this->assertStringContainsString('class="labels"', $page);
        $this->assertStringContainsString('n° E-123456', $page);
        $this->assertStringContainsString('data:image/png;base64,', $page);
        $this->assertStringContainsString('data:image/jpeg;base64,', $page);
        $this->assertStringNotContainsString('Ancien label', $page);
        $this->assertStringNotContainsString('OLD-1', $page);

        // Une autre entreprise n'a pas ces labels.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->agirEn($etranger)->getJson('/api/entreprise/labels')->assertOk()->assertJsonCount(0, 'labels');
        $this->agirEn($etranger)->getJson("/api/entreprise/labels/{$qualibat}/visuel")->assertNotFound();
        $this->agirEn($etranger)->deleteJson("/api/entreprise/labels/{$qualibat}")->assertNotFound();

        // Archivage : la place se libère.
        $this->agirEn($this->commercial)->deleteJson("/api/entreprise/labels/{$ancien}")->assertForbidden();
        $this->agirEn($this->direction)->deleteJson("/api/entreprise/labels/{$ancien}")->assertNoContent();
        $this->agirEn($this->direction)->getJson('/api/entreprise/labels')->assertOk()->assertJsonCount(2, 'labels');
        $envoi($this->direction, ['nom' => 'Nouveau label'])->assertCreated();

        // Journal.
        $evenements = $this->chez(fn () => Activity::query()->whereIn('event', ['label_cree', 'label_modifie', 'label_archive'])->orderBy('id')->pluck('event')->all());
        $this->assertSame(['label_cree', 'label_cree', 'label_cree', 'label_modifie', 'label_modifie', 'label_archive', 'label_cree'], $evenements);
        $this->assertSame(3, $this->chez(fn () => Label::query()->count()));
    }

    public function test_une_version_recopie_les_textes_mais_pas_le_commentaire_vers_un_autre_client(): void
    {
        $devis = $this->devis();
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis['id']}/textes", [
            'commentaire_client' => 'Pour Madame Martin.', 'engagements_visible' => false,
            'dechets_quantite' => 400, 'dechets_unite' => 'kg', 'dechets_cout_ht' => 90, 'dechets_texte' => 'Benne dans la cour.',
        ])->assertOk();

        // Nouvelle version : tout suit.
        $versionId = (int) $this->agirEn($this->commercial)->postJson("/api/devis/{$devis['id']}/versions", ['mode' => 'en_plus'])->assertCreated()->json('id');
        $this->agirEn($this->commercial)->getJson("/api/devis/{$versionId}")->assertOk()
            ->assertJsonPath('commentaire_client', 'Pour Madame Martin.')
            ->assertJsonPath('engagements_visible', false)
            ->assertJsonPath('mentions_libres_visible', true)
            ->assertJsonPath('dechets_unite', 'kg')
            ->assertJsonPath('dechets_texte', 'Benne dans la cour.');

        // Duplication pour le même client : le commentaire suit.
        $copieId = (int) $this->agirEn($this->commercial)->postJson("/api/devis/{$devis['id']}/dupliquer", ['confirmation' => true])->assertCreated()->json('id');
        $this->agirEn($this->commercial)->getJson("/api/devis/{$copieId}")->assertOk()->assertJsonPath('commentaire_client', 'Pour Madame Martin.');

        // Duplication pour un autre client : le commentaire ne suit pas, le reste oui.
        $autre = $this->chez(fn () => Client::create(['type' => 'particulier', 'nom' => 'Durand']));
        $copieId = (int) $this->agirEn($this->commercial)->postJson("/api/devis/{$devis['id']}/dupliquer", [
            'client_id' => $autre->id, 'titre' => 'Cuisine Durand', 'confirmation' => true,
        ])->assertCreated()->json('id');
        $this->agirEn($this->commercial)->getJson("/api/devis/{$copieId}")->assertOk()
            ->assertJsonPath('commentaire_client', null)
            ->assertJsonPath('engagements_visible', false)
            ->assertJsonPath('dechets_texte', 'Benne dans la cour.');
    }
}
