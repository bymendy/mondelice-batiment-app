<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Chantier;
use App\Models\Client;
use App\Models\CommandeFournisseur;
use App\Models\Fournisseur;
use App\Models\Fourniture;
use App\Models\ReceptionCommande;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Devis\AutomatisationsDevis;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.10, lot A2 : statuts d'une commande fournisseur, réceptions en
 * plusieurs fois, destinations, annulation d'une réception, solde du
 * reliquat, coût réel du chantier (règles du 16 décembre 2026).
 */
class CommandesFournisseurCycleTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $conducteur;

    private User $administratif;

    private int $fournisseur;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->conducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $this->administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $this->fournisseur = (int) $this->chez(fn () => Fournisseur::create(['nom' => 'Point P'])->id);
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    private function chantier(): int
    {
        [$client, $adresse] = $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });

        return (int) $this->agirEn($this->conducteur)->postJson('/api/chantiers', [
            'titre' => 'Rénovation de la cuisine', 'client_id' => $client, 'adresse_chantier_id' => $adresse,
        ])->assertCreated()->json('id');
    }

    /**
     * Commande de deux lignes : 100 sacs à 8 € et 40 m² à 25 €, soit 1 800 € HT.
     * Les sacs viennent de la Base (ils peuvent entrer en stock, lot A4) ; le
     * carrelage est une ligne libre.
     *
     * @return array{0: int, 1: int, 2: int} La commande, la ligne des sacs, la ligne du carrelage.
     */
    private function commande(?int $chantier = null, bool $passee = true): array
    {
        $id = (int) $this->agirEn($this->conducteur)->postJson('/api/commandes-fournisseur', array_filter([
            'fournisseur_id' => $this->fournisseur, 'chantier_id' => $chantier,
        ]))->assertCreated()->json('id');
        $ciment = (int) $this->chez(fn () => Fourniture::query()->firstOrCreate(['reference' => 'CIM-35'], [
            'fournisseur_id' => $this->fournisseur, 'designation' => 'Ciment gris 35 kg', 'unite' => 'sac',
            'prix_achat_ht' => 8, 'prix_vente_ht' => 12, 'prix_vente_saisi' => true,
        ])->id);
        $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/lignes", [
            'fourniture_id' => $ciment, 'quantite' => 100,
        ])->assertCreated();
        $lignes = $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/lignes", [
            'designation' => 'Carrelage 60 × 60', 'unite' => 'm²', 'quantite' => 40, 'prix_unitaire_ht' => 25,
        ])->assertCreated()->json('lignes');
        if ($passee) {
            $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/commander")->assertOk();
        }

        return [$id, (int) $lignes[0]['id'], (int) $lignes[1]['id']];
    }

    private function action(int $commande, string $chemin, array $corps = [], ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->postJson("/api/commandes-fournisseur/{$commande}/{$chemin}", $corps);
    }

    private function recevoir(int $commande, array $lignes, array $plus = []): TestResponse
    {
        return $this->action($commande, 'receptions', array_merge(['lignes' => $lignes], $plus));
    }

    private function statut(int $commande): string
    {
        return (string) $this->chez(fn () => CommandeFournisseur::query()->findOrFail($commande)->statut);
    }

    private function journal(int $commande, string $evenement): \Illuminate\Support\Collection
    {
        return $this->chez(fn () => Activity::query()->where('event', $evenement)->where('subject_id', $commande)
            ->where('description', 'like', 'Commande %')->orderBy('id')->get());
    }

    private function aujourdhui(): string
    {
        return AutomatisationsDevis::aujourdhui()->toDateString();
    }

    public function test_une_commande_se_passe_et_se_rouvre(): void
    {
        // Sans ligne, une commande ne se passe pas.
        $vide = (int) $this->agirEn($this->conducteur)->postJson('/api/commandes-fournisseur', ['fournisseur_id' => $this->fournisseur])->assertCreated()
            ->assertJsonPath('actions_possibles', ['commander', 'annuler'])->json('id');
        $this->action($vide, 'commander')->assertUnprocessable()->assertJsonValidationErrors('lignes');

        [$id] = $this->commande(null, false);
        $this->action($id, 'commander')->assertOk()
            ->assertJsonPath('statut', 'commandee')->assertJsonPath('statut_libelle', 'Commandée')
            ->assertJsonPath('modifiable', false)
            ->assertJsonPath('commandee_le', $this->aujourdhui())
            ->assertJsonPath('actions_possibles', ['recevoir', 'rouvrir', 'annuler'])
            ->assertJsonPath('total_ht', '1800.00');
        $passage = $this->journal($id, 'statut')->sole();
        $this->assertEquals(['de' => 'brouillon', 'vers' => 'commandee', 'motif' => null], $passage->properties->all());
        $this->assertStringContainsString('Brouillon → Commandée', $passage->description);

        // Une commande passée est figée, et ne se passe pas deux fois.
        $this->agirEn($this->conducteur)->putJson("/api/commandes-fournisseur/{$id}", ['lieu_livraison' => 'Ailleurs'])->assertUnprocessable();
        $this->action($id, 'commander')->assertUnprocessable()->assertJsonValidationErrors('commande');

        // Rouvrir : motif obligatoire ; la commande redevient modifiable, sa date de commande est gardée.
        $this->action($id, 'rouvrir')->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->action($id, 'rouvrir', ['motif' => 'Quantité à corriger'])->assertOk()
            ->assertJsonPath('statut', 'brouillon')->assertJsonPath('modifiable', true)->assertJsonPath('commandee_le', $this->aujourdhui());
        $this->assertSame('Quantité à corriger', $this->journal($id, 'statut')[1]->properties['motif']);
        $this->action($id, 'rouvrir', ['motif' => 'Encore'])->assertUnprocessable()->assertJsonValidationErrors('commande');

        // Une date de commande déjà saisie est gardée ; une livraison prévue avant elle bloque le passage.
        $this->agirEn($this->conducteur)->putJson("/api/commandes-fournisseur/{$id}", ['commandee_le' => '2026-01-05', 'livraison_prevue_le' => null])->assertOk();
        $this->action($id, 'commander')->assertOk()->assertJsonPath('commandee_le', '2026-01-05');

        // Un fournisseur devenu inactif bloque le passage.
        [$autre] = $this->commande(null, false);
        $this->chez(fn () => Fournisseur::query()->findOrFail($this->fournisseur)->update(['actif' => false]));
        $this->action($autre, 'commander')->assertUnprocessable()->assertJsonValidationErrors('fournisseur_id');
    }

    public function test_une_commande_s_annule_avec_motif_et_confirmation(): void
    {
        [$id] = $this->commande();

        $this->action($id, 'annuler', ['confirmation' => true])->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->action($id, 'annuler', ['motif' => 'Le chantier est reporté'])->assertStatus(409)->assertJsonPath('motif', 'confirmation_requise');
        $this->assertSame('commandee', $this->statut($id));
        $this->action($id, 'annuler', ['motif' => 'Le chantier est reporté', 'confirmation' => true])->assertOk()
            ->assertJsonPath('statut', 'annulee')->assertJsonPath('annulee_motif', 'Le chantier est reporté')
            ->assertJsonPath('actions_possibles', [])->assertJsonPath('modifiable', false);

        // Annulée est définitif.
        foreach (['commander' => [], 'rouvrir' => ['motif' => 'Reprise'], 'annuler' => ['motif' => 'Encore', 'confirmation' => true], 'reliquat/solder' => ['motif' => 'Fin']] as $chemin => $corps) {
            $this->action($id, $chemin, $corps)->assertUnprocessable()->assertJsonValidationErrors('commande');
        }
        $this->agirEn($this->direction)->deleteJson("/api/commandes-fournisseur/{$id}")->assertUnprocessable();

        // Un brouillon s'annule aussi. Une commande reçue, même en partie, ne s'annule plus.
        [$brouillon] = $this->commande(null, false);
        $this->action($brouillon, 'annuler', ['motif' => 'Doublon', 'confirmation' => true])->assertOk()->assertJsonPath('statut', 'annulee');
        [$recue, $sacs] = $this->commande();
        $this->recevoir($recue, [['ligne_id' => $sacs, 'quantite' => 10]])->assertCreated();
        $this->action($recue, 'annuler', ['motif' => 'Trop tard', 'confirmation' => true])->assertUnprocessable()->assertJsonValidationErrors('commande');
        $this->action($recue, 'rouvrir', ['motif' => 'Trop tard'])->assertUnprocessable()->assertJsonValidationErrors('commande');
    }

    public function test_une_commande_se_recoit_en_plusieurs_fois(): void
    {
        $chantier = $this->chantier();
        [$id, $sacs, $carrelage] = $this->commande($chantier);

        // Première livraison : 60 sacs, vers le chantier par défaut.
        $reponse = $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 60]], ['bon_livraison' => 'BL-7741', 'notes' => 'Palette filmée'])->assertCreated()
            ->assertJsonPath('statut', 'recue_partiellement')->assertJsonPath('statut_libelle', 'Reçue en partie')
            ->assertJsonPath('actions_possibles', ['recevoir', 'solder_reliquat'])
            ->assertJsonPath('lignes.0.quantite_recue', '60.0000')->assertJsonPath('lignes.0.quantite_restante', '40.0000')
            ->assertJsonPath('lignes.1.quantite_recue', '0.0000')->assertJsonPath('lignes.1.quantite_restante', '40.0000')
            ->assertJsonPath('recu_ht', '480.00')->assertJsonPath('recu_chantier_ht', '480.00')->assertJsonPath('recu_stock_ht', '0.00')
            ->assertJsonPath('recue_le', null)
            ->assertJsonCount(1, 'receptions')
            ->assertJsonPath('receptions.0.recue_le', $this->aujourdhui())
            ->assertJsonPath('receptions.0.bon_livraison', 'BL-7741')
            ->assertJsonPath('receptions.0.annulee', false)
            ->assertJsonPath('receptions.0.auteur', $this->conducteur->name)
            ->assertJsonPath('receptions.0.montant_ht', '480.00')
            ->assertJsonPath('receptions.0.lignes.0.destination', 'chantier')
            ->assertJsonPath('receptions.0.lignes.0.quantite', '60.0000');
        $this->assertSame($sacs, $reponse->json('receptions.0.lignes.0.ligne_id'));

        // Deuxième livraison : le reste des sacs, partagé entre le chantier et le stock, et 15 m² de carrelage.
        $this->recevoir($id, [
            ['ligne_id' => $sacs, 'quantite' => 30, 'destination' => 'chantier'],
            ['ligne_id' => $sacs, 'quantite' => 10, 'destination' => 'stock'],
            ['ligne_id' => $carrelage, 'quantite' => 15.5],
        ])->assertCreated()
            ->assertJsonPath('statut', 'recue_partiellement')
            ->assertJsonPath('lignes.0.quantite_recue', '100.0000')->assertJsonPath('lignes.0.quantite_restante', '0.0000')
            ->assertJsonPath('lignes.1.quantite_recue', '15.5000')->assertJsonPath('lignes.1.quantite_restante', '24.5000')
            ->assertJsonPath('recu_ht', '1187.50')->assertJsonPath('recu_chantier_ht', '1107.50')->assertJsonPath('recu_stock_ht', '80.00');

        // Troisième livraison : tout est là, la commande passe à « Reçue » toute seule.
        $complete = $this->recevoir($id, [['ligne_id' => $carrelage, 'quantite' => 24.5]])->assertCreated()
            ->assertJsonPath('statut', 'recue')->assertJsonPath('statut_libelle', 'Reçue')
            ->assertJsonPath('actions_possibles', [])
            ->assertJsonPath('recu_ht', '1800.00')
            ->assertJsonCount(3, 'receptions');
        $this->assertNotNull($complete->json('recue_le'));
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 1]])->assertUnprocessable()->assertJsonValidationErrors('commande');

        // Le journal : trois réceptions, et les passages de statut faits tout seuls.
        $receptions = $this->journal($id, 'reception');
        $this->assertCount(3, $receptions);
        $this->assertSame('BL-7741', $receptions[0]->properties['bon_livraison']);
        $this->assertEquals(480.0, $receptions[0]->properties['montant_ht']);
        $this->assertSame(
            [['brouillon', 'commandee'], ['commandee', 'recue_partiellement'], ['recue_partiellement', 'recue']],
            $this->journal($id, 'statut')->map(fn (Activity $a): array => [$a->properties['de'], $a->properties['vers']])->all()
        );

        // Le coût réel du chantier : ce qui lui a été livré, sans la part envoyée au stock.
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()
            ->assertJsonPath('achats.commandes', 1)->assertJsonPath('achats.commande_ht', '1800.00')->assertJsonPath('achats.recu_ht', '1720.00');
    }

    public function test_les_controles_d_une_reception(): void
    {
        [$id, $sacs, $carrelage] = $this->commande(null, false);

        // Un brouillon ne se reçoit pas.
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 1]])->assertUnprocessable()->assertJsonValidationErrors('commande');
        $this->agirEn($this->conducteur)->putJson("/api/commandes-fournisseur/{$id}", ['commandee_le' => '2026-01-05'])->assertOk();
        $this->action($id, 'commander')->assertOk();

        // Les lignes : au moins une, de cette commande, avec une quantité.
        $this->recevoir($id, [])->assertUnprocessable()->assertJsonValidationErrors('lignes');
        $this->recevoir($id, [['ligne_id' => $sacs]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.quantite');
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 0]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.quantite');
        [, $etrangere] = $this->commande();
        $this->recevoir($id, [['ligne_id' => $etrangere, 'quantite' => 1]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.ligne_id');

        // On ne reçoit pas plus que ce qui est commandé, en une fois ou en plusieurs lignes.
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 100.5]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.quantite');
        $this->recevoir($id, [['ligne_id' => $carrelage, 'quantite' => 30, 'destination' => 'stock'], ['ligne_id' => $carrelage, 'quantite' => 30, 'destination' => 'stock']])
            ->assertUnprocessable();
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 90]])->assertCreated();
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 11]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.quantite');

        // La destination : sans chantier, la marchandise va au stock (fourniture de la Base) ou hors stock (ligne libre).
        $this->recevoir($id, [['ligne_id' => $carrelage, 'quantite' => 1, 'destination' => 'stock']])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.destination');
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 1, 'destination' => 'chantier']])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.destination');
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 1, 'destination' => 'cave']])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.destination');
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 1]])->assertCreated()
            ->assertJsonPath('receptions.1.lignes.0.destination', 'stock')->assertJsonPath('recu_stock_ht', '728.00');

        // La date : ni dans le futur, ni avant la commande.
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 1]], ['recue_le' => '2999-01-01'])->assertUnprocessable()->assertJsonValidationErrors('recue_le');
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 1]], ['recue_le' => '2026-01-04'])->assertUnprocessable()->assertJsonValidationErrors('recue_le');
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 1]], ['recue_le' => '2026-01-06'])->assertCreated()
            ->assertJsonPath('receptions.2.recue_le', '2026-01-06');
        $this->assertSame(3, $this->chez(fn () => ReceptionCommande::query()->where('commande_fournisseur_id', $id)->count()));
    }

    public function test_une_reception_s_annule_et_le_statut_est_recalcule(): void
    {
        [$id, $sacs, $carrelage] = $this->commande();
        $premiere = $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 100]])->assertCreated()->json('receptions.0.id');
        $seconde = $this->recevoir($id, [['ligne_id' => $carrelage, 'quantite' => 40]])->assertCreated()->assertJsonPath('statut', 'recue')->json('receptions.1.id');

        // Motif obligatoire. La réception reste visible, marquée annulée ; elle ne compte plus.
        $this->action($id, "receptions/{$seconde}/annuler")->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->action($id, "receptions/{$seconde}/annuler", ['motif' => 'Mauvais bon de livraison'])->assertOk()
            ->assertJsonPath('statut', 'recue_partiellement')
            ->assertJsonPath('recue_le', null)
            ->assertJsonPath('lignes.1.quantite_recue', '0.0000')->assertJsonPath('lignes.1.quantite_restante', '40.0000')
            ->assertJsonPath('recu_ht', '800.00')
            ->assertJsonCount(2, 'receptions')
            ->assertJsonPath('receptions.1.annulee', true)->assertJsonPath('receptions.1.annulee_motif', 'Mauvais bon de livraison');
        $this->action($id, "receptions/{$seconde}/annuler", ['motif' => 'Encore'])->assertUnprocessable()->assertJsonValidationErrors('reception');
        $this->assertSame('Mauvais bon de livraison', $this->journal($id, 'reception_annulee')->sole()->properties['motif']);

        // Plus aucune réception valable : la commande redevient « Commandée », mais ne revient plus en brouillon.
        $this->action($id, "receptions/{$premiere}/annuler", ['motif' => 'Livré à un autre client'])->assertOk()
            ->assertJsonPath('statut', 'commandee')->assertJsonPath('recu_ht', '0.00')->assertJsonPath('lignes.0.quantite_recue', '0.0000');
        $this->action($id, 'rouvrir', ['motif' => 'Tout reprendre'])->assertUnprocessable()->assertJsonValidationErrors('commande');
        // Elle se reçoit de nouveau.
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 100], ['ligne_id' => $carrelage, 'quantite' => 40]])->assertCreated()->assertJsonPath('statut', 'recue');

        // Une réception d'une autre commande est introuvable ici.
        [$autre, $sacsAutre] = $this->commande();
        $ailleurs = $this->recevoir($autre, [['ligne_id' => $sacsAutre, 'quantite' => 5]])->assertCreated()->json('receptions.0.id');
        $this->action($id, "receptions/{$ailleurs}/annuler", ['motif' => 'Erreur'])->assertNotFound();
    }

    public function test_le_reliquat_se_solde(): void
    {
        [$id, $sacs, $carrelage] = $this->commande();

        // Rien de reçu : pas de reliquat à solder.
        $this->action($id, 'reliquat/solder', ['motif' => 'Rupture'])->assertUnprocessable()->assertJsonValidationErrors('commande');

        $reception = $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 80]])->assertCreated()->json('receptions.0.id');
        $this->action($id, 'reliquat/solder')->assertUnprocessable()->assertJsonValidationErrors('motif');
        $solde = $this->action($id, 'reliquat/solder', ['motif' => 'Le fournisseur est en rupture'])->assertOk()
            ->assertJsonPath('statut', 'recue')
            ->assertJsonPath('reliquat_motif', 'Le fournisseur est en rupture')
            ->assertJsonPath('lignes.0.quantite_recue', '80.0000')->assertJsonPath('lignes.0.quantite_abandonnee', '20.0000')->assertJsonPath('lignes.0.quantite_restante', '0.0000')
            ->assertJsonPath('lignes.1.quantite_recue', '0.0000')->assertJsonPath('lignes.1.quantite_abandonnee', '40.0000')
            ->assertJsonPath('recu_ht', '640.00')->assertJsonPath('total_ht', '1800.00')
            ->assertJsonPath('actions_possibles', []);
        $this->assertNotNull($solde->json('reliquat_solde_le'));
        $this->assertNotNull($solde->json('recue_le'));

        $entree = $this->journal($id, 'reliquat_solde')->sole();
        $this->assertSame('Le fournisseur est en rupture', $entree->properties['motif']);
        $this->assertEquals([20.0, 40.0], array_column($entree->properties['lignes'], 'quantite'));

        // Après le solde : plus de réception, plus d'annulation de réception, pas de second solde.
        $this->recevoir($id, [['ligne_id' => $carrelage, 'quantite' => 1]])->assertUnprocessable()->assertJsonValidationErrors('commande');
        $this->action($id, "receptions/{$reception}/annuler", ['motif' => 'Erreur'])->assertUnprocessable()->assertJsonValidationErrors('reception');
        $this->action($id, 'reliquat/solder', ['motif' => 'Encore'])->assertUnprocessable()->assertJsonValidationErrors('commande');
    }

    public function test_les_droits_le_cout_du_chantier_et_le_cloisonnement(): void
    {
        $chantier = $this->chantier();
        [$id, $sacs] = $this->commande($chantier, false);

        // Un brouillon ne compte pas dans les achats du chantier.
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()
            ->assertJsonPath('achats.commandes', 0)->assertJsonPath('achats.commande_ht', '0.00')->assertJsonPath('achats.recu_ht', '0.00');

        // L'Administratif voit, sans pouvoir agir ; les autres rôles n'ont rien.
        $this->agirEn($this->administratif)->getJson("/api/commandes-fournisseur/{$id}")->assertOk()->assertJsonPath('actions_possibles', []);
        foreach (['Administratif', 'Commercial', 'Salarié terrain', 'Ressources Humaines'] as $role) {
            $utilisateur = $this->creerUtilisateur($this->entreprise, $role);
            foreach (['commander' => [], 'rouvrir' => ['motif' => 'x'], 'annuler' => ['motif' => 'x', 'confirmation' => true],
                'receptions' => ['lignes' => [['ligne_id' => $sacs, 'quantite' => 1]]], 'receptions/1/annuler' => ['motif' => 'x'], 'reliquat/solder' => ['motif' => 'x']] as $chemin => $corps) {
                $this->action($id, $chemin, $corps, $utilisateur)->assertForbidden();
            }
        }
        $this->assertSame('brouillon', $this->statut($id));

        // La Direction agit comme le Conducteur.
        $this->action($id, 'commander', [], $this->direction)->assertOk();
        $reception = $this->agirEn($this->direction)->postJson("/api/commandes-fournisseur/{$id}/receptions", ['lignes' => [['ligne_id' => $sacs, 'quantite' => 25]]])
            ->assertCreated()->json('receptions.0.id');
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()
            ->assertJsonPath('achats.commandes', 1)->assertJsonPath('achats.commande_ht', '1800.00')->assertJsonPath('achats.recu_ht', '200.00');

        // Les achats du chantier ne sont montrés qu'à ceux qui voient les commandes.
        $commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->agirEn($commercial)->getJson("/api/chantiers/{$chantier}")->assertOk()->assertJsonPath('achats', null);
        $this->agirEn($this->administratif)->getJson("/api/chantiers/{$chantier}")->assertOk()->assertJsonPath('achats.recu_ht', '200.00');

        // Une réception annulée, ou une commande annulée, ne compte plus.
        $this->action($id, "receptions/{$reception}/annuler", ['motif' => 'Erreur de pointage'])->assertOk();
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()
            ->assertJsonPath('achats.commande_ht', '1800.00')->assertJsonPath('achats.recu_ht', '0.00');
        $this->action($id, 'annuler', ['motif' => 'Chantier reporté', 'confirmation' => true])->assertOk();
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()
            ->assertJsonPath('achats.commandes', 0)->assertJsonPath('achats.commande_ht', '0.00');

        // Une autre entreprise ne trouve rien.
        [$notre, $nosSacs] = $this->commande();
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        foreach (['commander' => [], 'annuler' => ['motif' => 'x', 'confirmation' => true], 'receptions' => ['lignes' => [['ligne_id' => $nosSacs, 'quantite' => 1]]], 'reliquat/solder' => ['motif' => 'x']] as $chemin => $corps) {
            $this->action($notre, $chemin, $corps, $etranger)->assertNotFound();
        }
        $this->assertSame('commandee', $this->statut($notre));

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/commandes-fournisseur/{$notre}/commander")->assertUnauthorized();
        $this->postJson("/api/commandes-fournisseur/{$notre}/receptions", ['lignes' => [['ligne_id' => $nosSacs, 'quantite' => 1]]])->assertUnauthorized();
    }
}
