<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Client;
use App\Models\DeductionDevis;
use App\Models\Devis;
use App\Models\LigneDevis;
use App\Models\LotDevis;
use App\Models\SituationTravaux;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.13 : les situations de travaux (règles du 18 décembre 2026).
 * Avancement cumulé par ligne, travaux de la période, validation, annulation.
 */
class SituationsTravauxTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $conducteur;

    private User $administratif;

    private User $commercial;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->conducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $this->administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $this->commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    private function jour(int $jours): string
    {
        return Carbon::now('Europe/Paris')->addDays($jours)->toDateString();
    }

    /** Devis sans ligne, créé par l'API. */
    private function devis(): int
    {
        [$client, $adresse] = $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });

        return (int) $this->agirEn($this->commercial)->postJson('/api/devis', [
            'client_id' => $client, 'adresse_chantier_id' => $adresse, 'titre' => 'Rénovation complète', 'portee' => 'entreprise',
        ])->assertCreated()->json('id');
    }

    private function lot(int $devis, string $libelle): int
    {
        return (int) $this->chez(fn () => LotDevis::create(['devis_id' => $devis, 'type' => 'lot', 'libelle' => $libelle, 'ordre' => ((int) LotDevis::query()->where('devis_id', $devis)->max('ordre')) + 1])->id);
    }

    private function ligne(int $devis, ?int $lot, string $libelle, float $quantite, float $prix, float $tva, float $remise = 0): int
    {
        return (int) $this->chez(fn () => LigneDevis::create([
            'devis_id' => $devis, 'lot_id' => $lot, 'libelle' => $libelle, 'quantite' => $quantite, 'unite' => 'u', 'prix_unitaire_ht' => $prix,
            'prix_revient_unitaire' => 1, 'taux_tva' => $tva, 'remise_pct' => $remise,
            'ordre' => ((int) LigneDevis::query()->where('devis_id', $devis)->max('ordre')) + 1,
        ])->id);
    }

    private function remise(int $devis, ?int $lot, string $type, float $valeur): void
    {
        $this->chez(fn () => DeductionDevis::create(['devis_id' => $devis, 'lot_id' => $lot, 'libelle' => 'Remise', 'type' => $type, 'valeur' => $valeur,
            'ordre' => ((int) DeductionDevis::query()->where('devis_id', $devis)->max('ordre')) + 1]));
    }

    /** Refait les totaux du devis, le marque accepté, et rend ses totaux en base. */
    private function accepter(int $devis): object
    {
        return $this->chez(function () use ($devis): object {
            $trouve = Devis::query()->findOrFail($devis);
            $trouve->recalculerTotaux();
            $trouve->forceFill(['statut' => 'accepte'])->save();

            return DB::table('devis')->where('id', $devis)->first(['total_ht', 'total_tva', 'total_ttc']);
        });
    }

    /** Chantier né du devis accepté ; « en cours », sauf demande contraire. */
    private function chantier(?int $devis, string $statut = 'en_cours'): int
    {
        if ($devis === null) {
            [$client, $adresse] = $this->chez(function (): array {
                $client = Client::create(['type' => 'particulier', 'nom' => 'Durand', 'prenom' => 'Paul']);
                $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '3 rue du Lac', 'code_postal' => '69003', 'ville' => 'Lyon']);

                return [(int) $client->id, (int) $adresse->id];
            });
            $corps = ['titre' => 'Chantier sans devis', 'client_id' => $client, 'adresse_chantier_id' => $adresse];
        } else {
            $corps = ['devis_id' => $devis];
        }
        $id = (int) $this->agirEn($this->direction)->postJson('/api/chantiers', $corps)->assertCreated()->json('id');
        $this->chez(fn () => DB::table('chantiers')->where('id', $id)->update(['statut' => $statut]));

        return $id;
    }

    /** Le marché simple : carrelage 4 000 € à 10 %, peinture 6 000 € à 20 %. Rend [chantier, devis, carrelage, peinture, lot carrelage, lot peinture]. */
    private function marcheSimple(): array
    {
        $devis = $this->devis();
        $lotCarrelage = $this->lot($devis, 'Carrelage');
        $lotPeinture = $this->lot($devis, 'Peinture');
        $carrelage = $this->ligne($devis, $lotCarrelage, 'Pose de carrelage', 10, 400, 10);
        $peinture = $this->ligne($devis, $lotPeinture, 'Peinture des murs', 1, 6000, 20);
        $this->accepter($devis);

        return [$this->chantier($devis), $devis, $carrelage, $peinture, $lotCarrelage, $lotPeinture];
    }

    private function ouvrir(int $chantier, array $corps = [], ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->postJson("/api/chantiers/{$chantier}/situations", $corps);
    }

    private function saisir(int $situation, array $corps, ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->putJson("/api/situations/{$situation}", $corps);
    }

    private function action(int $situation, string $action, array $corps = [], ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->postJson("/api/situations/{$situation}/{$action}", $corps);
    }

    private function fiche(int $situation, ?User $lecteur = null): TestResponse
    {
        return $this->agirEn($lecteur ?? $this->conducteur)->getJson("/api/situations/{$situation}");
    }

    /** Ouvre une situation, saisit, valide, et rend sa fiche. */
    private function situationValidee(int $chantier, array $saisie): array
    {
        $id = (int) $this->ouvrir($chantier)->assertCreated()->json('id');
        $this->saisir($id, $saisie)->assertOk();

        return $this->action($id, 'valider')->assertOk()->json();
    }

    /** Compare des montants sans dépendre de leur écriture (2000 ou 2000.0). */
    private function montants(array $attendus, array $fiche): void
    {
        foreach ($attendus as $cle => $valeur) {
            $this->assertEqualsWithDelta($valeur, $fiche[$cle], 0.0001, "Montant « {$cle} ».");
        }
    }

    private function journal(string $evenement): int
    {
        return (int) $this->chez(fn () => Activity::query()->where('event', $evenement)->count());
    }

    public function test_les_situations_se_suivent_en_pourcentages_cumules(): void
    {
        [$chantier, $devis, $carrelage, $peinture] = $this->marcheSimple();

        // Une situation s'ouvre avec toutes les lignes du marché, à zéro.
        $ouverte = $this->ouvrir($chantier, ['notes' => ' Fin de la première semaine '])->assertCreated()
            ->assertJsonPath('statut', 'en_preparation')->assertJsonPath('statut_libelle', 'En préparation')->assertJsonPath('numero', null)
            ->assertJsonPath('chantier.id', $chantier)->assertJsonPath('date_situation', $this->jour(0))->assertJsonPath('notes', 'Fin de la première semaine')
            ->assertJsonPath('cree_par', $this->conducteur->name)
            ->assertJsonPath('actions_possibles', ['modifier', 'valider', 'supprimer'])
            ->assertJsonCount(2, 'lignes')
            ->assertJsonPath('lignes.0.ligne_devis_id', $carrelage)->assertJsonPath('lignes.0.libelle', 'Pose de carrelage')->assertJsonPath('lignes.0.lot.libelle', 'Carrelage')
            ->assertJsonPath('lignes.0.devis.id', $devis)->assertJsonPath('lignes.0.devis.rang_avenant', null)
            ->assertJsonPath('lignes.1.ligne_devis_id', $peinture)
            ->json();
        $premiere = (int) $ouverte['id'];
        $this->montants(['marche_ht' => 10000, 'cumul_ht' => 0, 'precedent_ht' => 0, 'periode_ht' => 0, 'periode_ttc' => 0, 'avancement_pct' => 0], $ouverte);
        $this->montants(['montant_ht' => 4000, 'pourcentage' => 0, 'pourcentage_precedent' => 0, 'taux_tva' => 10], $ouverte['lignes'][0]);
        $this->montants(['montant_ht' => 6000, 'taux_tva' => 20], $ouverte['lignes'][1]);
        // Jamais de prix de revient ni de marge dans une situation.
        $this->assertStringNotContainsString('revient', json_encode($ouverte));
        $this->assertStringNotContainsString('marge', json_encode($ouverte));

        // Situation n° 1 : le carrelage est fait à moitié.
        $saisie = $this->saisir($premiere, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]])->assertOk()->json();
        $this->montants(['cumul_ht' => 2000, 'periode_ht' => 2000, 'periode_tva' => 200, 'periode_ttc' => 2200, 'avancement_pct' => 20], $saisie);
        $this->montants(['pourcentage' => 50, 'montant_cumul' => 2000, 'montant_periode' => 2000], $saisie['lignes'][0]);
        $this->assertEquals([['taux' => 20, 'base_ht' => 0, 'tva' => 0], ['taux' => 10, 'base_ht' => 2000, 'tva' => 200]], $saisie['tva']);
        $validee = $this->action($premiere, 'valider')->assertOk()
            ->assertJsonPath('statut', 'validee')->assertJsonPath('numero', 1)->assertJsonPath('validee_par', $this->conducteur->name)
            ->assertJsonPath('actions_possibles', ['annuler'])->json();
        $this->assertNotNull($validee['validee_le']);

        // Situation n° 2 : elle repart des pourcentages de la première, et ne compte que ce qui est nouveau.
        $deuxieme = $this->ouvrir($chantier)->assertCreated()->json();
        $this->montants(['precedent_ht' => 2000, 'cumul_ht' => 2000, 'periode_ht' => 0], $deuxieme);
        $this->montants(['pourcentage_precedent' => 50, 'pourcentage' => 50, 'montant_precedent' => 2000], $deuxieme['lignes'][0]);
        $saisie = $this->saisir((int) $deuxieme['id'], ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 100], ['ligne_devis_id' => $peinture, 'pourcentage' => 30]]])->assertOk()->json();
        $this->montants(['cumul_ht' => 5800, 'precedent_ht' => 2000, 'periode_ht' => 3800, 'periode_tva' => 560, 'periode_ttc' => 4360, 'avancement_pct' => 58], $saisie);
        $this->assertEquals([['taux' => 20, 'base_ht' => 1800, 'tva' => 360], ['taux' => 10, 'base_ht' => 2000, 'tva' => 200]], $saisie['tva']);
        $this->action((int) $deuxieme['id'], 'valider')->assertOk()->assertJsonPath('numero', 2);
        // La première n'est plus la dernière : elle ne s'annule plus.
        $this->fiche($premiere)->assertOk()->assertJsonPath('actions_possibles', []);

        // Un avenant accepté entre dans la situation suivante : le marché grossit, l'avancement global baisse.
        $avenant = (int) $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/avenants", ['titre' => 'Douche à l\'italienne'])->assertCreated()->json('id');
        $douche = $this->ligne($avenant, null, 'Douche à l\'italienne', 1, 2000, 10);
        $this->accepter($avenant);
        $troisieme = $this->ouvrir($chantier)->assertCreated()->assertJsonCount(3, 'lignes')
            ->assertJsonPath('lignes.2.ligne_devis_id', $douche)->assertJsonPath('lignes.2.devis.id', $avenant)->assertJsonPath('lignes.2.devis.rang_avenant', 1)->assertJsonPath('lignes.2.lot', null)
            ->json();
        $this->montants(['marche_ht' => 12000, 'cumul_ht' => 5800, 'avancement_pct' => 48.33], $troisieme);
        // Tout le marché à 100 % d'un geste.
        $saisie = $this->saisir((int) $troisieme['id'], ['tout' => 100])->assertOk()->json();
        $this->montants(['cumul_ht' => 12000, 'periode_ht' => 6200, 'periode_tva' => 1040, 'periode_ttc' => 7240, 'avancement_pct' => 100], $saisie);
        $this->action((int) $troisieme['id'], 'valider')->assertOk()->assertJsonPath('numero', 3);

        // Le total des situations est exactement le marché : hors taxes et toutes taxes.
        $liste = $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}/situations")->assertOk()
            ->assertJsonCount(3, 'data')->assertJsonPath('data.0.numero', 3)->assertJsonPath('data.2.numero', 1)
            ->assertJsonMissingPath('data.0.lignes')
            ->assertJsonPath('resume.validees', 3)->assertJsonPath('resume.en_preparation', false)->assertJsonPath('resume.derniere.numero', 3)
            ->json();
        $this->assertEqualsWithDelta(12000, array_sum(array_column($liste['data'], 'periode_ht')), 0.0001);
        $this->assertEqualsWithDelta(13800, array_sum(array_column($liste['data'], 'periode_ttc')), 0.0001);
        $this->montants(['cumul_ht' => 12000, 'marche_ht' => 12000, 'avancement_pct' => 100], $liste['resume']);
        // La fiche du chantier le dit aussi.
        $resume = $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()->assertJsonPath('situations.validees', 3)->json('situations');
        $this->montants(['cumul_ht' => 12000, 'avancement_pct' => 100], $resume);
        $this->agirEn($this->commercial)->getJson("/api/chantiers/{$chantier}")->assertOk()->assertJsonPath('situations', null);

        // Quand tout est fait, une situation de plus ne constate rien : elle ne se valide pas.
        $vide = (int) $this->ouvrir($chantier)->assertCreated()->json('id');
        $this->action($vide, 'valider')->assertUnprocessable()->assertJsonValidationErrors('situation');
        $this->agirEn($this->conducteur)->deleteJson("/api/situations/{$vide}")->assertNoContent();
        $this->fiche($vide)->assertNotFound();

        $this->assertSame(4, $this->journal('situation_creee'));
        $this->assertSame(3, $this->journal('situation_validee'));
        $this->assertSame(1, $this->journal('situation_supprimee'));
        $trace = $this->chez(fn () => Activity::query()->where('event', 'situation_validee')->orderBy('id')->firstOrFail());
        $this->assertEquals($this->conducteur->id, $trace->causer_id);
        $this->assertEquals(1, $trace->properties['numero']);
        $this->assertEqualsWithDelta(2200, $trace->properties['periode_ttc'], 0.0001);
    }

    public function test_les_remises_du_devis_sont_suivies_au_centime_pres(): void
    {
        // Des prix et des remises qui ne tombent pas rond : remise de ligne, remise de lot, deux remises globales, trois taux de TVA.
        $devis = $this->devis();
        $lotA = $this->lot($devis, 'Plomberie');
        $lotB = $this->lot($devis, 'Électricité');
        $l1 = $this->ligne($devis, $lotA, 'Tuyauterie', 3, 33.33, 10, 5);
        $l2 = $this->ligne($devis, $lotA, 'Robinetterie', 7, 19.99, 20);
        $l3 = $this->ligne($devis, $lotB, 'Tableau électrique', 1, 1234.56, 20);
        $l4 = $this->ligne($devis, null, 'Nettoyage', 2.5, 47.10, 5.5);
        $this->remise($devis, $lotA, 'pourcentage', 7);
        $this->remise($devis, null, 'montant', 100);
        $this->remise($devis, null, 'pourcentage', 3);
        $totaux = $this->accepter($devis);
        $chantier = $this->chantier($devis);

        // Le marché d'une situation est le total du devis ; la somme des lignes aussi.
        $ouverte = $this->ouvrir($chantier)->assertCreated()->assertJsonCount(4, 'lignes')->json();
        $this->assertEqualsWithDelta((float) $totaux->total_ht, $ouverte['marche_ht'], 0.0001);
        $this->assertEqualsWithDelta((float) $totaux->total_ht, array_sum(array_column($ouverte['lignes'], 'montant_ht')), 0.0001);
        // La remise de 7 % du lot Plomberie ne touche pas le tableau électrique plus que les remises globales.
        $this->assertLessThan(1234.56, $ouverte['lignes'][2]['montant_ht']);
        $this->assertLessThan(3 * 33.33 * 0.95 * 0.93, $ouverte['lignes'][0]['montant_ht'] + 0.01);

        // Deux situations, avec des pourcentages qui ne tombent pas rond.
        $this->saisir((int) $ouverte['id'], ['lignes' => [
            ['ligne_devis_id' => $l1, 'pourcentage' => 33.33], ['ligne_devis_id' => $l2, 'pourcentage' => 12.5],
            ['ligne_devis_id' => $l3, 'pourcentage' => 77.77], ['ligne_devis_id' => $l4, 'pourcentage' => 50],
        ]])->assertOk()->assertJsonPath('lignes.0.ligne_devis_id', $l1);
        $premiere = $this->action((int) $ouverte['id'], 'valider')->assertOk()->json();
        $seconde = $this->situationValidee($chantier, ['tout' => 100]);

        // À 100 %, le total des situations est exactement celui du devis : hors taxes, TVA et toutes taxes.
        $this->assertEqualsWithDelta((float) $totaux->total_ht, $seconde['cumul_ht'], 0.0001);
        foreach (['periode_ht' => 'total_ht', 'periode_tva' => 'total_tva', 'periode_ttc' => 'total_ttc'] as $cle => $colonne) {
            $this->assertEqualsWithDelta((float) $totaux->{$colonne}, round($premiere[$cle] + $seconde[$cle], 2), 0.0001, "Somme des situations : {$cle}.");
        }
        $this->assertEqualsWithDelta(100, $seconde['avancement_pct'], 0.0001);
        // Chaque situation est cohérente : hors taxes + TVA = toutes taxes, et la TVA par taux fait la TVA.
        foreach ([$premiere, $seconde] as $situation) {
            $this->assertEqualsWithDelta($situation['periode_ttc'], round($situation['periode_ht'] + $situation['periode_tva'], 2), 0.0001);
            $this->assertEqualsWithDelta($situation['periode_tva'], round(array_sum(array_column($situation['tva'], 'tva')), 2), 0.0001);
            $this->assertEqualsWithDelta($situation['periode_ht'], round(array_sum(array_column($situation['tva'], 'base_ht')), 2), 0.0001);
            $this->assertCount(3, $situation['tva']);
        }
    }

    public function test_la_saisie_par_lot_et_les_controles(): void
    {
        [$chantier, $devis, $carrelage, $peinture, $lotCarrelage, $lotPeinture] = $this->marcheSimple();
        $sansLot = $this->chez(fn () => LigneDevis::create(['devis_id' => $devis, 'lot_id' => null, 'libelle' => 'Protection', 'quantite' => 1, 'unite' => 'u', 'prix_unitaire_ht' => 500, 'taux_tva' => 20, 'ordre' => 9])->id);

        // Sans devis accepté, ou avant le début des travaux : pas de situation.
        $this->ouvrir($this->chantier(null))->assertUnprocessable()->assertJsonValidationErrors('chantier');
        $pasDemarre = $this->devis();
        $this->ligne($pasDemarre, null, 'Étude', 1, 100, 20);
        $this->accepter($pasDemarre);
        $enAttente = $this->chantier($pasDemarre, 'planifie');
        $this->ouvrir($enAttente)->assertUnprocessable()->assertJsonValidationErrors('chantier');
        $this->chez(fn () => DB::table('chantiers')->where('id', $enAttente)->update(['statut' => 'annule']));
        $this->ouvrir($enAttente)->assertUnprocessable()->assertJsonValidationErrors('chantier');
        $this->ouvrir(999999)->assertNotFound();
        // La date : pas dans le futur.
        $this->ouvrir($chantier, ['date_situation' => $this->jour(1)])->assertUnprocessable()->assertJsonValidationErrors('date_situation');
        $this->ouvrir($chantier, ['date_situation' => 'hier'])->assertUnprocessable()->assertJsonValidationErrors('date_situation');

        $id = (int) $this->ouvrir($chantier, ['date_situation' => $this->jour(-3)])->assertCreated()->assertJsonPath('date_situation', $this->jour(-3))->assertJsonCount(3, 'lignes')->json('id');
        // Une seule situation en préparation à la fois.
        $this->ouvrir($chantier)->assertUnprocessable()->assertJsonValidationErrors('chantier');

        // La saisie par lot, y compris les lignes sans lot ; puis une ligne affinée.
        $saisie = $this->saisir($id, ['lots' => [['lot_id' => $lotCarrelage, 'pourcentage' => 50], ['lot_id' => null, 'pourcentage' => 20]], 'lignes' => [['ligne_devis_id' => $peinture, 'pourcentage' => 12.5]]])->assertOk()->json();
        $this->montants(['pourcentage' => 50, 'montant_cumul' => 2000], $saisie['lignes'][0]);
        $this->montants(['pourcentage' => 12.5, 'montant_cumul' => 750], $saisie['lignes'][1]);
        $this->montants(['pourcentage' => 20, 'montant_cumul' => 100], $saisie['lignes'][2]);
        $this->montants(['cumul_ht' => 2850, 'marche_ht' => 10500], $saisie);

        // Les pourcentages : de 0 à 100, deux décimales au plus, sur des lignes et des lots du marché.
        foreach ([101, -1, 33.333, 'moitié'] as $refuse) {
            $this->saisir($id, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => $refuse]]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.pourcentage');
        }
        $this->saisir($id, ['tout' => 150])->assertUnprocessable()->assertJsonValidationErrors('tout');
        $this->saisir($id, ['lignes' => [['ligne_devis_id' => 999999, 'pourcentage' => 10]]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.ligne_devis_id');
        $this->saisir($id, ['lots' => [['lot_id' => 999999, 'pourcentage' => 10]]])->assertUnprocessable()->assertJsonValidationErrors('lots.0.lot_id');
        $this->saisir($id, ['date_situation' => $this->jour(2)])->assertUnprocessable()->assertJsonValidationErrors('date_situation');
        // Une saisie refusée ne change rien.
        $this->montants(['cumul_ht' => 2850], $this->fiche($id)->assertOk()->json());
        // Tant qu'elle est en préparation, un pourcentage se corrige librement, même à la baisse.
        $this->montants(['cumul_ht' => 2450], $this->saisir($id, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 40]]])->assertOk()->json());
        $this->action($id, 'valider')->assertOk()->assertJsonPath('numero', 1);

        // Une situation validée est figée.
        $this->saisir($id, ['tout' => 100])->assertUnprocessable()->assertJsonValidationErrors('situation');
        $this->agirEn($this->conducteur)->deleteJson("/api/situations/{$id}")->assertUnprocessable()->assertJsonValidationErrors('situation');
        $this->action($id, 'valider')->assertUnprocessable()->assertJsonValidationErrors('situation');

        // La suivante : la date ne vient pas avant ; un avancement ne recule pas.
        $this->ouvrir($chantier, ['date_situation' => $this->jour(-5)])->assertUnprocessable()->assertJsonValidationErrors('date_situation');
        $suivante = (int) $this->ouvrir($chantier, ['date_situation' => $this->jour(-3)])->assertCreated()->json('id');
        $this->saisir($suivante, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 39.99]]])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.pourcentage');
        // Par lot ou pour tout le marché, une ligne déjà plus avancée garde son avancement.
        $saisie = $this->saisir($suivante, ['tout' => 15])->assertOk()->json();
        $this->montants(['pourcentage' => 40], $saisie['lignes'][0]);
        $this->montants(['pourcentage' => 15], $saisie['lignes'][1]);
        $this->montants(['pourcentage' => 20], $saisie['lignes'][2]);
        $saisie = $this->saisir($suivante, ['lots' => [['lot_id' => $lotCarrelage, 'pourcentage' => 10], ['lot_id' => $lotPeinture, 'pourcentage' => 60]]])->assertOk()->json();
        $this->montants(['pourcentage' => 40], $saisie['lignes'][0]);
        $this->montants(['pourcentage' => 60, 'montant_periode' => 2850], $saisie['lignes'][1]);
        $this->assertSame($sansLot, $saisie['lignes'][2]['ligne_devis_id']);
    }

    public function test_seule_la_derniere_situation_validee_s_annule(): void
    {
        [$chantier, , $carrelage, $peinture] = $this->marcheSimple();
        $premiere = (int) $this->situationValidee($chantier, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]])['id'];
        $deuxieme = (int) $this->situationValidee($chantier, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 80]]])['id'];

        // Les situations suivantes s'appuient sur la première : elle ne s'annule pas.
        $this->action($premiere, 'annuler', ['motif' => 'Erreur'])->assertUnprocessable()->assertJsonValidationErrors('situation');
        $this->action($deuxieme, 'annuler')->assertUnprocessable()->assertJsonValidationErrors('motif');
        // Une situation en préparation s'appuie sur la deuxième : il faut d'abord la supprimer.
        $brouillon = (int) $this->ouvrir($chantier)->assertCreated()->json('id');
        $this->action($deuxieme, 'annuler', ['motif' => 'Erreur de métré'])->assertUnprocessable()->assertJsonValidationErrors('situation');
        $this->action($brouillon, 'annuler', ['motif' => 'Erreur'])->assertUnprocessable()->assertJsonValidationErrors('situation');
        $this->agirEn($this->conducteur)->deleteJson("/api/situations/{$brouillon}")->assertNoContent();

        // Elle s'annule avec un motif, garde son numéro, et reste visible.
        $this->action($deuxieme, 'annuler', ['motif' => 'Erreur de métré'], $this->direction)->assertOk()
            ->assertJsonPath('statut', 'annulee')->assertJsonPath('statut_libelle', 'Annulée')->assertJsonPath('numero', 2)
            ->assertJsonPath('annulee_motif', 'Erreur de métré')->assertJsonPath('annulee_par', $this->direction->name)->assertJsonPath('actions_possibles', []);
        $this->action($deuxieme, 'annuler', ['motif' => 'Encore'])->assertUnprocessable()->assertJsonValidationErrors('situation');
        // La première redevient la dernière validée.
        $this->fiche($premiere)->assertOk()->assertJsonPath('actions_possibles', ['annuler']);
        $resume = $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}/situations")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('resume.validees', 1)->assertJsonPath('resume.derniere.numero', 1)->json('resume');
        $this->montants(['cumul_ht' => 2000, 'avancement_pct' => 20], $resume);

        // On la refait : elle repart de la première, et prend un numéro neuf.
        $refaite = $this->ouvrir($chantier)->assertCreated()->json();
        $this->montants(['precedent_ht' => 2000], $refaite);
        $this->montants(['pourcentage_precedent' => 50], $refaite['lignes'][0]);
        $this->saisir((int) $refaite['id'], ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 70], ['ligne_devis_id' => $peinture, 'pourcentage' => 10]]])->assertOk();
        $validee = $this->action((int) $refaite['id'], 'valider')->assertOk()->assertJsonPath('numero', 3)->json();
        $this->montants(['cumul_ht' => 3400, 'periode_ht' => 1400], $validee);

        $this->assertSame(1, $this->journal('situation_annulee'));
        $trace = $this->chez(fn () => Activity::query()->where('event', 'situation_annulee')->sole());
        $this->assertEquals('Erreur de métré', $trace->properties['motif']);
        $this->assertEquals($this->direction->id, $trace->causer_id);
        $this->assertSame(3, $this->chez(fn () => SituationTravaux::query()->count()));
    }

    public function test_les_droits_et_le_cloisonnement(): void
    {
        [$chantier, , $carrelage] = $this->marcheSimple();
        $validee = (int) $this->situationValidee($chantier, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]])['id'];
        $brouillon = (int) $this->ouvrir($chantier, [], $this->direction)->assertCreated()->json('id');

        // L'Administratif consulte, sans rien écrire.
        $this->agirEn($this->administratif)->getJson("/api/chantiers/{$chantier}/situations")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $brouillon);
        $this->fiche($validee, $this->administratif)->assertOk()->assertJsonPath('actions_possibles', []);
        $this->fiche($brouillon, $this->administratif)->assertOk()->assertJsonPath('actions_possibles', []);
        $this->ouvrir($chantier, [], $this->administratif)->assertForbidden();
        $this->saisir($brouillon, ['tout' => 100], $this->administratif)->assertForbidden();
        $this->action($brouillon, 'valider', [], $this->administratif)->assertForbidden();
        $this->action($validee, 'annuler', ['motif' => 'Essai'], $this->administratif)->assertForbidden();
        $this->agirEn($this->administratif)->deleteJson("/api/situations/{$brouillon}")->assertForbidden();

        // Le Commercial, le Salarié terrain et les Ressources Humaines : aucun accès.
        foreach (['Commercial', 'Salarié terrain', 'Ressources Humaines'] as $role) {
            $sansAcces = $this->creerUtilisateur($this->entreprise, $role);
            $this->agirEn($sansAcces)->getJson("/api/chantiers/{$chantier}/situations")->assertForbidden();
            $this->fiche($validee, $sansAcces)->assertForbidden();
            $this->ouvrir($chantier, [], $sansAcces)->assertForbidden();
            $this->saisir($brouillon, ['tout' => 100], $sansAcces)->assertForbidden();
            $this->action($brouillon, 'valider', [], $sansAcces)->assertForbidden();
        }

        // Une autre entreprise ne voit rien et n'atteint rien.
        $ailleurs = $this->creerEntreprise();
        $directionAilleurs = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->agirEn($directionAilleurs)->getJson("/api/chantiers/{$chantier}/situations")->assertNotFound();
        $this->fiche($validee, $directionAilleurs)->assertNotFound();
        $this->ouvrir($chantier, [], $directionAilleurs)->assertNotFound();
        $this->saisir($brouillon, ['tout' => 100], $directionAilleurs)->assertNotFound();
        $this->action($validee, 'annuler', ['motif' => 'Essai'], $directionAilleurs)->assertNotFound();
        $this->agirEn($directionAilleurs)->deleteJson("/api/situations/{$brouillon}")->assertNotFound();
        $this->assertSame(0, $this->chez(fn () => SituationTravaux::query()->count(), $ailleurs));
        $this->assertSame(2, $this->chez(fn () => SituationTravaux::query()->count()));

        // L'ancienne table a disparu. Tâche 3.14 : la table des factures de la Phase 1 est devenue `factures` (voir FacturesTest).
        $this->assertFalse(Schema::hasTable('work_progress_statements'));
        $this->assertFalse(Schema::hasTable('invoices'));
        $this->assertTrue(Schema::hasColumn('factures', 'situation_id'));

        // La base refuse elle-même : un statut inconnu, une situation validée sans numéro, un numéro en double,
        // une deuxième situation en préparation, un pourcentage au-delà de 100, et l'effacement du chantier.
        $refus = [
            'situations_travaux_statut_check' => fn () => DB::table('situations_travaux')->where('id', $validee)->update(['statut' => 'peut_etre']),
            'situations_travaux_numero_check' => fn () => DB::table('situations_travaux')->where('id', $validee)->update(['numero' => null]),
            'situations_travaux_numero_unique' => fn () => DB::table('situations_travaux')->where('id', $brouillon)->update(['statut' => 'validee', 'numero' => 1]),
            'situations_travaux_preparation_unique' => fn () => DB::table('situations_travaux')->where('id', $validee)->update(['statut' => 'en_preparation', 'numero' => null]),
            'situation_lignes_pourcentage_check' => fn () => DB::table('situation_lignes')->where('situation_id', $brouillon)->update(['pourcentage' => 150]),
            'situations_travaux_chantier_id_fkey' => fn () => DB::table('chantiers')->where('id', $chantier)->delete(),
        ];
        foreach ($refus as $contrainte => $ecriture) {
            try {
                DB::transaction($ecriture);
                $this->fail("La base a accepté : {$contrainte}.");
            } catch (QueryException $refuse) {
                $this->assertStringContainsString($contrainte, $refuse->getMessage());
            }
        }

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/chantiers/{$chantier}/situations")->assertUnauthorized();
        $this->postJson("/api/chantiers/{$chantier}/situations")->assertUnauthorized();
        $this->getJson("/api/situations/{$validee}")->assertUnauthorized();
        $this->putJson("/api/situations/{$brouillon}", ['tout' => 100])->assertUnauthorized();
        $this->postJson("/api/situations/{$validee}/annuler", ['motif' => 'Essai'])->assertUnauthorized();
    }
}
