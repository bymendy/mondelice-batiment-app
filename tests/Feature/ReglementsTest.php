<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Client;
use App\Models\Devis;
use App\Models\LigneDevis;
use App\Models\Paiement;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\RappelReglement;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.14, lot B : le règlement des factures (règles du 23 décembre 2026).
 * Paiements, reste dû, facture payée, annulation d'un paiement, litige,
 * rappels de règlement.
 */
class ReglementsTest extends TestCase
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
    private function marcheSimple(?float $acompte = 30, array $client = ['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']): array
    {
        $devis = $this->devis($client);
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

    public function test_une_facture_se_regle_en_un_ou_plusieurs_paiements(): void
    {
        [$chantier] = $this->marcheSimple(30);
        $facture = (int) $this->emettre($chantier, ['type' => 'acompte'])['id'];

        // Une facture émise, pas encore réglée : 3 480 € à recevoir.
        $fiche = $this->fiche($facture)->assertOk()
            ->assertJsonPath('statut', 'emise')->assertJsonPath('etat_reglement', 'non_regle')->assertJsonPath('payee_le', null)
            ->assertJsonPath('litige', null)->assertJsonPath('paiements', [])
            ->assertJsonPath('actions_possibles', ['avoir', 'paiement', 'litige'])
            ->json();
        $this->montants(['montant_regle' => 0, 'reste_du' => 3480], $fiche);

        // Refus : montant nul, trop-perçu, mode inconnu, date dans le futur, date avant la facture.
        $this->payer($facture, ['montant' => 0, 'mode' => 'virement'])->assertUnprocessable()->assertJsonValidationErrors('montant');
        $this->payer($facture, ['montant' => 3480.01, 'mode' => 'virement'])->assertUnprocessable()->assertJsonValidationErrors('montant');
        $this->payer($facture, ['montant' => 100, 'mode' => 'bitcoin'])->assertUnprocessable()->assertJsonValidationErrors('mode');
        $this->payer($facture, ['montant' => 100])->assertUnprocessable()->assertJsonValidationErrors('mode');
        $this->payer($facture, ['montant' => 100, 'mode' => 'virement', 'date_paiement' => $this->jour(1)])->assertUnprocessable()->assertJsonValidationErrors('date_paiement');
        $this->payer($facture, ['montant' => 100, 'mode' => 'virement', 'date_paiement' => $this->jour(-1)])->assertUnprocessable()->assertJsonValidationErrors('date_paiement');
        $this->assertSame(0, $this->chez(fn () => Paiement::query()->count()));

        // Premier paiement, partiel : la facture reste émise, son état est « partiel ».
        $partiel = $this->payer($facture, ['montant' => 1000, 'mode' => 'virement', 'reference' => ' VIR 2212 ', 'notes' => 'Premier versement'])->assertCreated()
            ->assertJsonPath('id', $facture)->assertJsonPath('statut', 'emise')->assertJsonPath('etat_reglement', 'partiel')->assertJsonPath('payee_le', null)
            ->assertJsonCount(1, 'paiements')
            ->assertJsonPath('paiements.0.date_paiement', $this->jour(0))->assertJsonPath('paiements.0.mode', 'virement')->assertJsonPath('paiements.0.mode_libelle', 'Virement')
            ->assertJsonPath('paiements.0.reference', 'VIR 2212')->assertJsonPath('paiements.0.notes', 'Premier versement')
            ->assertJsonPath('paiements.0.statut', 'actif')->assertJsonPath('paiements.0.saisi_par', $this->administratif->name)->assertJsonPath('paiements.0.annulable', true)
            // Une facture qui a des paiements ne propose plus l'avoir.
            ->assertJsonPath('actions_possibles', ['paiement', 'litige'])
            ->json();
        $this->montants(['montant_regle' => 1000, 'reste_du' => 2480, 'total_ttc' => 3480], $partiel);
        $this->montants(['montant' => 1000], $partiel['paiements'][0]);
        $premier = (int) $partiel['paiements'][0]['id'];
        // Règle 9 : pas d'avoir tant qu'il y a des paiements.
        $this->action($facture, 'avoir', ['motif' => 'Erreur'])->assertUnprocessable()->assertJsonValidationErrors('facture');
        // Pas de trop-perçu : il reste 2 480 €.
        $this->payer($facture, ['montant' => 2480.01, 'mode' => 'cheque'])->assertUnprocessable()->assertJsonValidationErrors('montant');

        // Second paiement : le reste. La facture passe à « Payée », à la date du dernier paiement.
        $soldee = $this->payer($facture, ['montant' => 2480, 'mode' => 'cheque', 'date_paiement' => $this->jour(0)], $this->direction)->assertCreated()
            ->assertJsonPath('statut', 'payee')->assertJsonPath('statut_libelle', 'Payée')->assertJsonPath('etat_reglement', 'regle')
            ->assertJsonPath('payee_le', $this->jour(0))->assertJsonPath('en_retard', false)->assertJsonCount(2, 'paiements')
            ->assertJsonPath('paiements.1.mode_libelle', 'Chèque')->assertJsonPath('paiements.1.saisi_par', $this->direction->name)
            ->assertJsonPath('rappel.suspendu', 'sans_objet')->assertJsonPath('actions_possibles', [])
            ->json();
        $this->montants(['montant_regle' => 3480, 'reste_du' => 0], $soldee);
        $second = (int) $soldee['paiements'][1]['id'];
        // Une facture payée ne se règle plus, ne s'annule pas par un avoir, et n'est jamais en retard.
        $this->payer($facture, ['montant' => 1, 'mode' => 'especes'])->assertUnprocessable()->assertJsonValidationErrors('facture');
        $this->action($facture, 'avoir', ['motif' => 'Erreur'])->assertUnprocessable()->assertJsonValidationErrors('facture');
        $this->chez(fn () => DB::table('factures')->where('id', $facture)->update(['echeance_le' => $this->jour(-1)]));
        $this->fiche($facture)->assertOk()->assertJsonPath('en_retard', false);
        $this->chez(fn () => DB::table('factures')->where('id', $facture)->update(['echeance_le' => $this->jour(0)]));
        $this->agirEn($this->administratif)->getJson('/api/factures?statut=payee')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $facture);

        // La fiche du chantier dit ce qui est encaissé.
        $resume = $this->agirEn($this->direction)->getJson("/api/chantiers/{$chantier}")->assertOk()->assertJsonPath('factures.emises', 1)->json('factures');
        $this->montants(['facture_ttc' => 3480, 'encaisse_ttc' => 3480, 'reste_a_encaisser_ttc' => 0], $resume);

        // Un paiement ne s'efface pas : il s'annule, avec un motif, et reste visible. La facture redevient « Émise ».
        $this->annulerPaiement($second)->assertUnprocessable()->assertJsonValidationErrors('motif');
        $rouverte = $this->annulerPaiement($second, ['motif' => ' Chèque revenu impayé '])->assertOk()
            ->assertJsonPath('statut', 'emise')->assertJsonPath('etat_reglement', 'partiel')->assertJsonPath('payee_le', null)->assertJsonCount(2, 'paiements')
            ->assertJsonPath('paiements.1.statut', 'annule')->assertJsonPath('paiements.1.annule_motif', 'Chèque revenu impayé')
            ->assertJsonPath('paiements.1.annule_par', $this->administratif->name)->assertJsonPath('paiements.1.annulable', false)
            ->json();
        $this->montants(['montant_regle' => 1000, 'reste_du' => 2480], $rouverte);
        $this->montants(['montant' => 2480], $rouverte['paiements'][1]);
        $this->annulerPaiement($second, ['motif' => 'Encore'])->assertUnprocessable()->assertJsonValidationErrors('paiement');
        $resume = $this->agirEn($this->direction)->getJson("/api/chantiers/{$chantier}")->assertOk()->json('factures');
        $this->montants(['encaisse_ttc' => 1000, 'reste_a_encaisser_ttc' => 2480], $resume);

        // Tous les paiements annulés : l'avoir redevient possible.
        $this->annulerPaiement($premier, ['motif' => 'Saisi sur la mauvaise facture'])->assertOk()
            ->assertJsonPath('etat_reglement', 'non_regle')->assertJsonPath('actions_possibles', ['avoir', 'paiement', 'litige']);
        $avoir = (int) $this->action($facture, 'avoir', ['motif' => 'Chantier arrêté'])->assertCreated()
            ->assertJsonPath('etat_reglement', null)->assertJsonPath('reste_du', null)->assertJsonPath('rappel.suspendu', 'sans_objet')->json('id');

        // Ni un avoir, ni une facture annulée, ni un brouillon ne se règlent.
        $this->payer($avoir, ['montant' => 10, 'mode' => 'virement'])->assertUnprocessable()->assertJsonValidationErrors('facture');
        $this->payer($facture, ['montant' => 10, 'mode' => 'virement'])->assertUnprocessable()->assertJsonValidationErrors('facture');
        $brouillon = (int) $this->preparer($chantier, ['type' => 'acompte'])->assertCreated()
            ->assertJsonPath('etat_reglement', null)->assertJsonPath('reste_du', null)->json('id');
        $this->payer($brouillon, ['montant' => 10, 'mode' => 'virement'])->assertUnprocessable()->assertJsonValidationErrors('facture');
        $this->payer(999999, ['montant' => 10, 'mode' => 'virement'])->assertNotFound();
        $this->annulerPaiement(999999, ['motif' => 'Essai'])->assertNotFound();

        $this->assertSame(2, $this->journal('paiement_enregistre'));
        $this->assertSame(2, $this->journal('paiement_annule'));
    }

    public function test_les_quatre_rappels_partent_une_seule_fois_chacun(): void
    {
        [$chantier] = $this->marcheSimple(30);
        // Une facture d'acompte est payable à réception : son échéance est sa date, aujourd'hui.
        $facture = (int) $this->emettre($chantier, ['type' => 'acompte'])['id'];
        $this->fiche($facture)->assertOk()
            ->assertJsonPath('rappel.niveau', 0)->assertJsonPath('rappel.dernier_le', null)->assertJsonPath('rappel.prochain_le', $this->jour(15))->assertJsonPath('rappel.suspendu', null);

        // Avant le délai (15 jours par défaut) : rien.
        $this->nuit($this->jour(14));
        $this->rappelsRecus(0, 0);

        // Premier rappel : à l'Administratif seulement, à l'écran et par e-mail.
        $this->nuit($this->jour(15));
        $this->rappelsRecus(1, 0);
        Notification::assertSentTo($this->administratif, RappelReglement::class, fn (RappelReglement $n): bool => $n->niveau === 1 && $n->jours === 15
            && $n->facture->getKey() === $facture && abs($n->resteDu - 3480) < 0.001 && $n->via($this->administratif) === ['database', 'mail']
            && $n->toArray($this->administratif)['evenement'] === 'rappel_reglement' && $n->toArray($this->administratif)['client'] === 'MARTIN Claire');
        $this->fiche($facture)->assertOk()
            ->assertJsonPath('rappel.niveau', 1)->assertJsonPath('rappel.dernier_le', $this->jour(15))->assertJsonPath('rappel.prochain_le', $this->jour(22));
        // Le journal dit que c'est une action du système, avec le nom de sa règle.
        $entree = $this->chez(fn () => Activity::query()->where('event', 'rappel_reglement')->where('subject_id', $facture)->firstOrFail());
        $this->assertSame('system', $entree->triggered_by);
        $this->assertSame('facture_rappel', $entree->automation_rule);
        $this->assertNull($entree->causer_id);
        $this->assertSame(1, $entree->properties['niveau']);

        // La même nuit relancée : rien de plus.
        $this->nuit($this->jour(15));
        $this->nuit($this->jour(21));
        $this->rappelsRecus(1, 0);

        // Deuxième rappel une semaine après, troisième trois jours après : toujours à l'Administratif.
        $this->nuit($this->jour(22));
        $this->rappelsRecus(2, 0);
        $this->nuit($this->jour(25));
        $this->rappelsRecus(3, 0);
        $this->fiche($facture)->assertOk()->assertJsonPath('rappel.niveau', 3)->assertJsonPath('rappel.prochain_le', $this->jour(28));

        // Quatrième rappel : la Direction est prévenue aussi. Ensuite, plus rien.
        $this->nuit($this->jour(28));
        $this->rappelsRecus(4, 1);
        Notification::assertSentTo($this->direction, RappelReglement::class, fn (RappelReglement $n): bool => $n->niveau === 4 && $n->jours === 28);
        $this->nuit($this->jour(60));
        $this->rappelsRecus(4, 1);
        $this->fiche($facture)->assertOk()->assertJsonPath('rappel.niveau', 4)->assertJsonPath('rappel.prochain_le', null);
        $this->assertSame(4, $this->journal('rappel_reglement'));

        // Le filtre « règlements à saisir » remplace la tâche : les factures qui ont reçu un rappel.
        $this->agirEn($this->administratif)->getJson('/api/factures?reglements_a_saisir=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $facture);

        // Le règlement saisi : les rappels s'arrêtent, la facture sort du filtre.
        $this->payer($facture, ['montant' => 3480, 'mode' => 'virement'])->assertCreated()
            ->assertJsonPath('statut', 'payee')->assertJsonPath('rappel.niveau', 0)->assertJsonPath('rappel.suspendu', 'sans_objet');
        $this->nuit($this->jour(90));
        $this->rappelsRecus(4, 1);
        $this->agirEn($this->administratif)->getJson('/api/factures?reglements_a_saisir=1')->assertOk()->assertJsonCount(0, 'data');

        // Une date mal écrite arrête la commande.
        tenancy()->end();
        $this->artisan('factures:rappels', ['--date' => '15/01/2027'])->assertFailed();
    }

    public function test_les_rappels_repartent_apres_un_paiement_et_se_suspendent(): void
    {
        // Une facture émise il y a vingt jours, toujours impayée : le premier rappel est dû.
        [$chantier] = $this->marcheSimple(30);
        $facture = (int) $this->emettre($chantier, ['type' => 'acompte'], ['date_facture' => $this->jour(-20)])['id'];
        $this->nuit($this->jour(0));
        $this->rappelsRecus(1, 0);

        // Un paiement partiel : le cycle repart de la date de ce paiement.
        $this->payer($facture, ['montant' => 1000, 'mode' => 'virement'])->assertCreated()
            ->assertJsonPath('rappel.niveau', 0)->assertJsonPath('rappel.dernier_le', null)->assertJsonPath('rappel.prochain_le', $this->jour(15));
        $this->nuit($this->jour(14));
        $this->rappelsRecus(1, 0);
        $this->nuit($this->jour(15));
        $this->rappelsRecus(2, 0);

        // Une facture en litige ne reçoit plus de rappel.
        $this->action($facture, 'litige')->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->action($facture, 'litige', ['motif' => ' Le client conteste la pose '])->assertOk()
            ->assertJsonPath('litige.motif', 'Le client conteste la pose')->assertJsonPath('litige.par', $this->administratif->name)
            ->assertJsonPath('rappel.suspendu', 'litige')->assertJsonPath('rappel.prochain_le', null)
            ->assertJsonPath('actions_possibles', ['paiement', 'lever_litige']);
        $this->action($facture, 'litige', ['motif' => 'Encore'])->assertUnprocessable()->assertJsonValidationErrors('facture');
        $this->nuit($this->jour(40));
        $this->rappelsRecus(2, 0);
        $this->agirEn($this->administratif)->getJson('/api/factures?litige=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $facture);
        $this->agirEn($this->administratif)->getJson('/api/factures?litige=0')->assertOk()->assertJsonCount(0, 'data');

        // Le litige levé : les rappels reprennent. Quarante jours ont passé : c'est directement le quatrième, en un seul envoi.
        $this->action($facture, 'litige/lever')->assertOk()->assertJsonPath('litige', null)->assertJsonPath('rappel.suspendu', null)->assertJsonPath('rappel.niveau', 0);
        $this->action($facture, 'litige/lever')->assertUnprocessable()->assertJsonValidationErrors('facture');
        $this->nuit($this->jour(40));
        $this->rappelsRecus(3, 1);
        Notification::assertSentTo($this->direction, RappelReglement::class, fn (RappelReglement $n): bool => $n->niveau === 4 && abs($n->resteDu - 2480) < 0.001);

        // Une collectivité est exclue : son règlement est géré en dehors de l'application.
        [$mairie] = $this->marcheSimple(30, ['type' => 'collectivite', 'raison_sociale' => 'Mairie de Lyon']);
        $publique = (int) $this->emettre($mairie, ['type' => 'acompte'])['id'];
        $this->fiche($publique)->assertOk()->assertJsonPath('client_fige.type', 'collectivite')->assertJsonPath('rappel.suspendu', 'collectivite')->assertJsonPath('rappel.prochain_le', null);
        $this->nuit($this->jour(60));
        $this->rappelsRecus(3, 1);

        // Les deux réglages de l'entreprise : le délai, et l'option elle-même.
        $liste = collect($this->agirEn($this->administratif)->getJson('/api/parametres')->assertOk()->json())->keyBy('cle');
        $this->assertTrue($liste['rappels_reglement_actifs']['valeur']);
        $this->assertEquals(15, $liste['rappels_reglement_delai_jours']['valeur']);
        $this->agirEn($this->commercial)->putJson('/api/parametres/rappels_reglement_delai_jours', ['valeur' => 5])->assertForbidden();
        $this->agirEn($this->administratif)->putJson('/api/parametres/rappels_reglement_delai_jours', ['valeur' => 'bientôt'])->assertUnprocessable();
        $this->agirEn($this->administratif)->putJson('/api/parametres/rappels_reglement_delai_jours', ['valeur' => 5])->assertOk()->assertJsonPath('valeur', 5);
        [$autre] = $this->marcheSimple(30);
        $recente = (int) $this->emettre($autre, ['type' => 'acompte'])['id'];
        $this->fiche($recente)->assertOk()->assertJsonPath('rappel.prochain_le', $this->jour(5));

        // L'option désactivée : aucun rappel ne part.
        $this->agirEn($this->direction)->putJson('/api/parametres/rappels_reglement_actifs', ['valeur' => false])->assertOk();
        $this->fiche($recente)->assertOk()->assertJsonPath('rappel.suspendu', 'desactive')->assertJsonPath('rappel.prochain_le', null);
        $this->nuit($this->jour(30));
        $this->rappelsRecus(3, 1);
        // L'option réactivée, avec le délai de 5 jours : le rappel part.
        $this->agirEn($this->direction)->putJson('/api/parametres/rappels_reglement_actifs', ['valeur' => true])->assertOk();
        $this->nuit($this->jour(5));
        $this->rappelsRecus(4, 1);
        Notification::assertSentTo($this->administratif, RappelReglement::class, fn (RappelReglement $n): bool => $n->facture->getKey() === $recente && $n->niveau === 1 && $n->jours === 5);
        $this->assertSame(3, $this->journal('reglage_rappels'));

        // Les utilisateurs d'une autre entreprise ne reçoivent rien.
        $ailleurs = $this->creerEntreprise();
        $voisin = $this->creerUtilisateur($ailleurs, 'Administratif');
        $this->nuit($this->jour(60));
        Notification::assertNotSentTo($voisin, RappelReglement::class);
    }

    public function test_les_droits_et_le_cloisonnement(): void
    {
        [$chantier] = $this->marcheSimple(30);
        $facture = (int) $this->emettre($chantier, ['type' => 'acompte'])['id'];
        $paiement = (int) $this->payer($facture, ['montant' => 500, 'mode' => 'especes'])->assertCreated()->json('paiements.0.id');

        // Le Conducteur de travaux voit les paiements, sans écrire. Le Commercial n'a aucun accès.
        $this->fiche($facture, $this->conducteur)->assertOk()
            ->assertJsonCount(1, 'paiements')->assertJsonPath('paiements.0.mode_libelle', 'Espèces')->assertJsonPath('paiements.0.annulable', false)
            ->assertJsonPath('etat_reglement', 'partiel')->assertJsonPath('actions_possibles', []);
        foreach ([$this->conducteur, $this->commercial] as $sansDroit) {
            $this->payer($facture, ['montant' => 10, 'mode' => 'virement'], $sansDroit)->assertForbidden();
            $this->annulerPaiement($paiement, ['motif' => 'Essai'], $sansDroit)->assertForbidden();
            $this->action($facture, 'litige', ['motif' => 'Essai'], $sansDroit)->assertForbidden();
            $this->action($facture, 'litige/lever', [], $sansDroit)->assertForbidden();
        }
        $this->fiche($facture, $this->commercial)->assertForbidden();

        // Une autre entreprise ne voit rien et ne règle rien.
        $ailleurs = $this->creerEntreprise();
        $directionAilleurs = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->payer($facture, ['montant' => 10, 'mode' => 'virement'], $directionAilleurs)->assertNotFound();
        $this->annulerPaiement($paiement, ['motif' => 'Essai'], $directionAilleurs)->assertNotFound();
        $this->action($facture, 'litige', ['motif' => 'Essai'], $directionAilleurs)->assertNotFound();
        $this->action($facture, 'litige/lever', [], $directionAilleurs)->assertNotFound();
        $this->assertSame(0, $this->chez(fn () => Paiement::query()->count(), $ailleurs));
        $this->assertSame(1, $this->chez(fn () => Paiement::query()->count()));

        // La base refuse elle-même : un montant nul, un mode ou un statut inconnu, un paiement annulé sans date,
        // une facture payée sans date de solde, un rappel n° 5, un montant réglé négatif, et l'effacement d'une facture qui a un paiement.
        $refus = [
            'paiements_montant_check' => fn () => DB::table('paiements')->where('id', $paiement)->update(['montant' => 0]),
            'paiements_mode_check' => fn () => DB::table('paiements')->where('id', $paiement)->update(['mode' => 'bitcoin']),
            'paiements_statut_check' => fn () => DB::table('paiements')->where('id', $paiement)->update(['statut' => 'peut_etre']),
            'paiements_annulation_check' => fn () => DB::table('paiements')->where('id', $paiement)->update(['statut' => 'annule']),
            'factures_payee_check' => fn () => DB::table('factures')->where('id', $facture)->update(['statut' => 'payee']),
            'factures_rappel_check' => fn () => DB::table('factures')->where('id', $facture)->update(['rappel_niveau' => 5]),
            'factures_regle_check' => fn () => DB::table('factures')->where('id', $facture)->update(['montant_regle' => -1]),
            'paiements_facture_id_fkey' => fn () => DB::table('factures')->where('id', $facture)->delete(),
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
        $this->postJson("/api/factures/{$facture}/paiements", ['montant' => 10, 'mode' => 'virement'])->assertUnauthorized();
        $this->postJson("/api/paiements/{$paiement}/annuler", ['motif' => 'Essai'])->assertUnauthorized();
        $this->postJson("/api/factures/{$facture}/litige", ['motif' => 'Essai'])->assertUnauthorized();
        $this->postJson("/api/factures/{$facture}/litige/lever")->assertUnauthorized();
    }
}
