<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Chantier;
use App\Models\Client;
use App\Models\Devis;
use App\Models\Opportunite;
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
 * Tâche 3.8, lot C1 : la table `chantiers` (qui remplace `construction_sites`),
 * la fiche, le numéro, les liens, les droits (règles du 11 décembre 2026).
 */
class ChantiersApiTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $conducteur;

    private User $commercial;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->conducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $this->commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    /**
     * Client avec une adresse de chantier.
     *
     * @return array{0: int, 1: int} Le client et son adresse de chantier.
     */
    private function client(string $nom = 'Martin', ?Tenant $entreprise = null): array
    {
        return $this->chez(function () use ($nom): array {
            $client = Client::create(['type' => 'particulier', 'nom' => $nom, 'prenom' => 'Claire']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        }, $entreprise);
    }

    /** Crée un chantier sans devis et rend son identifiant. */
    private function chantier(int $client, int $adresse, array $plus = [], ?User $auteur = null): int
    {
        return (int) $this->agirEn($auteur ?? $this->conducteur)->postJson('/api/chantiers', array_merge([
            'titre' => 'Rénovation de la cuisine', 'client_id' => $client, 'adresse_chantier_id' => $adresse,
        ], $plus))->assertCreated()->json('id');
    }

    /** Devis d'une ligne (1 000,50 € HT), passé au statut voulu sans passer par l'envoi. */
    private function devis(int $client, int $adresse, string $statut = 'accepte', string $portee = 'entreprise', ?User $auteur = null): int
    {
        $auteur ??= $this->commercial;
        $id = (int) $this->agirEn($auteur)->postJson('/api/devis', [
            'client_id' => $client, 'adresse_chantier_id' => $adresse, 'titre' => 'Salle de bain complète', 'portee' => $portee,
        ])->assertCreated()->json('id');
        $this->agirEn($auteur)->postJson("/api/devis/{$id}/lignes", [
            'libelle' => 'Pose du carrelage', 'quantite' => 1, 'prix_unitaire_ht' => 1000.5,
        ])->assertCreated();
        $this->chez(fn () => Devis::query()->findOrFail($id)->forceFill(['statut' => $statut])->save());

        return $id;
    }

    private function tableCible(string $table, string $colonne): ?string
    {
        foreach (Schema::getForeignKeys($table) as $cle) {
            if ($cle['columns'] === [$colonne]) {
                return $cle['foreign_table'];
            }
        }

        return null;
    }

    public function test_la_table_chantiers_remplace_construction_sites(): void
    {
        $this->assertFalse(Schema::hasTable('construction_sites'));
        $this->assertTrue(Schema::hasTable('chantiers'));
        $this->assertTrue(Schema::hasColumns('chantiers', [
            'tenant_id', 'numero', 'statut', 'titre', 'client_id', 'adresse_chantier_id', 'opportunite_id', 'devis_id',
            'responsable_id', 'cree_par', 'debut_prevu_le', 'fin_prevue_le', 'debut_reel_le', 'fin_reelle_le',
            'receptionne_le', 'solde_le', 'notes', 'deleted_at',
        ]));
        foreach (['quote_id', 'reference', 'status', 'address', 'planned_start_at', 'received_at'] as $ancienne) {
            $this->assertFalse(Schema::hasColumn('chantiers', $ancienne), "L'ancienne colonne {$ancienne} devrait avoir disparu.");
        }

        $this->assertSame('tenants', $this->tableCible('chantiers', 'tenant_id'));
        $this->assertSame('clients', $this->tableCible('chantiers', 'client_id'));
        $this->assertSame('adresses', $this->tableCible('chantiers', 'adresse_chantier_id'));
        $this->assertSame('devis', $this->tableCible('chantiers', 'devis_id'));
        $this->assertSame('opportunites', $this->tableCible('chantiers', 'opportunite_id'));

        // Les tables de la Phase 1 qui pointent vers un chantier ont suivi le renommage.
        // Tâche 3.10 : `purchase_orders` est devenue `commandes_fournisseur` (voir CommandesFournisseurApiTest).
        // Tâche 3.11 : `interventions` a été reprise, sa colonne s'appelle `chantier_id` (voir PlanningTest).
        // Tâche 3.13 : `work_progress_statements` est devenue `situations_travaux` (voir SituationsTravauxTest).
        // Tâche 3.14 : `invoices` est devenue `factures`, sa colonne s'appelle `chantier_id` (voir FacturesTest).
        foreach (['sav_tickets'] as $table) {
            $this->assertSame('chantiers', $this->tableCible($table, 'construction_site_id'), "La table {$table} devrait pointer vers chantiers.");
        }
    }

    public function test_la_base_refuse_un_statut_inconnu_et_des_dates_inversees(): void
    {
        [$client, $adresse] = $this->client();
        $id = $this->chantier($client, $adresse);

        foreach ([['statut' => 'nimporte'], ['debut_prevu_le' => '2027-02-10', 'fin_prevue_le' => '2027-02-01']] as $valeurs) {
            try {
                DB::transaction(fn () => DB::table('chantiers')->where('id', $id)->update($valeurs));
                $this->fail('La base aurait dû refuser : ' . json_encode($valeurs));
            } catch (QueryException $erreur) {
                $this->assertStringContainsString('chantiers_', $erreur->getMessage());
            }
        }
    }

    public function test_un_conducteur_cree_un_chantier_numerote_sans_devis(): void
    {
        [$client, $adresse] = $this->client();
        $annee = now()->format('Y');

        $reponse = $this->agirEn($this->conducteur)->postJson('/api/chantiers', [
            'titre' => 'Dépannage de la toiture', 'client_id' => $client, 'adresse_chantier_id' => $adresse,
            'responsable_id' => $this->conducteur->id, 'debut_prevu_le' => '2027-01-11', 'fin_prevue_le' => '2027-01-15',
            'notes' => 'Clé chez le gardien.',
        ])->assertCreated()
            ->assertJsonPath('numero', "CH{$annee}-0001")
            ->assertJsonPath('statut', 'cree')
            ->assertJsonPath('statut_libelle', 'Créé')
            ->assertJsonPath('titre', 'Dépannage de la toiture')
            ->assertJsonPath('client.id', $client)
            ->assertJsonPath('adresse_chantier.id', $adresse)
            ->assertJsonPath('responsable.id', $this->conducteur->id)
            ->assertJsonPath('cree_par', $this->conducteur->id)
            ->assertJsonPath('debut_prevu_le', '2027-01-11')
            ->assertJsonPath('fin_prevue_le', '2027-01-15')
            ->assertJsonPath('devis', null)
            ->assertJsonPath('marche', null);

        // Les numéros se suivent ; une autre entreprise a sa propre suite.
        $this->assertSame("CH{$annee}-0002", $this->agirEn($this->direction)->postJson('/api/chantiers', [
            'titre' => 'Second chantier', 'client_id' => $client, 'adresse_chantier_id' => $adresse,
        ])->assertCreated()->json('numero'));

        $ailleurs = $this->creerEntreprise();
        $directionAilleurs = $this->creerUtilisateur($ailleurs, 'Direction');
        [$clientAilleurs, $adresseAilleurs] = $this->client('Durand', $ailleurs);
        $this->agirEn($directionAilleurs)->postJson('/api/chantiers', [
            'titre' => 'Chantier d\'ailleurs', 'client_id' => $clientAilleurs, 'adresse_chantier_id' => $adresseAilleurs,
        ])->assertCreated()->assertJsonPath('numero', "CH{$annee}-0001");

        // La fiche se relit.
        $this->agirEn($this->commercial)->getJson('/api/chantiers/' . $reponse->json('id'))->assertOk()
            ->assertJsonPath('numero', "CH{$annee}-0001")->assertJsonPath('notes', 'Clé chez le gardien.');
    }

    public function test_les_donnees_d_un_chantier_sont_controlees(): void
    {
        [$client, $adresse] = $this->client();
        [$autreClient, $autreAdresse] = $this->client('Durand');
        $base = ['titre' => 'Chantier', 'client_id' => $client, 'adresse_chantier_id' => $adresse];
        $envoyer = fn (array $corps) => $this->agirEn($this->conducteur)->postJson('/api/chantiers', $corps)->assertUnprocessable();

        $envoyer(['client_id' => $client, 'adresse_chantier_id' => $adresse])->assertJsonValidationErrors('titre');
        $envoyer(['titre' => 'Chantier', 'adresse_chantier_id' => $adresse])->assertJsonValidationErrors('client_id');
        $envoyer(['titre' => 'Chantier', 'client_id' => $client])->assertJsonValidationErrors('adresse_chantier_id');
        $envoyer(array_merge($base, ['client_id' => 999999]))->assertJsonValidationErrors('client_id');
        // L'adresse d'un autre client.
        $envoyer(array_merge($base, ['adresse_chantier_id' => $autreAdresse]))->assertJsonValidationErrors('adresse_chantier_id');
        // L'affaire d'un autre client.
        $affaire = (int) $this->chez(fn () => Opportunite::create(['client_id' => $autreClient, 'titre' => 'Affaire Durand'])->id);
        $envoyer(array_merge($base, ['opportunite_id' => $affaire]))->assertJsonValidationErrors('opportunite_id');
        // Le responsable doit pouvoir modifier les chantiers : pas un commercial, pas un inconnu.
        $envoyer(array_merge($base, ['responsable_id' => $this->commercial->id]))->assertJsonValidationErrors('responsable_id');
        $envoyer(array_merge($base, ['responsable_id' => 999999]))->assertJsonValidationErrors('responsable_id');
        // La fin ne précède pas le début.
        $envoyer(array_merge($base, ['debut_prevu_le' => '2027-02-10', 'fin_prevue_le' => '2027-02-01']))->assertJsonValidationErrors('fin_prevue_le');
        $envoyer(array_merge($base, ['debut_reel_le' => '2027-02-10', 'fin_reelle_le' => '2027-02-09']))->assertJsonValidationErrors('fin_reelle_le');

        $this->assertSame(0, $this->chez(fn () => Chantier::withTrashed()->count()));

        // L'affaire du bon client est acceptée.
        $bonne = (int) $this->chez(fn () => Opportunite::create(['client_id' => $client, 'titre' => 'Affaire Martin'])->id);
        $this->agirEn($this->conducteur)->postJson('/api/chantiers', array_merge($base, ['opportunite_id' => $bonne]))
            ->assertCreated()->assertJsonPath('opportunite.id', $bonne);
    }

    public function test_un_chantier_nait_d_un_devis_accepte(): void
    {
        [$client, $adresse] = $this->client();
        $devis = $this->devis($client, $adresse);
        $numeroDevis = (string) $this->chez(fn () => Devis::query()->findOrFail($devis)->numero);
        $affaire = (int) $this->chez(fn () => Devis::query()->findOrFail($devis)->opportunite_id);

        // Le client, l'adresse, l'affaire et le titre viennent du devis.
        $reponse = $this->agirEn($this->conducteur)->postJson('/api/chantiers', ['devis_id' => $devis])->assertCreated()
            ->assertJsonPath('titre', 'Salle de bain complète')
            ->assertJsonPath('client.id', $client)
            ->assertJsonPath('adresse_chantier.id', $adresse)
            ->assertJsonPath('opportunite.id', $affaire)
            ->assertJsonPath('devis.id', $devis)
            ->assertJsonPath('devis.numero', $numeroDevis)
            ->assertJsonPath('devis.statut', 'accepte')
            ->assertJsonPath('marche.devis_accepte', true)
            ->assertJsonPath('marche.cumul_ht', 1000.5)
            ->assertJsonPath('avenants', []);
        $chantier = (int) $reponse->json('id');

        // Un avenant accepté s'ajoute au marché du même chantier, sans rien enregistrer sur le chantier.
        $avenant = (int) $this->chez(function () use ($client, $devis, $numeroDevis): int {
            $avenant = new Devis();
            $avenant->forceFill([
                'client_id' => $client, 'devis_parent_id' => $devis, 'rang_avenant' => 1, 'numero' => $numeroDevis . '-AV1',
                'titre' => 'Ajout d\'une douche', 'statut' => 'accepte', 'portee' => 'entreprise',
                'date_devis' => now()->toDateString(), 'validite_jours' => 30,
                'total_ht' => 200.25, 'total_tva' => 20.03, 'total_ttc' => 220.28,
            ])->save();

            return (int) $avenant->id;
        });
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()
            ->assertJsonPath('marche.cumul_ht', 1200.75)
            ->assertJsonCount(1, 'avenants');

        // Un seul chantier par devis ; pas de chantier sur un avenant, ni sur un devis non accepté.
        $refus = fn (array $corps) => $this->agirEn($this->conducteur)->postJson('/api/chantiers', $corps)->assertUnprocessable()->assertJsonValidationErrors('devis_id');
        $refus(['devis_id' => $devis]);
        $refus(['devis_id' => $avenant]);
        $refus(['devis_id' => $this->devis($client, $adresse, 'envoye')]);
        $refus(['devis_id' => 999999]);
        // Le devis d'un autre client que celui demandé.
        [$autreClient] = $this->client('Durand');
        $refus(['devis_id' => $this->devis($client, $adresse), 'client_id' => $autreClient]);

        // Un devis privé n'est pas visible du conducteur : il ne peut pas en tirer un chantier ; la Direction, si.
        $prive = $this->devis($client, $adresse, 'accepte', 'prive');
        $refus(['devis_id' => $prive]);
        $issuDuPrive = (int) $this->agirEn($this->direction)->postJson('/api/chantiers', ['devis_id' => $prive])->assertCreated()->json('id');
        // Une fois créé, le chantier est visible de tous, avec le montant du marché.
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$issuDuPrive}")->assertOk()
            ->assertJsonPath('devis.id', $prive)->assertJsonPath('marche.cumul_ht', 1000.5);

        // Un chantier supprimé libère son devis.
        $this->agirEn($this->conducteur)->deleteJson("/api/chantiers/{$chantier}")->assertNoContent();
        $this->agirEn($this->conducteur)->postJson('/api/chantiers', ['devis_id' => $devis])->assertCreated();
    }

    public function test_un_chantier_se_modifie_mais_son_client_est_fige_apres_le_statut_cree(): void
    {
        [$client, $adresse] = $this->client();
        [$autreClient, $autreAdresse] = $this->client('Durand');
        $id = $this->chantier($client, $adresse);

        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$id}", [
            'titre' => 'Rénovation complète', 'responsable_id' => $this->direction->id,
            'debut_prevu_le' => '2027-03-01', 'fin_prevue_le' => '2027-03-20', 'notes' => 'Accès par la cour.',
        ])->assertOk()
            ->assertJsonPath('titre', 'Rénovation complète')
            ->assertJsonPath('responsable.id', $this->direction->id)
            ->assertJsonPath('fin_prevue_le', '2027-03-20');

        // La fin se compare au début déjà enregistré.
        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$id}", ['fin_prevue_le' => '2027-02-20'])
            ->assertUnprocessable()->assertJsonValidationErrors('fin_prevue_le');
        // Un client sans la bonne adresse est refusé ; avec son adresse, il passe (le chantier est encore « Créé »).
        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$id}", ['client_id' => $autreClient])
            ->assertUnprocessable()->assertJsonValidationErrors('adresse_chantier_id');
        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$id}", ['client_id' => $autreClient, 'adresse_chantier_id' => $autreAdresse])
            ->assertOk()->assertJsonPath('client.id', $autreClient)->assertJsonPath('adresse_chantier.id', $autreAdresse);

        // Dès que le chantier a quitté « Créé », le client, l'adresse et le devis ne changent plus.
        $this->chez(fn () => Chantier::query()->findOrFail($id)->forceFill(['statut' => 'en_cours'])->save());
        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$id}", ['client_id' => $client, 'adresse_chantier_id' => $adresse])
            ->assertUnprocessable()->assertJsonValidationErrors(['client_id', 'adresse_chantier_id']);
        // Le devis est créé avant l'appel : sa création se fait au nom du commercial.
        $autreDevis = $this->devis($autreClient, $autreAdresse);
        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$id}", ['devis_id' => $autreDevis])
            ->assertUnprocessable()->assertJsonValidationErrors('devis_id');
        // Le reste se modifie toujours.
        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$id}", ['titre' => 'Rénovation en cours', 'debut_reel_le' => '2027-03-02'])
            ->assertOk()->assertJsonPath('titre', 'Rénovation en cours')->assertJsonPath('debut_reel_le', '2027-03-02')
            ->assertJsonPath('statut_libelle', 'En cours');
    }

    public function test_seul_un_chantier_cree_se_supprime_et_son_numero_n_est_pas_reutilise(): void
    {
        [$client, $adresse] = $this->client();
        $annee = now()->format('Y');
        $premier = $this->chantier($client, $adresse);
        $second = $this->chantier($client, $adresse);

        // Un chantier qui a commencé son parcours ne se supprime plus.
        $this->chez(fn () => Chantier::query()->findOrFail($premier)->forceFill(['statut' => 'planifie'])->save());
        $this->agirEn($this->direction)->deleteJson("/api/chantiers/{$premier}")->assertUnprocessable()->assertJsonValidationErrors('chantier');

        $this->agirEn($this->conducteur)->deleteJson("/api/chantiers/{$second}")->assertNoContent();
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$second}")->assertNotFound();
        $this->assertNotNull($this->chez(fn () => Chantier::withTrashed()->findOrFail($second)->deleted_at));

        // Le numéro 0002 reste pris.
        $this->assertSame("CH{$annee}-0003", $this->agirEn($this->conducteur)->postJson('/api/chantiers', [
            'titre' => 'Troisième', 'client_id' => $client, 'adresse_chantier_id' => $adresse,
        ])->assertCreated()->json('numero'));
    }

    public function test_les_droits_suivent_les_roles(): void
    {
        [$client, $adresse] = $this->client();
        $id = $this->chantier($client, $adresse);
        $corps = ['titre' => 'Chantier', 'client_id' => $client, 'adresse_chantier_id' => $adresse];

        foreach (['Direction', 'Commercial', 'Conducteur travaux', 'Administratif', 'Salarié terrain', 'Ressources Humaines'] as $role) {
            $utilisateur = $this->creerUtilisateur($this->entreprise, $role);
            $peut = $this->chez(fn (): array => [
                'voir' => $utilisateur->can('chantiers.voir'), 'creer' => $utilisateur->can('chantiers.creer'),
                'modifier' => $utilisateur->can('chantiers.modifier'), 'supprimer' => $utilisateur->can('chantiers.supprimer'),
            ]);
            // La matrice du 15 octobre : Direction et Conducteur font tout ; Commercial et Administratif voient ; les autres, rien.
            $attendu = in_array($role, ['Direction', 'Conducteur travaux'], true) ? [true, true, true, true]
                : (in_array($role, ['Commercial', 'Administratif'], true) ? [true, false, false, false] : [false, false, false, false]);
            $this->assertSame($attendu, array_values($peut), "Droits du rôle {$role}.");

            $liste = $this->agirEn($utilisateur)->getJson('/api/chantiers');
            $fiche = $this->agirEn($utilisateur)->getJson("/api/chantiers/{$id}");
            $peut['voir'] ? $liste->assertOk() : $liste->assertForbidden();
            $peut['voir'] ? $fiche->assertOk() : $fiche->assertForbidden();

            $creation = $this->agirEn($utilisateur)->postJson('/api/chantiers', $corps);
            $peut['creer'] ? $creation->assertCreated() : $creation->assertForbidden();
            $modification = $this->agirEn($utilisateur)->putJson("/api/chantiers/{$id}", ['notes' => 'Vu par ' . $role]);
            $peut['modifier'] ? $modification->assertOk() : $modification->assertForbidden();
            if (! $peut['supprimer']) {
                $this->agirEn($utilisateur)->deleteJson("/api/chantiers/{$id}")->assertForbidden();
            }
        }
    }

    public function test_la_liste_se_filtre(): void
    {
        [$martin, $adresseMartin] = $this->client('Martin');
        [$durand, $adresseDurand] = $this->client('Durand');
        $cuisine = $this->chantier($martin, $adresseMartin, ['titre' => 'Cuisine', 'responsable_id' => $this->conducteur->id]);
        $toiture = $this->chantier($durand, $adresseDurand, ['titre' => 'Toiture']);
        $this->chez(fn () => Chantier::query()->findOrFail($toiture)->forceFill(['statut' => 'en_cours'])->save());
        $numero = (string) $this->chez(fn () => Chantier::query()->findOrFail($toiture)->numero);

        $ids = fn (string $filtre): array => array_column($this->agirEn($this->commercial)->getJson('/api/chantiers?' . $filtre)->assertOk()->json('data'), 'id');

        $this->assertSame([$toiture, $cuisine], $ids(''));
        $this->assertSame([$cuisine], $ids('client_id=' . $martin));
        $this->assertSame([$toiture], $ids('statut=en_cours'));
        $this->assertSame([$cuisine], $ids('responsable_id=' . $this->conducteur->id));
        $this->assertSame([$cuisine], $ids('recherche=cuis'));
        $this->assertSame([$toiture], $ids('recherche=durand'));
        $this->assertSame([$toiture], $ids('recherche=' . $numero));
        $this->assertSame([], $ids('recherche=introuvable'));
        $this->assertSame([$toiture], $ids('par_page=1'));

        $this->agirEn($this->commercial)->getJson('/api/chantiers?statut=en_cours')->assertOk()
            ->assertJsonPath('data.0.statut_libelle', 'En cours')->assertJsonPath('data.0.client.id', $durand)->assertJsonPath('total', 1);
    }

    public function test_les_chantiers_d_une_autre_entreprise_sont_introuvables(): void
    {
        [$client, $adresse] = $this->client();
        $id = $this->chantier($client, $adresse);

        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->agirEn($etranger)->getJson("/api/chantiers/{$id}")->assertNotFound();
        $this->agirEn($etranger)->putJson("/api/chantiers/{$id}", ['titre' => 'Piraté'])->assertNotFound();
        $this->agirEn($etranger)->deleteJson("/api/chantiers/{$id}")->assertNotFound();
        $this->agirEn($etranger)->getJson('/api/chantiers')->assertOk()->assertJsonPath('total', 0);
        // Le client, l'adresse et le responsable d'une autre entreprise sont refusés.
        $this->agirEn($etranger)->postJson('/api/chantiers', ['titre' => 'Chantier', 'client_id' => $client, 'adresse_chantier_id' => $adresse])
            ->assertUnprocessable()->assertJsonValidationErrors('client_id');
        [$clientAilleurs, $adresseAilleurs] = $this->client('Durand', $ailleurs);
        $this->agirEn($etranger)->postJson('/api/chantiers', [
            'titre' => 'Chantier', 'client_id' => $clientAilleurs, 'adresse_chantier_id' => $adresseAilleurs, 'responsable_id' => $this->conducteur->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('responsable_id');

        $this->assertSame('Rénovation de la cuisine', $this->chez(fn () => Chantier::query()->findOrFail($id)->titre));
    }

    public function test_un_visiteur_non_connecte_est_refuse(): void
    {
        [$client, $adresse] = $this->client();
        $id = $this->chantier($client, $adresse);

        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/chantiers')->assertUnauthorized();
        $this->getJson("/api/chantiers/{$id}")->assertUnauthorized();
        $this->postJson('/api/chantiers', ['titre' => 'Chantier'])->assertUnauthorized();
        $this->putJson("/api/chantiers/{$id}", ['titre' => 'Chantier'])->assertUnauthorized();
        $this->deleteJson("/api/chantiers/{$id}")->assertUnauthorized();
    }

    public function test_les_ecritures_sont_journalisees(): void
    {
        [$client, $adresse] = $this->client();
        $id = $this->chantier($client, $adresse);
        $numero = (string) $this->chez(fn () => Chantier::query()->findOrFail($id)->numero);
        $journal = fn (string $evenement) => $this->chez(fn () => Activity::query()
            ->where('subject_id', $id)->where('description', 'like', 'Chantier %')->where('event', $evenement)->orderBy('id')->get());

        $creation = $journal('created');
        $this->assertCount(1, $creation);
        $this->assertSame("Chantier {$numero} créé.", $creation[0]->description);
        $this->assertSame($this->conducteur->id, (int) $creation[0]->causer_id);

        // Une modification sans changement n'écrit rien.
        $this->agirEn($this->direction)->putJson("/api/chantiers/{$id}", ['titre' => 'Rénovation de la cuisine'])->assertOk();
        $this->assertCount(0, $journal('updated'));

        $this->agirEn($this->direction)->putJson("/api/chantiers/{$id}", ['titre' => 'Cuisine et cellier', 'notes' => 'Code du portail : 1234'])->assertOk();
        $modifications = $journal('updated');
        $this->assertCount(1, $modifications);
        $changements = $modifications[0]->properties['changements'];
        $this->assertSame(['avant' => 'Rénovation de la cuisine', 'apres' => 'Cuisine et cellier'], $changements['titre']);
        // Les notes internes ne sont pas recopiées dans le journal.
        $this->assertSame(['modifiees' => true], $changements['notes']);
        $this->assertStringNotContainsString('1234', json_encode($modifications[0]->properties));

        $this->agirEn($this->direction)->deleteJson("/api/chantiers/{$id}")->assertNoContent();
        $this->assertCount(1, $journal('deleted'));
    }
}
