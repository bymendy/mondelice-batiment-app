<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Chantier;
use App\Models\Client;
use App\Models\Devis;
use App\Models\Fournisseur;
use App\Models\Fourniture;
use App\Models\LigneDevis;
use App\Models\LigneDevisComposant;
use App\Models\MouvementStock;
use App\Models\Stock;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Devis\AutomatisationsDevis;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use LogicException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.10, lot A4 : le stock des fournitures (règles du 16 décembre
 * 2026). Quatre mouvements, coût moyen pondéré, lien avec les réceptions
 * et avec le coût réel du chantier.
 */
class StockTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $conducteur;

    private User $administratif;

    private int $fournisseur;

    private int $ciment;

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
        $this->ciment = $this->fourniture('CIM-35', 'Ciment gris 35 kg', 'sac', 8);
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    private function fourniture(string $reference, string $designation, string $unite, float $prixAchat): int
    {
        return (int) $this->chez(fn () => Fourniture::create([
            'fournisseur_id' => $this->fournisseur, 'reference' => $reference, 'designation' => $designation, 'unite' => $unite,
            'prix_achat_ht' => $prixAchat, 'prix_vente_ht' => 30, 'prix_vente_saisi' => true,
        ])->id);
    }

    /** @return array{0: int, 1: int} Un client et son adresse de chantier. */
    private function client(): array
    {
        return $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });
    }

    private function chantier(): int
    {
        [$client, $adresse] = $this->client();

        return (int) $this->agirEn($this->conducteur)->postJson('/api/chantiers', [
            'titre' => 'Rénovation de la cuisine', 'client_id' => $client, 'adresse_chantier_id' => $adresse,
        ])->assertCreated()->json('id');
    }

    private function mouvement(array $corps, ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->postJson('/api/stock/mouvements', $corps);
    }

    private function entree(float $quantite, float $cout, ?int $fourniture = null): TestResponse
    {
        return $this->mouvement(['type' => 'entree', 'fourniture_id' => $fourniture ?? $this->ciment, 'quantite' => $quantite, 'cout_unitaire_ht' => $cout]);
    }

    private function article(?int $fourniture = null, ?User $lecteur = null): TestResponse
    {
        return $this->agirEn($lecteur ?? $this->conducteur)->getJson('/api/stock/' . ($fourniture ?? $this->ciment));
    }

    /**
     * Commande passée : une ligne de la Base (100 sacs à 8 €) et une ligne libre (40 m² à 25 €).
     *
     * @return array{0: int, 1: int, 2: int} La commande, la ligne des sacs, la ligne libre.
     */
    private function commande(?int $chantier = null): array
    {
        $id = (int) $this->agirEn($this->conducteur)->postJson('/api/commandes-fournisseur', array_filter([
            'fournisseur_id' => $this->fournisseur, 'chantier_id' => $chantier,
        ]))->assertCreated()->json('id');
        $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/lignes", ['fourniture_id' => $this->ciment, 'quantite' => 100])->assertCreated();
        $lignes = $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/lignes", [
            'designation' => 'Carrelage 60 × 60', 'unite' => 'm²', 'quantite' => 40, 'prix_unitaire_ht' => 25,
        ])->assertCreated()->json('lignes');
        $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/commander")->assertOk();

        return [$id, (int) $lignes[0]['id'], (int) $lignes[1]['id']];
    }

    private function recevoir(int $commande, array $lignes): TestResponse
    {
        return $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$commande}/receptions", ['lignes' => $lignes]);
    }

    public function test_les_quatre_mouvements_et_le_cout_moyen_pondere(): void
    {
        $chantier = $this->chantier();

        // Avant tout mouvement : l'article existe, à zéro.
        $this->article()->assertOk()->assertJsonPath('quantite', '0.0000')->assertJsonPath('valeur_ht', '0.00')->assertJsonPath('mouvements', []);

        // Entrée : 100 sacs à 8 €. Le stock vaut 800 €.
        $this->entree(100, 8)->assertCreated()
            ->assertJsonPath('fourniture_id', $this->ciment)->assertJsonPath('designation', 'Ciment gris 35 kg')->assertJsonPath('unite', 'sac')
            ->assertJsonPath('fournisseur.nom', 'Point P')->assertJsonPath('archivee', false)
            ->assertJsonPath('quantite', '100.0000')->assertJsonPath('cout_moyen_ht', '8.0000')->assertJsonPath('valeur_ht', '800.00')
            ->assertJsonPath('mouvement.type', 'entree')->assertJsonPath('mouvement.type_libelle', 'Entrée')->assertJsonPath('mouvement.origine', 'manuelle')
            ->assertJsonPath('mouvement.quantite', '100.0000')->assertJsonPath('mouvement.montant_ht', '800.00')
            ->assertJsonPath('mouvement.date', AutomatisationsDevis::aujourdhui()->toDateString())
            ->assertJsonPath('mouvement.auteur', $this->conducteur->name);

        // Deuxième entrée : 100 sacs à 10 €. Coût moyen : (800 + 1 000) ÷ 200 = 9 €.
        $this->entree(100, 10)->assertCreated()
            ->assertJsonPath('quantite', '200.0000')->assertJsonPath('cout_moyen_ht', '9.0000')->assertJsonPath('valeur_ht', '1800.00')
            ->assertJsonPath('mouvement.cout_moyen_apres', '9.0000');

        // Sortie de 30 sacs vers le chantier, au coût moyen : 270 €. Le coût moyen ne change pas.
        $this->mouvement(['type' => 'sortie', 'fourniture_id' => $this->ciment, 'quantite' => 30, 'chantier_id' => $chantier, 'motif' => 'Dalle du garage'])->assertCreated()
            ->assertJsonPath('quantite', '170.0000')->assertJsonPath('cout_moyen_ht', '9.0000')->assertJsonPath('valeur_ht', '1530.00')
            ->assertJsonPath('mouvement.type', 'sortie')->assertJsonPath('mouvement.quantite', '-30.0000')
            ->assertJsonPath('mouvement.cout_unitaire_ht', '9.0000')->assertJsonPath('mouvement.montant_ht', '-270.00')
            ->assertJsonPath('mouvement.quantite_apres', '170.0000')
            ->assertJsonPath('mouvement.chantier.id', $chantier)->assertJsonPath('mouvement.motif', 'Dalle du garage');

        // Retour de 5 sacs. On ne rend pas plus que ce que le chantier a pris.
        $this->mouvement(['type' => 'retour', 'fourniture_id' => $this->ciment, 'quantite' => 5, 'chantier_id' => $chantier])->assertCreated()
            ->assertJsonPath('quantite', '175.0000')->assertJsonPath('cout_moyen_ht', '9.0000')->assertJsonPath('valeur_ht', '1575.00')
            ->assertJsonPath('mouvement.type', 'retour')->assertJsonPath('mouvement.quantite', '5.0000')->assertJsonPath('mouvement.montant_ht', '45.00');
        $this->mouvement(['type' => 'retour', 'fourniture_id' => $this->ciment, 'quantite' => 25.5, 'chantier_id' => $chantier])
            ->assertUnprocessable()->assertJsonValidationErrors('quantite');
        $autreChantier = $this->chantier();
        $this->mouvement(['type' => 'retour', 'fourniture_id' => $this->ciment, 'quantite' => 1, 'chantier_id' => $autreChantier])
            ->assertUnprocessable()->assertJsonValidationErrors('quantite');

        // Correction d'inventaire : on compte 170 sacs au lieu de 175. Motif obligatoire.
        $this->mouvement(['type' => 'correction', 'fourniture_id' => $this->ciment, 'quantite_comptee' => 170])->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->mouvement(['type' => 'correction', 'fourniture_id' => $this->ciment, 'quantite_comptee' => 175, 'motif' => 'Comptage'])
            ->assertUnprocessable()->assertJsonValidationErrors('quantite_comptee');
        $this->mouvement(['type' => 'correction', 'fourniture_id' => $this->ciment, 'quantite_comptee' => 170, 'motif' => 'Sacs crevés'])->assertCreated()
            ->assertJsonPath('quantite', '170.0000')->assertJsonPath('cout_moyen_ht', '9.0000')->assertJsonPath('valeur_ht', '1530.00')
            ->assertJsonPath('mouvement.type', 'correction')->assertJsonPath('mouvement.quantite', '-5.0000')->assertJsonPath('mouvement.montant_ht', '-45.00')
            ->assertJsonPath('mouvement.motif', 'Sacs crevés');

        // La fiche : cinq mouvements, du plus récent au plus ancien.
        $this->article()->assertOk()->assertJsonCount(5, 'mouvements')
            ->assertJsonPath('mouvements.0.type', 'correction')->assertJsonPath('mouvements.4.type', 'entree')->assertJsonPath('mouvements.4.quantite', '100.0000');

        // La liste : l'article, et la valeur totale du stock.
        $this->agirEn($this->administratif)->getJson('/api/stock')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.fourniture_id', $this->ciment)->assertJsonPath('data.0.quantite', '170.0000')->assertJsonPath('data.0.valeur_ht', '1530.00')
            ->assertJsonPath('totaux.articles_en_stock', 1)->assertJsonPath('totaux.valeur_ht', '1530.00');
        $sable = $this->fourniture('SAB-1', 'Sable fin', 't', 45);
        $this->entree(2, 45, $sable)->assertCreated();
        $this->agirEn($this->conducteur)->getJson('/api/stock')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('totaux.articles_en_stock', 2)->assertJsonPath('totaux.valeur_ht', '1620.00');
        $this->agirEn($this->conducteur)->getJson('/api/stock?recherche=sable')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.designation', 'Sable fin')
            ->assertJsonPath('totaux.valeur_ht', '1620.00');
        $this->mouvement(['type' => 'correction', 'fourniture_id' => $sable, 'quantite_comptee' => 0, 'motif' => 'Tas emporté par la pluie'])->assertCreated()->assertJsonPath('quantite', '0.0000');
        $this->agirEn($this->conducteur)->getJson('/api/stock?en_stock=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('totaux.articles_en_stock', 1);
        $this->agirEn($this->conducteur)->getJson('/api/stock')->assertOk()->assertJsonCount(2, 'data');

        // Les mouvements d'un chantier.
        $this->agirEn($this->conducteur)->getJson("/api/stock/mouvements?chantier_id={$chantier}")->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.type', 'retour')->assertJsonPath('data.1.type', 'sortie')->assertJsonPath('data.1.designation', 'Ciment gris 35 kg');
        $this->agirEn($this->conducteur)->getJson('/api/stock/mouvements?type=entree&fourniture_id=' . $this->ciment)->assertOk()->assertJsonCount(2, 'data');

        // Le coût réel du chantier : sorties de stock, moins retours.
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()
            ->assertJsonPath('achats.recu_ht', '0.00')->assertJsonPath('achats.sorties_stock_ht', '270.00')
            ->assertJsonPath('achats.retours_stock_ht', '45.00')->assertJsonPath('achats.cout_reel_ht', '225.00');

        // Le journal : un mouvement, une entrée.
        $sortie = $this->chez(fn () => Activity::query()->where('event', 'stock_sortie')->sole());
        $this->assertEquals($this->conducteur->id, $sortie->causer_id);
        $this->assertEquals(-30.0, $sortie->properties['quantite']);
        $this->assertEquals(-270.0, $sortie->properties['montant_ht']);
        $this->assertEquals($chantier, $sortie->properties['chantier_id']);
        $this->assertSame(2, $this->chez(fn () => Activity::query()->where('event', 'stock_correction')->count()));

        // Un mouvement ne se modifie pas et ne s'efface pas.
        $mouvement = $this->chez(fn () => MouvementStock::query()->orderBy('id')->firstOrFail());
        foreach ([fn () => $mouvement->forceFill(['motif' => 'Réécrit'])->save(), fn () => $mouvement->delete()] as $interdit) {
            try {
                $this->chez($interdit);
                $this->fail('Un mouvement de stock a pu être modifié ou effacé.');
            } catch (LogicException $refus) {
                $this->assertStringContainsString('mouvement de stock', $refus->getMessage());
            }
        }
        $this->assertSame(7, $this->chez(fn () => MouvementStock::query()->count()));
    }

    public function test_les_controles_d_un_mouvement(): void
    {
        $chantier = $this->chantier();
        $sortie = fn (float $quantite, ?int $vers = null): array => ['type' => 'sortie', 'fourniture_id' => $this->ciment, 'quantite' => $quantite, 'chantier_id' => $vers ?? $chantier];

        // Le stock ne passe jamais sous zéro.
        $this->mouvement($sortie(1))->assertUnprocessable()->assertJsonValidationErrors('quantite');
        $this->entree(10, 8)->assertCreated();
        $this->mouvement($sortie(10.5))->assertUnprocessable()->assertJsonValidationErrors('quantite');
        $this->assertSame('10.0000', $this->article()->json('quantite'));

        // Les champs.
        $this->mouvement(['type' => 'vol', 'fourniture_id' => $this->ciment, 'quantite' => 1])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->mouvement(['type' => 'entree', 'fourniture_id' => $this->ciment, 'quantite' => 5])->assertUnprocessable()->assertJsonValidationErrors('cout_unitaire_ht');
        $this->entree(0, 8)->assertUnprocessable()->assertJsonValidationErrors('quantite');
        $this->entree(-3, 8)->assertUnprocessable()->assertJsonValidationErrors('quantite');
        $this->entree(5, -1)->assertUnprocessable()->assertJsonValidationErrors('cout_unitaire_ht');
        $this->entree(5, 8, 999999)->assertUnprocessable()->assertJsonValidationErrors('fourniture_id');
        $this->mouvement(['type' => 'correction', 'fourniture_id' => $this->ciment, 'quantite_comptee' => -1, 'motif' => 'Comptage'])->assertUnprocessable()->assertJsonValidationErrors('quantite_comptee');

        // La date : jamais dans le futur ; une date passée est gardée.
        $this->mouvement(array_merge($sortie(1), ['date' => '2999-01-01']))->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->mouvement(array_merge($sortie(1), ['date' => '2026-01-06']))->assertCreated()->assertJsonPath('mouvement.date', '2026-01-06');

        // Le chantier : obligatoire pour une sortie et un retour, connu, ni annulé ni clos.
        $this->mouvement(['type' => 'sortie', 'fourniture_id' => $this->ciment, 'quantite' => 1])->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        $this->mouvement(['type' => 'retour', 'fourniture_id' => $this->ciment, 'quantite' => 1])->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        $this->mouvement($sortie(1, 999999))->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        foreach (['annule', 'clos'] as $statut) {
            $ferme = $this->chantier();
            $this->chez(fn () => Chantier::query()->findOrFail($ferme)->forceFill(['statut' => $statut])->save());
            $this->mouvement($sortie(1, $ferme))->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        }

        // Stock à zéro : la correction demande le prix de ce qui a été compté, et ce prix devient le coût moyen.
        $sable = $this->fourniture('SAB-1', 'Sable fin', 't', 45);
        $this->mouvement(['type' => 'correction', 'fourniture_id' => $sable, 'quantite_comptee' => 3, 'motif' => 'Stock de départ'])->assertUnprocessable()->assertJsonValidationErrors('cout_unitaire_ht');
        $this->mouvement(['type' => 'correction', 'fourniture_id' => $sable, 'quantite_comptee' => 3, 'motif' => 'Stock de départ', 'cout_unitaire_ht' => 40])->assertCreated()
            ->assertJsonPath('quantite', '3.0000')->assertJsonPath('cout_moyen_ht', '40.0000')->assertJsonPath('valeur_ht', '120.00');

        // Une fourniture archivée reste visible et peut sortir, mais ne peut plus entrer.
        $this->chez(fn () => Fourniture::query()->findOrFail($this->ciment)->delete());
        $this->article()->assertOk()->assertJsonPath('archivee', true)->assertJsonPath('quantite', '9.0000');
        $this->entree(5, 8)->assertUnprocessable()->assertJsonValidationErrors('fourniture_id');
        $this->mouvement($sortie(4))->assertCreated()->assertJsonPath('quantite', '5.0000');
        $this->agirEn($this->conducteur)->getJson('/api/stock?en_stock=1')->assertOk()->assertJsonCount(2, 'data');

        // La base refuse elle-même une quantité négative.
        try {
            $this->chez(fn () => DB::transaction(fn () => DB::table('stocks')->where('fourniture_id', $this->ciment)->update(['quantite' => -1])));
            $this->fail('La base a accepté un stock négatif.');
        } catch (QueryException $refus) {
            $this->assertStringContainsString('stocks_valeurs_check', $refus->getMessage());
        }
    }

    public function test_une_reception_vers_le_stock_cree_une_entree(): void
    {
        // Commande sans chantier : la fourniture de la Base va au stock, la ligne libre « hors stock ».
        [$id, $sacs, $carrelage] = $this->commande();
        $numero = $this->agirEn($this->conducteur)->getJson("/api/commandes-fournisseur/{$id}")->assertOk()
            ->assertJsonPath('lignes.0.stockable', true)->assertJsonPath('lignes.1.stockable', false)->json('numero');
        $reception = $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 60], ['ligne_id' => $carrelage, 'quantite' => 10]])->assertCreated()
            ->assertJsonPath('receptions.0.lignes.0.destination', 'stock')->assertJsonPath('receptions.0.lignes.1.destination', 'hors_stock')
            ->assertJsonPath('recu_ht', '730.00')->assertJsonPath('recu_stock_ht', '480.00')->assertJsonPath('recu_hors_stock_ht', '250.00')->assertJsonPath('recu_chantier_ht', '0.00')
            ->json('receptions.0.id');
        $this->article()->assertOk()
            ->assertJsonPath('quantite', '60.0000')->assertJsonPath('cout_moyen_ht', '8.0000')->assertJsonPath('valeur_ht', '480.00')
            ->assertJsonCount(1, 'mouvements')
            ->assertJsonPath('mouvements.0.type', 'entree')->assertJsonPath('mouvements.0.origine', 'reception')
            ->assertJsonPath('mouvements.0.quantite', '60.0000')->assertJsonPath('mouvements.0.montant_ht', '480.00')
            ->assertJsonPath('mouvements.0.commande.id', $id)->assertJsonPath('mouvements.0.commande.numero', $numero);
        // La ligne libre n'a créé aucun mouvement.
        $this->assertSame(1, $this->chez(fn () => MouvementStock::query()->count()));

        // Une ligne libre n'entre pas en stock ; « hors stock » est réservé aux commandes sans chantier.
        $this->recevoir($id, [['ligne_id' => $carrelage, 'quantite' => 1, 'destination' => 'stock']])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.destination');
        $chantier = $this->chantier();
        [$avecChantier, $sacsChantier, $carrelageChantier] = $this->commande($chantier);
        $this->recevoir($avecChantier, [['ligne_id' => $carrelageChantier, 'quantite' => 1, 'destination' => 'hors_stock']])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.destination');
        $this->recevoir($avecChantier, [['ligne_id' => $sacsChantier, 'quantite' => 20], ['ligne_id' => $sacsChantier, 'quantite' => 5, 'destination' => 'stock']])->assertCreated()
            ->assertJsonPath('recu_chantier_ht', '160.00')->assertJsonPath('recu_stock_ht', '40.00');
        $this->article()->assertJsonPath('quantite', '65.0000');

        // La marchandise est sortie : la réception ne s'annule plus, et rien ne bouge.
        $this->mouvement(['type' => 'sortie', 'fourniture_id' => $this->ciment, 'quantite' => 60, 'chantier_id' => $chantier])->assertCreated()->assertJsonPath('quantite', '5.0000');
        $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/receptions/{$reception}/annuler", ['motif' => 'Mauvais bon'])
            ->assertUnprocessable()->assertJsonValidationErrors('reception');
        $this->agirEn($this->conducteur)->getJson("/api/commandes-fournisseur/{$id}")->assertOk()
            ->assertJsonPath('receptions.0.annulee', false)->assertJsonPath('statut', 'recue_partiellement')->assertJsonPath('lignes.0.quantite_recue', '60.0000');
        $this->article()->assertJsonPath('quantite', '5.0000');

        // Le chantier rend 55 sacs, puis 40 sacs entrent à 10 € : 100 sacs, coût moyen 8,80 €.
        $this->mouvement(['type' => 'retour', 'fourniture_id' => $this->ciment, 'quantite' => 55, 'chantier_id' => $chantier])->assertCreated()->assertJsonPath('quantite', '60.0000');
        $this->entree(40, 10)->assertCreated()->assertJsonPath('quantite', '100.0000')->assertJsonPath('cout_moyen_ht', '8.8000')->assertJsonPath('valeur_ht', '880.00');

        // La réception s'annule : son entrée ressort à son prix (60 × 8 €). Il reste 40 sacs à 10 €.
        $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/receptions/{$reception}/annuler", ['motif' => 'Mauvais bon'])->assertOk()
            ->assertJsonPath('receptions.0.annulee', true)->assertJsonPath('statut', 'commandee')->assertJsonPath('recu_stock_ht', '0.00');
        $this->article()->assertOk()
            ->assertJsonPath('quantite', '40.0000')->assertJsonPath('cout_moyen_ht', '10.0000')->assertJsonPath('valeur_ht', '400.00')
            ->assertJsonPath('mouvements.0.type', 'entree')->assertJsonPath('mouvements.0.origine', 'annulation_reception')
            ->assertJsonPath('mouvements.0.quantite', '-60.0000')->assertJsonPath('mouvements.0.montant_ht', '-480.00')->assertJsonPath('mouvements.0.motif', 'Mauvais bon');

        // Le coût réel du chantier : 20 sacs reçus directement, 60 pris au stock, 55 rendus.
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()
            ->assertJsonPath('achats.recu_ht', '160.00')->assertJsonPath('achats.sorties_stock_ht', '480.00')
            ->assertJsonPath('achats.retours_stock_ht', '440.00')->assertJsonPath('achats.cout_reel_ht', '200.00');

        // Une fourniture archivée ne peut plus entrer en stock : sans chantier, elle part « hors stock ».
        $this->chez(fn () => Fourniture::query()->findOrFail($this->ciment)->delete());
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 1, 'destination' => 'stock']])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.destination');
        $this->recevoir($id, [['ligne_id' => $sacs, 'quantite' => 1]])->assertCreated()->assertJsonPath('receptions.1.lignes.0.destination', 'hors_stock');
        $this->article()->assertJsonPath('quantite', '40.0000');
    }

    public function test_les_besoins_d_un_chantier_montrent_le_stock(): void
    {
        [$client, $adresse] = $this->client();
        $commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $devis = (int) $this->agirEn($commercial)->postJson('/api/devis', [
            'client_id' => $client, 'adresse_chantier_id' => $adresse, 'titre' => 'Dalle du garage', 'portee' => 'entreprise',
        ])->assertCreated()->json('id');
        $this->chez(function () use ($devis): void {
            $ligne = LigneDevis::create(['devis_id' => $devis, 'libelle' => 'Dalle béton', 'quantite' => 20, 'unite' => 'm²', 'prix_unitaire_ht' => 60, 'taux_tva' => 10, 'ordre' => 1]);
            LigneDevisComposant::create(['ligne_devis_id' => $ligne->id, 'type' => 'fourniture_base', 'designation' => 'Ciment gris 35 kg', 'quantite' => 1.5, 'unite' => 'sac',
                'prix_achat_ht' => 8, 'prix_vente_ht' => 12, 'fourniture_id' => $this->ciment, 'fourniture_standard_id' => $this->ciment, 'ordre' => 1]);
            LigneDevisComposant::create(['ligne_devis_id' => $ligne->id, 'type' => 'fourniture_libre', 'designation' => 'Treillis soudé', 'quantite' => 1, 'unite' => 'm²',
                'prix_achat_ht' => 3, 'prix_vente_ht' => 5, 'ordre' => 2]);
            Devis::query()->findOrFail($devis)->forceFill(['statut' => 'accepte'])->save();
        });
        $chantier = (int) $this->agirEn($this->direction)->postJson('/api/chantiers', ['devis_id' => $devis])->assertCreated()->json('id');
        $this->entree(12, 8)->assertCreated();

        // Le stock est montré pour information : le reste à commander ne change pas.
        $besoins = collect($this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}/besoins-fournitures")->assertOk()->json('besoins'))->keyBy('designation');
        $this->assertSame('30.0000', $besoins['Ciment gris 35 kg']['quantite_besoin']);
        $this->assertSame('12.0000', $besoins['Ciment gris 35 kg']['quantite_en_stock']);
        $this->assertSame('30.0000', $besoins['Ciment gris 35 kg']['reste_a_commander']);
        $this->assertNull($besoins['Treillis soudé']['quantite_en_stock']);
    }

    public function test_les_droits_les_prix_et_le_cloisonnement(): void
    {
        $chantier = $this->chantier();
        $this->entree(100, 8)->assertCreated();
        $this->mouvement(['type' => 'sortie', 'fourniture_id' => $this->ciment, 'quantite' => 30, 'chantier_id' => $chantier], $this->direction)->assertCreated();

        // Voir : Direction, Conducteur, Administratif. Gérer : Direction, Conducteur.
        foreach ([$this->direction, $this->conducteur, $this->administratif] as $lecteur) {
            $this->agirEn($lecteur)->getJson('/api/stock')->assertOk();
            $this->article(null, $lecteur)->assertOk()->assertJsonPath('valeur_ht', '560.00');
            $this->agirEn($lecteur)->getJson('/api/stock/mouvements')->assertOk()->assertJsonCount(2, 'data');
        }
        $this->entree(1, 8)->assertCreated();
        $this->agirEn($this->administratif)->postJson('/api/stock/mouvements', ['type' => 'entree', 'fourniture_id' => $this->ciment, 'quantite' => 1, 'cout_unitaire_ht' => 8])->assertForbidden();
        foreach (['Commercial', 'Salarié terrain', 'Ressources Humaines'] as $role) {
            $utilisateur = $this->creerUtilisateur($this->entreprise, $role);
            $this->agirEn($utilisateur)->getJson('/api/stock')->assertForbidden();
            $this->article(null, $utilisateur)->assertForbidden();
            $this->agirEn($utilisateur)->getJson('/api/stock/mouvements')->assertForbidden();
            $this->agirEn($utilisateur)->postJson('/api/stock/mouvements', ['type' => 'entree', 'fourniture_id' => $this->ciment, 'quantite' => 1, 'cout_unitaire_ht' => 8])->assertForbidden();
        }

        // Une autre entreprise ne voit rien du stock, et ne trouve pas la fourniture.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->agirEn($etranger)->getJson('/api/stock')->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('totaux.articles_en_stock', 0)->assertJsonPath('totaux.valeur_ht', '0.00');
        $this->agirEn($etranger)->getJson('/api/stock/mouvements')->assertOk()->assertJsonCount(0, 'data');
        $this->article(null, $etranger)->assertNotFound();
        $this->agirEn($etranger)->postJson('/api/stock/mouvements', ['type' => 'entree', 'fourniture_id' => $this->ciment, 'quantite' => 1, 'cout_unitaire_ht' => 8])
            ->assertUnprocessable()->assertJsonValidationErrors('fourniture_id');
        $this->assertSame(0, $this->chez(fn () => Stock::query()->count(), $ailleurs));
        $this->assertSame('71.0000', (string) $this->chez(fn () => Stock::query()->where('fourniture_id', $this->ciment)->value('quantite')));

        // Sans le droit de voir les prix d'achat : les quantités, pas les coûts ni les valeurs.
        Role::where('name', 'Administratif')->where('guard_name', 'web')->firstOrFail()->revokePermissionTo('bibliotheque.voir_prix_achat');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $sansPrix = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $this->agirEn($sansPrix)->getJson('/api/stock')->assertOk()
            ->assertJsonPath('data.0.quantite', '71.0000')->assertJsonPath('data.0.cout_moyen_ht', null)->assertJsonPath('data.0.valeur_ht', null)
            ->assertJsonPath('totaux.articles_en_stock', 1)->assertJsonPath('totaux.valeur_ht', null);
        $this->article(null, $sansPrix)->assertOk()
            ->assertJsonPath('quantite', '71.0000')->assertJsonPath('valeur_ht', null)
            ->assertJsonPath('mouvements.0.quantite', '1.0000')->assertJsonPath('mouvements.0.cout_unitaire_ht', null)
            ->assertJsonPath('mouvements.0.montant_ht', null)->assertJsonPath('mouvements.0.cout_moyen_apres', null);
        $this->agirEn($sansPrix)->getJson('/api/stock/mouvements')->assertOk()->assertJsonPath('data.0.montant_ht', null);

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/stock')->assertUnauthorized();
        $this->getJson('/api/stock/' . $this->ciment)->assertUnauthorized();
        $this->getJson('/api/stock/mouvements')->assertUnauthorized();
        $this->postJson('/api/stock/mouvements', ['type' => 'entree', 'fourniture_id' => $this->ciment, 'quantite' => 1, 'cout_unitaire_ht' => 8])->assertUnauthorized();
    }
}
