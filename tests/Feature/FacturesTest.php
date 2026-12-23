<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Client;
use App\Models\DeductionDevis;
use App\Models\Devis;
use App\Models\Facture;
use App\Models\LigneDevis;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Entreprise\ProfilEntreprise;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.14, lot A : les factures et les avoirs (règles du 21 décembre 2026).
 * Facture d'acompte, facture de situation avec l'acompte au prorata,
 * validation, numérotation, avoir.
 */
class FacturesTest extends TestCase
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

    /** Le numéro attendu : FA ou AV, l'année en cours, le rang. */
    private function numero(string $prefixe, int $rang): string
    {
        return sprintf('%s%s-%04d', $prefixe, Carbon::now('Europe/Paris')->format('Y'), $rang);
    }

    /** Devis sans ligne, créé par l'API, pour un client qui a ses deux adresses. */
    private function devis(): int
    {
        [$client, $adresse] = $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $client->adresses()->create(['type' => 'facturation', 'ligne1' => '8 avenue de la République', 'code_postal' => '69003', 'ville' => 'Villeurbanne']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });

        return (int) $this->agirEn($this->commercial)->postJson('/api/devis', [
            'client_id' => $client, 'adresse_chantier_id' => $adresse, 'titre' => 'Rénovation complète', 'portee' => 'entreprise',
        ])->assertCreated()->json('id');
    }

    private function ligne(int $devis, string $libelle, float $quantite, float $prix, float $tva, float $remise = 0): int
    {
        return (int) $this->chez(fn () => LigneDevis::create([
            'devis_id' => $devis, 'lot_id' => null, 'libelle' => $libelle, 'quantite' => $quantite, 'unite' => 'u', 'prix_unitaire_ht' => $prix,
            'prix_revient_unitaire' => 1, 'taux_tva' => $tva, 'remise_pct' => $remise,
            'ordre' => ((int) LigneDevis::query()->where('devis_id', $devis)->max('ordre')) + 1,
        ])->id);
    }

    /** Refait les totaux du devis, le marque accepté avec son acompte, et rend ses totaux en base. */
    private function accepter(int $devis, ?float $acompte): object
    {
        return $this->chez(function () use ($devis, $acompte): object {
            $trouve = Devis::query()->findOrFail($devis);
            $trouve->recalculerTotaux();
            $trouve->forceFill(['statut' => 'accepte', 'acompte_pct' => $acompte])->save();

            return DB::table('devis')->where('id', $devis)->first(['total_ht', 'total_tva', 'total_ttc']);
        });
    }

    /** Chantier né du devis accepté, au statut voulu. */
    private function chantier(int $devis, string $statut = 'en_cours'): int
    {
        $id = (int) $this->agirEn($this->direction)->postJson('/api/chantiers', ['devis_id' => $devis])->assertCreated()->json('id');
        $this->chez(fn () => DB::table('chantiers')->where('id', $id)->update(['statut' => $statut]));

        return $id;
    }

    /** Le marché simple : carrelage 4 000 € à 10 %, peinture 6 000 € à 20 %, acompte de 30 %. Rend [chantier, devis, carrelage, peinture]. */
    private function marcheSimple(?float $acompte = 30): array
    {
        $devis = $this->devis();
        $carrelage = $this->ligne($devis, 'Pose de carrelage', 10, 400, 10);
        $peinture = $this->ligne($devis, 'Peinture des murs', 1, 6000, 20);
        $this->accepter($devis, $acompte);

        return [$this->chantier($devis), $devis, $carrelage, $peinture];
    }

    /** Ouvre une situation, saisit, valide, et rend son identifiant. */
    private function situationValidee(int $chantier, array $saisie): int
    {
        $id = (int) $this->agirEn($this->conducteur)->postJson("/api/chantiers/{$chantier}/situations")->assertCreated()->json('id');
        $this->agirEn($this->conducteur)->putJson("/api/situations/{$id}", $saisie)->assertOk();
        $this->agirEn($this->conducteur)->postJson("/api/situations/{$id}/valider")->assertOk();

        return $id;
    }

    private function preparer(int $chantier, array $corps, ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->administratif)->postJson("/api/chantiers/{$chantier}/factures", $corps);
    }

    private function action(int $facture, string $action, array $corps = [], ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->administratif)->postJson("/api/factures/{$facture}/{$action}", $corps);
    }

    private function fiche(int $facture, ?User $lecteur = null): TestResponse
    {
        return $this->agirEn($lecteur ?? $this->administratif)->getJson("/api/factures/{$facture}");
    }

    /** Prépare une facture, la valide, et rend sa fiche. */
    private function emettre(int $chantier, array $corps, array $validation = []): array
    {
        $id = (int) $this->preparer($chantier, $corps)->assertCreated()->json('id');

        return $this->action($id, 'valider', $validation)->assertOk()->json();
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

    public function test_la_facture_d_acompte_se_prepare_se_valide_et_se_fige(): void
    {
        // Le chantier vient d'être signé : il n'a pas encore démarré.
        $devis = $this->devis();
        $this->ligne($devis, 'Pose de carrelage', 10, 400, 10);
        $this->ligne($devis, 'Peinture des murs', 1, 6000, 20);
        $this->accepter($devis, 30);
        $chantier = $this->chantier($devis, 'a_planifier');

        // 30 % du marché, taux par taux : 1 800 € HT à 20 %, 1 200 € HT à 10 %.
        $brouillon = $this->preparer($chantier, ['type' => 'acompte', 'notes' => ' À envoyer lundi '])->assertCreated()
            ->assertJsonPath('type', 'acompte')->assertJsonPath('type_libelle', 'Facture d\'acompte')
            ->assertJsonPath('statut', 'brouillon')->assertJsonPath('statut_libelle', 'Brouillon')
            ->assertJsonPath('numero', null)->assertJsonPath('date_facture', null)->assertJsonPath('echeance_le', null)
            ->assertJsonPath('chantier.id', $chantier)->assertJsonPath('devis.id', $devis)->assertJsonPath('client.nom', 'MARTIN Claire')
            ->assertJsonPath('situation', null)->assertJsonPath('notes', 'À envoyer lundi')->assertJsonPath('en_retard', false)
            ->assertJsonPath('cree_par', $this->administratif->name)
            ->assertJsonPath('actions_possibles', ['modifier', 'valider', 'supprimer'])
            ->json();
        $acompte = (int) $brouillon['id'];
        $this->montants(['acompte_pct' => 30, 'travaux_ht' => 0, 'acompte_deduit_ttc' => 0, 'total_ht' => 3000, 'total_tva' => 480, 'total_ttc' => 3480], $brouillon);
        $this->assertCount(2, $brouillon['tva']);
        $this->montants(['taux' => 20, 'base_ht' => 1800, 'tva' => 360], $brouillon['tva'][0]);
        $this->montants(['taux' => 10, 'base_ht' => 1200, 'tva' => 120], $brouillon['tva'][1]);
        // Jamais de prix de revient ni de marge dans une facture.
        $this->assertStringNotContainsString('revient', json_encode($brouillon));
        $this->assertStringNotContainsString('marge', json_encode($brouillon));

        // Une seule facture d'acompte par devis.
        $this->preparer($chantier, ['type' => 'acompte'])->assertUnprocessable()->assertJsonValidationErrors('type');

        // Un brouillon se modifie. Le pourcentage du devis change : le brouillon suit.
        $this->chez(fn () => DB::table('devis')->where('id', $devis)->update(['acompte_pct' => 40]));
        $modifie = $this->agirEn($this->administratif)->putJson("/api/factures/{$acompte}", ['notes' => 'Acompte porté à 40 %'])->assertOk()
            ->assertJsonPath('notes', 'Acompte porté à 40 %')->json();
        $this->montants(['acompte_pct' => 40, 'total_ht' => 4000, 'total_tva' => 640, 'total_ttc' => 4640], $modifie);

        // La validation donne le numéro, la date et l'échéance (un acompte est payable à réception), et copie le client.
        $emise = $this->action($acompte, 'valider')->assertOk()
            ->assertJsonPath('statut', 'emise')->assertJsonPath('statut_libelle', 'Émise')
            ->assertJsonPath('numero', $this->numero('FA', 1))
            ->assertJsonPath('date_facture', $this->jour(0))->assertJsonPath('echeance_le', $this->jour(0))
            ->assertJsonPath('validee_par', $this->administratif->name)
            ->assertJsonPath('client_fige.nom', 'MARTIN Claire')->assertJsonPath('client_fige.type', 'particulier')->assertJsonPath('client_fige.siren', null)
            ->assertJsonPath('client_fige.adresse_facturation.ville', 'Villeurbanne')
            ->assertJsonPath('adresse_chantier_figee.ville', 'Lyon')
            ->assertJsonPath('actions_possibles', ['avoir', 'paiement', 'litige'])
            ->json();
        $this->montants(['total_ttc' => 4640], $emise);

        // Une facture émise est figée : ni modification, ni suppression, ni seconde validation.
        $this->chez(fn () => DB::table('devis')->where('id', $devis)->update(['acompte_pct' => 10]));
        $this->agirEn($this->administratif)->putJson("/api/factures/{$acompte}", ['notes' => 'Trop tard'])->assertUnprocessable()->assertJsonValidationErrors('facture');
        $this->agirEn($this->direction)->deleteJson("/api/factures/{$acompte}")->assertUnprocessable()->assertJsonValidationErrors('facture');
        $this->action($acompte, 'valider')->assertUnprocessable()->assertJsonValidationErrors('facture');
        $relue = $this->fiche($acompte)->assertOk()->assertJsonPath('notes', 'Acompte porté à 40 %')->json();
        $this->montants(['acompte_pct' => 40, 'total_ttc' => 4640], $relue);

        // La fiche du chantier dit où en est la facturation.
        $resume = $this->agirEn($this->direction)->getJson("/api/chantiers/{$chantier}")->assertOk()
            ->assertJsonPath('factures.emises', 1)->assertJsonPath('factures.brouillons', 0)
            ->assertJsonPath('factures.acompte.facture.numero', $this->numero('FA', 1))
            ->assertJsonPath('factures.situations_a_facturer', [])
            ->json('factures');
        $this->montants(['facture_ht' => 4000, 'facture_ttc' => 4640], $resume);

        // Refus : un devis sans acompte, un chantier sans devis accepté, un chantier annulé, un type inconnu.
        [$sansAcompte] = $this->marcheSimple(null);
        $this->preparer($sansAcompte, ['type' => 'acompte'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->preparer($sansAcompte, ['type' => 'proforma'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->preparer($sansAcompte, ['type' => 'situation'])->assertUnprocessable()->assertJsonValidationErrors('situation_id');
        [$client, $adresse] = $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Durand', 'prenom' => 'Paul']);

            return [(int) $client->id, (int) $client->adresses()->create(['type' => 'chantier', 'ligne1' => '3 rue du Lac', 'code_postal' => '69003', 'ville' => 'Lyon'])->id];
        });
        $sansDevis = (int) $this->agirEn($this->direction)->postJson('/api/chantiers', ['titre' => 'Dépannage', 'client_id' => $client, 'adresse_chantier_id' => $adresse])->assertCreated()->json('id');
        $this->preparer($sansDevis, ['type' => 'acompte'])->assertUnprocessable()->assertJsonValidationErrors('chantier');
        [$annule] = $this->marcheSimple();
        $this->chez(fn () => DB::table('chantiers')->where('id', $annule)->update(['statut' => 'annule']));
        $this->preparer($annule, ['type' => 'acompte'])->assertUnprocessable()->assertJsonValidationErrors('chantier');

        $this->assertSame(1, $this->journal('facture_creee'));
        $this->assertSame(1, $this->journal('facture_modifiee'));
        $this->assertSame(1, $this->journal('facture_validee'));
    }

    public function test_les_factures_de_situation_deduisent_l_acompte_au_prorata(): void
    {
        [$chantier, $devis, $carrelage] = $this->marcheSimple(30);
        $totaux = $this->chez(fn () => DB::table('devis')->where('id', $devis)->first(['total_ht', 'total_ttc']));
        // Les factures de travaux sont payables à 30 jours.
        $this->chez(fn () => ProfilEntreprise::conditions()->forceFill(['delai_jours' => 30, 'type_delai' => 'net'])->save());

        // Tant que l'acompte est en brouillon, une situation ne se facture pas.
        $premiere = $this->situationValidee($chantier, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]]);
        $acompte = (int) $this->preparer($chantier, ['type' => 'acompte'])->assertCreated()->json('id');
        $this->preparer($chantier, ['type' => 'situation', 'situation_id' => $premiere])->assertUnprocessable()->assertJsonValidationErrors('situation_id');
        $this->action($acompte, 'valider')->assertOk()->assertJsonPath('numero', $this->numero('FA', 1));

        // Situation n° 1 : la moitié du carrelage. 2 000 € HT à 10 %, moins la moitié de l'acompte de ce taux (600 € HT).
        $brouillon = $this->preparer($chantier, ['type' => 'situation', 'situation_id' => $premiere])->assertCreated()
            ->assertJsonPath('type', 'situation')->assertJsonPath('type_libelle', 'Facture de situation')->assertJsonPath('statut', 'brouillon')
            ->assertJsonPath('situation.id', $premiere)->assertJsonPath('situation.numero', 1)->assertJsonPath('numero', null)
            ->json();
        $this->montants([
            'acompte_pct' => 30, 'travaux_ht' => 2000, 'travaux_tva' => 200, 'travaux_ttc' => 2200,
            'acompte_deduit_ht' => 600, 'acompte_deduit_tva' => 60, 'acompte_deduit_ttc' => 660,
            'total_ht' => 1400, 'total_tva' => 140, 'total_ttc' => 1540,
        ], $brouillon);
        $this->montants(['taux' => 20, 'travaux_ht' => 0, 'acompte_deduit_ht' => 0, 'base_ht' => 0, 'tva' => 0], $brouillon['tva'][0]);
        $this->montants(['taux' => 10, 'travaux_ht' => 2000, 'travaux_tva' => 200, 'acompte_deduit_ht' => 600, 'acompte_deduit_tva' => 60, 'base_ht' => 1400, 'tva' => 140], $brouillon['tva'][1]);
        // Une situation ne se facture qu'une fois ; la situation dit quelle facture la porte.
        $this->preparer($chantier, ['type' => 'situation', 'situation_id' => $premiere])->assertUnprocessable()->assertJsonValidationErrors('situation_id');
        $this->agirEn($this->conducteur)->getJson("/api/situations/{$premiere}")->assertOk()
            ->assertJsonPath('facture.id', $brouillon['id'])->assertJsonPath('facture.statut', 'brouillon')->assertJsonPath('facture.numero', null);
        $this->action((int) $brouillon['id'], 'valider')->assertOk()
            ->assertJsonPath('numero', $this->numero('FA', 2))->assertJsonPath('date_facture', $this->jour(0))->assertJsonPath('echeance_le', $this->jour(30));

        // Situation n° 2 : tout est fait. Le reste de l'acompte est déduit ; c'est la facture de solde.
        $seconde = $this->situationValidee($chantier, ['tout' => 100]);
        $solde = $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $seconde]);
        $this->assertSame($this->numero('FA', 3), $solde['numero']);
        $this->assertEqualsWithDelta(100, $solde['situation']['avancement_pct'], 0.0001);
        $this->montants([
            'travaux_ht' => 8000, 'travaux_tva' => 1400, 'travaux_ttc' => 9400,
            'acompte_deduit_ht' => 2400, 'acompte_deduit_tva' => 420, 'acompte_deduit_ttc' => 2820,
            'total_ht' => 5600, 'total_tva' => 980, 'total_ttc' => 6580,
        ], $solde);

        // Acompte + situations = le marché, au centime près. Tout l'acompte a été déduit.
        $resume = $this->agirEn($this->administratif)->getJson("/api/chantiers/{$chantier}/factures")->assertOk()
            ->assertJsonPath('chantier.id', $chantier)->assertJsonCount(3, 'data')
            ->assertJsonPath('resume.emises', 3)->assertJsonPath('resume.situations_a_facturer', [])
            ->assertJsonPath('data.0.numero', $this->numero('FA', 3))
            ->json();
        $this->assertEqualsWithDelta((float) $totaux->total_ht, $resume['resume']['facture_ht'], 0.0001);
        $this->assertEqualsWithDelta((float) $totaux->total_ttc, $resume['resume']['facture_ttc'], 0.0001);
        $this->assertEqualsWithDelta(3480, array_sum(array_column($resume['data'], 'acompte_deduit_ttc')), 0.0001);

        // Refus : une situation en préparation, une situation d'un autre chantier, une situation inconnue.
        [$autre, , $carrelageAutre] = $this->marcheSimple(null);
        $ouverte = (int) $this->agirEn($this->conducteur)->postJson("/api/chantiers/{$autre}/situations")->assertCreated()->json('id');
        $this->preparer($autre, ['type' => 'situation', 'situation_id' => $ouverte])->assertUnprocessable()->assertJsonValidationErrors('situation_id');
        $this->preparer($autre, ['type' => 'situation', 'situation_id' => $seconde])->assertUnprocessable()->assertJsonValidationErrors('situation_id');
        $this->preparer($autre, ['type' => 'situation', 'situation_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('situation_id');

        // Sans facture d'acompte, rien n'est déduit ; et l'acompte ne se facture plus après une situation.
        $this->agirEn($this->conducteur)->putJson("/api/situations/{$ouverte}", ['lignes' => [['ligne_devis_id' => $carrelageAutre, 'pourcentage' => 25]]])->assertOk();
        $this->agirEn($this->conducteur)->postJson("/api/situations/{$ouverte}/valider")->assertOk();
        $sansAcompte = $this->preparer($autre, ['type' => 'situation', 'situation_id' => $ouverte])->assertCreated()->assertJsonPath('acompte_pct', null)->json();
        $this->montants(['travaux_ht' => 1000, 'acompte_deduit_ttc' => 0, 'total_ht' => 1000, 'total_ttc' => 1100], $sansAcompte);
        $this->chez(fn () => DB::table('devis')->where('id', DB::table('chantiers')->where('id', $autre)->value('devis_id'))->update(['acompte_pct' => 20]));
        $this->preparer($autre, ['type' => 'acompte'])->assertUnprocessable()->assertJsonValidationErrors('type');
    }

    public function test_les_montants_difficiles_tombent_juste_au_centime(): void
    {
        // Trois taux de TVA, des prix qui ne tombent pas rond, une remise de ligne, une remise globale, un acompte de 33,33 %.
        $devis = $this->devis();
        $a = $this->ligne($devis, 'Fourniture', 3, 33.33, 20);
        $b = $this->ligne($devis, 'Pose', 7, 19.99, 10, 3);
        $c = $this->ligne($devis, 'Isolation', 1, 100.10, 5.5);
        $this->chez(fn () => DeductionDevis::create(['devis_id' => $devis, 'lot_id' => null, 'libelle' => 'Geste commercial', 'type' => 'pourcentage', 'valeur' => 7, 'ordre' => 1]));
        $totaux = $this->accepter($devis, 33.33);
        $chantier = $this->chantier($devis);

        $factures = [$this->emettre($chantier, ['type' => 'acompte'])];
        foreach ([
            ['lignes' => [['ligne_devis_id' => $a, 'pourcentage' => 33.33], ['ligne_devis_id' => $b, 'pourcentage' => 12.5]]],
            ['lignes' => [['ligne_devis_id' => $a, 'pourcentage' => 66.67], ['ligne_devis_id' => $c, 'pourcentage' => 41.17]]],
            ['tout' => 100],
        ] as $saisie) {
            $factures[] = $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $this->situationValidee($chantier, $saisie)]);
        }

        // Le total des quatre factures est le total du devis, hors taxes et toutes taxes comprises.
        $this->assertCount(4, $factures);
        $this->assertEqualsWithDelta((float) $totaux->total_ht, array_sum(array_column($factures, 'total_ht')), 0.0001);
        $this->assertEqualsWithDelta((float) $totaux->total_tva, array_sum(array_column($factures, 'total_tva')), 0.0001);
        $this->assertEqualsWithDelta((float) $totaux->total_ttc, array_sum(array_column($factures, 'total_ttc')), 0.0001);
        // Tout l'acompte facturé a été déduit des situations, ni plus ni moins.
        $this->assertEqualsWithDelta($factures[0]['total_ht'], array_sum(array_column($factures, 'acompte_deduit_ht')), 0.0001);
        $this->assertEqualsWithDelta($factures[0]['total_ttc'], array_sum(array_column($factures, 'acompte_deduit_ttc')), 0.0001);
        // Chaque facture se tient : total = travaux - acompte déduit, et HT + TVA = TTC.
        foreach (array_slice($factures, 1) as $facture) {
            $this->assertEqualsWithDelta($facture['travaux_ht'] - $facture['acompte_deduit_ht'], $facture['total_ht'], 0.0001);
            $this->assertEqualsWithDelta($facture['total_ht'] + $facture['total_tva'], $facture['total_ttc'], 0.0001);
            $this->assertEqualsWithDelta($facture['total_ht'], array_sum(array_column($facture['tva'], 'base_ht')), 0.0001);
        }
    }

    public function test_un_avoir_annule_une_facture_emise(): void
    {
        [$chantier, , $carrelage] = $this->marcheSimple(30);
        $acompte = $this->emettre($chantier, ['type' => 'acompte']);
        $situation = $this->situationValidee($chantier, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]]);
        $facture = $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $situation]);
        $id = (int) $facture['id'];

        // Règle 13 : une situation facturée ne s'annule pas.
        $this->agirEn($this->conducteur)->postJson("/api/situations/{$situation}/annuler", ['motif' => 'Erreur de métré'])->assertUnprocessable()->assertJsonValidationErrors('situation');
        // L'acompte ne s'annule pas sous une facture de situation qui en a déduit une part.
        $this->action((int) $acompte['id'], 'avoir', ['motif' => 'Erreur'])->assertUnprocessable()->assertJsonValidationErrors('facture');
        // Un motif est obligatoire.
        $this->action($id, 'avoir')->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->action($id, 'avoir', ['motif' => '   '])->assertUnprocessable()->assertJsonValidationErrors('motif');

        // L'avoir reprend la facture, montants opposés, avec son propre numéro. Il est émis tout de suite.
        $avoir = $this->action($id, 'avoir', ['motif' => ' Erreur de métré '])->assertCreated()
            ->assertJsonPath('type', 'avoir')->assertJsonPath('type_libelle', 'Avoir')->assertJsonPath('statut', 'emise')
            ->assertJsonPath('numero', $this->numero('AV', 1))->assertJsonPath('date_facture', $this->jour(0))->assertJsonPath('echeance_le', null)
            ->assertJsonPath('motif', 'Erreur de métré')->assertJsonPath('situation', null)
            ->assertJsonPath('facture_origine.id', $id)->assertJsonPath('facture_origine.numero', $facture['numero'])->assertJsonPath('facture_origine.statut', 'annulee')
            ->assertJsonPath('client_fige.nom', 'MARTIN Claire')->assertJsonPath('en_retard', false)
            ->assertJsonPath('actions_possibles', [])
            ->json();
        $this->montants(['travaux_ht' => -2000, 'acompte_deduit_ht' => -600, 'total_ht' => -1400, 'total_tva' => -140, 'total_ttc' => -1540], $avoir);
        $this->montants(['taux' => 10, 'base_ht' => -1400, 'tva' => -140], $avoir['tva'][1]);

        // La facture est annulée : elle garde son numéro, et montre son avoir.
        $this->fiche($id)->assertOk()->assertJsonPath('statut', 'annulee')->assertJsonPath('statut_libelle', 'Annulée')
            ->assertJsonPath('numero', $facture['numero'])->assertJsonPath('avoir.numero', $this->numero('AV', 1))
            ->assertJsonPath('annulee_par', $this->administratif->name)->assertJsonPath('actions_possibles', []);
        // Ni la facture annulée ni l'avoir ne s'annulent une seconde fois.
        $this->action($id, 'avoir', ['motif' => 'Encore'])->assertUnprocessable()->assertJsonValidationErrors('facture');
        $this->action((int) $avoir['id'], 'avoir', ['motif' => 'Encore'])->assertUnprocessable()->assertJsonValidationErrors('facture');

        // Le chantier ne compte plus la facture annulée ; la situation redevient facturable.
        $this->agirEn($this->administratif)->getJson("/api/chantiers/{$chantier}/factures")->assertOk()
            ->assertJsonPath('resume.emises', 1)->assertJsonPath('resume.situations_a_facturer.0.id', $situation)->assertJsonCount(3, 'data');
        $this->agirEn($this->conducteur)->getJson("/api/situations/{$situation}")->assertOk()->assertJsonPath('facture', null);

        // Un brouillon supprimé ne prend pas de numéro : la suite reste continue.
        $brouillon = (int) $this->preparer($chantier, ['type' => 'situation', 'situation_id' => $situation])->assertCreated()->json('id');
        $this->agirEn($this->direction)->deleteJson("/api/factures/{$brouillon}")->assertNoContent();
        $this->fiche($brouillon)->assertNotFound();
        $refaite = $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $situation]);
        $this->assertSame($this->numero('FA', 3), $refaite['numero']);
        $this->montants(['total_ht' => 1400, 'total_ttc' => 1540], $refaite);

        // Une fois les factures de situation annulées, l'acompte s'annule ; la situation aussi.
        $this->action((int) $refaite['id'], 'avoir', ['motif' => 'Chantier arrêté'])->assertCreated()->assertJsonPath('numero', $this->numero('AV', 2));
        $this->action((int) $acompte['id'], 'avoir', ['motif' => 'Chantier arrêté'])->assertCreated()->assertJsonPath('numero', $this->numero('AV', 3));
        $this->agirEn($this->conducteur)->postJson("/api/situations/{$situation}/annuler", ['motif' => 'Chantier arrêté'])->assertOk()->assertJsonPath('statut', 'annulee');
        $resume = $this->agirEn($this->direction)->getJson("/api/chantiers/{$chantier}")->assertOk()->assertJsonPath('factures.emises', 0)->json('factures');
        $this->montants(['facture_ht' => 0, 'facture_ttc' => 0], $resume);

        $this->assertSame(3, $this->journal('avoir_emis'));
        $this->assertSame(3, $this->journal('facture_annulee'));
        $this->assertSame(1, $this->journal('facture_supprimee'));
    }

    public function test_les_dates_suivent_les_numeros_et_l_echeance_se_calcule(): void
    {
        [$chantier, , $carrelage] = $this->marcheSimple(30);
        // 30 jours fin de mois : trente jours, puis la fin du mois atteint.
        $this->chez(fn () => ProfilEntreprise::conditions()->forceFill(['delai_jours' => 30, 'type_delai' => 'fin_de_mois'])->save());
        $acompte = (int) $this->preparer($chantier, ['type' => 'acompte'])->assertCreated()->json('id');

        // Refus : une date dans le futur, une échéance avant la date, une date mal écrite.
        $this->action($acompte, 'valider', ['date_facture' => $this->jour(1)])->assertUnprocessable()->assertJsonValidationErrors('date_facture');
        $this->action($acompte, 'valider', ['date_facture' => $this->jour(-3), 'echeance_le' => $this->jour(-4)])->assertUnprocessable()->assertJsonValidationErrors('echeance_le');
        $this->action($acompte, 'valider', ['date_facture' => '21/12/2026'])->assertUnprocessable()->assertJsonValidationErrors('date_facture');
        // Une date passée et une échéance choisie sont acceptées. Le numéro porte l'année de la date.
        $jour = Carbon::now('Europe/Paris')->subDays(3);
        $this->action($acompte, 'valider', ['date_facture' => $jour->toDateString(), 'echeance_le' => $this->jour(10)])->assertOk()
            ->assertJsonPath('numero', sprintf('FA%s-0001', $jour->format('Y')))
            ->assertJsonPath('date_facture', $jour->toDateString())->assertJsonPath('echeance_le', $this->jour(10))->assertJsonPath('en_retard', false);

        // La facture suivante ne peut pas être datée avant la précédente.
        $situation = $this->situationValidee($chantier, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]]);
        $suivante = (int) $this->preparer($chantier, ['type' => 'situation', 'situation_id' => $situation])->assertCreated()->json('id');
        $this->action($suivante, 'valider', ['date_facture' => $this->jour(-4)])->assertUnprocessable()->assertJsonValidationErrors('date_facture');
        $attendue = Carbon::now('Europe/Paris')->addDays(30)->endOfMonth()->toDateString();
        $this->action($suivante, 'valider')->assertOk()->assertJsonPath('date_facture', $this->jour(0))->assertJsonPath('echeance_le', $attendue);

        // « En retard » se calcule : une facture émise dont l'échéance est passée.
        $this->chez(fn () => DB::table('factures')->where('id', $suivante)->update(['echeance_le' => $this->jour(-1)]));
        $this->fiche($suivante)->assertOk()->assertJsonPath('statut', 'emise')->assertJsonPath('en_retard', true);
        $this->agirEn($this->administratif)->getJson('/api/factures?en_retard=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $suivante);
        $this->agirEn($this->administratif)->getJson('/api/factures')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $suivante);
        $this->agirEn($this->administratif)->getJson('/api/factures?type=acompte&statut=emise')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $acompte);
        $this->agirEn($this->administratif)->getJson("/api/factures?chantier_id={$chantier}&statut=brouillon")->assertOk()->assertJsonCount(0, 'data');
        $this->agirEn($this->administratif)->getJson('/api/factures?statut=perdue')->assertUnprocessable()->assertJsonValidationErrors('statut');
    }

    public function test_les_droits_et_le_cloisonnement(): void
    {
        [$chantier, , $carrelage] = $this->marcheSimple(30);
        $emise = (int) $this->emettre($chantier, ['type' => 'acompte'])['id'];
        $situation = $this->situationValidee($chantier, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]]);

        // Le Conducteur de travaux lit, sans écrire. Le Commercial n'a aucun accès.
        $this->preparer($chantier, ['type' => 'situation', 'situation_id' => $situation], $this->conducteur)->assertForbidden();
        $brouillon = (int) $this->preparer($chantier, ['type' => 'situation', 'situation_id' => $situation], $this->direction)->assertCreated()->json('id');
        $this->fiche($emise, $this->conducteur)->assertOk()->assertJsonPath('actions_possibles', []);
        $this->fiche($brouillon, $this->conducteur)->assertOk()->assertJsonPath('actions_possibles', []);
        $this->agirEn($this->conducteur)->getJson('/api/factures')->assertOk()->assertJsonCount(2, 'data');
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}/factures")->assertOk();
        $this->agirEn($this->conducteur)->putJson("/api/factures/{$brouillon}", ['notes' => 'Essai'])->assertForbidden();
        $this->agirEn($this->conducteur)->deleteJson("/api/factures/{$brouillon}")->assertForbidden();
        $this->action($brouillon, 'valider', [], $this->conducteur)->assertForbidden();
        $this->action($emise, 'avoir', ['motif' => 'Essai'], $this->conducteur)->assertForbidden();
        $this->fiche($emise, $this->commercial)->assertForbidden();
        $this->agirEn($this->commercial)->getJson('/api/factures')->assertForbidden();
        $this->agirEn($this->commercial)->getJson("/api/chantiers/{$chantier}/factures")->assertForbidden();
        $this->preparer($chantier, ['type' => 'acompte'], $this->commercial)->assertForbidden();
        // La fiche du chantier montre la facturation à ceux qui voient les factures.
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()->assertJsonPath('factures.emises', 1)->assertJsonPath('factures.brouillons', 1);

        // Un chantier qui a une facture ne se supprime pas, même encore « Créé ».
        $this->chez(fn () => DB::table('chantiers')->where('id', $chantier)->update(['statut' => 'cree']));
        $this->agirEn($this->direction)->deleteJson("/api/chantiers/{$chantier}")->assertUnprocessable()->assertJsonValidationErrors('chantier');
        $this->chez(fn () => DB::table('chantiers')->where('id', $chantier)->update(['statut' => 'en_cours']));

        // Une autre entreprise ne voit rien, et n'a pas la même suite de numéros.
        $ailleurs = $this->creerEntreprise();
        $directionAilleurs = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->fiche($emise, $directionAilleurs)->assertNotFound();
        $this->agirEn($directionAilleurs)->getJson("/api/chantiers/{$chantier}/factures")->assertNotFound();
        $this->preparer($chantier, ['type' => 'acompte'], $directionAilleurs)->assertNotFound();
        $this->action($brouillon, 'valider', [], $directionAilleurs)->assertNotFound();
        $this->action($emise, 'avoir', ['motif' => 'Essai'], $directionAilleurs)->assertNotFound();
        $this->agirEn($directionAilleurs)->deleteJson("/api/factures/{$brouillon}")->assertNotFound();
        $this->agirEn($directionAilleurs)->getJson('/api/factures')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(0, $this->chez(fn () => Facture::query()->count(), $ailleurs));
        $this->assertSame(2, $this->chez(fn () => Facture::query()->count()));

        // L'ancienne table de la Phase 1 a disparu.
        $this->assertFalse(Schema::hasTable('invoices'));
        $this->assertTrue(Schema::hasColumn('factures', 'situation_id'));

        // La base refuse elle-même : un statut inconnu, une facture émise sans numéro, un numéro en double,
        // une situation facturée deux fois, un deuxième acompte, une facture de situation sans situation, et l'effacement d'une situation facturée.
        $numero = (string) $this->chez(fn () => DB::table('factures')->where('id', $emise)->value('numero'));
        $copie = fn (array $valeurs): array => array_merge(
            (array) DB::table('factures')->where('id', $brouillon)->first(['tenant_id', 'chantier_id', 'devis_id', 'client_id', 'situation_id', 'type', 'statut']),
            $valeurs
        );
        $refus = [
            'factures_statut_check' => fn () => DB::table('factures')->where('id', $emise)->update(['statut' => 'peut_etre']),
            'factures_numero_check' => fn () => DB::table('factures')->where('id', $emise)->update(['numero' => null]),
            'factures_numero_unique' => fn () => DB::table('factures')->where('id', $brouillon)->update(['statut' => 'emise', 'numero' => $numero, 'date_facture' => $this->jour(0)]),
            'factures_situation_unique' => fn () => DB::table('factures')->insert($copie([])),
            'factures_acompte_unique' => fn () => DB::table('factures')->insert($copie(['type' => 'acompte', 'situation_id' => null])),
            'factures_liens_check' => fn () => DB::table('factures')->where('id', $brouillon)->update(['situation_id' => null]),
            'factures_situation_id_fkey' => fn () => DB::table('situations_travaux')->where('id', $situation)->delete(),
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
        $this->getJson('/api/factures')->assertUnauthorized();
        $this->getJson("/api/chantiers/{$chantier}/factures")->assertUnauthorized();
        $this->postJson("/api/chantiers/{$chantier}/factures", ['type' => 'acompte'])->assertUnauthorized();
        $this->getJson("/api/factures/{$emise}")->assertUnauthorized();
        $this->putJson("/api/factures/{$brouillon}", ['notes' => 'Essai'])->assertUnauthorized();
        $this->deleteJson("/api/factures/{$brouillon}")->assertUnauthorized();
        $this->postJson("/api/factures/{$brouillon}/valider")->assertUnauthorized();
        $this->postJson("/api/factures/{$emise}/avoir", ['motif' => 'Essai'])->assertUnauthorized();
    }
}
