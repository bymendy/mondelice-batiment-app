<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Client;
use App\Models\Devis;
use App\Models\LigneDevis;
use App\Models\Paiement;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Pdf\DocumentDevis;
use App\Notifications\RappelReglement;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.14, lot C : la retenue de garantie (règles du 23 décembre 2026).
 * Réglages de l'entreprise et du devis, mention sur le devis, calcul sur les
 * factures de situation, caution, reste exigible.
 */
class RetenueGarantieTest extends TestCase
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
        Notification::fake();
        Storage::fake();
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
    private function devis(array $client = ['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']): int
    {
        [$client, $adresse] = $this->chez(function () use ($client): array {
            $client = Client::create($client);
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
    private function accepter(int $devis, ?float $acompte, float $retenue = 5): object
    {
        return $this->chez(function () use ($devis, $acompte, $retenue): object {
            $trouve = Devis::query()->findOrFail($devis);
            $trouve->recalculerTotaux();
            $trouve->forceFill(['statut' => 'accepte', 'acompte_pct' => $acompte, 'retenue_garantie_pct' => $retenue])->save();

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
    private function marcheSimple(?float $acompte = 30, float $retenue = 5): array
    {
        $devis = $this->devis();
        $carrelage = $this->ligne($devis, 'Pose de carrelage', 10, 400, 10);
        $peinture = $this->ligne($devis, 'Peinture des murs', 1, 6000, 20);
        $this->accepter($devis, $acompte, $retenue);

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

    private function payer(int $facture, array $corps, ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->administratif)->postJson("/api/factures/{$facture}/paiements", $corps);
    }

    private function annulerPaiement(int $paiement, array $corps = [], ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->administratif)->postJson("/api/paiements/{$paiement}/annuler", $corps);
    }

    /** La commande de nuit, pour le jour donné. */
    private function nuit(string $date): void
    {
        tenancy()->end();
        $this->artisan('factures:rappels', ['--date' => $date])->assertSuccessful();
    }

    /** Le nombre de rappels reçus par chacun : [Administratif, Direction]. */
    private function rappelsRecus(int $administratif, int $direction): void
    {
        foreach ([[$this->administratif, $administratif], [$this->direction, $direction]] as [$destinataire, $nombre]) {
            if ($nombre === 0) {
                Notification::assertNotSentTo($destinataire, RappelReglement::class);
            } else {
                Notification::assertSentToTimes($destinataire, RappelReglement::class, $nombre);
            }
        }
        Notification::assertNotSentTo($this->conducteur, RappelReglement::class);
        Notification::assertNotSentTo($this->commercial, RappelReglement::class);
    }

    /** Les réglages d'un devis : sa retenue de garantie et son type de marché. */
    private function reglagesDevis(int $devis, array $corps = []): TestResponse
    {
        return $this->agirEn($this->commercial)->putJson("/api/devis/{$devis}/textes", $corps);
    }

    private function conditions(array $corps, ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->administratif)->putJson('/api/entreprise/conditions-reglement', $corps);
    }

    private function formeRetenue(int $chantier, array $corps, ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->administratif)->putJson("/api/chantiers/{$chantier}/retenue-garantie", $corps);
    }

    /** Les mentions imprimées sur le devis, en un seul texte. */
    private function mentions(int $devis): string
    {
        return $this->chez(function () use ($devis): string {
            $modele = Devis::query()->with(['client.adresses', 'adresseChantier', 'parent', 'lots', 'lignes', 'deductions'])->findOrFail($devis);

            return (string) json_encode(DocumentDevis::courant()->donnees($modele)['mentions'], JSON_UNESCAPED_UNICODE);
        });
    }

    public function test_la_retenue_se_regle_pour_l_entreprise_puis_pour_chaque_devis(): void
    {
        // Un devis créé avant tout réglage : pas de retenue, marché privé.
        $ancien = $this->devis();
        $this->ligne($ancien, 'Pose de carrelage', 10, 400, 10);
        $this->assertEquals(0, $this->reglagesDevis($ancien)->assertOk()->assertJsonPath('type_marche', 'prive')->json('retenue_garantie_pct'));

        // L'entreprise règle son taux habituel (5 % au plus) et sa base de calcul.
        $this->conditions(['retenue_garantie_pct' => 5], $this->commercial)->assertForbidden();
        $this->conditions(['retenue_garantie_pct' => 6])->assertUnprocessable()->assertJsonValidationErrors('retenue_garantie_pct');
        $this->conditions(['retenue_garantie_base' => 'net'])->assertUnprocessable()->assertJsonValidationErrors('retenue_garantie_base');
        $profil = $this->conditions(['retenue_garantie_pct' => 5, 'retenue_garantie_base' => 'ht'])->assertOk()
            ->assertJsonPath('conditions_reglement.retenue_garantie_base', 'ht')->json();
        $this->assertEquals(5, $profil['conditions_reglement']['retenue_garantie_pct']);
        $entree = $this->chez(fn () => Activity::query()->where('event', 'conditions_reglement')->latest('id')->firstOrFail());
        $this->assertEqualsCanonicalizing(['retenue_garantie_pct', 'retenue_garantie_base'], $entree->properties['champs']);

        // Le devis déjà créé ne bouge pas ; un nouveau devis reprend le taux de l'entreprise.
        $this->assertEquals(0, $this->reglagesDevis($ancien)->assertOk()->json('retenue_garantie_pct'));
        $nouveau = $this->devis();
        $this->ligne($nouveau, 'Pose de carrelage', 10, 400, 10);
        $this->assertEquals(5, $this->reglagesDevis($nouveau)->assertOk()->assertJsonPath('type_marche', 'prive')->json('retenue_garantie_pct'));

        // Tant que le devis est en préparation, le commercial change le taux et le type de marché.
        $this->reglagesDevis($nouveau, ['retenue_garantie_pct' => 5.5])->assertUnprocessable()->assertJsonValidationErrors('retenue_garantie_pct');
        $this->reglagesDevis($nouveau, ['type_marche' => 'mixte'])->assertUnprocessable()->assertJsonValidationErrors('type_marche');
        $this->assertEquals(3, $this->reglagesDevis($nouveau, ['retenue_garantie_pct' => 3, 'type_marche' => 'public'])->assertOk()
            ->assertJsonPath('type_marche', 'public')->json('retenue_garantie_pct'));
        $this->assertSame(1, $this->chez(fn () => Activity::query()->where('event', 'textes_devis')->count()));

        // Le devis imprime la retenue : elle doit être prévue au contrat. Sans retenue, rien n'est imprimé.
        $page = $this->mentions($nouveau);
        $this->assertStringContainsString('Retenue de garantie de 3', $page);
        $this->assertStringContainsString('du montant hors taxes des travaux', $page);
        $this->assertStringContainsString('loi n° 71-584 du 16 juillet 1971', $page);
        $this->assertStringNotContainsString('Retenue de garantie', $this->mentions($ancien));

        // Changer le réglage de l'entreprise ne touche jamais un devis déjà créé.
        $this->conditions(['retenue_garantie_pct' => 2, 'retenue_garantie_base' => 'ttc'])->assertOk();
        $this->assertEquals(3, $this->reglagesDevis($nouveau)->assertOk()->json('retenue_garantie_pct'));
        $this->assertEquals(2, $this->reglagesDevis($this->devis())->assertOk()->json('retenue_garantie_pct'));
        $this->conditions(['retenue_garantie_pct' => 0])->assertOk();
        $this->assertEquals(0, $this->reglagesDevis($this->devis())->assertOk()->json('retenue_garantie_pct'));

        // Un avenant suit le devis d'origine : il reprend son taux et son type de marché, et ne les change pas.
        $this->chez(fn () => Devis::query()->findOrFail($nouveau)->forceFill(['statut' => 'accepte'])->save());
        $avenant = (int) $this->agirEn($this->direction)->postJson("/api/devis/{$nouveau}/avenants", ['titre' => 'Travaux en plus'])->assertSuccessful()->json('id');
        $this->assertEquals(3, $this->reglagesDevis($avenant)->assertOk()->assertJsonPath('type_marche', 'public')->json('retenue_garantie_pct'));
        $this->reglagesDevis($avenant, ['retenue_garantie_pct' => 1])->assertUnprocessable()->assertJsonValidationErrors('retenue_garantie_pct');
        $this->reglagesDevis($avenant, ['type_marche' => 'prive'])->assertUnprocessable()->assertJsonValidationErrors('type_marche');
    }

    public function test_la_retenue_se_calcule_sur_les_travaux_de_chaque_situation(): void
    {
        // Marché de 11 600 € TTC, acompte de 30 %, retenue de 5 % sur le TTC.
        [$chantier, , $carrelage] = $this->marcheSimple(30, 5);

        // La facture d'acompte ne porte pas de retenue : aucun travail n'est encore fait.
        $acompte = $this->emettre($chantier, ['type' => 'acompte']);
        $this->assertNull($acompte['retenue']);
        $this->montants(['total_ttc' => 3480, 'net_a_payer' => 3480, 'reste_exigible' => 3480], $acompte);

        // Situation n° 1 : 2 200 € TTC de travaux. Retenue : 5 % = 110 €. Le total ne change pas ; le net à payer baisse.
        $premiere = $this->situationValidee($chantier, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]]);
        $brouillon = $this->preparer($chantier, ['type' => 'situation', 'situation_id' => $premiere])->assertCreated()
            ->assertJsonPath('retenue.base', 'ttc')->assertJsonPath('etat_reglement', null)->json();
        $this->montants(['pourcentage' => 5, 'montant' => 110], $brouillon['retenue']);
        $facture = $this->action((int) $brouillon['id'], 'valider')->assertOk()
            ->assertJsonPath('retenue.base', 'ttc')->assertJsonPath('etat_reglement', 'non_regle')->json();
        $this->montants(['pourcentage' => 5, 'montant' => 110], $facture['retenue']);
        $this->montants(['travaux_ttc' => 2200, 'acompte_deduit_ttc' => 660, 'total_ttc' => 1540, 'net_a_payer' => 1430, 'reste_du' => 1540, 'reste_exigible' => 1430], $facture);

        // Situation n° 2 : tout est fait. Retenue : 5 % de 11 600 € moins les 110 € déjà retenus = 470 €.
        $seconde = $this->situationValidee($chantier, ['tout' => 100]);
        $solde = $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $seconde]);
        $this->montants(['pourcentage' => 5, 'montant' => 470], $solde['retenue']);
        $this->montants(['travaux_ttc' => 9400, 'total_ttc' => 6580, 'net_a_payer' => 6110, 'reste_exigible' => 6110], $solde);

        // Le total retenu est 5 % du marché, au centime. Le total facturé reste celui du marché.
        $resume = $this->agirEn($this->administratif)->getJson("/api/chantiers/{$chantier}/factures")->assertOk()
            ->assertJsonPath('resume.retenue.type_marche', 'prive')->assertJsonPath('resume.retenue.forme', 'retenue')->assertJsonPath('resume.retenue.caution_reference', null)
            ->json('resume');
        $this->montants(['pourcentage' => 5, 'retenu' => 580, 'reste_retenu' => 580], $resume['retenue']);
        $this->montants(['facture_ttc' => 11600, 'encaisse_ttc' => 0, 'reste_a_encaisser_ttc' => 11600], $resume);

        // Un avoir reprend la retenue, montant opposé.
        $avoir = $this->action((int) $solde['id'], 'avoir', ['motif' => 'Erreur de métré'])->assertCreated()->assertJsonPath('retenue.base', 'ttc')->json();
        $this->montants(['pourcentage' => 5, 'montant' => -470], $avoir['retenue']);
        $this->montants(['total_ttc' => -6580, 'net_a_payer' => -6110], $avoir);
        $resume = $this->agirEn($this->administratif)->getJson("/api/chantiers/{$chantier}/factures")->assertOk()->json('resume');
        $this->montants(['retenu' => 110, 'reste_retenu' => 110], $resume['retenue']);

        // Un devis sans retenue : rien n'est retenu.
        [$sans, , $carrelageSans] = $this->marcheSimple(null, 0);
        $libre = $this->emettre($sans, ['type' => 'situation', 'situation_id' => $this->situationValidee($sans, ['lignes' => [['ligne_devis_id' => $carrelageSans, 'pourcentage' => 50]]])]);
        $this->assertNull($libre['retenue']);
        $this->montants(['total_ttc' => 2200, 'net_a_payer' => 2200, 'reste_exigible' => 2200], $libre);

        // La base hors taxes : 5 % de 2 000 € HT = 100 €.
        $this->conditions(['retenue_garantie_base' => 'ht'])->assertOk();
        [$horsTaxes, , $carrelageHt] = $this->marcheSimple(null, 5);
        $ht = $this->emettre($horsTaxes, ['type' => 'situation', 'situation_id' => $this->situationValidee($horsTaxes, ['lignes' => [['ligne_devis_id' => $carrelageHt, 'pourcentage' => 50]]])]);
        $this->assertSame('ht', $ht['retenue']['base']);
        $this->montants(['pourcentage' => 5, 'montant' => 100], $ht['retenue']);
        $this->montants(['total_ttc' => 2200, 'net_a_payer' => 2100], $ht);
        $this->conditions(['retenue_garantie_base' => 'ttc'])->assertOk();

        // Des montants difficiles : trois taux de TVA, une remise, trois situations. Le total retenu est exact au centime.
        $devis = $this->devis();
        $a = $this->ligne($devis, 'Fourniture', 3, 33.33, 20);
        $b = $this->ligne($devis, 'Pose', 7, 19.99, 10, 3);
        $c = $this->ligne($devis, 'Isolation', 1, 100.10, 5.5);
        $this->accepter($devis, null, 4.5);
        $difficile = $this->chantier($devis);
        $retenues = [];
        $travaux = 0; // Les travaux facturés, TTC, en centimes.
        foreach ([
            ['lignes' => [['ligne_devis_id' => $a, 'pourcentage' => 33.33], ['ligne_devis_id' => $b, 'pourcentage' => 12.5]]],
            ['lignes' => [['ligne_devis_id' => $a, 'pourcentage' => 66.67], ['ligne_devis_id' => $c, 'pourcentage' => 41.17]]],
            ['tout' => 100],
        ] as $saisie) {
            $emise = $this->emettre($difficile, ['type' => 'situation', 'situation_id' => $this->situationValidee($difficile, $saisie)]);
            $retenues[] = $emise['retenue']['montant'];
            $travaux += (int) round($emise['travaux_ttc'] * 100);
            $this->assertEqualsWithDelta($emise['total_ttc'] - $emise['retenue']['montant'], $emise['net_a_payer'], 0.0001);
        }
        // 4,5 % du total TTC des travaux, arrondi au centime (la moitié monte).
        $attendu = intdiv($travaux * 450 + 5000, 10000) / 100;
        $this->assertGreaterThan(0, $attendu);
        $this->assertEqualsWithDelta($attendu, array_sum($retenues), 0.0001);
    }

    public function test_les_rappels_et_le_retard_ne_regardent_que_la_part_exigible(): void
    {
        // Sans acompte : une facture de 2 200 € TTC, dont 110 € retenus. Net à payer : 2 090 €.
        [$chantier, , $carrelage] = $this->marcheSimple(null, 5);
        $facture = (int) $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $this->situationValidee($chantier, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]])])['id'];
        $fiche = $this->fiche($facture)->assertOk()->assertJsonPath('etat_reglement', 'non_regle')->assertJsonPath('rappel.prochain_le', $this->jour(15))->json();
        $this->montants(['total_ttc' => 2200, 'net_a_payer' => 2090, 'reste_du' => 2200, 'reste_exigible' => 2090], $fiche);

        // Le rappel réclame la part exigible, pas la retenue.
        $this->nuit($this->jour(15));
        $this->rappelsRecus(1, 0);
        Notification::assertSentTo($this->administratif, RappelReglement::class, fn (RappelReglement $n): bool => $n->niveau === 1 && abs($n->resteDu - 2090) < 0.001);

        // Un trop-perçu reste refusé ; le client peut payer le net, ou plus, jusqu'au total.
        $this->payer($facture, ['montant' => 2200.01, 'mode' => 'virement'])->assertUnprocessable()->assertJsonValidationErrors('montant');
        $regle = $this->payer($facture, ['montant' => 2090, 'mode' => 'virement'])->assertCreated()
            ->assertJsonPath('statut', 'emise')->assertJsonPath('etat_reglement', 'retenue_en_attente')->assertJsonPath('en_retard', false)
            ->assertJsonPath('rappel.suspendu', 'sans_objet')->assertJsonPath('rappel.prochain_le', null)
            ->assertJsonPath('actions_possibles', ['paiement', 'litige'])
            ->json();
        $this->montants(['montant_regle' => 2090, 'reste_du' => 110, 'reste_exigible' => 0], $regle);

        // Il ne reste que la retenue : ni retard, ni rappel, même longtemps après l'échéance.
        $this->chez(fn () => DB::table('factures')->where('id', $facture)->update(['echeance_le' => $this->jour(-5)]));
        $this->fiche($facture)->assertOk()->assertJsonPath('en_retard', false);
        $this->agirEn($this->administratif)->getJson('/api/factures?en_retard=1')->assertOk()->assertJsonCount(0, 'data');
        $this->nuit($this->jour(60));
        $this->rappelsRecus(1, 0);
        $resume = $this->agirEn($this->administratif)->getJson("/api/chantiers/{$chantier}/factures")->assertOk()->json('resume');
        $this->montants(['retenu' => 110, 'reste_retenu' => 110], $resume['retenue']);
        $this->montants(['encaisse_ttc' => 2090, 'reste_a_encaisser_ttc' => 110], $resume);

        // La retenue payée : la facture est « Payée ». Le paiement annulé : elle revient à « retenue en attente ».
        $this->payer($facture, ['montant' => 110.01, 'mode' => 'cheque'])->assertUnprocessable()->assertJsonValidationErrors('montant');
        $soldee = $this->payer($facture, ['montant' => 110, 'mode' => 'cheque'])->assertCreated()->assertJsonPath('statut', 'payee')->assertJsonPath('etat_reglement', 'regle')->json();
        $resume = $this->agirEn($this->administratif)->getJson("/api/chantiers/{$chantier}/factures")->assertOk()->json('resume');
        $this->montants(['retenu' => 110, 'reste_retenu' => 0], $resume['retenue']);
        $this->annulerPaiement((int) $soldee['paiements'][1]['id'], ['motif' => 'Chèque revenu impayé'])->assertOk()
            ->assertJsonPath('statut', 'emise')->assertJsonPath('etat_reglement', 'retenue_en_attente');

        // Une facture payée en partie, sous le net : elle est « partielle », et en retard si son échéance est passée.
        $seconde = (int) $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $this->situationValidee($chantier, ['tout' => 100])])['id'];
        $partielle = $this->payer($seconde, ['montant' => 1000, 'mode' => 'virement'])->assertCreated()->assertJsonPath('etat_reglement', 'partiel')->json();
        $this->montants(['total_ttc' => 9400, 'net_a_payer' => 8930, 'reste_du' => 8400, 'reste_exigible' => 7930], $partielle);
        $this->montants(['montant' => 470], $partielle['retenue']);
        $this->chez(fn () => DB::table('factures')->where('id', $seconde)->update(['echeance_le' => $this->jour(-1)]));
        $this->fiche($seconde)->assertOk()->assertJsonPath('en_retard', true);
        $this->agirEn($this->administratif)->getJson('/api/factures?en_retard=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $seconde);
    }

    public function test_la_caution_remplace_la_retenue_et_les_droits(): void
    {
        [$chantier, $devis, $carrelage] = $this->marcheSimple(null, 5);

        // La retenue se remplace par une caution bancaire, avec sa référence.
        $this->formeRetenue($chantier, ['forme' => 'caution'])->assertUnprocessable()->assertJsonValidationErrors('caution_reference');
        $this->formeRetenue($chantier, ['forme' => 'depot'])->assertUnprocessable()->assertJsonValidationErrors('forme');
        foreach ([$this->conducteur, $this->commercial] as $sansDroit) {
            $this->formeRetenue($chantier, ['forme' => 'caution', 'caution_reference' => 'CIC'], $sansDroit)->assertForbidden();
        }
        $ailleurs = $this->creerEntreprise();
        $this->formeRetenue($chantier, ['forme' => 'caution', 'caution_reference' => 'CIC'], $this->creerUtilisateur($ailleurs, 'Direction'))->assertNotFound();
        $reponse = $this->formeRetenue($chantier, ['forme' => 'caution', 'caution_reference' => ' CIC, caution n° 2026-118 '])->assertOk()
            ->assertJsonPath('chantier.id', $chantier)->assertJsonPath('retenue.forme', 'caution')->assertJsonPath('retenue.caution_reference', 'CIC, caution n° 2026-118')
            ->json('retenue');
        $this->montants(['pourcentage' => 5, 'retenu' => 0], $reponse);

        // Avec une caution, la facture ne retient rien : le taux reste noté, le net à payer est le total.
        $premiere = $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $this->situationValidee($chantier, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]])]);
        $this->montants(['pourcentage' => 5, 'montant' => 0], $premiere['retenue']);
        $this->montants(['total_ttc' => 2200, 'net_a_payer' => 2200, 'reste_exigible' => 2200], $premiere);

        // Retour à la retenue : la facture suivante retient sa part, pas celle de la facture déjà émise.
        $this->formeRetenue($chantier, ['forme' => 'retenue', 'caution_reference' => 'ignorée'])->assertOk()
            ->assertJsonPath('retenue.forme', 'retenue')->assertJsonPath('retenue.caution_reference', null);
        $seconde = $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $this->situationValidee($chantier, ['tout' => 100])]);
        $this->montants(['pourcentage' => 5, 'montant' => 470], $seconde['retenue']);
        $this->montants(['total_ttc' => 9400, 'net_a_payer' => 8930], $seconde);
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()->assertJsonPath('factures.retenue.forme', 'retenue');
        // Le même choix répété n'écrit rien de plus au journal.
        $this->formeRetenue($chantier, ['forme' => 'retenue'])->assertOk();
        $this->assertSame(2, $this->journal('retenue_forme'));

        // La base refuse elle-même : un taux au-delà de 5 %, sur le devis, la facture et l'entreprise ; une caution sans référence.
        $this->conditions(['retenue_garantie_pct' => 5])->assertOk();
        $facture = (int) $seconde['id'];
        $refus = [
            'devis_retenue_garantie_check' => fn () => DB::table('devis')->where('id', $devis)->update(['retenue_garantie_pct' => 6]),
            'factures_retenue_check' => fn () => DB::table('factures')->where('id', $facture)->update(['retenue_pct' => 6]),
            'chantiers_retenue_forme_check' => fn () => DB::table('chantiers')->where('id', $chantier)->update(['retenue_forme' => 'caution']),
            'conditions_reglement_retenue_check' => fn () => DB::table('conditions_reglement')->update(['retenue_garantie_pct' => 9]),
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
        $this->putJson("/api/chantiers/{$chantier}/retenue-garantie", ['forme' => 'caution', 'caution_reference' => 'CIC'])->assertUnauthorized();
    }
}
