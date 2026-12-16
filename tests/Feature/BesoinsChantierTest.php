<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Chantier;
use App\Models\Client;
use App\Models\CommandeFournisseur;
use App\Models\Devis;
use App\Models\Fournisseur;
use App\Models\Fourniture;
use App\Models\LigneDevis;
use App\Models\LigneDevisComposant;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.10, lot A3 : besoins en fournitures d'un chantier, calculés depuis
 * le devis accepté et ses avenants, et commandes préparées à partir de ces
 * besoins (règles du 16 décembre 2026).
 */
class BesoinsChantierTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $conducteur;

    private User $commercial;

    private User $administratif;

    private int $pointP;

    private int $cedeo;

    private int $carreaux;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->conducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $this->commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $this->pointP = (int) $this->chez(fn () => Fournisseur::create(['nom' => 'Point P'])->id);
        $this->cedeo = (int) $this->chez(fn () => Fournisseur::create(['nom' => 'Cedeo'])->id);
        $this->carreaux = $this->fourniture($this->pointP, 'CAR-60', 'Carreaux 60 × 60', 'm²', 18.5);
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    private function fourniture(?int $fournisseur, string $reference, string $designation, string $unite, ?float $prixAchat): int
    {
        return (int) $this->chez(fn () => Fourniture::create([
            'fournisseur_id' => $fournisseur, 'reference' => $reference, 'designation' => $designation, 'unite' => $unite,
            'prix_achat_ht' => $prixAchat, 'prix_vente_ht' => 30, 'prix_vente_saisi' => true,
        ])->id);
    }

    /**
     * Devis sans ligne, créé par l'API.
     */
    private function devis(string $portee = 'entreprise'): int
    {
        [$client, $adresse] = $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });

        return (int) $this->agirEn($this->commercial)->postJson('/api/devis', [
            'client_id' => $client, 'adresse_chantier_id' => $adresse, 'titre' => 'Salle de bain complète', 'portee' => $portee,
        ])->assertCreated()->json('id');
    }

    /**
     * Ajoute une ligne et son sous-détail, sans passer par la bibliothèque.
     *
     * @param list<array<string, mixed>> $composants
     */
    private function ligne(int $devis, float $quantite, array $composants, string $libelle = 'Pose de carrelage'): void
    {
        $this->chez(function () use ($devis, $quantite, $composants, $libelle): void {
            $ligne = LigneDevis::create([
                'devis_id' => $devis, 'libelle' => $libelle, 'quantite' => $quantite, 'unite' => 'm²', 'prix_unitaire_ht' => 60, 'taux_tva' => 10,
                'ordre' => ((int) LigneDevis::query()->where('devis_id', $devis)->max('ordre')) + 1,
            ]);
            foreach ($composants as $rang => $composant) {
                LigneDevisComposant::create(array_merge(['ligne_devis_id' => $ligne->id, 'prix_vente_ht' => 10, 'ordre' => $rang + 1], $composant));
            }
        });
    }

    private function carreaux(float $parUnite = 1.1): array
    {
        return ['type' => 'fourniture_base', 'designation' => 'Carreaux 60 × 60', 'quantite' => $parUnite, 'unite' => 'm²',
            'prix_achat_ht' => 15, 'fourniture_id' => $this->carreaux, 'fourniture_standard_id' => $this->carreaux];
    }

    private function colle(float $parUnite = 0.25): array
    {
        return ['type' => 'fourniture_libre', 'designation' => 'Colle spéciale grand format', 'quantite' => $parUnite, 'unite' => 'sac', 'prix_achat_ht' => 9];
    }

    private function accepter(int $devis): void
    {
        $this->chez(fn () => Devis::query()->findOrFail($devis)->forceFill(['statut' => 'accepte'])->save());
    }

    /** Chantier né du devis accepté (création à la main, par la Direction). */
    private function chantier(int $devis): int
    {
        $this->accepter($devis);

        return (int) $this->agirEn($this->direction)->postJson('/api/chantiers', ['devis_id' => $devis])->assertCreated()->json('id');
    }

    private function avenant(int $devis, float $quantite, array $composants, bool $accepte = true): int
    {
        $id = (int) $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/avenants", ['titre' => 'Travaux en plus'])->assertCreated()->json('id');
        $this->ligne($id, $quantite, $composants, 'Complément');
        if ($accepte) {
            $this->accepter($id);
        }

        return $id;
    }

    private function besoins(int $chantier, ?User $lecteur = null): TestResponse
    {
        return $this->agirEn($lecteur ?? $this->conducteur)->getJson("/api/chantiers/{$chantier}/besoins-fournitures");
    }

    private function commander(int $chantier, array $lignes, ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->postJson("/api/chantiers/{$chantier}/commandes-depuis-besoins", ['lignes' => $lignes]);
    }

    /** @return array<string, array<string, mixed>> Les besoins, par désignation. */
    private function parDesignation(TestResponse $reponse): array
    {
        return collect($reponse->json('besoins'))->keyBy('designation')->all();
    }

    public function test_les_besoins_viennent_du_devis_accepte_et_de_ses_avenants(): void
    {
        $devis = $this->devis();
        // 20 m² posés : 1,1 m² de carreaux et 0,25 sac de colle par m², plus des frais et une location.
        $this->ligne($devis, 20, [
            $this->carreaux(),
            $this->colle(),
            ['type' => 'frais', 'designation' => 'Déplacement', 'quantite' => 0.1, 'unite' => 'forfait'],
            ['type' => 'materiel', 'designation' => 'Coupe-carreaux', 'quantite' => 0.05, 'unite' => 'jour'],
        ]);
        // 10 m² d'une autre pièce : la même fourniture, dans une autre ligne.
        $this->ligne($devis, 10, [$this->carreaux()], 'Pose dans l\'entrée');
        // Une ligne rédigée à la main, sans sous-détail.
        $this->ligne($devis, 1, [], 'Dépose de l\'ancien sol');
        $chantier = $this->chantier($devis);

        $reponse = $this->besoins($chantier)->assertOk()
            ->assertJsonPath('lignes_sans_sous_detail', 1)
            ->assertJsonCount(1, 'devis')->assertJsonPath('devis.0.id', $devis)->assertJsonPath('devis.0.avenant', false)
            ->assertJsonCount(2, 'besoins')
            ->assertJsonCount(1, 'materiel')
            ->assertJsonPath('materiel.0.designation', 'Coupe-carreaux')->assertJsonPath('materiel.0.quantite', '1.0000');
        $besoins = $this->parDesignation($reponse);

        // La fourniture de la Base : 20 × 1,1 + 10 × 1,1 = 33 m², une seule ligne, au prix actuel de la Base.
        $carreaux = $besoins['Carreaux 60 × 60'];
        $this->assertSame('f' . $this->carreaux, $carreaux['cle']);
        $this->assertSame('base', $carreaux['origine']);
        $this->assertSame($this->carreaux, $carreaux['fourniture_id']);
        $this->assertSame('CAR-60', $carreaux['reference']);
        $this->assertSame('m²', $carreaux['unite']);
        $this->assertSame('33.0000', $carreaux['quantite_besoin']);
        $this->assertSame('0.0000', $carreaux['quantite_commandee']);
        $this->assertSame('33.0000', $carreaux['reste_a_commander']);
        $this->assertSame('18.5000', $carreaux['prix_achat_ht']);
        $this->assertSame(['id' => $this->pointP, 'nom' => 'Point P', 'actif' => true], $carreaux['fournisseur']);
        $this->assertTrue($carreaux['commandable']);

        // La fourniture libre : 20 × 0,25 = 5 sacs, sans fournisseur connu, au prix noté dans le devis.
        $colle = $besoins['Colle spéciale grand format'];
        $this->assertSame('libre', $colle['origine']);
        $this->assertNull($colle['fourniture_id']);
        $this->assertSame('5.0000', $colle['quantite_besoin']);
        $this->assertSame('9.0000', $colle['prix_achat_ht']);
        $this->assertNull($colle['fournisseur']);
        // Les frais ne sont pas des fournitures.
        $this->assertArrayNotHasKey('Déplacement', $besoins);

        // Le prix est celui de la Base aujourd'hui, pas celui du jour du devis.
        $this->chez(fn () => Fourniture::query()->findOrFail($this->carreaux)->update(['prix_achat_ht' => 21.75]));
        $this->assertSame('21.7500', $this->parDesignation($this->besoins($chantier))['Carreaux 60 × 60']['prix_achat_ht']);

        // Un avenant accepté ajoute ses fournitures ; un avenant non accepté ne compte pas ; une moins-value retranche.
        $this->avenant($devis, 5, [$this->carreaux(), $this->colle(0.2)]);
        $this->avenant($devis, -2, [$this->carreaux()]);
        $this->avenant($devis, 100, [$this->carreaux()], false);
        $apres = $this->besoins($chantier)->assertOk()->assertJsonCount(3, 'devis')->assertJsonPath('devis.1.avenant', true);
        $besoins = $this->parDesignation($apres);
        $this->assertSame('36.3000', $besoins['Carreaux 60 × 60']['quantite_besoin']);
        $this->assertSame('6.0000', $besoins['Colle spéciale grand format']['quantite_besoin']);

        // Un chantier sans devis n'a pas de besoins calculés.
        $lieu = $this->chez(fn (): array => Chantier::query()->findOrFail($chantier)->only(['client_id', 'adresse_chantier_id']));
        $sans = (int) $this->agirEn($this->conducteur)->postJson('/api/chantiers', array_merge(['titre' => 'Dépannage sans devis'], $lieu))->assertCreated()->json('id');
        $this->besoins($sans)->assertOk()->assertJsonPath('devis', [])->assertJsonPath('besoins', [])->assertJsonPath('lignes_sans_sous_detail', 0);
    }

    public function test_les_commandes_se_preparent_depuis_les_besoins(): void
    {
        $devis = $this->devis();
        $robinet = $this->fourniture($this->cedeo, 'ROB-1', 'Mitigeur thermostatique', 'u', 84);
        $this->ligne($devis, 20, [
            $this->carreaux(),
            $this->colle(),
            ['type' => 'fourniture_base', 'designation' => 'Mitigeur thermostatique', 'quantite' => 0.1, 'unite' => 'u', 'prix_achat_ht' => 80, 'fourniture_id' => $robinet, 'fourniture_standard_id' => $robinet],
        ]);
        $chantier = $this->chantier($devis);
        $besoins = $this->parDesignation($this->besoins($chantier));
        $cles = array_map(fn (array $b): string => $b['cle'], $besoins);

        // Trois besoins choisis : un brouillon par fournisseur. La colle, sans fournisseur connu, est confiée à Point P.
        $reponse = $this->commander($chantier, [
            ['cle' => $cles['Carreaux 60 × 60']],
            ['cle' => $cles['Mitigeur thermostatique']],
            ['cle' => $cles['Colle spéciale grand format'], 'fournisseur_id' => $this->pointP],
        ])->assertCreated()->assertJsonCount(2, 'commandes');
        $commandes = collect($reponse->json('commandes'))->keyBy(fn (array $c): string => $c['fournisseur']['nom']);

        $pointP = $commandes['Point P'];
        $this->assertSame('brouillon', $pointP['statut']);
        $this->assertSame($chantier, $pointP['chantier']['id']);
        $this->assertMatchesRegularExpression('/^BC\d{4}-000[12]$/', (string) $pointP['numero']);
        $this->assertSame($this->conducteur->id, $pointP['createur']['id']);
        $this->assertCount(2, $pointP['lignes']);
        $this->assertSame(['Carreaux 60 × 60', 'Colle spéciale grand format'], array_column($pointP['lignes'], 'designation'));
        // Quantité : le reste à commander. Prix : celui de la Base aujourd'hui, ou celui du devis pour la fourniture libre.
        $this->assertSame(['22.0000', '5.0000'], array_column($pointP['lignes'], 'quantite'));
        $this->assertSame(['18.5000', '9.0000'], array_column($pointP['lignes'], 'prix_unitaire_ht'));
        $this->assertSame([$this->carreaux, null], array_column($pointP['lignes'], 'fourniture_id'));
        $this->assertSame(['base', 'libre'], array_column($pointP['lignes'], 'origine'));
        $this->assertSame('CAR-60', $pointP['lignes'][0]['reference']);
        $this->assertSame('452.00', $pointP['total_ht']);

        $cedeo = $commandes['Cedeo'];
        $this->assertCount(1, $cedeo['lignes']);
        $this->assertSame('2.0000', $cedeo['lignes'][0]['quantite']);
        $this->assertSame('168.00', $cedeo['total_ht']);

        // Le journal dit que la commande vient des besoins du chantier.
        $entree = $this->chez(fn () => Activity::query()->where('event', 'created')->where('subject_id', $pointP['id'])
            ->where('description', 'like', 'Commande %')->sole());
        $this->assertSame('besoins_chantier', $entree->properties['origine']);
        $this->assertSame(2, $entree->properties['lignes']);

        // La réponse rend les besoins à jour : tout est commandé, brouillons compris.
        foreach ($reponse->json('besoins') as $besoin) {
            $this->assertSame($besoin['quantite_besoin'], $besoin['quantite_commandee'], $besoin['designation']);
            $this->assertSame('0.0000', $besoin['reste_a_commander'], $besoin['designation']);
        }

        // Tout est commandé : sans quantité, la ligne est refusée ; avec une quantité, on peut commander davantage.
        $this->commander($chantier, [['cle' => $cles['Carreaux 60 × 60']]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.quantite');
        $this->commander($chantier, [['cle' => $cles['Carreaux 60 × 60'], 'quantite' => 3, 'prix_unitaire_ht' => 17, 'taux_tva' => 10]])->assertCreated()
            ->assertJsonCount(1, 'commandes')
            ->assertJsonPath('commandes.0.lignes.0.quantite', '3.0000')
            ->assertJsonPath('commandes.0.lignes.0.prix_unitaire_ht', '17.0000')
            ->assertJsonPath('commandes.0.lignes.0.taux_tva', '10.00');
        $carreaux = $this->parDesignation($this->besoins($chantier))['Carreaux 60 × 60'];
        $this->assertSame(['22.0000', '25.0000', '0.0000'], [$carreaux['quantite_besoin'], $carreaux['quantite_commandee'], $carreaux['reste_a_commander']]);
        // Un brouillon existant n'est jamais modifié : trois commandes existent maintenant.
        $this->assertSame(3, $this->chez(fn () => CommandeFournisseur::query()->where('chantier_id', $chantier)->count()));

        // Une commande annulée ne compte plus ; une commande d'un autre chantier non plus.
        $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$pointP['id']}/annuler", ['motif' => 'Doublon', 'confirmation' => true])->assertOk();
        $carreaux = $this->parDesignation($this->besoins($chantier))['Carreaux 60 × 60'];
        $this->assertSame(['3.0000', '19.0000'], [$carreaux['quantite_commandee'], $carreaux['reste_a_commander']]);
        $ailleurs = (int) $this->agirEn($this->conducteur)->postJson('/api/commandes-fournisseur', ['fournisseur_id' => $this->pointP])->assertCreated()->json('id');
        $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$ailleurs}/lignes", ['fourniture_id' => $this->carreaux, 'quantite' => 50])->assertCreated();
        $this->assertSame('3.0000', $this->parDesignation($this->besoins($chantier))['Carreaux 60 × 60']['quantite_commandee']);
    }

    public function test_les_controles_d_une_commande_depuis_les_besoins(): void
    {
        $devis = $this->devis();
        $sansPrix = $this->fourniture($this->pointP, 'SAB-1', 'Sable fin', 't', null);
        $sansFournisseur = $this->fourniture(null, 'JOI-1', 'Joint époxy', 'kg', 12);
        $archivee = $this->fourniture($this->pointP, 'OLD-1', 'Plinthe ancienne série', 'm', 4);
        $base = fn (int $id, string $designation, string $unite): array => ['type' => 'fourniture_base', 'designation' => $designation, 'quantite' => 1, 'unite' => $unite,
            'prix_achat_ht' => 1, 'fourniture_id' => $id, 'fourniture_standard_id' => $id];
        $this->ligne($devis, 4, [$this->carreaux(), $this->colle(), $base($sansPrix, 'Sable fin', 't'), $base($sansFournisseur, 'Joint époxy', 'kg'), $base($archivee, 'Plinthe ancienne série', 'm')]);
        $chantier = $this->chantier($devis);
        $this->chez(fn () => Fourniture::query()->findOrFail($archivee)->delete());
        $inactif = (int) $this->chez(fn () => Fournisseur::create(['nom' => 'Inactif', 'actif' => false])->id);

        $besoins = $this->parDesignation($this->besoins($chantier)->assertOk()->assertJsonCount(5, 'besoins'));
        $cle = fn (string $designation): string => $besoins[$designation]['cle'];

        // Une fourniture archivée reste listée, signalée, et ne se commande pas automatiquement.
        $this->assertTrue($besoins['Plinthe ancienne série']['archivee']);
        $this->assertFalse($besoins['Plinthe ancienne série']['commandable']);
        $this->commander($chantier, [['cle' => $cle('Plinthe ancienne série')]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.cle');

        // Les lignes : au moins une, connue, citée une seule fois.
        $this->commander($chantier, [])->assertUnprocessable()->assertJsonValidationErrors('lignes');
        $this->commander($chantier, [['cle' => 'f999999']])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.cle');
        $this->commander($chantier, [['cle' => $cle('Carreaux 60 × 60')], ['cle' => $cle('Carreaux 60 × 60')]])->assertUnprocessable()->assertJsonValidationErrors('lignes.1.cle');
        $this->commander($chantier, [['cle' => $cle('Carreaux 60 × 60'), 'quantite' => 0]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.quantite');

        // Le fournisseur : obligatoire s'il n'est pas connu ; actif et non archivé.
        $this->assertNull($besoins['Joint époxy']['fournisseur']);
        $this->commander($chantier, [['cle' => $cle('Joint époxy')]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.fournisseur_id');
        $this->commander($chantier, [['cle' => $cle('Colle spéciale grand format')]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.fournisseur_id');
        $this->commander($chantier, [['cle' => $cle('Joint époxy'), 'fournisseur_id' => $inactif]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.fournisseur_id');
        $this->commander($chantier, [['cle' => $cle('Joint époxy'), 'fournisseur_id' => 999999]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.fournisseur_id');

        // Le prix : à saisir si la Base n'en a pas.
        $this->assertNull($besoins['Sable fin']['prix_achat_ht']);
        $this->commander($chantier, [['cle' => $cle('Sable fin')]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.prix_unitaire_ht');

        // Une seule ligne en erreur : rien n'est créé.
        $this->commander($chantier, [['cle' => $cle('Carreaux 60 × 60')], ['cle' => $cle('Sable fin')]])->assertUnprocessable()->assertJsonValidationErrors('lignes.1.prix_unitaire_ht');
        $this->assertSame(0, $this->chez(fn () => CommandeFournisseur::query()->count()));

        // Tout est juste : le fournisseur choisi l'emporte sur celui de la Base, le prix saisi sur le prix absent.
        $this->commander($chantier, [
            ['cle' => $cle('Sable fin'), 'prix_unitaire_ht' => 45],
            ['cle' => $cle('Joint époxy'), 'fournisseur_id' => $this->cedeo],
            ['cle' => $cle('Carreaux 60 × 60'), 'fournisseur_id' => $this->cedeo],
        ])->assertCreated()->assertJsonCount(2, 'commandes');

        // On ne commande pas pour un chantier annulé ou clos.
        foreach (['annule', 'clos'] as $statut) {
            $this->chez(fn () => Chantier::query()->findOrFail($chantier)->forceFill(['statut' => $statut])->save());
            $this->commander($chantier, [['cle' => $cle('Carreaux 60 × 60'), 'quantite' => 1]])->assertUnprocessable()->assertJsonValidationErrors('chantier');
        }
        $this->besoins($chantier)->assertOk();
    }

    public function test_les_droits_et_le_cloisonnement(): void
    {
        // Le devis est privé : le chantier, lui, est visible de tous, et ses besoins aussi.
        $devis = $this->devis('prive');
        $this->ligne($devis, 10, [$this->carreaux()]);
        $chantier = $this->chantier($devis);
        $this->agirEn($this->conducteur)->getJson("/api/devis/{$devis}")->assertNotFound();
        $cle = $this->besoins($chantier)->assertOk()->assertJsonCount(1, 'besoins')->assertJsonPath('besoins.0.quantite_besoin', '11.0000')->json('besoins.0.cle');

        // Voir : Direction, Conducteur, Administratif. Créer : Direction, Conducteur.
        $this->besoins($chantier, $this->direction)->assertOk();
        $this->besoins($chantier, $this->administratif)->assertOk();
        $this->commander($chantier, [['cle' => $cle]], $this->administratif)->assertForbidden();
        foreach (['Commercial', 'Salarié terrain', 'Ressources Humaines'] as $role) {
            $utilisateur = $this->creerUtilisateur($this->entreprise, $role);
            $this->besoins($chantier, $utilisateur)->assertForbidden();
            $this->commander($chantier, [['cle' => $cle]], $utilisateur)->assertForbidden();
        }
        $this->commander($chantier, [['cle' => $cle]], $this->direction)->assertCreated();

        // Une autre entreprise ne trouve pas le chantier.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->besoins($chantier, $etranger)->assertNotFound();
        $this->commander($chantier, [['cle' => $cle, 'quantite' => 1]], $etranger)->assertNotFound();
        $this->assertSame(0, $this->chez(fn () => CommandeFournisseur::query()->count(), $ailleurs));
        $this->assertSame(1, $this->chez(fn () => CommandeFournisseur::query()->count()));

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/chantiers/{$chantier}/besoins-fournitures")->assertUnauthorized();
        $this->postJson("/api/chantiers/{$chantier}/commandes-depuis-besoins", ['lignes' => [['cle' => $cle]]])->assertUnauthorized();
    }
}
