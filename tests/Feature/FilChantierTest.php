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
 * Tâche 3.15, lot D : le fil du chantier (règles du 25 décembre 2026).
 * Une seule liste, ordonnée, qui réunit le journal du chantier, de ses
 * situations et de ses factures ; cinq familles ; chaque famille suit son
 * droit de voir.
 */
class FilChantierTest extends TestCase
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

    /** Une page du fil, lue par la Direction sauf mention contraire. */
    private function fil(int $chantier, array $filtres = [], ?User $lecteur = null): TestResponse
    {
        return $this->agirEn($lecteur ?? $this->direction)->getJson("/api/chantiers/{$chantier}/fil".($filtres === [] ? '' : '?'.http_build_query($filtres)));
    }

    /** Toutes les lignes du fil (100 au plus), pour ce lecteur. */
    private function lignes(int $chantier, ?User $lecteur = null, array $filtres = []): array
    {
        return $this->fil($chantier, array_merge(['par_page' => 100], $filtres), $lecteur)->assertOk()->json('data');
    }

    /**
     * Un chantier qui a vécu : fiche modifiée, situation validée, facture émise
     * et payée en partie, statut changé, caution notée. Rend [chantier, facture, numéro de la facture].
     */
    private function chantierVecu(): array
    {
        [$chantier, , $carrelage] = $this->marcheSimple(null, 5);
        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$chantier}", ['titre' => 'Rénovation complète', 'notes' => 'Code du portail : ZX81Q'])->assertOk();
        $situation = $this->situationValidee($chantier, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]]);
        $facture = $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $situation]);
        $this->payer((int) $facture['id'], ['montant' => 1000, 'mode' => 'virement'])->assertCreated();
        $this->agirEn($this->conducteur)->postJson("/api/chantiers/{$chantier}/statut", ['statut' => 'en_pause', 'motif' => 'Congés du client'])->assertOk();
        $this->agirEn($this->administratif)->putJson("/api/chantiers/{$chantier}/retenue-garantie", ['forme' => 'caution', 'caution_reference' => 'CIC, caution n° 2026-118'])->assertOk();

        return [$chantier, (int) $facture['id'], (string) $facture['numero']];
    }

    public function test_le_fil_reunit_le_journal_du_chantier_de_ses_situations_et_de_ses_factures(): void
    {
        [$chantier, $facture, $numero] = $this->chantierVecu();
        $reponse = $this->fil($chantier, ['par_page' => 100])->assertOk()
            ->assertJsonPath('chantier.id', $chantier)
            ->assertJsonPath('familles', [
                ['famille' => 'statut', 'libelle' => 'Statut'], ['famille' => 'chantier', 'libelle' => 'Chantier'], ['famille' => 'travaux', 'libelle' => 'Travaux'],
                ['famille' => 'facturation', 'libelle' => 'Facturation'], ['famille' => 'garanties', 'libelle' => 'Garanties'], ['famille' => 'achats', 'libelle' => 'Achats'],
                ['famille' => 'planning', 'libelle' => 'Planning'], ['famille' => 'pointages', 'libelle' => 'Pointages'], ['famille' => 'outillage', 'libelle' => 'Outillage'],
            ])
            ->json();
        $lignes = $reponse['data'];
        $this->assertSame(count($lignes), $reponse['total']);

        // En union : les cinq familles sont dans la même liste, et chaque événement y est une seule fois.
        $this->assertEqualsCanonicalizing(['statut', 'chantier', 'travaux', 'facturation', 'garanties'], array_values(array_unique(array_column($lignes, 'famille'))));
        $evenements = array_column($lignes, 'evenement');
        foreach (['created', 'updated', 'situation_creee', 'situation_modifiee', 'situation_validee', 'facture_creee', 'facture_validee', 'paiement_enregistre', 'statut', 'retenue_forme'] as $attendu) {
            $this->assertContains($attendu, $evenements, "Événement « {$attendu} » absent du fil.");
        }
        $this->assertSame(1, collect($lignes)->filter(fn (array $l): bool => $l['evenement'] === 'statut' && ($l['detail']['vers'] ?? null) === 'en_pause')->count());
        $this->assertSame(count($lignes), count(array_unique(array_column($lignes, 'id'))));

        // Ordonné : du plus récent au plus ancien.
        $ids = array_column($lignes, 'id');
        $tries = $ids;
        rsort($tries);
        $this->assertSame($tries, $ids);
        $dates = array_column($lignes, 'date');
        $this->assertSame($dates, collect($dates)->sortDesc()->values()->all());

        // Distinct : la famille de chaque événement.
        $familles = collect($lignes)->mapWithKeys(fn (array $l): array => [$l['evenement'] => $l['famille']]);
        $this->assertSame(
            ['chantier', 'chantier', 'travaux', 'facturation', 'facturation', 'statut', 'garanties'],
            [$familles['created'], $familles['updated'], $familles['situation_validee'], $familles['facture_validee'], $familles['paiement_enregistre'], $familles['statut'], $familles['retenue_forme']]
        );

        // Compréhensible : la dernière ligne écrite est la caution. Qui, quoi, sur quel objet.
        $caution = $lignes[0];
        $this->assertSame(['garanties', 'Garanties', 'retenue_forme'], [$caution['famille'], $caution['famille_libelle'], $caution['evenement']]);
        $this->assertSame(['type' => 'personne', 'nom' => $this->administratif->name, 'regle' => null, 'declenche_par' => null], $caution['auteur']);
        $this->assertSame('chantier', $caution['objet']['type']);
        $this->assertSame($chantier, $caution['objet']['id']);
        $this->assertStringStartsWith('CH', (string) $caution['objet']['numero']);
        $this->assertStringContainsString('caution', $caution['phrase']);
        $this->assertSame('caution', $caution['detail']['forme']);
        $this->assertNotNull($caution['date']);

        // Le paiement : rangé sous la facture, avec son numéro et son montant.
        $paiement = collect($lignes)->firstWhere('evenement', 'paiement_enregistre');
        $this->assertSame(['type' => 'facture', 'id' => $facture, 'numero' => $numero], $paiement['objet']);
        $this->assertStringContainsString($numero, $paiement['phrase']);
        $this->assertEqualsWithDelta(1000, $paiement['detail']['montant'], 0.0001);
        $this->assertSame($this->administratif->name, $paiement['auteur']['nom']);

        // Le changement de statut : avec son motif.
        $statut = collect($lignes)->first(fn (array $l): bool => $l['evenement'] === 'statut' && ($l['detail']['vers'] ?? null) === 'en_pause');
        $this->assertSame(['en_cours', 'en_pause', 'Congés du client'], [$statut['detail']['de'], $statut['detail']['vers'], $statut['detail']['motif']]);
        $this->assertSame($this->conducteur->name, $statut['auteur']['nom']);

        // La situation : rangée sous la situation, avec son numéro.
        $situation = collect($lignes)->firstWhere('evenement', 'situation_validee');
        $this->assertSame('situation', $situation['objet']['type']);
        $this->assertEquals(1, $situation['objet']['numero']);

        // Les notes internes restent masquées : le fil dit qu'elles ont changé, sans les recopier.
        $modification = collect($lignes)->firstWhere('evenement', 'updated');
        $this->assertSame(['modifiees' => true], $modification['detail']['changements']['notes']);
        $this->assertStringNotContainsString('ZX81Q', (string) json_encode($lignes));

        // Le filtre par famille : une famille, ou plusieurs.
        $this->assertSame(['facturation'], array_values(array_unique(array_column($this->lignes($chantier, null, ['famille' => 'facturation']), 'famille'))));
        $this->assertEqualsCanonicalizing(['statut', 'travaux'], array_values(array_unique(array_column($this->lignes($chantier, null, ['famille' => 'statut,travaux']), 'famille'))));
        $this->assertEqualsCanonicalizing(['chantier', 'garanties'], array_values(array_unique(array_column($this->lignes($chantier, null, ['famille' => ['chantier', 'garanties']]), 'famille'))));
        $this->fil($chantier, ['famille' => 'paiements'])->assertUnprocessable()->assertJsonValidationErrors('famille.0');

        // Les pages : 25 lignes par défaut, 100 au plus.
        $this->fil($chantier)->assertOk()->assertJsonPath('per_page', 25);
        $this->fil($chantier, ['par_page' => 500])->assertOk()->assertJsonPath('per_page', 100);
        $premiere = $this->fil($chantier, ['par_page' => 2])->assertOk()->assertJsonPath('total', count($lignes))->assertJsonCount(2, 'data')->json('data');
        $seconde = $this->fil($chantier, ['par_page' => 2, 'page' => 2])->assertOk()->assertJsonCount(2, 'data')->json('data');
        $this->assertSame(array_slice($ids, 0, 4), array_merge(array_column($premiere, 'id'), array_column($seconde, 'id')));

        // Le fil d'un autre chantier ne contient rien de celui-ci.
        [$autre] = $this->marcheSimple(null, 0);
        $this->assertSame([], array_values(array_intersect($ids, array_column($this->lignes($autre), 'id'))));
        $this->assertNotContains('paiement_enregistre', array_column($this->lignes($autre), 'evenement'));
    }

    public function test_chaque_famille_suit_son_droit_de_voir(): void
    {
        [$chantier] = $this->chantierVecu();
        // Une réception avec réserves, puis la nuit : l'alerte des garanties légales, écrite par l'application.
        $reception = Carbon::now('Europe/Paris')->addDays(10)->subYearNoOverflow()->toDateString();
        $this->chez(fn () => DB::table('chantiers')->where('id', $chantier)->update(['receptionne_le' => $reception, 'reception_avec_reserves' => true, 'reserves' => 'Plinthe à reposer']));
        tenancy()->end();
        $this->artisan('chantiers:garanties', ['--date' => $this->jour(0)])->assertSuccessful();

        // La Direction, l'Administratif et le Conducteur voient les cinq familles.
        foreach ([$this->direction, $this->administratif, $this->conducteur] as $lecteur) {
            $this->assertEqualsCanonicalizing(['statut', 'chantier', 'travaux', 'facturation', 'garanties'], array_values(array_unique(array_column($this->lignes($chantier, $lecteur), 'famille'))));
        }

        // Le Commercial voit le chantier, pas ses situations ni ses factures : ni travaux, ni facturation, ni retenue de garantie.
        $reponse = $this->fil($chantier, ['par_page' => 100], $this->commercial)->assertOk()
            ->assertJsonPath('familles', [['famille' => 'statut', 'libelle' => 'Statut'], ['famille' => 'chantier', 'libelle' => 'Chantier'], ['famille' => 'garanties', 'libelle' => 'Garanties'], ['famille' => 'planning', 'libelle' => 'Planning']])
            ->json('data');
        $this->assertEqualsCanonicalizing(['statut', 'chantier', 'garanties'], array_values(array_unique(array_column($reponse, 'famille'))));
        $evenements = array_column($reponse, 'evenement');
        $this->assertContains('garantie_alerte', $evenements);
        foreach (['retenue_forme', 'paiement_enregistre', 'facture_validee', 'situation_validee'] as $interdit) {
            $this->assertNotContains($interdit, $evenements);
        }
        // Demander une famille qu'il ne voit pas ne lui montre rien.
        $this->assertSame([], $this->lignes($chantier, $this->commercial, ['famille' => 'facturation']));
        $this->assertSame([], $this->lignes($chantier, $this->commercial, ['famille' => 'travaux']));
        $this->assertSame(['garantie_alerte'], array_column($this->lignes($chantier, $this->commercial, ['famille' => 'garanties']), 'evenement'));

        // Une action du système : pas d'auteur humain, le nom de sa règle.
        $alerte = collect($this->lignes($chantier))->firstWhere('evenement', 'garantie_alerte');
        $this->assertSame(['type' => 'application', 'nom' => 'Application', 'regle' => 'garantie_reserves', 'declenche_par' => null], $alerte['auteur']);
        $this->assertSame('garanties', $alerte['famille']);

        // Sans le droit de voir les chantiers : refus. Une autre entreprise ne trouve pas le chantier.
        foreach (['Salarié terrain', 'Ressources Humaines'] as $role) {
            $this->fil($chantier, [], $this->creerUtilisateur($this->entreprise, $role))->assertForbidden();
        }
        $this->fil($chantier, [], $this->creerUtilisateur($this->creerEntreprise(), 'Direction'))->assertNotFound();

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/chantiers/{$chantier}/fil")->assertUnauthorized();
    }

    public function test_le_fil_garde_les_actions_du_systeme_et_les_objets_supprimes(): void
    {
        // Un marché facturé en entier, réceptionné : le dernier paiement solde le chantier tout seul.
        [$chantier] = $this->marcheSimple(null, 0);
        $facture = $this->emettre($chantier, ['type' => 'situation', 'situation_id' => $this->situationValidee($chantier, ['tout' => 100])]);
        $this->chez(fn () => DB::table('chantiers')->where('id', $chantier)->update(['statut' => 'receptionne', 'receptionne_le' => $this->jour(0)]));
        $this->payer((int) $facture['id'], ['montant' => 11600, 'mode' => 'virement'])->assertCreated()->assertJsonPath('statut', 'payee');

        // Le passage à « Soldé » est noté « Application », avec la personne dont le paiement l'a déclenché.
        $lignes = $this->lignes($chantier);
        $solde = collect($lignes)->firstWhere('evenement', 'statut');
        $this->assertSame(['type' => 'application', 'nom' => 'Application', 'regle' => 'cloture_financiere', 'declenche_par' => $this->administratif->name], $solde['auteur']);
        $this->assertSame(['receptionne', 'solde', 'Tout est payé.'], [$solde['detail']['de'], $solde['detail']['vers'], $solde['detail']['motif']]);
        $this->assertArrayNotHasKey('declenche_par', $solde['detail']);
        // Il est écrit après le paiement : il est donc au-dessus de lui dans le fil.
        $evenements = array_column($lignes, 'evenement');
        $this->assertLessThan(array_search('paiement_enregistre', $evenements, true), array_search('statut', $evenements, true));

        // Un rappel de règlement, écrit la nuit sur une facture impayée, est dans le fil du chantier.
        [$impaye] = $this->marcheSimple(null, 0);
        $due = $this->emettre($impaye, ['type' => 'situation', 'situation_id' => $this->situationValidee($impaye, ['tout' => 100])]);
        $this->nuit($this->jour(15));
        $rappel = collect($this->lignes($impaye))->firstWhere('evenement', 'rappel_reglement');
        $this->assertNotNull($rappel);
        $this->assertSame(['facturation', 'application', 'facture_rappel'], [$rappel['famille'], $rappel['auteur']['type'], $rappel['auteur']['regle']]);
        $this->assertSame(['type' => 'facture', 'id' => (int) $due['id'], 'numero' => (string) $due['numero']], $rappel['objet']);
        $this->assertNotContains('rappel_reglement', array_column($this->lignes($chantier), 'evenement'));

        // Une facture en brouillon supprimée, une situation en préparation supprimée : leurs lignes restent.
        [$efface, , $carrelage] = $this->marcheSimple(null, 0);
        $situation = $this->situationValidee($efface, ['lignes' => [['ligne_devis_id' => $carrelage, 'pourcentage' => 50]]]);
        $brouillon = (int) $this->preparer($efface, ['type' => 'situation', 'situation_id' => $situation])->assertCreated()->json('id');
        $this->agirEn($this->administratif)->deleteJson("/api/factures/{$brouillon}")->assertSuccessful();
        $ouverte = (int) $this->agirEn($this->conducteur)->postJson("/api/chantiers/{$efface}/situations")->assertCreated()->json('id');
        $this->agirEn($this->conducteur)->deleteJson("/api/situations/{$ouverte}")->assertSuccessful();
        $lignes = $this->lignes($efface);
        $supprimee = collect($lignes)->firstWhere('evenement', 'facture_supprimee');
        $this->assertSame(['facturation', 'facture', $brouillon, null], [$supprimee['famille'], $supprimee['objet']['type'], $supprimee['objet']['id'], $supprimee['objet']['numero']]);
        $this->assertContains('facture_creee', array_column($lignes, 'evenement'));
        $retiree = collect($lignes)->firstWhere('evenement', 'situation_supprimee');
        $this->assertSame(['travaux', 'situation', $ouverte], [$retiree['famille'], $retiree['objet']['type'], $retiree['objet']['id']]);

        // Le journal reste en écriture seule : lire le fil n'y écrit rien.
        $avant = $this->chez(fn () => Activity::query()->count());
        $this->lignes($efface);
        $this->assertSame($avant, $this->chez(fn () => Activity::query()->count()));
    }
}
