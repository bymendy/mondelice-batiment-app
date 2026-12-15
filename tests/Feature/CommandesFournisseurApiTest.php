<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Chantier;
use App\Models\Client;
use App\Models\CommandeFournisseur;
use App\Models\Fournisseur;
use App\Models\Fourniture;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.10, lot A1 : la table `commandes_fournisseur` (qui remplace
 * `purchase_orders`), ses lignes, le numéro, la fiche, les droits (règles du
 * 15 décembre 2026).
 */
class CommandesFournisseurApiTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $conducteur;

    private User $administratif;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->conducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $this->administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    private function fournisseur(string $nom = 'Point P', array $plus = [], ?Tenant $entreprise = null): int
    {
        return (int) $this->chez(fn () => Fournisseur::create(array_merge(['nom' => $nom], $plus))->id, $entreprise);
    }

    private function fourniture(?int $fournisseur, array $plus = []): int
    {
        return (int) $this->chez(fn () => Fourniture::create(array_merge([
            'fournisseur_id' => $fournisseur, 'reference' => 'CIM-35', 'designation' => 'Ciment gris 35 kg', 'unite' => 'sac',
            'prix_achat_ht' => 12.5, 'prix_vente_ht' => 18, 'prix_vente_saisi' => true,
        ], $plus))->id);
    }

    /** Chantier sans devis, créé par l'API, puis placé dans un statut sans passer par les règles. */
    private function chantier(?string $statut = null): int
    {
        [$client, $adresse] = $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });
        $id = (int) $this->agirEn($this->conducteur)->postJson('/api/chantiers', [
            'titre' => 'Rénovation de la cuisine', 'client_id' => $client, 'adresse_chantier_id' => $adresse,
        ])->assertCreated()->json('id');
        if ($statut !== null) {
            $this->chez(fn () => Chantier::query()->findOrFail($id)->forceFill(['statut' => $statut])->save());
        }

        return $id;
    }

    private function commande(int $fournisseur, array $plus = [], ?User $auteur = null): int
    {
        return (int) $this->agirEn($auteur ?? $this->conducteur)->postJson('/api/commandes-fournisseur', array_merge(['fournisseur_id' => $fournisseur], $plus))
            ->assertCreated()->json('id');
    }

    private function journal(int $commande, string $evenement): \Illuminate\Support\Collection
    {
        return $this->chez(fn () => Activity::query()->where('event', $evenement)->where('subject_id', $commande)
            ->where('description', 'like', 'Commande %')->orderBy('id')->get());
    }

    private function cible(string $table, string $colonne): ?string
    {
        foreach (Schema::getForeignKeys($table) as $cle) {
            if ($cle['columns'] === [$colonne]) {
                return $cle['foreign_table'];
            }
        }

        return null;
    }

    public function test_la_table_commandes_fournisseur_remplace_purchase_orders(): void
    {
        $this->assertFalse(Schema::hasTable('purchase_orders'));
        $this->assertTrue(Schema::hasTable('commandes_fournisseur'));
        $this->assertTrue(Schema::hasColumns('commandes_fournisseur', [
            'tenant_id', 'numero', 'statut', 'fournisseur_id', 'chantier_id', 'commandee_le', 'livraison_prevue_le', 'recue_le',
            'lieu_livraison', 'reference_fournisseur', 'total_ht', 'total_tva', 'total_ttc', 'notes', 'cree_par', 'deleted_at',
        ]));
        foreach (['supplier_id', 'construction_site_id', 'order_number', 'status', 'amount_ht', 'ordered_at'] as $ancienne) {
            $this->assertFalse(Schema::hasColumn('commandes_fournisseur', $ancienne), "L'ancienne colonne {$ancienne} devrait avoir disparu.");
        }
        $this->assertTrue(Schema::hasColumns('commande_fournisseur_lignes', [
            'tenant_id', 'commande_fournisseur_id', 'fourniture_id', 'designation', 'reference', 'unite', 'quantite',
            'prix_unitaire_ht', 'taux_tva', 'total_ht', 'ordre',
        ]));

        $this->assertSame('tenants', $this->cible('commandes_fournisseur', 'tenant_id'));
        $this->assertSame('fournisseurs', $this->cible('commandes_fournisseur', 'fournisseur_id'));
        $this->assertSame('chantiers', $this->cible('commandes_fournisseur', 'chantier_id'));
        $this->assertSame('commandes_fournisseur', $this->cible('commande_fournisseur_lignes', 'commande_fournisseur_id'));
        $this->assertSame('fournitures', $this->cible('commande_fournisseur_lignes', 'fourniture_id'));

        // La base refuse un statut inconnu, des dates inversées, et d'effacer un chantier ou un fournisseur qui a une commande.
        $fournisseur = $this->fournisseur();
        $chantier = $this->chantier();
        $id = $this->commande($fournisseur, ['chantier_id' => $chantier]);
        $refus = [
            'statut inconnu' => fn () => DB::table('commandes_fournisseur')->where('id', $id)->update(['statut' => 'nimporte']),
            'dates inversées' => fn () => DB::table('commandes_fournisseur')->where('id', $id)->update(['commandee_le' => '2027-02-10', 'livraison_prevue_le' => '2027-02-01']),
            'chantier effacé' => fn () => DB::table('chantiers')->where('id', $chantier)->delete(),
            'fournisseur effacé' => fn () => DB::table('fournisseurs')->where('id', $fournisseur)->delete(),
        ];
        foreach ($refus as $cas => $action) {
            try {
                DB::transaction($action);
                $this->fail("La base aurait dû refuser : {$cas}.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_une_commande_se_cree_en_brouillon_avec_un_numero(): void
    {
        $fournisseur = $this->fournisseur('Point P', ['reference' => 'PP']);
        $chantier = $this->chantier();

        $reponse = $this->agirEn($this->conducteur)->postJson('/api/commandes-fournisseur', [
            'fournisseur_id' => $fournisseur, 'chantier_id' => $chantier, 'commandee_le' => '2027-01-11', 'livraison_prevue_le' => '2027-01-14',
            'lieu_livraison' => 'Sur le chantier, portail vert', 'reference_fournisseur' => 'CMD-88421', 'notes' => 'Livrer avant 9 h.',
        ])->assertCreated()
            ->assertJsonPath('statut', 'brouillon')
            ->assertJsonPath('statut_libelle', 'Brouillon')
            ->assertJsonPath('modifiable', true)
            ->assertJsonPath('fournisseur.nom', 'Point P')
            ->assertJsonPath('fournisseur.reference', 'PP')
            ->assertJsonPath('chantier.id', $chantier)
            ->assertJsonPath('commandee_le', '2027-01-11')
            ->assertJsonPath('livraison_prevue_le', '2027-01-14')
            ->assertJsonPath('lieu_livraison', 'Sur le chantier, portail vert')
            ->assertJsonPath('reference_fournisseur', 'CMD-88421')
            ->assertJsonPath('total_ht', '0.00')
            ->assertJsonPath('total_ttc', '0.00')
            ->assertJsonPath('lignes', [])
            ->assertJsonPath('createur.id', $this->conducteur->id);
        $this->assertMatchesRegularExpression('/^BC\d{4}-0001$/', (string) $reponse->json('numero'));
        $id = (int) $reponse->json('id');

        $entree = $this->journal($id, 'created')->sole();
        $this->assertSame($this->conducteur->id, (int) $entree->causer_id);
        $this->assertSame($fournisseur, (int) $entree->properties['fournisseur_id']);

        // Sans chantier : permis (outillage, consommables). Le numéro suit.
        $seconde = $this->agirEn($this->direction)->postJson('/api/commandes-fournisseur', ['fournisseur_id' => $fournisseur])->assertCreated()
            ->assertJsonPath('chantier', null)->assertJsonPath('chantier_id', null);
        $this->assertMatchesRegularExpression('/^BC\d{4}-0002$/', (string) $seconde->json('numero'));

        // La fiche et la liste.
        $this->agirEn($this->administratif)->getJson("/api/commandes-fournisseur/{$id}")->assertOk()->assertJsonPath('numero', $reponse->json('numero'));
        $this->agirEn($this->administratif)->getJson('/api/commandes-fournisseur')->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.statut_libelle', 'Brouillon');
        $this->agirEn($this->conducteur)->getJson("/api/commandes-fournisseur?chantier_id={$chantier}")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $id);
        $this->agirEn($this->conducteur)->getJson('/api/commandes-fournisseur?recherche=88421')->assertOk()->assertJsonPath('total', 1);
        $this->agirEn($this->conducteur)->getJson('/api/commandes-fournisseur?recherche=point')->assertOk()->assertJsonPath('total', 2);
        $this->agirEn($this->conducteur)->getJson('/api/commandes-fournisseur?statut=commandee')->assertOk()->assertJsonPath('total', 0);

        // Chaque entreprise a sa propre suite de numéros.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $autre = $this->fournisseur('Cedeo', [], $ailleurs);
        $numero = $this->agirEn($etranger)->postJson('/api/commandes-fournisseur', ['fournisseur_id' => $autre])->assertCreated()->json('numero');
        $this->assertMatchesRegularExpression('/^BC\d{4}-0001$/', (string) $numero);
    }

    public function test_les_controles_d_une_commande(): void
    {
        $fournisseur = $this->fournisseur();
        $creer = fn (array $corps) => $this->agirEn($this->conducteur)->postJson('/api/commandes-fournisseur', $corps);

        // Le fournisseur : obligatoire, existant, actif, non archivé, de l'entreprise.
        $inactif = $this->fournisseur('Inactif', ['actif' => false]);
        $archive = $this->fournisseur('Archivé');
        $this->chez(fn () => Fournisseur::query()->findOrFail($archive)->delete());
        $etranger = $this->fournisseur('Cedeo', [], $this->creerEntreprise());
        $creer([])->assertUnprocessable()->assertJsonValidationErrors('fournisseur_id');
        foreach ([999999, $inactif, $archive, $etranger] as $refuse) {
            $creer(['fournisseur_id' => $refuse])->assertUnprocessable()->assertJsonValidationErrors('fournisseur_id');
        }

        // Le chantier : existant, ni annulé, ni clos.
        $creer(['fournisseur_id' => $fournisseur, 'chantier_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        foreach (['annule', 'clos'] as $statut) {
            $ferme = $this->chantier($statut);
            $creer(['fournisseur_id' => $fournisseur, 'chantier_id' => $ferme])->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        }
        $ouvert = $this->chantier('en_cours');
        $creer(['fournisseur_id' => $fournisseur, 'chantier_id' => $ouvert])->assertCreated();

        // Les dates.
        $creer(['fournisseur_id' => $fournisseur, 'commandee_le' => '2027-02-10', 'livraison_prevue_le' => '2027-02-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('livraison_prevue_le');
        $creer(['fournisseur_id' => $fournisseur, 'commandee_le' => 'demain'])->assertUnprocessable()->assertJsonValidationErrors('commandee_le');
        $this->assertSame(1, $this->chez(fn () => CommandeFournisseur::query()->count()));
    }

    public function test_les_lignes_viennent_de_la_base_ou_se_saisissent_et_les_totaux_se_calculent(): void
    {
        $fournisseur = $this->fournisseur();
        $ciment = $this->fourniture($fournisseur);
        $id = $this->commande($fournisseur);
        $ajouter = fn (array $corps) => $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/lignes", $corps);

        // Depuis la Base : la ligne copie la désignation, la référence, l'unité et le prix d'achat. TVA à 20 % par défaut.
        $ajouter(['fourniture_id' => $ciment, 'quantite' => 10])->assertCreated()
            ->assertJsonPath('lignes.0.origine', 'base')
            ->assertJsonPath('lignes.0.fourniture_id', $ciment)
            ->assertJsonPath('lignes.0.designation', 'Ciment gris 35 kg')
            ->assertJsonPath('lignes.0.reference', 'CIM-35')
            ->assertJsonPath('lignes.0.unite', 'sac')
            ->assertJsonPath('lignes.0.quantite', '10.0000')
            ->assertJsonPath('lignes.0.prix_unitaire_ht', '12.5000')
            ->assertJsonPath('lignes.0.taux_tva', '20.00')
            ->assertJsonPath('lignes.0.total_ht', '125.00')
            ->assertJsonPath('lignes.0.autre_fournisseur', false)
            ->assertJsonPath('total_ht', '125.00')->assertJsonPath('total_tva', '25.00')->assertJsonPath('total_ttc', '150.00');

        // Ligne libre, à 10 % : les totaux additionnent les deux taux.
        $reponse = $ajouter(['designation' => 'Location d\'une bétonnière', 'unite' => 'jour', 'quantite' => 2, 'prix_unitaire_ht' => 40.25, 'taux_tva' => 10])
            ->assertCreated()
            ->assertJsonPath('lignes.1.origine', 'libre')
            ->assertJsonPath('lignes.1.fourniture_id', null)
            ->assertJsonPath('lignes.1.total_ht', '80.50')
            ->assertJsonPath('total_ht', '205.50')->assertJsonPath('total_tva', '33.05')->assertJsonPath('total_ttc', '238.55');
        [$premiere, $seconde] = [$reponse->json('lignes.0.id'), $reponse->json('lignes.1.id')];
        $this->assertSame([1, 2], [$reponse->json('lignes.0.ordre'), $reponse->json('lignes.1.ordre')]);

        // La Base change ensuite : la ligne reste figée.
        $this->chez(fn () => Fourniture::query()->findOrFail($ciment)->update(['prix_achat_ht' => 99, 'designation' => 'Ciment blanc']));
        $this->agirEn($this->conducteur)->getJson("/api/commandes-fournisseur/{$id}")->assertOk()
            ->assertJsonPath('lignes.0.designation', 'Ciment gris 35 kg')->assertJsonPath('lignes.0.prix_unitaire_ht', '12.5000');

        // Le prix et la quantité se modifient : le fournisseur annonce un autre tarif.
        $this->agirEn($this->conducteur)->putJson("/api/commandes-fournisseur/{$id}/lignes/{$premiere}", ['quantite' => 20, 'prix_unitaire_ht' => 11.75])
            ->assertOk()->assertJsonPath('lignes.0.total_ht', '235.00')
            ->assertJsonPath('total_ht', '315.50')->assertJsonPath('total_tva', '55.05')->assertJsonPath('total_ttc', '370.55');
        $modification = $this->journal($id, 'ligne_modifiee')->sole();
        $this->assertEqualsCanonicalizing(['quantite', 'prix_unitaire_ht'], array_keys($modification->properties['changements']));
        // Sans changement : rien n'est écrit.
        $this->agirEn($this->conducteur)->putJson("/api/commandes-fournisseur/{$id}/lignes/{$premiere}", ['quantite' => 20])->assertOk();
        $this->assertCount(1, $this->journal($id, 'ligne_modifiee'));

        // Fourniture d'un autre fournisseur : permis, et signalé.
        $cedeo = $this->fournisseur('Cedeo');
        $ailleurs = $this->fourniture($cedeo, ['reference' => 'TUB-16', 'designation' => 'Tube PER 16', 'unite' => 'm', 'prix_achat_ht' => 0.8]);
        $ajouter(['fourniture_id' => $ailleurs, 'quantite' => 50])->assertCreated()->assertJsonPath('lignes.2.autre_fournisseur', true);
        // Fourniture sans prix d'achat : le prix doit être saisi.
        $sansPrix = $this->fourniture($fournisseur, ['reference' => 'SAB-1', 'designation' => 'Sable', 'unite' => 't', 'prix_achat_ht' => null]);
        $ajouter(['fourniture_id' => $sansPrix, 'quantite' => 1])->assertUnprocessable()->assertJsonValidationErrors('prix_unitaire_ht');
        $ajouter(['fourniture_id' => $sansPrix, 'quantite' => 1, 'prix_unitaire_ht' => 45])->assertCreated();

        // Les contrôles.
        $ajouter(['fourniture_id' => 999999, 'quantite' => 1])->assertUnprocessable()->assertJsonValidationErrors('fourniture_id');
        $ajouter(['fourniture_id' => $ciment, 'quantite' => 0])->assertUnprocessable()->assertJsonValidationErrors('quantite');
        $ajouter(['fourniture_id' => $ciment])->assertUnprocessable()->assertJsonValidationErrors('quantite');
        $ajouter(['fourniture_id' => $ciment, 'quantite' => 1, 'prix_unitaire_ht' => -1])->assertUnprocessable()->assertJsonValidationErrors('prix_unitaire_ht');
        $ajouter(['fourniture_id' => $ciment, 'quantite' => 1, 'taux_tva' => 120])->assertUnprocessable()->assertJsonValidationErrors('taux_tva');
        $ajouter(['quantite' => 1, 'prix_unitaire_ht' => 5])->assertUnprocessable()->assertJsonValidationErrors(['designation', 'unite']);
        $ajouter(['designation' => 'Vis', 'unite' => 'boîte', 'quantite' => 1])->assertUnprocessable()->assertJsonValidationErrors('prix_unitaire_ht');
        $this->agirEn($this->conducteur)->putJson("/api/commandes-fournisseur/{$id}/lignes/{$seconde}", ['designation' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors('designation');

        // Le retrait recalcule les totaux ; une ligne d'une autre commande est introuvable.
        $this->agirEn($this->conducteur)->deleteJson("/api/commandes-fournisseur/{$id}/lignes/{$seconde}")->assertOk()->assertJsonCount(3, 'lignes');
        $autre = $this->commande($fournisseur);
        $this->agirEn($this->conducteur)->deleteJson("/api/commandes-fournisseur/{$autre}/lignes/{$premiere}")->assertNotFound();
        $this->assertCount(4, $this->journal($id, 'ligne_ajoutee'));
        $this->assertCount(1, $this->journal($id, 'ligne_retiree'));
        $this->assertSame('Location d\'une bétonnière', $this->journal($id, 'ligne_retiree')[0]->properties['designation']);
    }

    public function test_seul_un_brouillon_se_modifie_et_se_supprime(): void
    {
        $fournisseur = $this->fournisseur();
        $autre = $this->fournisseur('Cedeo');
        $id = $this->commande($fournisseur, ['notes' => 'Première note']);

        $this->agirEn($this->conducteur)->putJson("/api/commandes-fournisseur/{$id}", [
            'fournisseur_id' => $autre, 'lieu_livraison' => 'Au dépôt', 'notes' => 'Seconde note',
        ])->assertOk()->assertJsonPath('fournisseur.nom', 'Cedeo')->assertJsonPath('lieu_livraison', 'Au dépôt');
        $entree = $this->journal($id, 'updated')->sole();
        $this->assertSame(['avant' => $fournisseur, 'apres' => $autre], array_map('intval', $entree->properties['changements']['fournisseur_id']));
        $this->assertSame(['modifiees' => true], $entree->properties['changements']['notes']);
        $this->assertStringNotContainsString('Seconde note', json_encode($entree->properties));
        // Sans changement : rien n'est écrit. Un fournisseur inactif est refusé.
        $this->agirEn($this->conducteur)->putJson("/api/commandes-fournisseur/{$id}", ['lieu_livraison' => 'Au dépôt'])->assertOk();
        $this->assertCount(1, $this->journal($id, 'updated'));
        $inactif = $this->fournisseur('Inactif', ['actif' => false]);
        $this->agirEn($this->conducteur)->putJson("/api/commandes-fournisseur/{$id}", ['fournisseur_id' => $inactif])
            ->assertUnprocessable()->assertJsonValidationErrors('fournisseur_id');

        // Une commande passée ne bouge plus : ni l'en-tête, ni les lignes, ni la suppression.
        $ligne = $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/lignes", [
            'designation' => 'Vis', 'unite' => 'boîte', 'quantite' => 3, 'prix_unitaire_ht' => 7.5,
        ])->assertCreated()->json('lignes.0.id');
        $this->chez(fn () => CommandeFournisseur::query()->findOrFail($id)->forceFill(['statut' => 'commandee'])->save());
        $this->agirEn($this->conducteur)->getJson("/api/commandes-fournisseur/{$id}")->assertOk()
            ->assertJsonPath('modifiable', false)->assertJsonPath('statut_libelle', 'Commandée');
        $this->agirEn($this->conducteur)->putJson("/api/commandes-fournisseur/{$id}", ['lieu_livraison' => 'Ailleurs'])->assertUnprocessable()->assertJsonValidationErrors('commande');
        $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/lignes", ['designation' => 'Clous', 'unite' => 'kg', 'quantite' => 1, 'prix_unitaire_ht' => 4])
            ->assertUnprocessable()->assertJsonValidationErrors('commande');
        $this->agirEn($this->conducteur)->putJson("/api/commandes-fournisseur/{$id}/lignes/{$ligne}", ['quantite' => 9])->assertUnprocessable()->assertJsonValidationErrors('commande');
        $this->agirEn($this->conducteur)->deleteJson("/api/commandes-fournisseur/{$id}/lignes/{$ligne}")->assertUnprocessable()->assertJsonValidationErrors('commande');
        $this->agirEn($this->direction)->deleteJson("/api/commandes-fournisseur/{$id}")->assertUnprocessable()->assertJsonValidationErrors('commande');

        // Un brouillon se supprime ; son numéro n'est pas réutilisé.
        $brouillon = $this->agirEn($this->conducteur)->postJson('/api/commandes-fournisseur', ['fournisseur_id' => $fournisseur])->assertCreated();
        $this->assertMatchesRegularExpression('/^BC\d{4}-0002$/', (string) $brouillon->json('numero'));
        $this->agirEn($this->conducteur)->deleteJson('/api/commandes-fournisseur/' . $brouillon->json('id'))->assertNoContent();
        $this->agirEn($this->conducteur)->getJson('/api/commandes-fournisseur/' . $brouillon->json('id'))->assertNotFound();
        $this->assertCount(1, $this->journal((int) $brouillon->json('id'), 'deleted'));
        $suivante = $this->agirEn($this->conducteur)->postJson('/api/commandes-fournisseur', ['fournisseur_id' => $fournisseur])->assertCreated()->json('numero');
        $this->assertMatchesRegularExpression('/^BC\d{4}-0003$/', (string) $suivante);
    }

    public function test_les_droits_et_le_cloisonnement(): void
    {
        $fournisseur = $this->fournisseur();
        $id = $this->commande($fournisseur);
        $ligne = $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/lignes", [
            'designation' => 'Vis', 'unite' => 'boîte', 'quantite' => 3, 'prix_unitaire_ht' => 7.5,
        ])->assertCreated()->json('lignes.0.id');

        // Direction et Conducteur : tout. Administratif : voir. Les autres : rien.
        foreach (['Direction' => 'tout', 'Conducteur travaux' => 'tout', 'Administratif' => 'voir', 'Commercial' => 'rien', 'Salarié terrain' => 'rien', 'Ressources Humaines' => 'rien'] as $role => $acces) {
            $utilisateur = $this->creerUtilisateur($this->entreprise, $role);
            $this->agirEn($utilisateur)->getJson('/api/commandes-fournisseur')->assertStatus($acces === 'rien' ? 403 : 200);
            $this->agirEn($utilisateur)->getJson("/api/commandes-fournisseur/{$id}")->assertStatus($acces === 'rien' ? 403 : 200);
            if ($acces !== 'tout') {
                $this->agirEn($utilisateur)->postJson('/api/commandes-fournisseur', ['fournisseur_id' => $fournisseur])->assertForbidden();
                $this->agirEn($utilisateur)->putJson("/api/commandes-fournisseur/{$id}", ['lieu_livraison' => 'Au dépôt'])->assertForbidden();
                $this->agirEn($utilisateur)->postJson("/api/commandes-fournisseur/{$id}/lignes", ['designation' => 'Clous', 'unite' => 'kg', 'quantite' => 1, 'prix_unitaire_ht' => 4])->assertForbidden();
                $this->agirEn($utilisateur)->putJson("/api/commandes-fournisseur/{$id}/lignes/{$ligne}", ['quantite' => 9])->assertForbidden();
                $this->agirEn($utilisateur)->deleteJson("/api/commandes-fournisseur/{$id}/lignes/{$ligne}")->assertForbidden();
                $this->agirEn($utilisateur)->deleteJson("/api/commandes-fournisseur/{$id}")->assertForbidden();
            } else {
                $this->agirEn($utilisateur)->putJson("/api/commandes-fournisseur/{$id}", ['lieu_livraison' => 'Au dépôt'])->assertOk();
            }
        }

        // Une autre entreprise ne voit rien, et ne peut pas utiliser nos fournitures.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->agirEn($etranger)->getJson('/api/commandes-fournisseur')->assertOk()->assertJsonPath('total', 0);
        $this->agirEn($etranger)->getJson("/api/commandes-fournisseur/{$id}")->assertNotFound();
        $this->agirEn($etranger)->putJson("/api/commandes-fournisseur/{$id}", ['lieu_livraison' => 'Chez eux'])->assertNotFound();
        $this->agirEn($etranger)->postJson("/api/commandes-fournisseur/{$id}/lignes", ['designation' => 'Clous', 'unite' => 'kg', 'quantite' => 1, 'prix_unitaire_ht' => 4])->assertNotFound();
        $this->agirEn($etranger)->deleteJson("/api/commandes-fournisseur/{$id}")->assertNotFound();
        // Les valeurs sont calculées avant l'appel : ces aides changent d'entreprise en cours de route.
        $leurFournisseur = $this->fournisseur('Cedeo', [], $ailleurs);
        $notreFourniture = $this->fourniture($fournisseur);
        $chezEux = (int) $this->agirEn($etranger)->postJson('/api/commandes-fournisseur', ['fournisseur_id' => $leurFournisseur])->assertCreated()->json('id');
        $this->agirEn($etranger)->postJson("/api/commandes-fournisseur/{$chezEux}/lignes", ['fourniture_id' => $notreFourniture, 'quantite' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('fourniture_id');

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/commandes-fournisseur')->assertUnauthorized();
        $this->postJson("/api/commandes-fournisseur/{$id}/lignes", ['designation' => 'Clous', 'unite' => 'kg', 'quantite' => 1, 'prix_unitaire_ht' => 4])->assertUnauthorized();
    }
}
