<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Client;
use App\Models\Devis;
use App\Models\LigneDevis;
use App\Models\Paiement;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AlerteRetenue;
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
 * Tâche 3.15, lot A : la libération de la retenue de garantie (règles du 24 décembre 2026).
 * Échéance légale un an après la réception, opposition du client, libération
 * à la main, caution, effet sur les factures et les rappels, alertes internes.
 */
class LiberationRetenueTest extends TestCase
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

    /** L'état de la retenue du chantier, lu sur la liste de ses factures. */
    private function retenue(int $chantier): array
    {
        return $this->agirEn($this->administratif)->getJson("/api/chantiers/{$chantier}/factures")->assertOk()->json('resume.retenue');
    }

    /** Une action sur la retenue du chantier : liberer, liberer/annuler, opposition, opposition/lever. */
    private function agir(int $chantier, string $action, array $corps = [], ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->administratif)->postJson("/api/chantiers/{$chantier}/retenue-garantie/{$action}", $corps);
    }

    private function formeRetenue(int $chantier, array $corps): TestResponse
    {
        return $this->agirEn($this->administratif)->putJson("/api/chantiers/{$chantier}/retenue-garantie", $corps);
    }

    /**
     * Note une réception, avec des réserves non levées, pour que l'échéance
     * légale tombe dans `$jours` jours (négatif : elle est passée). Rend l'échéance.
     */
    private function receptionner(int $chantier, int $jours): string
    {
        $reception = Carbon::now('Europe/Paris')->addDays($jours)->subYearNoOverflow()->toDateString();
        $this->chez(fn () => DB::table('chantiers')->where('id', $chantier)->update([
            'receptionne_le' => $reception, 'reception_avec_reserves' => true, 'reserves' => 'Joint de la baie à reprendre',
        ]));

        return Carbon::parse($reception, 'Europe/Paris')->addYearNoOverflow()->toDateString();
    }

    /** Une facture de situation émise : 2 200 € TTC, dont 110 € retenus. Rend [chantier, devis, facture]. */
    private function factureAvecRetenue(float $retenue = 5): array
    {
        [$chantier, $devis, $carrelage] = $this->marcheSimple(null, $retenue);
        $situation = $this->situationValidee($chantier, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]]);

        return [$chantier, $devis, (int) $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $situation])['id']];
    }

    /** Le nombre d'alertes de retenue reçues par l'Administratif et par la Direction. */
    private function alertesRecues(int $nombre): void
    {
        foreach ([$this->administratif, $this->direction] as $destinataire) {
            if ($nombre === 0) {
                Notification::assertNotSentTo($destinataire, AlerteRetenue::class);
            } else {
                Notification::assertSentToTimes($destinataire, AlerteRetenue::class, $nombre);
            }
        }
        Notification::assertNotSentTo($this->conducteur, AlerteRetenue::class);
        Notification::assertNotSentTo($this->commercial, AlerteRetenue::class);
    }

    public function test_la_retenue_est_liberee_un_an_apres_la_reception(): void
    {
        [$chantier, $devis, $facture] = $this->factureAvecRetenue();
        $this->payer($facture, ['montant' => 2090, 'mode' => 'virement'])->assertCreated()
            ->assertJsonPath('etat_reglement', 'retenue_en_attente')->assertJsonPath('retenue.liberee_le', null);

        // Sans réception : pas d'échéance, rien n'est libéré.
        $this->assertSame(
            ['echeance_le' => null, 'liberee' => false, 'liberee_le' => null, 'liberation_origine' => null, 'liberation_prevue_le' => null, 'opposition' => null, 'actions_possibles' => ['liberer', 'opposition']],
            array_intersect_key($this->retenue($chantier), array_flip(['echeance_le', 'liberee', 'liberee_le', 'liberation_origine', 'liberation_prevue_le', 'opposition', 'actions_possibles']))
        );

        // Réception il y a moins d'un an : la retenue attend son échéance.
        $echeance = $this->receptionner($chantier, 100);
        $etat = $this->retenue($chantier);
        $this->assertSame([$echeance, false, null, $echeance], [$etat['echeance_le'], $etat['liberee'], $etat['liberee_le'], $etat['liberation_prevue_le']]);
        $this->fiche($facture)->assertOk()->assertJsonPath('etat_reglement', 'retenue_en_attente')->assertJsonPath('retenue.liberee_le', null);

        // Un an après la réception : la retenue est libérée toute seule, même avec des réserves non levées.
        $echeance = $this->receptionner($chantier, -10);
        $etat = $this->retenue($chantier);
        $this->assertSame([$echeance, true, $echeance, 'echeance', null, ['opposition']],
            [$etat['echeance_le'], $etat['liberee'], $etat['liberee_le'], $etat['liberation_origine'], $etat['liberation_prevue_le'], $etat['actions_possibles']]);
        $this->montants(['retenu' => 110, 'reste_retenu' => 110], $etat);

        // La facture : la retenue est exigible. Les montants ne changent pas. Son échéance est aujourd'hui : pas de retard.
        $fiche = $this->fiche($facture)->assertOk()
            ->assertJsonPath('statut', 'emise')->assertJsonPath('etat_reglement', 'partiel')->assertJsonPath('retenue.liberee_le', $echeance)
            ->assertJsonPath('en_retard', false)->assertJsonPath('rappel.suspendu', null)->assertJsonPath('rappel.prochain_le', $this->jour(15))
            ->json();
        $this->montants(['total_ttc' => 2200, 'net_a_payer' => 2090, 'reste_du' => 110, 'reste_exigible' => 110], $fiche);
        $this->montants(['montant' => 110], $fiche['retenue']);

        // Une facture ancienne, payée il y a longtemps : le retard et les rappels partent du jour de la libération.
        $this->chez(function () use ($facture): void {
            DB::table('factures')->where('id', $facture)->update(['echeance_le' => $this->jour(-400)]);
            DB::table('paiements')->where('facture_id', $facture)->update(['date_paiement' => $this->jour(-390)]);
        });
        $rappel = Carbon::parse($echeance, 'Europe/Paris')->addDays(15)->toDateString();
        $this->fiche($facture)->assertOk()->assertJsonPath('en_retard', true)->assertJsonPath('rappel.prochain_le', $rappel);
        $this->agirEn($this->administratif)->getJson('/api/factures?en_retard=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $facture);
        $this->nuit(Carbon::parse($rappel, 'Europe/Paris')->subDay()->toDateString());
        $this->rappelsRecus(0, 0);
        $this->nuit($rappel);
        $this->rappelsRecus(1, 0);
        Notification::assertSentTo($this->administratif, RappelReglement::class, fn (RappelReglement $n): bool => $n->niveau === 1 && $n->jours === 15 && abs($n->resteDu - 110) < 0.001);

        // Marché public : pas de libération automatique.
        $this->chez(fn () => DB::table('devis')->where('id', $devis)->update(['type_marche' => 'public']));
        $etat = $this->retenue($chantier);
        $this->assertSame([null, false, null, ['liberer', 'opposition']], [$etat['echeance_le'], $etat['liberee'], $etat['liberation_prevue_le'], $etat['actions_possibles']]);
        $this->fiche($facture)->assertOk()->assertJsonPath('etat_reglement', 'retenue_en_attente')->assertJsonPath('en_retard', false);
        $this->agirEn($this->administratif)->getJson('/api/factures?en_retard=1')->assertOk()->assertJsonCount(0, 'data');
        $this->chez(fn () => DB::table('devis')->where('id', $devis)->update(['type_marche' => 'prive']));

        // Corriger la date de réception déplace l'échéance : la retenue n'est plus libérée.
        $echeance = $this->receptionner($chantier, 50);
        $etat = $this->retenue($chantier);
        $this->assertSame([$echeance, false, $echeance], [$etat['echeance_le'], $etat['liberee'], $etat['liberation_prevue_le']]);
        $this->fiche($facture)->assertOk()->assertJsonPath('etat_reglement', 'retenue_en_attente')->assertJsonPath('retenue.liberee_le', null)->assertJsonPath('en_retard', false);

        // Une facture née après la libération ne retient plus rien : le taux reste noté.
        $this->receptionner($chantier, -10);
        $solde = $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $this->situationValidee($chantier, ['tout' => 100])]);
        $this->montants(['pourcentage' => 5, 'montant' => 0], $solde['retenue']);
        $this->montants(['total_ttc' => 9400, 'net_a_payer' => 9400, 'reste_exigible' => 9400], $solde);
    }

    public function test_l_opposition_et_la_liberation_a_la_main(): void
    {
        [$chantier, , $facture] = $this->factureAvecRetenue();

        // Les droits : Direction et Administratif seulement ; une autre entreprise ne trouve pas le chantier.
        foreach (['liberer', 'liberer/annuler', 'opposition', 'opposition/lever'] as $action) {
            foreach ([$this->conducteur, $this->commercial] as $sansDroit) {
                $this->agir($chantier, $action, ['motif' => 'Essai'], $sansDroit)->assertForbidden();
            }
        }
        $this->agir($chantier, 'liberer', [], $this->creerUtilisateur($this->creerEntreprise(), 'Direction'))->assertNotFound();

        // L'opposition du client suspend la libération, même après l'échéance.
        $this->receptionner($chantier, -10);
        $this->assertTrue($this->retenue($chantier)['liberee']);
        $this->agir($chantier, 'opposition')->assertUnprocessable()->assertJsonValidationErrors('motif');
        $etat = $this->agir($chantier, 'opposition', ['motif' => 'Réserves non levées, lettre recommandée du 3 mars'], $this->direction)->assertOk()
            ->assertJsonPath('chantier.id', $chantier)->assertJsonPath('retenue.liberee', false)->assertJsonPath('retenue.liberation_prevue_le', null)
            ->assertJsonPath('retenue.opposition.motif', 'Réserves non levées, lettre recommandée du 3 mars')
            ->assertJsonPath('retenue.actions_possibles', ['liberer', 'lever_opposition'])
            ->json('retenue');
        $this->assertNotNull($etat['opposition']['depuis']);
        $fiche = $this->fiche($facture)->assertOk()->assertJsonPath('retenue.liberee_le', null)->json();
        $this->montants(['reste_du' => 2200, 'reste_exigible' => 2090], $fiche);
        $this->agir($chantier, 'opposition', ['motif' => 'Encore'])->assertUnprocessable()->assertJsonValidationErrors('chantier');

        // L'opposition levée après l'échéance : la retenue est libérée le jour de la levée.
        $this->agir($chantier, 'opposition/lever')->assertOk()
            ->assertJsonPath('retenue.liberee', true)->assertJsonPath('retenue.liberee_le', $this->jour(0))->assertJsonPath('retenue.liberation_origine', 'echeance')
            ->assertJsonPath('retenue.opposition', null);
        $this->montants(['reste_exigible' => 2200], $this->fiche($facture)->assertOk()->assertJsonPath('retenue.liberee_le', $this->jour(0))->json());
        $this->agir($chantier, 'opposition/lever')->assertUnprocessable()->assertJsonValidationErrors('chantier');

        // La libération à la main, sur un chantier pas encore réceptionné.
        [$autre, , $seconde] = $this->factureAvecRetenue();
        $this->agir($autre, 'liberer', ['date' => $this->jour(1)])->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->agir($autre, 'liberer', ['date' => 'hier'])->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->agir($autre, 'liberer')->assertOk()
            ->assertJsonPath('retenue.liberee', true)->assertJsonPath('retenue.liberee_le', $this->jour(0))->assertJsonPath('retenue.liberation_origine', 'manuelle')
            ->assertJsonPath('retenue.echeance_le', null)->assertJsonPath('retenue.actions_possibles', ['annuler_liberation']);
        $this->montants(['reste_exigible' => 2200], $this->fiche($seconde)->assertOk()->assertJsonPath('retenue.liberee_le', $this->jour(0))->json());
        $this->agir($autre, 'liberer')->assertUnprocessable()->assertJsonValidationErrors('chantier');
        $this->agir($autre, 'opposition', ['motif' => 'Trop tard'])->assertUnprocessable()->assertJsonValidationErrors('chantier');

        // Elle s'annule, avec un motif.
        $this->agir($autre, 'liberer/annuler')->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->agir($autre, 'liberer/annuler', ['motif' => 'Erreur de chantier'])->assertOk()
            ->assertJsonPath('retenue.liberee', false)->assertJsonPath('retenue.liberee_le', null)->assertJsonPath('retenue.actions_possibles', ['liberer', 'opposition']);
        $this->montants(['reste_exigible' => 2090], $this->fiche($seconde)->assertOk()->json());
        $this->agir($autre, 'liberer/annuler', ['motif' => 'Encore'])->assertUnprocessable()->assertJsonValidationErrors('chantier');

        // Libérer à la main lève l'opposition.
        $this->agir($autre, 'opposition', ['motif' => 'Contestation'])->assertOk()->assertJsonPath('retenue.actions_possibles', ['liberer', 'lever_opposition']);
        $this->agir($autre, 'liberer', ['date' => $this->jour(-2)])->assertOk()
            ->assertJsonPath('retenue.liberee', true)->assertJsonPath('retenue.liberee_le', $this->jour(-2))->assertJsonPath('retenue.opposition', null);

        // Une fois l'échéance légale passée, la libération ne s'annule plus.
        $this->receptionner($autre, -10);
        $this->assertSame([], $this->retenue($autre)['actions_possibles']);
        $this->agir($autre, 'liberer/annuler', ['motif' => 'Trop tard'])->assertUnprocessable()->assertJsonValidationErrors('chantier');

        // Un chantier sans retenue : rien à libérer, rien à opposer.
        [$sans] = $this->factureAvecRetenue(0);
        $this->assertSame([], $this->retenue($sans)['actions_possibles']);
        $this->agir($sans, 'liberer')->assertUnprocessable()->assertJsonValidationErrors('chantier');
        $this->agir($sans, 'opposition', ['motif' => 'Sans objet'])->assertUnprocessable()->assertJsonValidationErrors('chantier');

        // Chaque écriture est au journal.
        $this->assertSame([2, 1, 2, 1], [$this->journal('retenue_opposition'), $this->journal('retenue_opposition_levee'), $this->journal('retenue_liberee'), $this->journal('retenue_liberation_annulee')]);

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/chantiers/{$chantier}/retenue-garantie/liberer")->assertUnauthorized();
    }

    public function test_une_caution_libere_ce_qui_etait_retenu(): void
    {
        [$chantier, , $facture] = $this->factureAvecRetenue();
        $this->payer($facture, ['montant' => 2090, 'mode' => 'virement'])->assertCreated()->assertJsonPath('etat_reglement', 'retenue_en_attente');
        $this->agir($chantier, 'opposition', ['motif' => 'Contestation'])->assertOk();

        // La caution remplace la retenue : ce qui était retenu devient exigible tout de suite.
        $this->formeRetenue($chantier, ['forme' => 'caution', 'caution_reference' => 'CIC, caution n° 2026-118'])->assertOk()
            ->assertJsonPath('retenue.forme', 'caution')->assertJsonPath('retenue.liberee', true)->assertJsonPath('retenue.liberee_le', $this->jour(0))
            ->assertJsonPath('retenue.liberation_origine', 'caution')->assertJsonPath('retenue.opposition', null)->assertJsonPath('retenue.actions_possibles', []);
        $fiche = $this->fiche($facture)->assertOk()->assertJsonPath('etat_reglement', 'partiel')->assertJsonPath('retenue.liberee_le', $this->jour(0))->json();
        $this->montants(['reste_du' => 110, 'reste_exigible' => 110], $fiche);
        $this->agir($chantier, 'liberer')->assertUnprocessable()->assertJsonValidationErrors('chantier');
        $this->agir($chantier, 'liberer/annuler', ['motif' => 'Essai'])->assertUnprocessable()->assertJsonValidationErrors('chantier');

        // Le retour à la retenue annule cette libération.
        $this->formeRetenue($chantier, ['forme' => 'retenue'])->assertOk()
            ->assertJsonPath('retenue.forme', 'retenue')->assertJsonPath('retenue.liberee', false)->assertJsonPath('retenue.liberation_origine', null);
        $this->fiche($facture)->assertOk()->assertJsonPath('etat_reglement', 'retenue_en_attente')->assertJsonPath('retenue.liberee_le', null);

        // La base refuse elle-même : une libération sans origine ou d'origine inconnue, une opposition sans motif, un niveau d'alerte inconnu.
        $refus = [
            ['chantiers_retenue_liberation_check', fn () => DB::table('chantiers')->where('id', $chantier)->update(['retenue_liberee_le' => $this->jour(0)])],
            ['chantiers_retenue_liberation_check', fn () => DB::table('chantiers')->where('id', $chantier)->update(['retenue_liberee_le' => $this->jour(0), 'retenue_liberation_origine' => 'autre'])],
            ['chantiers_retenue_opposition_check', fn () => DB::table('chantiers')->where('id', $chantier)->update(['retenue_opposition' => true])],
            ['chantiers_retenue_opposition_check', fn () => DB::table('chantiers')->where('id', $chantier)->update(['retenue_alerte_niveau' => 3])],
        ];
        foreach ($refus as [$contrainte, $ecriture]) {
            try {
                DB::transaction($ecriture);
                $this->fail("La base a accepté : {$contrainte}.");
            } catch (QueryException $refuse) {
                $this->assertStringContainsString($contrainte, $refuse->getMessage());
            }
        }
    }

    public function test_les_alertes_de_la_retenue_partent_une_seule_fois(): void
    {
        [$chantier, , $facture] = $this->factureAvecRetenue();
        $this->payer($facture, ['montant' => 2090, 'mode' => 'virement'])->assertCreated();
        $echeance = $this->receptionner($chantier, 100);
        $preavis = Carbon::parse($echeance, 'Europe/Paris')->subDays(30)->toDateString();

        // Plus de trente jours avant l'échéance : rien.
        $this->nuit(Carbon::parse($preavis, 'Europe/Paris')->subDay()->toDateString());
        $this->alertesRecues(0);

        // Trente jours avant : le préavis, à l'Administratif et à la Direction, à l'écran et par e-mail.
        $this->nuit($preavis);
        $this->alertesRecues(1);
        foreach ([$this->administratif, $this->direction] as $destinataire) {
            Notification::assertSentTo($destinataire, AlerteRetenue::class, fn (AlerteRetenue $n): bool => $n->type === 'preavis' && $n->date === $echeance
                && $n->chantier->getKey() === $chantier && abs($n->montant - 110) < 0.001 && $n->via($destinataire) === ['database', 'mail']
                && $n->toArray($destinataire)['evenement'] === 'retenue_alerte' && $n->toArray($destinataire)['client'] === 'MARTIN Claire');
        }
        // Le journal dit que c'est une action du système, avec le nom de sa règle.
        $entree = $this->chez(fn () => Activity::query()->where('event', 'retenue_alerte')->where('subject_id', $chantier)->firstOrFail());
        $this->assertSame('system', $entree->triggered_by);
        $this->assertSame('retenue_liberation', $entree->automation_rule);
        $this->assertNull($entree->causer_id);
        $this->assertSame('preavis', $entree->properties['type']);

        // Les nuits suivantes : rien de plus, jusqu'à l'échéance.
        $this->nuit(Carbon::parse($preavis, 'Europe/Paris')->addDay()->toDateString());
        $this->nuit(Carbon::parse($echeance, 'Europe/Paris')->subDay()->toDateString());
        $this->alertesRecues(1);

        // Le jour de l'échéance : la retenue est libérée, l'alerte part une seule fois.
        $this->nuit($echeance);
        $this->alertesRecues(2);
        Notification::assertSentTo($this->direction, AlerteRetenue::class, fn (AlerteRetenue $n): bool => $n->type === 'liberee' && $n->date === $echeance && abs($n->montant - 110) < 0.001);
        $this->assertSame(['preavis', 'liberee'], $this->chez(fn () => Activity::query()->where('event', 'retenue_alerte')->where('subject_id', $chantier)->orderBy('id')->get()
            ->map(fn (Activity $a): string => $a->properties['type'])->all()));
        $this->nuit(Carbon::parse($echeance, 'Europe/Paris')->addDays(5)->toDateString());
        $this->alertesRecues(2);

        // Avec une opposition : pas d'alerte. L'opposition levée : l'alerte de libération part.
        [$oppose] = $this->factureAvecRetenue();
        $this->receptionner($oppose, -10);
        $this->agir($oppose, 'opposition', ['motif' => 'Contestation'])->assertOk();
        $this->nuit($this->jour(0));
        $this->alertesRecues(2);
        $this->agir($oppose, 'opposition/lever')->assertOk();
        $this->nuit($this->jour(0));
        $this->alertesRecues(3);
        Notification::assertSentTo($this->administratif, AlerteRetenue::class, fn (AlerteRetenue $n): bool => $n->chantier->getKey() === $oppose && $n->type === 'liberee' && $n->date === $this->jour(0));

        // Une retenue déjà réglée par le client : rien à réclamer, pas d'alerte.
        [$regle, , $payee] = $this->factureAvecRetenue();
        $this->payer($payee, ['montant' => 2200, 'mode' => 'virement'])->assertCreated()->assertJsonPath('statut', 'payee');
        $this->receptionner($regle, -10);
        $this->nuit($this->jour(0));
        $this->alertesRecues(3);
    }
}
