<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Chantier;
use App\Models\ChantierStatut;
use App\Models\Client;
use App\Models\Devis;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AutomatisationDevis;
use App\Notifications\DevisAccepteChantier;
use App\Services\Chantiers\NumerotationChantiers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.9 : devis accepté → chantier (règles du 11 décembre 2026).
 */
class DevisAccepteChantierTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $commercial;

    private User $conducteur;

    private User $administratif;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->conducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $this->administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    /**
     * @return array{0: int, 1: int} Le client et son adresse de chantier.
     */
    private function client(): array
    {
        return $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });
    }

    /**
     * Devis envoyé, avec une ligne, créé par le commercial. `$forcer` pose des colonnes sans passer par les règles.
     */
    private function devisEnvoye(int $client, ?int $adresse, array $plus = [], array $forcer = []): int
    {
        $id = (int) $this->agirEn($this->commercial)->postJson('/api/devis', array_merge(
            ['client_id' => $client, 'titre' => 'Salle de bain complète'],
            $adresse === null ? [] : ['adresse_chantier_id' => $adresse],
            $plus
        ))->assertCreated()->json('id');
        $this->agirEn($this->commercial)->postJson("/api/devis/{$id}/lignes", [
            'libelle' => 'Pose du carrelage', 'quantite' => 1, 'prix_unitaire_ht' => 1000.5,
        ])->assertCreated();
        $this->chez(fn () => Devis::query()->findOrFail($id)->forceFill(array_merge(['statut' => 'envoye', 'envoye_le' => now()->subDay()], $forcer))->save());

        return $id;
    }

    private function accepter(int $devis, ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->commercial)->postJson("/api/devis/{$devis}/statut", [
            'statut' => 'accepte', 'confirmation' => true, 'motif' => 'Accord du client', 'preuve_acceptation' => 'Devis signé reçu par e-mail.',
        ]);
    }

    private function chantierDe(int $devis): ?Chantier
    {
        return $this->chez(fn () => Chantier::query()->where('devis_id', $devis)->first());
    }

    private function nombreDeChantiers(?Tenant $entreprise = null): int
    {
        return (int) $this->chez(fn () => Chantier::query()->count(), $entreprise);
    }

    public function test_un_devis_accepte_cree_son_chantier_a_planifier(): void
    {
        [$client, $adresse] = $this->client();
        $devis = $this->devisEnvoye($client, $adresse, [], ['acompte_pct' => 30]);
        $relu = $this->chez(fn () => Devis::query()->findOrFail($devis));
        $this->assertSame(0, $this->nombreDeChantiers());

        // Le commercial accepte : il n'a pas le droit de créer un chantier, c'est l'application qui le crée.
        $this->assertFalse($this->chez(fn (): bool => $this->commercial->can('chantiers.creer')));
        $reponse = $this->accepter($devis)->assertOk()->assertJsonPath('statut', 'accepte');

        $chantier = $this->chantierDe($devis);
        $this->assertNotNull($chantier);
        $this->assertSame(1, $this->nombreDeChantiers());
        $this->assertMatchesRegularExpression('/^CH\d{4}-0001$/', (string) $chantier->numero);
        $this->assertSame('a_planifier', (string) $chantier->statut);
        $this->assertNotNull($chantier->statut_change_le);
        $this->assertSame('Salle de bain complète', $chantier->titre);
        $this->assertSame($client, (int) $chantier->client_id);
        $this->assertSame($adresse, (int) $chantier->adresse_chantier_id);
        $this->assertSame((int) $relu->opportunite_id, (int) $chantier->opportunite_id);
        $this->assertNull($chantier->responsable_id);
        $this->assertSame($this->commercial->id, (int) $chantier->cree_par);

        // La réponse donne le chantier et dit qu'il vient d'être créé.
        $reponse->assertJsonPath('chantier.id', $chantier->id)
            ->assertJsonPath('chantier.numero', $chantier->numero)
            ->assertJsonPath('chantier.statut', 'a_planifier')
            ->assertJsonPath('chantier.statut_libelle', 'À planifier')
            ->assertJsonPath('chantier.origine', 'cree');

        // L'historique des statuts garde « Créé → À planifier ».
        $historique = $this->chez(fn () => ChantierStatut::query()->where('chantier_id', $chantier->id)->get());
        $this->assertCount(1, $historique);
        $this->assertSame(['cree', 'a_planifier'], [$historique[0]->statut_depuis, $historique[0]->statut_vers]);
        $this->assertStringContainsString((string) $relu->numero, (string) $historique[0]->motif);

        // Le journal : une écriture du système, sans auteur humain ; la personne qui a accepté y est notée.
        $entree = $this->chez(fn () => Activity::query()->where('event', 'created')->where('subject_id', $chantier->id)
            ->where('description', 'like', 'Chantier %')->sole());
        $this->assertSame('system', $entree->triggered_by);
        $this->assertSame('devis_accepte', $entree->automation_rule);
        $this->assertNull($entree->causer_id);
        $this->assertSame($this->commercial->id, (int) $entree->properties['declenche_par']);
        $this->assertSame($devis, (int) $entree->properties['devis_id']);
        // L'acceptation elle-même reste une action humaine.
        $statut = $this->chez(fn () => Activity::query()->where('event', 'statut')->where('subject_id', $devis)
            ->where('description', 'like', 'Devis %')->latest('id')->first());
        $this->assertNotSame('system', $statut->triggered_by);

        // Le conducteur voit le chantier, son devis et le montant du marché ; il ne peut plus le supprimer, il l'annule.
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier->id}")->assertOk()
            ->assertJsonPath('devis.id', $devis)->assertJsonPath('statut_famille', 'preparation')->assertJsonPath('a_completer', []);
        $this->agirEn($this->conducteur)->deleteJson("/api/chantiers/{$chantier->id}")->assertUnprocessable();

        // Chantier à planifier : Direction et conducteur. Acompte à émettre : Direction et administratif. Pas la personne qui a accepté.
        $planifier = fn (DevisAccepteChantier $n): bool => $n->evenement === DevisAccepteChantier::CHANTIER_A_PLANIFIER && $n->chantier->is($chantier);
        $montant = round(((float) $relu->total_ttc) * 30.0 / 100, 2);
        $this->assertGreaterThan(0, $montant);
        $acompte = fn (DevisAccepteChantier $n): bool => $n->evenement === DevisAccepteChantier::ACOMPTE_A_EMETTRE
            && abs($n->contexte['acompte_ttc'] - $montant) < 0.001 && abs($n->contexte['acompte_pct'] - 30) < 0.001;
        Notification::assertSentTo($this->direction, DevisAccepteChantier::class, $planifier);
        Notification::assertSentTo($this->conducteur, DevisAccepteChantier::class, $planifier);
        Notification::assertNotSentTo($this->administratif, DevisAccepteChantier::class, $planifier);
        Notification::assertSentTo($this->direction, DevisAccepteChantier::class, $acompte);
        Notification::assertSentTo($this->administratif, DevisAccepteChantier::class, $acompte);
        Notification::assertNotSentTo($this->conducteur, DevisAccepteChantier::class, $acompte);
        Notification::assertNotSentTo($this->commercial, DevisAccepteChantier::class);
        Notification::assertNotSentTo($this->commercial, AutomatisationDevis::class);

        // Le texte de l'alerte est lisible tel quel.
        $texte = (new DevisAccepteChantier($chantier, $relu, DevisAccepteChantier::ACOMPTE_A_EMETTRE, ['acompte_pct' => 30.0, 'acompte_ttc' => 360.18]))
            ->toArray($this->direction)['message'];
        $this->assertStringContainsString('30 %', $texte);
        $this->assertStringContainsString('360,18 TTC', $texte);
    }

    public function test_un_avenant_accepte_ne_cree_pas_de_chantier(): void
    {
        [$client, $adresse] = $this->client();
        $devis = $this->devisEnvoye($client, $adresse);
        $this->accepter($devis)->assertOk();
        $chantier = $this->chantierDe($devis);

        $avenant = (int) $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/avenants", ['titre' => 'Ajout d\'une douche'])
            ->assertCreated()->json('id');
        $this->agirEn($this->commercial)->postJson("/api/devis/{$avenant}/lignes", [
            'libelle' => 'Receveur de douche', 'quantite' => 1, 'prix_unitaire_ht' => 300.5,
        ])->assertCreated();
        $this->chez(fn () => Devis::query()->findOrFail($avenant)->forceFill(['statut' => 'envoye', 'envoye_le' => now()])->save());

        // L'avenant rejoint le chantier de son devis : rien n'est créé.
        $this->accepter($avenant)->assertOk()->assertJsonPath('statut', 'accepte')
            ->assertJsonPath('chantier.id', $chantier->id)->assertJsonPath('chantier.origine', null);
        $this->assertSame(1, $this->nombreDeChantiers());
        $this->assertNull($this->chantierDe($avenant));

        // Un devis refusé ne crée rien non plus.
        $refuse = $this->devisEnvoye($client, $adresse);
        $this->agirEn($this->commercial)->postJson("/api/devis/{$refuse}/statut", ['statut' => 'refuse', 'motif' => 'Trop cher'])
            ->assertOk()->assertJsonPath('chantier', null);
        $this->assertSame(1, $this->nombreDeChantiers());
    }

    public function test_un_devis_sans_adresse_cree_un_chantier_a_completer(): void
    {
        [$client, $adresse] = $this->client();
        $devis = $this->devisEnvoye($client, null, ['titre' => 'Dépannage chauffe-eau']);
        $this->accepter($devis)->assertOk()->assertJsonPath('chantier.origine', 'cree');

        $chantier = $this->chantierDe($devis);
        $this->assertNull($chantier->adresse_chantier_id);
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier->id}")->assertOk()
            ->assertJsonPath('a_completer', ['adresse_chantier_id']);

        // Sans adresse, le chantier se modifie, mais ne se planifie pas et ne démarre pas.
        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$chantier->id}", [
            'responsable_id' => $this->conducteur->id, 'debut_prevu_le' => '2027-01-11', 'fin_prevue_le' => '2027-01-15',
        ])->assertOk();
        $this->agirEn($this->conducteur)->postJson("/api/chantiers/{$chantier->id}/statut", ['statut' => 'planifie'])
            ->assertUnprocessable()->assertJsonValidationErrors('adresse_chantier_id');
        $this->agirEn($this->conducteur)->postJson("/api/chantiers/{$chantier->id}/statut", ['statut' => 'en_cours'])
            ->assertUnprocessable()->assertJsonValidationErrors('adresse_chantier_id');

        // L'adresse se complète, même si le chantier n'est plus « Créé » : une adresse de chantier de ce client.
        $autre = $this->chez(function (): int {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Durand', 'prenom' => 'Paul']);

            return (int) $client->adresses()->create(['type' => 'chantier', 'ligne1' => '3 rue Haute', 'code_postal' => '69001', 'ville' => 'Lyon'])->id;
        });
        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$chantier->id}", ['adresse_chantier_id' => $autre])
            ->assertUnprocessable()->assertJsonValidationErrors('adresse_chantier_id');
        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$chantier->id}", ['adresse_chantier_id' => $adresse])
            ->assertOk()->assertJsonPath('adresse_chantier_id', $adresse)->assertJsonPath('a_completer', []);
        $this->agirEn($this->conducteur)->postJson("/api/chantiers/{$chantier->id}/statut", ['statut' => 'planifie'])
            ->assertOk()->assertJsonPath('statut', 'planifie');

        // Une fois remplie, l'adresse est figée comme les autres.
        $seconde = $this->chez(fn (): int => (int) Client::query()->findOrFail($client)->adresses()
            ->create(['type' => 'chantier', 'ligne1' => '8 quai Saint-Antoine', 'code_postal' => '69002', 'ville' => 'Lyon'])->id);
        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$chantier->id}", ['adresse_chantier_id' => $seconde])
            ->assertUnprocessable()->assertJsonValidationErrors('adresse_chantier_id');
    }

    public function test_le_devis_se_rattache_au_seul_chantier_sans_devis_de_la_meme_affaire(): void
    {
        [$client, $adresse] = $this->client();
        $manuel = function (int $affaire) use ($client, $adresse): int {
            return (int) $this->agirEn($this->conducteur)->postJson('/api/chantiers', [
                'titre' => 'Travaux commencés avant la signature', 'client_id' => $client, 'adresse_chantier_id' => $adresse, 'opportunite_id' => $affaire,
            ])->assertCreated()->json('id');
        };
        $affaireDe = fn (int $devis): int => (int) $this->chez(fn () => Devis::query()->findOrFail($devis)->opportunite_id);

        // Un seul chantier sans devis sur l'affaire : le devis s'y rattache, rien n'est créé.
        $devis = $this->devisEnvoye($client, $adresse);
        $existant = $manuel($affaireDe($devis));
        $this->accepter($devis)->assertOk()->assertJsonPath('chantier.id', $existant)->assertJsonPath('chantier.origine', 'rattache')
            ->assertJsonPath('chantier.statut', 'cree');
        $this->assertSame(1, $this->nombreDeChantiers());
        $relu = $this->chantierDe($devis);
        $this->assertSame($existant, (int) $relu->id);
        $this->assertSame('Travaux commencés avant la signature', $relu->titre);
        $this->assertSame(0, $this->chez(fn () => ChantierStatut::query()->count()));
        $entree = $this->chez(fn () => Activity::query()->where('event', 'devis_rattache')->where('subject_id', $existant)->sole());
        $this->assertSame('system', $entree->triggered_by);
        $this->assertSame('devis_accepte', $entree->automation_rule);
        $this->assertSame($devis, (int) $entree->properties['devis_id']);
        $this->assertSame($this->commercial->id, (int) $entree->properties['declenche_par']);
        // Pas d'alerte « chantier à planifier » : le chantier existait déjà.
        Notification::assertNotSentTo($this->conducteur, DevisAccepteChantier::class);

        // Deux chantiers sans devis sur l'affaire : l'application ne choisit pas, elle crée.
        $second = $this->devisEnvoye($client, $adresse);
        $manuel($affaireDe($second));
        $manuel($affaireDe($second));
        $this->accepter($second)->assertOk()->assertJsonPath('chantier.origine', 'cree');
        $this->assertSame(4, $this->nombreDeChantiers());

        // Un chantier annulé ne compte pas.
        $troisieme = $this->devisEnvoye($client, $adresse);
        $annule = $manuel($affaireDe($troisieme));
        $this->chez(fn () => Chantier::query()->findOrFail($annule)->forceFill(['statut' => 'annule'])->save());
        $this->accepter($troisieme)->assertOk()->assertJsonPath('chantier.origine', 'cree');
        $this->assertNotSame($annule, (int) $this->chantierDe($troisieme)->id);
        $this->assertNull($this->chez(fn () => Chantier::query()->findOrFail($annule)->devis_id));
    }

    public function test_un_devis_prive_donne_un_chantier_visible_et_les_entreprises_restent_cloisonnees(): void
    {
        [$client, $adresse] = $this->client();
        $prive = $this->devisEnvoye($client, $adresse, ['portee' => 'prive']);
        $this->agirEn($this->conducteur)->getJson("/api/devis/{$prive}")->assertNotFound();

        $this->accepter($prive)->assertOk()->assertJsonPath('chantier.origine', 'cree');
        $chantier = $this->chantierDe($prive);
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier->id}")->assertOk()->assertJsonPath('numero', $chantier->numero);
        $this->agirEn($this->conducteur)->getJson("/api/devis/{$prive}")->assertNotFound();

        // Une autre entreprise ne voit rien et n'a reçu aucun chantier.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->agirEn($etranger)->getJson("/api/chantiers/{$chantier->id}")->assertNotFound();
        $this->assertSame(0, $this->nombreDeChantiers($ailleurs));
        Notification::assertNotSentTo($etranger, DevisAccepteChantier::class);
    }

    public function test_si_le_chantier_ne_peut_pas_etre_cree_le_devis_n_est_pas_accepte(): void
    {
        [$client, $adresse] = $this->client();
        $devis = $this->devisEnvoye($client, $adresse);

        $this->app->bind(NumerotationChantiers::class, fn () => new class extends NumerotationChantiers
        {
            public function attribuer(Chantier $chantier): string
            {
                throw new RuntimeException('Numérotation en panne.');
            }
        });

        $this->accepter($devis)->assertStatus(500);

        // Tout est annulé : le devis reste « Envoyé », aucun chantier, aucune alerte.
        $relu = $this->chez(fn () => Devis::query()->findOrFail($devis));
        $this->assertSame('envoye', (string) $relu->statut);
        $this->assertNull($relu->accepte_le);
        $this->assertSame(0, $this->nombreDeChantiers());
        Notification::assertNothingSent();
    }
}
