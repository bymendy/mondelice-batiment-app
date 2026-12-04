<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Client;
use App\Models\DeductionDevis;
use App\Models\DerogationDevis;
use App\Models\Devis;
use App\Models\LigneDevis;
use App\Models\LigneDevisComposant;
use App\Models\LotDevis;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Module Devis : avenant créé à partir d'un autre avenant du même devis
 * d'origine (décisions du 3 décembre 2026).
 */
class DevisAvenantsCopieTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $commercial;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    /**
     * Devis d'origine accepté, créé par l'API (numéroté, avec son affaire).
     *
     * @return array{id: int, numero: string}
     */
    private function devisAccepte(?User $auteur = null, array $corps = []): array
    {
        $auteur ??= $this->commercial;
        $client = $this->chez(fn () => Client::create(['type' => 'particulier', 'nom' => 'Dupont']));
        $reponse = $this->agirEn($auteur)->postJson('/api/devis', array_merge([
            'client_id' => $client->id, 'titre' => 'Rénovation de la salle de bain', 'portee' => 'entreprise',
        ], $corps))->assertCreated();
        $id = (int) $reponse->json('id');
        $this->agirEn($auteur)->postJson("/api/devis/{$id}/lignes", [
            'libelle' => 'Travaux', 'quantite' => 1, 'prix_unitaire_ht' => 1000, 'prix_revient_unitaire' => 600,
        ])->assertCreated();
        $this->passerA($id, 'accepte');

        return ['id' => $id, 'numero' => (string) $reponse->json('numero')];
    }

    private function passerA(int $devisId, string $statut): void
    {
        $this->chez(fn () => Devis::query()->findOrFail($devisId)->forceFill(['statut' => $statut])->save());
    }

    private function enBase(int $devisId): Devis
    {
        return $this->chez(fn () => Devis::query()->findOrFail($devisId));
    }

    /**
     * @return \Illuminate\Testing\TestResponse
     */
    private function creerAvenant(int $devisId, array $corps = [], ?User $auteur = null)
    {
        return $this->agirEn($auteur ?? $this->commercial)->postJson("/api/devis/{$devisId}/avenants", $corps);
    }

    /**
     * Avenant complet : un lot, deux lignes (dont une avec sous-détail), une remise, des notes.
     */
    private function avenantComplet(int $origineId): int
    {
        $id = (int) $this->creerAvenant($origineId, ['notes' => 'Accès par la cour.', 'validite_jours' => 15])->assertCreated()->json('id');

        $lotId = (int) $this->agirEn($this->commercial)->postJson("/api/devis/{$id}/lots", [
            'type' => 'lot', 'libelle' => 'Plomberie',
        ])->assertCreated()->json('id');
        $this->agirEn($this->commercial)->postJson("/api/devis/{$id}/lignes", [
            'libelle' => 'Pose de la douche', 'quantite' => 1, 'prix_unitaire_ht' => 1000, 'prix_revient_unitaire' => 600, 'lot_id' => $lotId,
        ])->assertCreated();
        $this->agirEn($this->commercial)->postJson("/api/devis/{$id}/lignes", [
            'libelle' => 'Dépose du lavabo prévu', 'quantite' => -1, 'prix_unitaire_ht' => 200, 'prix_revient_unitaire' => 120,
        ])->assertCreated();

        $this->chez(function () use ($id): void {
            $ligne = LigneDevis::query()->where('devis_id', $id)->where('libelle', 'Pose de la douche')->firstOrFail();
            LigneDevisComposant::create([
                'ligne_devis_id' => $ligne->id, 'type' => 'fourniture_libre', 'designation' => 'Receveur extra-plat',
                'quantite' => 1, 'unite' => 'u', 'prix_achat_ht' => 300, 'prix_vente_ht' => 450, 'ordre' => 1,
            ]);
            DeductionDevis::create(['devis_id' => $id, 'libelle' => 'Geste commercial', 'type' => 'pourcentage', 'valeur' => 10, 'ordre' => 1]);
            Devis::query()->findOrFail($id)->recalculerTotaux();
        });

        return $id;
    }

    public function test_un_avenant_reprend_le_contenu_d_un_autre_avenant(): void
    {
        $devis = $this->devisAccepte();
        $sourceId = $this->avenantComplet($devis['id']);
        $this->passerA($sourceId, 'refuse');
        $source = $this->enBase($sourceId);

        $reponse = $this->creerAvenant($devis['id'], ['copier_avenant_id' => $sourceId])->assertCreated()
            ->assertJsonPath('numero', $devis['numero'] . '-A2')
            ->assertJsonPath('rang_avenant', 2)
            ->assertJsonPath('devis_parent_id', $devis['id'])
            ->assertJsonPath('statut', 'en_preparation')
            ->assertJsonPath('titre', 'Avenant n° 2 au devis ' . $devis['numero'])
            ->assertJsonPath('notes', 'Accès par la cour.')
            ->assertJsonPath('validite_jours', 15)
            ->assertJsonPath('devis_origine.id', $devis['id'])
            ->assertJsonPath('copie_de.id', $sourceId)
            ->assertJsonPath('copie_de.numero', $devis['numero'] . '-A1');
        $copieId = (int) $reponse->json('id');
        $copie = $this->enBase($copieId);

        // Le contenu est le même, au centime.
        $this->assertEqualsWithDelta((float) $source->total_ht, (float) $copie->total_ht, 0.001);
        $this->assertEqualsWithDelta((float) $source->total_ttc, (float) $copie->total_ttc, 0.001);
        $this->assertEqualsWithDelta(720.0, (float) $copie->total_ht, 0.001);
        $this->assertSame(now()->toDateString(), $copie->date_devis->toDateString());

        $this->chez(function () use ($sourceId, $copieId): void {
            $this->assertSame(1, LotDevis::query()->where('devis_id', $copieId)->count());
            $lignes = LigneDevis::query()->where('devis_id', $copieId)->orderBy('id')->get();
            $this->assertSame(['Pose de la douche', 'Dépose du lavabo prévu'], $lignes->pluck('libelle')->all());
            // Copie indépendante : nouveau lot, aucun lien entre les lignes.
            $this->assertSame([null, null], $lignes->pluck('ligne_origine_id')->all());
            $this->assertEquals(LotDevis::query()->where('devis_id', $copieId)->value('id'), $lignes->first()->lot_id);
            $this->assertSame(1, LigneDevisComposant::query()->where('ligne_devis_id', $lignes->first()->id)->count());
            $this->assertSame(1, DeductionDevis::query()->where('devis_id', $copieId)->count());

            // L'avenant copié n'a pas bougé.
            $this->assertSame(2, LigneDevis::query()->where('devis_id', $sourceId)->count());
            $this->assertSame(1, DeductionDevis::query()->where('devis_id', $sourceId)->count());
        });
        $this->assertSame('refuse', (string) $this->enBase($sourceId)->statut);

        $entree = $this->chez(fn () => Activity::query()->where('event', 'created')->where('subject_id', $copieId)->latest('id')->firstOrFail());
        $this->assertEquals($sourceId, $entree->properties['copie_de']);
        $this->assertSame($devis['numero'] . '-A1', $entree->properties['numero_copie']);

        // La copie se modifie comme tout brouillon.
        $this->agirEn($this->commercial)->postJson("/api/devis/{$copieId}/lignes", [
            'libelle' => 'Robinetterie', 'quantite' => 1, 'prix_unitaire_ht' => 100, 'prix_revient_unitaire' => 60,
        ])->assertCreated();
        $this->assertEqualsWithDelta(720.0, (float) $this->enBase($sourceId)->total_ht, 0.001);
    }

    public function test_sans_avenant_a_recopier_l_avenant_part_vide(): void
    {
        $devis = $this->devisAccepte();
        $this->avenantComplet($devis['id']);

        $id = (int) $this->creerAvenant($devis['id'])->assertCreated()
            ->assertJsonPath('rang_avenant', 2)
            ->assertJsonPath('notes', null)
            ->assertJsonPath('copie_de', null)->json('id');

        $this->assertSame(0, $this->chez(fn () => LigneDevis::query()->where('devis_id', $id)->count()));
        $this->assertSame(30, (int) $this->enBase($id)->validite_jours);
    }

    public function test_un_avenant_encore_en_cours_demande_une_confirmation(): void
    {
        $devis = $this->devisAccepte();
        $sourceId = $this->avenantComplet($devis['id']);

        // Brouillon : confirmation demandée, rien n'est créé.
        $this->creerAvenant($devis['id'], ['copier_avenant_id' => $sourceId])
            ->assertStatus(409)
            ->assertJsonPath('confirmation_requise', true)
            ->assertJsonPath('avenant.id', $sourceId)
            ->assertJsonPath('avenant.statut', 'en_preparation');
        $this->assertSame(1, $this->chez(fn () => Devis::query()->where('devis_parent_id', $devis['id'])->count()));

        // Envoyé : même demande.
        $this->passerA($sourceId, 'envoye');
        $this->creerAvenant($devis['id'], ['copier_avenant_id' => $sourceId])->assertStatus(409);
        $this->creerAvenant($devis['id'], ['copier_avenant_id' => $sourceId, 'confirmation' => false])->assertStatus(409);

        $this->creerAvenant($devis['id'], ['copier_avenant_id' => $sourceId, 'confirmation' => true])->assertCreated()
            ->assertJsonPath('rang_avenant', 2);
        $this->assertSame('envoye', (string) $this->enBase($sourceId)->statut);
    }

    public function test_un_avenant_deja_decide_se_recopie_sans_confirmation(): void
    {
        $devis = $this->devisAccepte();
        $sourceId = $this->avenantComplet($devis['id']);

        foreach (['accepte', 'refuse', 'expire', 'annule'] as $rang => $statut) {
            $this->passerA($sourceId, $statut);
            $this->creerAvenant($devis['id'], ['copier_avenant_id' => $sourceId])->assertCreated()
                ->assertJsonPath('rang_avenant', $rang + 2);
        }

        // Un avenant accepté et sa copie acceptée s'ajoutent tous les deux au marché.
        $this->passerA($sourceId, 'accepte');
        $copieId = (int) $this->creerAvenant($devis['id'], ['copier_avenant_id' => $sourceId])->assertCreated()->json('id');
        $this->passerA($copieId, 'accepte');

        $fiche = $this->agirEn($this->commercial)->getJson("/api/devis/{$devis['id']}")->assertOk()
            ->assertJsonPath('marche.avenants_acceptes.nombre', 2);
        $this->assertEqualsWithDelta(1000 + 720 + 720, (float) $fiche->json('marche.cumul_ht'), 0.001);
    }

    public function test_le_titre_les_notes_et_la_validite_saisis_priment(): void
    {
        $devis = $this->devisAccepte();
        $sourceId = $this->avenantComplet($devis['id']);
        $this->passerA($sourceId, 'refuse');

        $this->creerAvenant($devis['id'], [
            'copier_avenant_id' => $sourceId, 'titre' => 'Douche, deuxième proposition', 'notes' => null, 'validite_jours' => 45,
        ])->assertCreated()
            ->assertJsonPath('titre', 'Douche, deuxième proposition')
            ->assertJsonPath('notes', null)
            ->assertJsonPath('validite_jours', 45);
    }

    public function test_les_derogations_ne_sont_pas_recopiees(): void
    {
        $devis = $this->devisAccepte();
        $sourceId = $this->avenantComplet($devis['id']);
        $this->chez(fn () => DerogationDevis::create([
            'devis_id' => $sourceId, 'type_seuil' => 'marge_globale_min', 'statut' => DerogationDevis::ACCEPTEE, 'seuil' => 25,
            'valeur_demandee' => 20, 'motif' => 'Client fidèle', 'demandeur_id' => $this->commercial->id, 'demandee_le' => now(),
        ]));
        $this->passerA($sourceId, 'refuse');

        $copieId = (int) $this->creerAvenant($devis['id'], ['copier_avenant_id' => $sourceId])->assertCreated()->json('id');

        $this->assertSame(0, $this->chez(fn () => DerogationDevis::query()->where('devis_id', $copieId)->count()));
        $this->assertSame(1, $this->chez(fn () => DerogationDevis::query()->where('devis_id', $sourceId)->count()));
    }

    public function test_seul_un_avenant_du_meme_devis_se_recopie(): void
    {
        $devis = $this->devisAccepte();
        $sourceId = $this->avenantComplet($devis['id']);
        $this->passerA($sourceId, 'refuse');

        $autre = $this->devisAccepte();
        $avenantAutre = (int) $this->creerAvenant($autre['id'])->assertCreated()->json('id');
        $this->passerA($avenantAutre, 'refuse');

        // Avenant d'un autre devis, devis d'origine lui-même, devis sans lien, identifiant inconnu.
        foreach ([$avenantAutre, $devis['id'], $autre['id'], 999999] as $id) {
            $this->creerAvenant($devis['id'], ['copier_avenant_id' => $id])
                ->assertUnprocessable()->assertJsonValidationErrors('copier_avenant_id');
        }
        $this->creerAvenant($devis['id'], ['copier_avenant_id' => 'abc'])
            ->assertUnprocessable()->assertJsonValidationErrors('copier_avenant_id');

        // Un avenant ne reçoit toujours pas d'avenant ; un devis non accepté non plus.
        $this->creerAvenant($sourceId, ['copier_avenant_id' => $sourceId])
            ->assertUnprocessable()->assertJsonValidationErrors('devis');
        $this->passerA($devis['id'], 'envoye');
        $this->creerAvenant($devis['id'], ['copier_avenant_id' => $sourceId])
            ->assertUnprocessable()->assertJsonValidationErrors('devis');

        $this->assertSame(1, $this->chez(fn () => Devis::query()->where('devis_parent_id', $devis['id'])->count()));
    }

    public function test_les_droits_et_la_visibilite(): void
    {
        $devis = $this->devisAccepte();
        $sourceId = $this->avenantComplet($devis['id']);
        $this->passerA($sourceId, 'refuse');

        // Sans la permission de créer un avenant : refus.
        foreach (['Administratif', 'Conducteur travaux'] as $role) {
            $this->creerAvenant($devis['id'], ['copier_avenant_id' => $sourceId], $this->creerUtilisateur($this->entreprise, $role))
                ->assertForbidden();
        }

        // La Direction recopie l'avenant d'un commercial.
        $this->creerAvenant($devis['id'], ['copier_avenant_id' => $sourceId], $this->direction)->assertCreated()
            ->assertJsonPath('auteur_id', $this->direction->id);

        // Un avenant privé d'un collègue est invisible : il ne se recopie pas.
        $collegue = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->chez(fn () => Devis::query()->findOrFail($sourceId)->forceFill(['portee' => 'prive'])->save());
        $this->creerAvenant($devis['id'], ['copier_avenant_id' => $sourceId], $collegue)
            ->assertUnprocessable()->assertJsonValidationErrors('copier_avenant_id');

        // Une autre entreprise ne voit ni le devis ni l'avenant.
        $voisine = $this->creerEntreprise();
        $voisin = $this->creerUtilisateur($voisine, 'Commercial');
        $this->creerAvenant($devis['id'], ['copier_avenant_id' => $sourceId], $voisin)->assertNotFound();
    }

    public function test_un_visiteur_non_connecte_est_refuse(): void
    {
        $devis = $this->devisAccepte();
        $sourceId = $this->avenantComplet($devis['id']);
        tenancy()->end();
        $this->app['auth']->forgetGuards();

        $this->postJson("/api/devis/{$devis['id']}/avenants", ['copier_avenant_id' => $sourceId])->assertUnauthorized();
    }
}
