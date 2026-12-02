<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\DeductionDevis;
use App\Models\Devis;
use App\Models\DevisParametres;
use App\Models\LigneDevis;
use App\Models\LigneDevisComposant;
use App\Models\LotDevis;
use App\Models\Opportunite;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Module Devis, lot V2 : comparatif entre versions, « Dupliquer » avec
 * alerte de doublon, une ligne par devis dans la liste.
 */
class DevisVersionsV2Test extends TestCase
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

    private function chez(callable $action): mixed
    {
        return $this->dansEntreprise($this->entreprise, $action);
    }

    /**
     * Devis créé par l'API (numéroté, avec son affaire) : un lot, deux
     * lignes (1 000 € et 2 × 250 € HT), un sous-détail, une remise de 10 %.
     * Total HT : 1 350 €.
     *
     * @return array{id: int, numero: string}
     */
    private function nouveauDevis(string $portee = 'entreprise', string $nomClient = 'Dupont'): array
    {
        $client = $this->chez(fn () => Client::create(['type' => 'particulier', 'nom' => $nomClient]));
        $reponse = $this->agirEn($this->commercial)->postJson('/api/devis', [
            'client_id' => $client->id, 'titre' => 'Rénovation de la salle de bain', 'portee' => $portee,
        ])->assertCreated();
        $id = (int) $reponse->json('id');

        $lotId = (int) $this->agirEn($this->commercial)->postJson("/api/devis/{$id}/lots", [
            'type' => 'lot', 'libelle' => 'Plomberie',
        ])->assertCreated()->json('id');

        $this->agirEn($this->commercial)->postJson("/api/devis/{$id}/lignes", [
            'libelle' => 'Pose de la douche', 'quantite' => 1, 'prix_unitaire_ht' => 1000, 'prix_revient_unitaire' => 600, 'lot_id' => $lotId,
        ])->assertCreated();
        $this->agirEn($this->commercial)->postJson("/api/devis/{$id}/lignes", [
            'libelle' => 'Faïence', 'quantite' => 2, 'prix_unitaire_ht' => 250, 'prix_revient_unitaire' => 150,
        ])->assertCreated();

        $this->chez(function () use ($id): void {
            $ligne = LigneDevis::query()->where('devis_id', $id)->where('libelle', 'Pose de la douche')->firstOrFail();
            LigneDevisComposant::create([
                'ligne_devis_id' => $ligne->id, 'type' => 'fourniture_libre', 'designation' => 'Receveur extra-plat',
                'quantite' => 1, 'unite' => 'u', 'prix_achat_ht' => 300, 'prix_vente_ht' => 450, 'ordre' => 1,
            ]);
            DeductionDevis::create(['devis_id' => $id, 'libelle' => 'Geste commercial', 'type' => 'pourcentage', 'valeur' => 10, 'ordre' => 1]);
            DevisParametres::query()->where('devis_id', $id)->update(['coefficient_zone' => 1.10]);
            Devis::query()->findOrFail($id)->recalculerTotaux();
        });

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

    private function creerVersion(int $devisId, string $mode = 'en_plus'): int
    {
        return (int) $this->agirEn($this->commercial)->postJson("/api/devis/{$devisId}/versions", ['mode' => $mode])
            ->assertCreated()->json('id');
    }

    /**
     * @return \Illuminate\Testing\TestResponse
     */
    private function dupliquer(int $devisId, array $corps = [], ?User $auteur = null)
    {
        return $this->agirEn($auteur ?? $this->commercial)->postJson("/api/devis/{$devisId}/dupliquer", $corps);
    }

    /**
     * @return \Illuminate\Testing\TestResponse
     */
    private function comparer(int $de, int $vers, ?User $auteur = null)
    {
        return $this->agirEn($auteur ?? $this->commercial)->getJson("/api/devis/{$de}/comparer/{$vers}");
    }

    /**
     * Dans la version : la douche est retirée, la faïence passe de 2 à 3, un
     * meuble vasque (500 €) est ajouté, la remise passe de 10 % à 5 %.
     * Total HT : (750 + 500) × 0,95 = 1 187,50 €.
     */
    private function transformer(int $versionId): void
    {
        $this->chez(function () use ($versionId): void {
            LigneDevis::query()->where('devis_id', $versionId)->where('libelle', 'Pose de la douche')->firstOrFail()->delete();
            LigneDevis::query()->where('devis_id', $versionId)->where('libelle', 'Faïence')->firstOrFail()->update(['quantite' => 3]);
            LigneDevis::create([
                'devis_id' => $versionId, 'libelle' => 'Meuble vasque', 'quantite' => 1, 'unite' => 'u',
                'prix_unitaire_ht' => 500, 'taux_tva' => 20, 'ordre' => 9,
            ]);
            DeductionDevis::query()->where('devis_id', $versionId)->update(['valeur' => 5]);
            Devis::query()->findOrFail($versionId)->recalculerTotaux();
        });
    }

    public function test_le_comparatif_montre_les_lignes_ajoutees_retirees_et_modifiees(): void
    {
        $devis = $this->nouveauDevis();
        $v2 = $this->creerVersion($devis['id']);
        $this->transformer($v2);

        $reponse = $this->comparer($devis['id'], $v2)->assertOk()
            ->assertJsonPath('de.numero', $devis['numero'])
            ->assertJsonPath('de.rang', 1)
            ->assertJsonPath('vers.numero', $devis['numero'] . '-V2')
            ->assertJsonPath('vers.rang', 2)
            ->assertJsonCount(1, 'lignes.ajoutees')
            ->assertJsonPath('lignes.ajoutees.0.libelle', 'Meuble vasque')
            ->assertJsonCount(1, 'lignes.retirees')
            ->assertJsonPath('lignes.retirees.0.libelle', 'Pose de la douche')
            ->assertJsonPath('lignes.retirees.0.lot', 'Plomberie')
            ->assertJsonCount(1, 'lignes.modifiees')
            ->assertJsonPath('lignes.modifiees.0.apres.libelle', 'Faïence')
            ->assertJsonPath('lignes.modifiees.0.champs', ['quantite'])
            ->assertJsonPath('lignes.inchangees', 0)
            ->assertJsonCount(1, 'remises.modifiees')
            ->assertJsonPath('remises.modifiees.0.apres.libelle', 'Geste commercial')
            ->assertJsonCount(0, 'remises.ajoutees')
            ->assertJsonCount(0, 'remises.retirees')
            ->assertJsonPath('resume', '1 ligne ajoutée, 1 ligne retirée, 1 ligne modifiée, 1 remise changée ; total HT −162,50 €.');

        $this->assertEqualsWithDelta(1350.0, (float) $reponse->json('de.total_ht'), 0.001);
        $this->assertEqualsWithDelta(1187.5, (float) $reponse->json('vers.total_ht'), 0.001);
        $this->assertEqualsWithDelta(-162.5, (float) $reponse->json('ecart.total_ht'), 0.001);
        $this->assertEqualsWithDelta(-12.04, (float) $reponse->json('ecart.pourcentage_ht'), 0.001);
        $this->assertEqualsWithDelta(2.0, (float) $reponse->json('lignes.modifiees.0.avant.quantite'), 0.001);
        $this->assertEqualsWithDelta(3.0, (float) $reponse->json('lignes.modifiees.0.apres.quantite'), 0.001);
        $this->assertEqualsWithDelta(250.0, (float) $reponse->json('lignes.modifiees.0.ecart_montant_ht'), 0.001);
        $this->assertEqualsWithDelta(10.0, (float) $reponse->json('remises.modifiees.0.avant.valeur'), 0.001);
        $this->assertEqualsWithDelta(5.0, (float) $reponse->json('remises.modifiees.0.apres.valeur'), 0.001);

        // Dans l'autre sens, ce qui était ajouté est retiré.
        $inverse = $this->comparer($v2, $devis['id'])->assertOk()
            ->assertJsonPath('lignes.ajoutees.0.libelle', 'Pose de la douche')
            ->assertJsonPath('lignes.retirees.0.libelle', 'Meuble vasque');
        $this->assertEqualsWithDelta(162.5, (float) $inverse->json('ecart.total_ht'), 0.001);

        // Le comparatif ne modifie rien.
        $this->assertSame(2, $this->chez(fn () => LigneDevis::query()->where('devis_id', $devis['id'])->count()));
        $this->assertSame(2, $this->chez(fn () => LigneDevis::query()->where('devis_id', $v2)->count()));
    }

    public function test_le_comparatif_suit_les_lignes_a_plusieurs_versions_d_ecart(): void
    {
        $devis = $this->nouveauDevis();
        $v2 = $this->creerVersion($devis['id']);
        $this->transformer($v2);
        $v3 = $this->creerVersion($v2);

        // Deux versions identiques.
        $this->comparer($v2, $v3)->assertOk()
            ->assertJsonCount(0, 'lignes.ajoutees')
            ->assertJsonCount(0, 'lignes.retirees')
            ->assertJsonCount(0, 'lignes.modifiees')
            ->assertJsonPath('lignes.inchangees', 2)
            ->assertJsonPath('remises.inchangees', 1)
            ->assertJsonPath('resume', 'Aucune différence dans les lignes ni dans les remises ; total HT identique.');

        // De la première à la troisième : la faïence est reconnue comme la même ligne.
        $this->comparer($devis['id'], $v3)->assertOk()
            ->assertJsonCount(1, 'lignes.ajoutees')
            ->assertJsonCount(1, 'lignes.retirees')
            ->assertJsonCount(1, 'lignes.modifiees')
            ->assertJsonPath('lignes.modifiees.0.apres.libelle', 'Faïence');

        // Deux versions sœurs, créées toutes deux depuis la première.
        $v4 = $this->creerVersion($devis['id']);
        $this->comparer($v4, $v3)->assertOk()
            ->assertJsonCount(1, 'lignes.modifiees')
            ->assertJsonPath('lignes.modifiees.0.champs', ['quantite']);
    }

    public function test_le_comparatif_refuse_deux_devis_sans_lien(): void
    {
        $devis = $this->nouveauDevis();
        $v2 = $this->creerVersion($devis['id']);
        $autre = $this->nouveauDevis('entreprise', 'Martin');

        $this->comparer($devis['id'], $autre['id'])->assertUnprocessable()->assertJsonValidationErrors('autre');
        $this->comparer($devis['id'], $devis['id'])->assertUnprocessable()->assertJsonValidationErrors('autre');
        $this->comparer($devis['id'], 999999)->assertNotFound();

        // Une copie par « Dupliquer » n'est pas une version.
        $copie = (int) $this->dupliquer($devis['id'], ['confirmation' => true])->assertCreated()->json('id');
        $this->comparer($devis['id'], $copie)->assertUnprocessable()->assertJsonValidationErrors('autre');

        // Une autre entreprise ne voit rien.
        $ailleurs = $this->creerEntreprise();
        $this->comparer($devis['id'], $v2, $this->creerUtilisateur($ailleurs, 'Direction'))->assertNotFound();
    }

    public function test_le_comparatif_suit_la_visibilite_des_devis(): void
    {
        $devis = $this->nouveauDevis('prive');
        $v2 = $this->creerVersion($devis['id']);
        $autreCommercial = $this->creerUtilisateur($this->entreprise, 'Commercial');

        $this->comparer($devis['id'], $v2, $autreCommercial)->assertNotFound();
        $this->comparer($devis['id'], $v2, $this->direction)->assertOk();

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/devis/{$devis['id']}/comparer/{$v2}")->assertUnauthorized();
    }

    public function test_dupliquer_previent_d_un_doublon_puis_cree_un_devis_independant(): void
    {
        $devis = $this->nouveauDevis();
        $origine = $this->enBase($devis['id']);

        // Même client, même chantier, même montant, devis encore ouvert : il faut confirmer.
        $this->dupliquer($devis['id'])->assertStatus(409)
            ->assertJsonPath('confirmation_requise', true)
            ->assertJsonCount(1, 'doublons')
            ->assertJsonPath('doublons.0.numero', $devis['numero'])
            ->assertJsonPath('doublons.0.statut_libelle', 'En préparation');
        $this->assertSame(1, $this->chez(fn () => Devis::query()->count()));

        $reponse = $this->dupliquer($devis['id'], ['confirmation' => true])->assertCreated()
            ->assertJsonPath('statut', 'en_preparation')
            ->assertJsonPath('version_origine_id', null)
            ->assertJsonPath('rang_version', null)
            ->assertJsonPath('devis_parent_id', null)
            ->assertJsonPath('client_id', $origine->client_id)
            ->assertJsonPath('portee', 'prive')
            ->assertJsonPath('auteur_id', $this->commercial->id)
            ->assertJsonPath('titre', 'Rénovation de la salle de bain')
            ->assertJsonPath('duplique_de.numero', $devis['numero'])
            ->assertJsonPath('version.nombre_de_versions', 1);
        $copieId = (int) $reponse->json('id');
        $numero = (string) $reponse->json('numero');

        $this->assertNotSame($devis['numero'], $numero);
        $this->assertStringNotContainsString('-V', $numero);
        $this->assertEqualsWithDelta(1350.0, (float) $reponse->json('total_ht'), 0.001);

        // La copie a sa propre affaire.
        $this->assertNotNull($reponse->json('opportunite_id'));
        $this->assertNotSame($origine->opportunite_id, $reponse->json('opportunite_id'));
        $this->assertSame(2, $this->chez(fn () => Opportunite::query()->count()));

        $this->chez(function () use ($copieId): void {
            $this->assertSame('Plomberie', LotDevis::query()->where('devis_id', $copieId)->sole()->libelle);
            $lignes = LigneDevis::query()->where('devis_id', $copieId)->get();
            $this->assertCount(2, $lignes);
            // Aucun lien avec les lignes du devis copié.
            $this->assertTrue($lignes->every(fn (LigneDevis $ligne): bool => $ligne->ligne_origine_id === null));
            $douche = $lignes->firstWhere('libelle', 'Pose de la douche');
            $this->assertEqualsWithDelta(600.0, (float) $douche->prix_revient_unitaire, 0.001);
            $this->assertSame('Receveur extra-plat', LigneDevisComposant::query()->where('ligne_devis_id', $douche->id)->sole()->designation);
            $this->assertEqualsWithDelta(10.0, (float) DeductionDevis::query()->where('devis_id', $copieId)->sole()->valeur, 0.001);
            $this->assertEqualsWithDelta(1.10, (float) DevisParametres::query()->where('devis_id', $copieId)->sole()->coefficient_zone, 0.001);
        });

        // Le devis copié n'a pas bougé, et la copie est tracée.
        $this->assertSame('en_preparation', (string) $this->enBase($devis['id'])->statut);
        $this->assertSame(1, $this->chez(fn () => Activity::query()
            ->where('event', 'created')
            ->where('subject_id', $copieId)
            ->where('properties->numero_source', $devis['numero'])
            ->count()));
    }

    public function test_dupliquer_un_devis_decide_ne_demande_rien(): void
    {
        $devis = $this->nouveauDevis();
        $this->passerA($devis['id'], 'refuse');

        $this->dupliquer($devis['id'])->assertCreated()->assertJsonPath('statut', 'en_preparation');
        $this->assertSame('refuse', (string) $this->enBase($devis['id'])->statut);
    }

    public function test_dupliquer_pour_un_autre_client(): void
    {
        $devis = $this->nouveauDevis();
        $martin = $this->chez(fn () => Client::create(['type' => 'particulier', 'nom' => 'Martin']));

        // Autre client : pas de doublon possible avec le devis copié.
        $this->dupliquer($devis['id'], ['client_id' => $martin->id, 'titre' => 'Salle de bain Martin', 'portee' => 'entreprise'])
            ->assertCreated()
            ->assertJsonPath('client_id', $martin->id)
            ->assertJsonPath('adresse_chantier_id', null)
            ->assertJsonPath('titre', 'Salle de bain Martin')
            ->assertJsonPath('portee', 'entreprise');

        $this->dupliquer($devis['id'], ['client_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('client_id');
        $this->dupliquer($devis['id'], ['client_id' => $martin->id, 'adresse_chantier_id' => 999999])
            ->assertUnprocessable()->assertJsonValidationErrors('adresse_chantier_id');
        $this->dupliquer($devis['id'], ['portee' => 'public'])->assertUnprocessable()->assertJsonValidationErrors('portee');

        // Le client d'une autre entreprise est inconnu ici.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->dansEntreprise($ailleurs, fn () => Client::create(['type' => 'particulier', 'nom' => 'Durand']));
        $this->dupliquer($devis['id'], ['client_id' => $etranger->id])->assertUnprocessable()->assertJsonValidationErrors('client_id');
    }

    public function test_les_notes_ne_suivent_pas_vers_un_autre_client(): void
    {
        $devis = $this->nouveauDevis();
        $notes = 'M. Dupont : accès par le portail vert, absent le mardi.';
        $this->chez(fn () => Devis::query()->findOrFail($devis['id'])->forceFill(['notes' => $notes])->save());
        $origine = $this->enBase($devis['id']);
        $martin = $this->chez(fn () => Client::create(['type' => 'particulier', 'nom' => 'Martin']));

        // Même client : les notes sont recopiées, que le client soit précisé ou non.
        $this->dupliquer($devis['id'], ['confirmation' => true])->assertCreated()
            ->assertJsonPath('notes', $notes)
            ->assertJsonPath('notes_recopiees', true);
        $this->dupliquer($devis['id'], ['client_id' => $origine->client_id, 'confirmation' => true])->assertCreated()
            ->assertJsonPath('notes', $notes)
            ->assertJsonPath('notes_recopiees', true);

        // Autre client : les notes restent vides, le reste est copié.
        $copieId = (int) $this->dupliquer($devis['id'], ['client_id' => $martin->id, 'titre' => 'Salle de bain Martin'])->assertCreated()
            ->assertJsonPath('client_id', $martin->id)
            ->assertJsonPath('notes', null)
            ->assertJsonPath('notes_recopiees', false)
            ->json('id');
        $this->assertNull($this->enBase($copieId)->notes);
        $this->assertSame(2, $this->chez(fn () => LigneDevis::query()->where('devis_id', $copieId)->count()));

        // Le devis d'origine garde ses notes, et une version (même client) les garde aussi.
        $this->assertSame($notes, $this->enBase($devis['id'])->notes);
        $this->assertSame($notes, $this->enBase($this->creerVersion($devis['id']))->notes);
    }

    public function test_un_autre_client_exige_un_nouveau_titre(): void
    {
        $devis = $this->nouveauDevis();
        $origine = $this->enBase($devis['id']);
        $martin = $this->chez(fn () => Client::create(['type' => 'particulier', 'nom' => 'Martin']));

        // Sans titre, ou avec un titre vide : refus, rien n'est créé.
        $this->dupliquer($devis['id'], ['client_id' => $martin->id])->assertUnprocessable()->assertJsonValidationErrors('titre');
        $this->dupliquer($devis['id'], ['client_id' => $martin->id, 'titre' => '   '])->assertUnprocessable()->assertJsonValidationErrors('titre');
        $this->assertSame(1, $this->chez(fn () => Devis::query()->count()));

        // Avec un titre : la copie est créée, avec un rappel de relecture.
        $reponse = $this->dupliquer($devis['id'], ['client_id' => $martin->id, 'titre' => 'Salle de bain Martin'])->assertCreated()
            ->assertJsonPath('titre', 'Salle de bain Martin')
            ->assertJsonPath('client_id', $martin->id);
        $this->assertStringContainsString('relisez', (string) $reponse->json('avertissement'));

        // Même client, précisé ou non : le titre est recopié, sans avertissement.
        foreach ([['confirmation' => true], ['client_id' => $origine->client_id, 'confirmation' => true]] as $corps) {
            $this->dupliquer($devis['id'], $corps)->assertCreated()
                ->assertJsonPath('titre', 'Rénovation de la salle de bain')
                ->assertJsonPath('avertissement', null);
        }

        // Même client avec un nouveau titre : il est pris.
        $this->dupliquer($devis['id'], ['titre' => 'Salle de bain, étage', 'confirmation' => true])->assertCreated()
            ->assertJsonPath('titre', 'Salle de bain, étage');
    }

    public function test_dupliquer_une_version_donne_un_devis_sans_lien(): void
    {
        $devis = $this->nouveauDevis();
        $v2 = $this->creerVersion($devis['id']);

        $copieId = (int) $this->dupliquer($v2, ['confirmation' => true])->assertCreated()
            ->assertJsonPath('version_origine_id', null)
            ->assertJsonCount(1, 'versions')
            ->json('id');

        $this->assertStringNotContainsString('-V', (string) $this->enBase($copieId)->numero);
        $this->agirEn($this->commercial)->getJson("/api/devis/{$devis['id']}")->assertOk()->assertJsonCount(2, 'versions');
    }

    public function test_un_avenant_ne_se_duplique_pas(): void
    {
        $devis = $this->nouveauDevis();
        $this->passerA($devis['id'], 'accepte');
        $avenantId = (int) $this->agirEn($this->commercial)->postJson("/api/devis/{$devis['id']}/avenants")->assertCreated()->json('id');

        $this->dupliquer($avenantId)->assertUnprocessable()->assertJsonValidationErrors('devis');
        // Le devis signé, lui, se duplique sans alerte : il n'est plus ouvert.
        $this->dupliquer($devis['id'])->assertCreated();
    }

    public function test_les_droits_de_duplication(): void
    {
        $devis = $this->nouveauDevis('prive');

        foreach (['Conducteur travaux', 'Administratif'] as $role) {
            $this->dupliquer($devis['id'], ['confirmation' => true], $this->creerUtilisateur($this->entreprise, $role))->assertForbidden();
        }
        // Le devis privé d'un autre et le devis d'une autre entreprise : introuvables.
        $this->dupliquer($devis['id'], ['confirmation' => true], $this->creerUtilisateur($this->entreprise, 'Commercial'))->assertNotFound();
        $ailleurs = $this->creerEntreprise();
        $this->dupliquer($devis['id'], ['confirmation' => true], $this->creerUtilisateur($ailleurs, 'Direction'))->assertNotFound();

        // La Direction duplique : la copie est à son nom.
        $this->dupliquer($devis['id'], ['confirmation' => true], $this->direction)->assertCreated()
            ->assertJsonPath('auteur_id', $this->direction->id);

        $this->app['auth']->forgetGuards();
        $this->postJson("/api/devis/{$devis['id']}/dupliquer")->assertUnauthorized();
    }

    public function test_la_liste_montre_une_ligne_par_devis(): void
    {
        $devis = $this->nouveauDevis();
        $v2 = $this->creerVersion($devis['id']);
        // La troisième version remplace la deuxième.
        $v3 = $this->creerVersion($v2, 'remplace');
        $seul = $this->nouveauDevis('entreprise', 'Martin');

        // Deux devis, donc deux lignes : la version montrée est la plus récente encore ouverte.
        $liste = $this->agirEn($this->commercial)->getJson('/api/devis')->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.id', $seul['id'])
            ->assertJsonPath('data.0.nombre_versions', 1)
            ->assertJsonPath('data.1.id', $v3)
            ->assertJsonPath('data.1.nombre_versions', 3);
        $this->assertSame($devis['numero'] . '-V3', $liste->json('data.1.numero'));

        // Toutes les versions, sur demande.
        $this->agirEn($this->commercial)->getJson('/api/devis?toutes_versions=1')->assertOk()->assertJsonPath('total', 4);
        $this->agirEn($this->commercial)->getJson("/api/devis?groupe={$v2}")->assertOk()->assertJsonPath('total', 3);

        // Le numéro d'une ancienne version retrouve le devis.
        $this->agirEn($this->commercial)->getJson('/api/devis?recherche=' . $devis['numero'] . '-V2')->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $v3);

        // Une version acceptée passe devant les autres.
        $this->passerA($devis['id'], 'accepte');
        $this->agirEn($this->commercial)->getJson('/api/devis')->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.1.id', $devis['id']);

        // Sans version ouverte ni acceptée : la plus récente.
        foreach ([$devis['id'], $v3] as $id) {
            $this->passerA($id, 'refuse');
        }
        $this->agirEn($this->commercial)->getJson('/api/devis')->assertOk()->assertJsonPath('data.1.id', $v3);
    }

    public function test_la_liste_ne_compte_que_les_versions_visibles(): void
    {
        $devis = $this->nouveauDevis('prive');
        $this->creerVersion($devis['id']);
        $autreCommercial = $this->creerUtilisateur($this->entreprise, 'Commercial');

        $this->agirEn($autreCommercial)->getJson('/api/devis')->assertOk()->assertJsonPath('total', 0);
        $this->agirEn($this->direction)->getJson('/api/devis')->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.nombre_versions', 2);
    }
}
