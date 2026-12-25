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
 * Tâche 3.15, lot C : la clôture financière (règles du 25 décembre 2026).
 * Un chantier réceptionné passe à « Soldé » tout seul quand tout est payé,
 * retenue de garantie comprise ; un paiement annulé le ramène à
 * « Réceptionné » ; le passage à la main demande une confirmation s'il reste
 * à facturer ou à payer ; la fiche donne la jauge du paiement.
 */
class ClotureFinanciereTest extends TestCase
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

    /** La fiche du chantier, lue par le conducteur de travaux. */
    private function chantierLu(int $id): array
    {
        return $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$id}")->assertOk()->json();
    }

    /** La jauge du paiement : [part facturée, part payée, tout payé, codes de ce qui reste à faire]. */
    private function jauge(int $id): array
    {
        $paiement = $this->chantierLu($id)['factures']['paiement'];

        return [$paiement['pourcentage_facture'], $paiement['pourcentage_paye'], $paiement['tout_paye'], array_column($paiement['reste_a_faire'], 'code')];
    }

    private function passer(int $id, string $statut, array $plus = [], ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->postJson("/api/chantiers/{$id}/statut", array_merge(['statut' => $statut], $plus));
    }

    private function statut(int $id): string
    {
        return (string) $this->chez(fn () => DB::table('chantiers')->where('id', $id)->value('statut'));
    }

    /** Place le chantier dans un état donné, sans passer par les règles. */
    private function etat(int $id, array $etat): void
    {
        $this->chez(fn () => DB::table('chantiers')->where('id', $id)->update($etat));
    }

    /** La dernière ligne de l'historique des statuts : [de, vers, motif, auteur]. */
    private function dernierPassage(int $id): array
    {
        $ligne = collect($this->chantierLu($id)['historique_statuts'])->last();

        return [$ligne['de'], $ligne['vers'], $ligne['motif'], $ligne['auteur']];
    }

    /**
     * Un marché de 11 600 € TTC, sans acompte, facturé en entier par une seule
     * situation à 100 %. Rend [chantier, facture, devis].
     */
    private function marcheFacture(float $retenue = 0, string $statut = 'receptionne'): array
    {
        [$chantier, $devis] = $this->marcheSimple(null, $retenue);
        $facture = (int) $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $this->situationValidee($chantier, ['tout' => 100])])['id'];
        $this->etat($chantier, ['statut' => $statut, 'receptionne_le' => $statut === 'receptionne' ? $this->jour(0) : null]);

        return [$chantier, $facture, $devis];
    }

    public function test_un_chantier_receptionne_passe_a_solde_quand_tout_est_paye(): void
    {
        [$chantier, $facture] = $this->marcheFacture();

        // Le marché est facturé en entier, rien n'est payé.
        $this->assertSame([100, 0, false, ['facture_a_regler']], array_map(fn ($v) => is_float($v) ? (int) round($v) : $v, $this->jauge($chantier)));
        $this->montants(['marche_ttc' => 11600, 'facture_ttc' => 11600, 'encaisse_ttc' => 0], $this->chantierLu($chantier)['factures']['paiement']);

        // Un premier paiement : la jauge avance, le chantier reste « Réceptionné ».
        $this->payer($facture, ['montant' => 5800, 'mode' => 'virement'])->assertCreated()->assertJsonPath('statut', 'emise');
        $this->assertSame('receptionne', $this->statut($chantier));
        $this->assertEqualsWithDelta(50, $this->jauge($chantier)[1], 0.0001);

        // Le paiement qui solde la dernière facture : le chantier passe à « Soldé » tout seul.
        $regle = $this->payer($facture, ['montant' => 5800, 'mode' => 'cheque'])->assertCreated()->assertJsonPath('statut', 'payee')->json();
        $fiche = $this->chantierLu($chantier);
        $this->assertSame('solde', $fiche['statut']);
        $this->assertNotNull($fiche['solde_le']);
        $this->assertSame(['receptionne', 'solde', 'Tout est payé.', $this->administratif->name], $this->dernierPassage($chantier));
        $this->assertEqualsWithDelta(100, $fiche['factures']['paiement']['pourcentage_paye'], 0.0001);
        $this->assertTrue($fiche['factures']['paiement']['tout_paye']);
        $this->assertSame([], $fiche['factures']['paiement']['reste_a_faire']);

        // Le journal dit que c'est une action du système, et qui l'a déclenchée.
        $entree = $this->chez(fn () => Activity::query()->where('event', 'statut')->where('subject_type', (new \App\Models\Chantier())->getMorphClass())->where('subject_id', $chantier)->latest('id')->firstOrFail());
        $this->assertSame('system', $entree->triggered_by);
        $this->assertSame('cloture_financiere', $entree->automation_rule);
        $this->assertNull($entree->causer_id);
        $this->assertSame(['receptionne', 'solde', $this->administratif->id], [$entree->properties['de'], $entree->properties['vers'], $entree->properties['declenche_par']]);

        // Un paiement annulé : tout n'est plus payé, le chantier revient à « Réceptionné » et la date du solde est effacée.
        $this->annulerPaiement((int) $regle['paiements'][1]['id'], ['motif' => 'Chèque revenu impayé'])->assertOk()->assertJsonPath('statut', 'emise');
        $fiche = $this->chantierLu($chantier);
        $this->assertSame('receptionne', $fiche['statut']);
        $this->assertNull($fiche['solde_le']);
        $this->assertSame(['solde', 'receptionne', 'Un paiement a été annulé : tout n\'est plus payé.', $this->administratif->name], $this->dernierPassage($chantier));
        $this->assertEqualsWithDelta(50, $fiche['factures']['paiement']['pourcentage_paye'], 0.0001);

        // Payé de nouveau : « Soldé » de nouveau.
        $regle = $this->payer($facture, ['montant' => 5800, 'mode' => 'virement'])->assertCreated()->assertJsonPath('statut', 'payee')->json();
        $this->assertSame('solde', $this->statut($chantier));

        // Un chantier clos ne bouge plus : le paiement annulé laisse le statut en place.
        $this->passer($chantier, 'clos', ['confirmation' => true])->assertOk();
        $dernier = collect($regle['paiements'])->last();
        $this->annulerPaiement((int) $dernier['id'], ['motif' => 'Virement rejeté'])->assertOk();
        $this->assertSame('clos', $this->statut($chantier));

        // Depuis « SAV », rien n'est automatique.
        [$sav, $factureSav] = $this->marcheFacture();
        $this->passer($sav, 'sav')->assertOk();
        $this->payer($factureSav, ['montant' => 11600, 'mode' => 'virement'])->assertCreated()->assertJsonPath('statut', 'payee');
        $this->assertSame('sav', $this->statut($sav));

        // Un chantier pas encore réceptionné ne passe pas à « Soldé », même payé.
        [$enCours, $factureEnCours] = $this->marcheFacture(0, 'termine');
        $this->payer($factureEnCours, ['montant' => 11600, 'mode' => 'virement'])->assertCreated()->assertJsonPath('statut', 'payee');
        $this->assertSame('termine', $this->statut($enCours));

        // À la réception, tout est déjà payé : le chantier passe à « Soldé » dans la foulée.
        $this->etat($enCours, ['debut_reel_le' => $this->jour(-5), 'fin_reelle_le' => $this->jour(-1)]);
        $this->passer($enCours, 'receptionne', ['confirmation' => true, 'date_reception' => $this->jour(0), 'reserves' => false])->assertOk();
        $fiche = $this->chantierLu($enCours);
        $this->assertSame('solde', $fiche['statut']);
        $this->assertSame($this->jour(0), substr((string) $fiche['receptionne_le'], 0, 10));
        $passages = array_map(fn (array $l): array => [$l['de'], $l['vers']], array_slice($fiche['historique_statuts'], -2));
        $this->assertSame([['termine', 'receptionne'], ['receptionne', 'solde']], $passages);
    }

    public function test_tout_est_paye_veut_dire_marche_facture_et_factures_reglees_retenue_comprise(): void
    {
        // Une première situation à 50 % du carrelage, facturée et payée : le marché n'est pas facturé en entier.
        [$chantier, $devis, $carrelage] = $this->marcheSimple(null, 0);
        $premiere = (int) $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $this->situationValidee($chantier, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]])])['id'];
        $this->etat($chantier, ['statut' => 'receptionne', 'receptionne_le' => $this->jour(0)]);
        $this->payer($premiere, ['montant' => 2200, 'mode' => 'virement'])->assertCreated()->assertJsonPath('statut', 'payee');
        $this->assertSame('receptionne', $this->statut($chantier));
        [$facture, $paye, $tout, $reste] = $this->jauge($chantier);
        // 2 200 € sur 11 600 € : 19 %.
        $this->assertEqualsWithDelta(19, $facture, 0.0001);
        $this->assertEqualsWithDelta(19, $paye, 0.0001);
        $this->assertSame([false, ['marche_non_facture']], [$tout, $reste]);

        // La situation à 100 % est validée, sans facture.
        $seconde = $this->situationValidee($chantier, ['tout' => 100]);
        $this->assertSame(['situation_a_facturer'], $this->jauge($chantier)[3]);

        // Sa facture est en brouillon.
        $brouillon = (int) $this->preparer($chantier, ['type' => 'situation', 'situation_id' => $seconde])->assertCreated()->json('id');
        $this->assertSame(['facture_en_brouillon'], $this->jauge($chantier)[3]);

        // Elle est validée : il reste à la régler.
        $this->action($brouillon, 'valider')->assertOk();
        [$facture, $paye, , $reste] = $this->jauge($chantier);
        $this->assertEqualsWithDelta(100, $facture, 0.0001);
        $this->assertEqualsWithDelta(19, $paye, 0.0001);
        $this->assertSame(['facture_a_regler'], $reste);

        // Un avenant attend une réponse : même tout payé, le chantier n'est pas soldé.
        $avenant = (int) $this->agirEn($this->direction)->postJson("/api/devis/{$devis}/avenants", ['titre' => 'Travaux en plus'])->assertSuccessful()->json('id');
        $this->assertSame(['avenant_en_attente', 'facture_a_regler'], $this->jauge($chantier)[3]);
        $this->payer($brouillon, ['montant' => 9400, 'mode' => 'virement'])->assertCreated()->assertJsonPath('statut', 'payee');
        $this->assertSame('receptionne', $this->statut($chantier));
        $this->assertSame([false, ['avenant_en_attente']], array_slice($this->jauge($chantier), 2));
        // Le passage à la main demande alors une confirmation, et dit pourquoi.
        $this->passer($chantier, 'solde')->assertStatus(409)->assertJsonPath('motif', 'confirmation_requise')->assertJsonPath('raisons.0.code', 'avenant_en_attente');

        // L'avenant est annulé : tout est payé. Le passage à la main ne demande plus de confirmation.
        $this->chez(fn () => DB::table('devis')->where('id', $avenant)->update(['statut' => 'annule']));
        $this->assertSame([true, []], array_slice($this->jauge($chantier), 2));
        $possibles = collect($this->chantierLu($chantier)['passages_possibles'])->keyBy('statut');
        $this->assertFalse($possibles['solde']['confirmation_requise']);
        $this->passer($chantier, 'solde')->assertOk();
        $this->assertSame('solde', $this->statut($chantier));
        $this->assertSame($this->conducteur->name, $this->dernierPassage($chantier)[3]);

        // Avec une retenue de garantie : le net payé ne suffit pas. Le chantier est soldé quand la retenue est payée.
        [$retenu, $factureRetenue] = $this->marcheFacture(5);
        $this->payer($factureRetenue, ['montant' => 11020, 'mode' => 'virement'])->assertCreated()->assertJsonPath('statut', 'emise')->assertJsonPath('etat_reglement', 'retenue_en_attente');
        $this->assertSame('receptionne', $this->statut($retenu));
        [, $paye, $tout, $reste] = $this->jauge($retenu);
        $this->assertEqualsWithDelta(95, $paye, 0.0001);
        $this->assertSame([false, ['facture_a_regler']], [$tout, $reste]);
        $this->payer($factureRetenue, ['montant' => 580, 'mode' => 'virement'])->assertCreated()->assertJsonPath('statut', 'payee');
        $this->assertSame('solde', $this->statut($retenu));
    }

    public function test_le_passage_a_la_main_demande_une_confirmation_s_il_reste_a_payer(): void
    {
        // Une facture émise, pas payée : la fiche annonce la confirmation.
        [$chantier, $facture] = $this->marcheFacture();
        $possibles = collect($this->chantierLu($chantier)['passages_possibles'])->keyBy('statut');
        $this->assertTrue($possibles['solde']['confirmation_requise']);
        $this->assertFalse($possibles['sav']['confirmation_requise']);

        // Sans confirmation : refus, avec la raison. Avec : le chantier est soldé à la main.
        $this->passer($chantier, 'solde')->assertStatus(409)
            ->assertJsonPath('motif', 'confirmation_requise')->assertJsonPath('statut', 'solde')
            ->assertJsonPath('raisons.0.code', 'facture_a_regler')->assertJsonPath('raisons.0.message', 'Une facture n\'est pas réglée en entier.');
        $this->assertSame('receptionne', $this->statut($chantier));
        $this->passer($chantier, 'solde', ['confirmation' => true])->assertOk();
        $this->assertSame('solde', $this->statut($chantier));
        $this->assertSame(['receptionne', 'solde', null, $this->conducteur->name], $this->dernierPassage($chantier));

        // Un paiement ne change rien à un chantier déjà soldé ; un paiement annulé le ramène à « Réceptionné ».
        $regle = $this->payer($facture, ['montant' => 1000, 'mode' => 'virement'])->assertCreated()->json();
        $this->assertSame('solde', $this->statut($chantier));
        $this->annulerPaiement((int) $regle['paiements'][0]['id'], ['motif' => 'Erreur de saisie'])->assertOk();
        $this->assertSame('receptionne', $this->statut($chantier));

        // Depuis « SAV » aussi, le passage à la main demande la confirmation.
        $this->passer($chantier, 'sav')->assertOk();
        $this->passer($chantier, 'solde')->assertStatus(409)->assertJsonPath('raisons.0.code', 'facture_a_regler');
        $this->passer($chantier, 'solde', ['confirmation' => true])->assertOk();

        // Les droits ne changent pas : le commercial et l'administratif ne changent pas le statut.
        [$autre] = $this->marcheFacture();
        foreach ([$this->commercial, $this->administratif] as $sansDroit) {
            $this->passer($autre, 'solde', ['confirmation' => true], $sansDroit)->assertForbidden();
        }

        // Un chantier sans devis n'a pas de facture ici : il se solde à la main, sans confirmation.
        $client = $this->chez(function (): array {
            $client = \App\Models\Client::create(['type' => 'particulier', 'nom' => 'Durand', 'prenom' => 'Paul']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '3 rue des Lilas', 'code_postal' => '69003', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });
        $sans = (int) $this->agirEn($this->conducteur)->postJson('/api/chantiers', ['titre' => 'Dépannage', 'client_id' => $client[0], 'adresse_chantier_id' => $client[1]])->assertCreated()->json('id');
        $this->etat($sans, ['statut' => 'receptionne', 'receptionne_le' => $this->jour(0)]);
        $fiche = $this->chantierLu($sans);
        $this->assertFalse(collect($fiche['passages_possibles'])->keyBy('statut')['solde']['confirmation_requise']);
        $this->assertSame([null, null, false, ['sans_devis']], [
            $fiche['factures']['paiement']['pourcentage_facture'], $fiche['factures']['paiement']['pourcentage_paye'],
            $fiche['factures']['paiement']['tout_paye'], array_column($fiche['factures']['paiement']['reste_a_faire'], 'code'),
        ]);
        $this->passer($sans, 'solde')->assertOk();
        $this->assertSame('solde', $this->statut($sans));
    }
}
