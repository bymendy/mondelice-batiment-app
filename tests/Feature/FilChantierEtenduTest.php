<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Client;
use App\Models\Fournisseur;
use App\Models\Fourniture;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.15, lot E (règles du 25 décembre 2026) : le fil du chantier s'étend
 * aux achats (commandes et stock), au planning, aux pointages et à l'outillage.
 *
 * Distinct : quatre familles de plus. Ordonné : la même liste, du plus récent
 * au plus ancien. En union : le journal pour les lignes écrites, et une ligne
 * par jour pour les heures pointées, sans nommer personne. Chaque famille suit
 * son droit de voir ; les prix d'achat sont retirés pour qui ne les voit pas.
 */
class FilChantierEtenduTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    private Tenant $entreprise;

    private User $direction;

    private User $conducteur;

    private User $autreConducteur;

    private User $administratif;

    private User $commercial;

    private User $salarie;

    private User $macon;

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
        $this->autreConducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $this->administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $this->commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->salarie = $this->creerUtilisateur($this->entreprise, 'Salarié terrain');
        $this->macon = $this->creerUtilisateur($this->entreprise, 'Salarié terrain');
        $this->fournisseur = (int) $this->chez(fn () => Fournisseur::create(['nom' => 'Point P'])->id);
        $this->ciment = (int) $this->chez(fn () => Fourniture::create([
            'fournisseur_id' => $this->fournisseur, 'reference' => 'CIM-35', 'designation' => 'Ciment gris 35 kg', 'unite' => 'sac',
            'prix_achat_ht' => 8, 'prix_vente_ht' => 30, 'prix_vente_saisi' => true,
        ])->id);
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    private function jour(int $jours): string
    {
        return Carbon::now('Europe/Paris')->addDays($jours)->toDateString();
    }

    private function h(int $jours, int $heure): string
    {
        return Carbon::now('Europe/Paris')->addDays($jours)->setTime($heure, 0)->toIso8601String();
    }

    /** Un chantier en cours, dont le conducteur est le responsable. */
    private function chantier(string $titre = 'Rénovation de la cuisine'): int
    {
        [$client, $adresse] = $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });
        $id = (int) $this->agirEn($this->conducteur)->postJson('/api/chantiers', [
            'titre' => $titre, 'client_id' => $client, 'adresse_chantier_id' => $adresse,
        ])->assertCreated()->json('id');
        $this->chez(fn () => DB::table('chantiers')->where('id', $id)->update(['statut' => 'en_cours', 'responsable_id' => $this->conducteur->id]));

        return $id;
    }

    private function fil(int $chantier, array $filtres = [], ?User $lecteur = null): TestResponse
    {
        return $this->agirEn($lecteur ?? $this->direction)->getJson("/api/chantiers/{$chantier}/fil".($filtres === [] ? '' : '?'.http_build_query($filtres)));
    }

    /** Toutes les lignes du fil (100 au plus), pour ce lecteur. */
    private function lignes(int $chantier, ?User $lecteur = null, array $filtres = []): array
    {
        return $this->fil($chantier, array_merge(['par_page' => 100], $filtres), $lecteur)->assertOk()->json('data');
    }

    /** Les familles présentes dans des lignes. */
    private function familles(array $lignes): array
    {
        return array_values(array_unique(array_column($lignes, 'famille')));
    }

    /**
     * Une commande en brouillon pour ce chantier, avec une ligne de ciment.
     *
     * @return array{0: int, 1: int} La commande, sa ligne.
     */
    private function commande(int $chantier): array
    {
        $id = (int) $this->agirEn($this->conducteur)->postJson('/api/commandes-fournisseur', [
            'fournisseur_id' => $this->fournisseur, 'chantier_id' => $chantier,
        ])->assertCreated()->json('id');
        $ligne = (int) $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/lignes", ['fourniture_id' => $this->ciment, 'quantite' => 100])
            ->assertCreated()->json('lignes.0.id');

        return [$id, $ligne];
    }

    private function mouvement(array $corps): TestResponse
    {
        return $this->agirEn($this->conducteur)->postJson('/api/stock/mouvements', $corps);
    }

    private function intervention(int $chantier, User $personne, int $du, int $au): int
    {
        return (int) $this->agirEn($this->conducteur)->postJson('/api/interventions', [
            'chantier_id' => $chantier, 'utilisateur_ids' => [$personne->id],
            'debut_le' => $this->h($du, 8), 'fin_le' => $this->h($au, 17), 'confirmation' => true,
        ])->assertCreated()->json('interventions.0.id');
    }

    /** Un pointage régularisé par la Direction, pour cette personne. */
    private function pointage(int $chantier, User $personne, int $jour, string $debut, string $fin): int
    {
        return (int) $this->agirEn($this->direction)->postJson('/api/pointages', [
            'utilisateur_id' => $personne->id, 'chantier_id' => $chantier, 'jour' => $this->jour($jour), 'debut' => $debut, 'fin' => $fin,
        ])->assertCreated()->json('id');
    }

    private function outil(string $designation = 'Perforateur SDS'): int
    {
        return (int) $this->agirEn($this->conducteur)->postJson('/api/outils', ['designation' => $designation])->assertCreated()->json('id');
    }

    private function evenement(int $outil, string $type, array $corps = []): TestResponse
    {
        return $this->agirEn($this->conducteur)->postJson("/api/outils/{$outil}/evenements", array_merge(['type' => $type], $corps));
    }

    /**
     * Un chantier qui a vécu, côté terrain : une commande passée et reçue, une
     * sortie de stock, une intervention planifiée puis modifiée, des heures
     * pointées sur deux jours (dont une annulée), un outil sorti puis rentré.
     *
     * @return array{0: int, 1: int, 2: int} Le chantier, la commande, l'outil.
     */
    private function chantierDeTerrain(): array
    {
        $chantier = $this->chantier();

        // Achats : la commande, passée puis reçue en partie ; une sortie du stock pour le chantier.
        [$commande, $ligne] = $this->commande($chantier);
        $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$commande}/commander")->assertOk();
        $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$commande}/receptions", ['lignes' => [['ligne_id' => $ligne, 'quantite' => 60]]])->assertCreated();
        // Une réception pour un chantier n'entre pas au stock : le stock est alimenté à part.
        $this->mouvement(['type' => 'entree', 'fourniture_id' => $this->ciment, 'quantite' => 60, 'cout_unitaire_ht' => 8])->assertCreated();
        $this->mouvement(['type' => 'sortie', 'fourniture_id' => $this->ciment, 'quantite' => 30, 'chantier_id' => $chantier, 'motif' => 'Dalle du garage'])->assertCreated();

        // Planning : une intervention, puis son horaire change.
        $intervention = $this->intervention($chantier, $this->salarie, -3, -1);
        $this->agirEn($this->conducteur)->putJson("/api/interventions/{$intervention}", ['fin_le' => $this->h(-1, 16)])->assertOk();

        // Pointages : deux personnes avant-hier (4 h et 3 h 30), une hier (4 h) ; un pointage annulé ne compte pas.
        $this->pointage($chantier, $this->salarie, -2, '08:00', '12:00');
        $this->pointage($chantier, $this->macon, -2, '08:00', '11:30');
        $this->pointage($chantier, $this->salarie, -1, '08:00', '12:00');
        $annule = $this->pointage($chantier, $this->macon, -1, '13:00', '17:00');
        $this->agirEn($this->direction)->postJson("/api/pointages/{$annule}/annuler", ['motif' => 'Erreur de saisie'])->assertOk();

        // Outillage : un outil sort vers le chantier, puis rentre au dépôt.
        $outil = $this->outil();
        $this->evenement($outil, 'sortie', ['chantier_id' => $chantier])->assertCreated();
        $this->evenement($outil, 'retour')->assertCreated();

        return [$chantier, $commande, $outil];
    }

    public function test_le_fil_reunit_les_achats_le_planning_les_pointages_et_l_outillage(): void
    {
        [$chantier, $commande, $outil] = $this->chantierDeTerrain();
        $reponse = $this->fil($chantier, ['par_page' => 100])->assertOk()
            ->assertJsonPath('familles', [
                ['famille' => 'statut', 'libelle' => 'Statut'], ['famille' => 'chantier', 'libelle' => 'Chantier'], ['famille' => 'travaux', 'libelle' => 'Travaux'],
                ['famille' => 'facturation', 'libelle' => 'Facturation'], ['famille' => 'garanties', 'libelle' => 'Garanties'], ['famille' => 'achats', 'libelle' => 'Achats'],
                ['famille' => 'planning', 'libelle' => 'Planning'], ['famille' => 'pointages', 'libelle' => 'Pointages'], ['famille' => 'outillage', 'libelle' => 'Outillage'],
            ])
            ->json();
        $lignes = $reponse['data'];
        $this->assertSame(count($lignes), $reponse['total']);

        // En union : les quatre nouvelles familles sont dans la même liste que le chantier, chaque ligne une seule fois.
        foreach (['chantier', 'achats', 'planning', 'pointages', 'outillage'] as $famille) {
            $this->assertContains($famille, $this->familles($lignes), "Famille « {$famille} » absente du fil.");
        }
        $cles = array_column($lignes, 'cle');
        $this->assertSame(count($lignes), count(array_unique($cles)));

        // Distinct : la famille et l'objet de chaque ligne.
        $de = fn (string $type): array => array_values(array_filter($lignes, fn (array $l): bool => $l['objet']['type'] === $type));
        $commandes = $de('commande');
        $this->assertSame(['achats'], $this->familles($commandes));
        $this->assertSame([$commande], array_values(array_unique(array_column(array_column($commandes, 'objet'), 'id'))));
        $this->assertNotNull($commandes[0]['objet']['numero']);
        foreach (['created', 'statut', 'reception'] as $attendu) {
            $this->assertContains($attendu, array_column($commandes, 'evenement'), "Événement de commande « {$attendu} » absent du fil.");
        }
        $sortie = collect($de('stock'))->firstWhere('evenement', 'stock_sortie');
        $this->assertSame('achats', $sortie['famille']);
        $this->assertEquals(-30.0, $sortie['detail']['quantite']);
        $this->assertArrayHasKey('montant_ht', $sortie['detail']);
        $this->assertSame($this->conducteur->name, $sortie['auteur']['nom']);
        $interventions = $de('intervention');
        $this->assertSame(['planning'], $this->familles($interventions));
        foreach (['created', 'updated'] as $attendu) {
            $this->assertContains($attendu, array_column($interventions, 'evenement'), "Événement de planning « {$attendu} » absent du fil.");
        }
        $outils = $de('outil');
        $this->assertSame(['outillage'], $this->familles($outils));
        // La fiche de l'outil (sa création) ne concerne aucun chantier : seuls ses mouvements sont au fil.
        $this->assertSame(['outil_retour', 'outil_sortie'], array_column($outils, 'evenement'));
        $this->assertSame([$outil, $outil], array_column(array_column($outils, 'objet'), 'id'));
        $this->assertSame('OU-0001', $outils[0]['objet']['numero']);

        // Les pointages : une ligne par jour, un nombre de personnes et un total d'heures, sans nommer personne.
        $pointages = array_values(array_filter($lignes, fn (array $l): bool => $l['famille'] === 'pointages'));
        $this->assertSame(['pointages-'.$this->jour(-1), 'pointages-'.$this->jour(-2)], array_column($pointages, 'cle'));
        $this->assertSame([null, null], array_column($pointages, 'id'));
        $this->assertSame(['pointages_du_jour', 'pointages_du_jour'], array_column($pointages, 'evenement'));
        $this->assertEquals(['jour' => $this->jour(-1), 'personnes' => 1, 'minutes' => 240, 'heures' => 4.0], $pointages[0]['detail']);
        $this->assertEquals(['jour' => $this->jour(-2), 'personnes' => 2, 'minutes' => 450, 'heures' => 7.5], $pointages[1]['detail']);
        $this->assertSame(sprintf('Pointages du %s : 2 personnes, 7 h 30.', Carbon::parse($this->jour(-2))->format('d/m/Y')), $pointages[1]['phrase']);
        $this->assertSame(sprintf('Pointages du %s : 1 personne, 4 h 00.', Carbon::parse($this->jour(-1))->format('d/m/Y')), $pointages[0]['phrase']);
        $this->assertSame(['type' => 'application', 'nom' => 'Application', 'regle' => null, 'declenche_par' => null], $pointages[0]['auteur']);
        $this->assertSame(['type' => 'chantier', 'id' => $chantier], array_intersect_key($pointages[0]['objet'], ['type' => 1, 'id' => 1]));
        $texte = (string) json_encode($pointages);
        $this->assertStringNotContainsString($this->salarie->name, $texte);
        $this->assertStringNotContainsString($this->macon->name, $texte);
        // Le journal des pointages (saisie, annulation) n'est pas recopié au fil.
        $this->assertNotContains('pointage_annule', array_column($lignes, 'evenement'));

        // Ordonné : du plus récent au plus ancien. Les heures d'hier et d'avant-hier viennent après ce qui a été écrit aujourd'hui.
        $dates = array_column($lignes, 'date');
        $this->assertSame($dates, collect($dates)->sortDesc()->values()->all());
        $this->assertSame(['pointages', 'pointages'], array_column(array_slice($lignes, -2), 'famille'));
        $journal = array_values(array_filter(array_column($lignes, 'id')));
        $tries = $journal;
        rsort($tries);
        $this->assertSame($tries, $journal);

        // Le filtre par famille.
        $this->assertSame(['pointages'], $this->familles($this->lignes($chantier, null, ['famille' => 'pointages'])));
        $this->assertEqualsCanonicalizing(['achats', 'outillage'], $this->familles($this->lignes($chantier, null, ['famille' => 'achats,outillage'])));
        $this->assertNotContains('pointages', $this->familles($this->lignes($chantier, null, ['famille' => ['planning', 'chantier']])));

        // Les pages suivent le même ordre, lignes du journal et lignes de pointages mêlées.
        $pages = [];
        for ($page = 1; $page <= (int) ceil(count($lignes) / 4); $page++) {
            $pages = array_merge($pages, array_column($this->fil($chantier, ['par_page' => 4, 'page' => $page])->assertOk()->assertJsonPath('total', count($lignes))->json('data'), 'cle'));
        }
        $this->assertSame($cles, $pages);

        // Le fil d'un autre chantier ne contient rien de celui-ci.
        $autre = $this->chantier('Extension du garage');
        $ailleurs = $this->lignes($autre);
        $this->assertSame([], array_values(array_intersect($cles, array_column($ailleurs, 'cle'))));
        $this->assertSame([], array_values(array_intersect(['achats', 'planning', 'pointages', 'outillage'], $this->familles($ailleurs))));
    }

    public function test_chaque_nouvelle_famille_suit_son_droit_de_voir(): void
    {
        [$chantier] = $this->chantierDeTerrain();
        $noms = fn (User $lecteur): array => array_column($this->fil($chantier, [], $lecteur)->assertOk()->json('familles'), 'famille');

        // Le conducteur responsable du chantier voit tout, comme la Direction.
        $this->assertSame(['statut', 'chantier', 'travaux', 'facturation', 'garanties', 'achats', 'planning', 'pointages', 'outillage'], $noms($this->conducteur));
        $this->assertContains('pointages', $this->familles($this->lignes($chantier, $this->conducteur)));

        // Les pointages suivent la règle de la fiche du chantier : un autre conducteur, l'Administratif et le Commercial ne les voient pas.
        $this->assertSame(['statut', 'chantier', 'travaux', 'facturation', 'garanties', 'achats', 'planning', 'outillage'], $noms($this->autreConducteur));
        $this->assertSame(['statut', 'chantier', 'travaux', 'facturation', 'garanties', 'achats', 'planning', 'outillage'], $noms($this->administratif));
        foreach ([$this->autreConducteur, $this->administratif, $this->commercial] as $lecteur) {
            $this->assertNotContains('pointages', $this->familles($this->lignes($chantier, $lecteur)));
            $this->assertSame([], $this->lignes($chantier, $lecteur, ['famille' => 'pointages']));
        }

        // Le Commercial voit le planning ; pas les achats, ni l'outillage (réglage désactivé par défaut pour son rôle).
        $this->assertSame(['statut', 'chantier', 'garanties', 'planning'], $noms($this->commercial));
        $duCommercial = $this->lignes($chantier, $this->commercial);
        $this->assertContains('planning', $this->familles($duCommercial));
        $this->assertSame([], array_values(array_intersect(['achats', 'outillage', 'pointages'], $this->familles($duCommercial))));
        $this->assertSame([], $this->lignes($chantier, $this->commercial, ['famille' => 'achats,outillage']));

        // L'outillage suit ses réglages : la Direction retire au rôle Conducteur de travaux le droit de le voir
        // et celui de le gérer (qui gère voit).
        $this->agirEn($this->direction)->putJson('/api/parametres/outillage_voir_conducteur', ['valeur' => false])->assertOk();
        $this->assertContains('outillage', $noms($this->conducteur));
        $this->agirEn($this->direction)->putJson('/api/parametres/outillage_gerer_conducteur', ['valeur' => false])->assertOk();
        $this->assertNotContains('outillage', $noms($this->conducteur));
        $this->assertNotContains('outillage', $this->familles($this->lignes($chantier, $this->conducteur)));
        $this->assertContains('outillage', $this->familles($this->lignes($chantier, $this->direction)));

        // Les prix d'achat : montrés à qui les voit, retirés du détail pour les autres.
        $sortie = fn (User $lecteur): array => collect($this->lignes($chantier, $lecteur, ['famille' => 'achats']))->firstWhere('evenement', 'stock_sortie');
        $this->assertArrayHasKey('cout_unitaire_ht', $sortie($this->administratif)['detail']);
        Role::where('name', 'Administratif')->where('guard_name', 'web')->firstOrFail()->revokePermissionTo('bibliotheque.voir_prix_achat');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $sansPrix = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $masquee = $sortie($sansPrix);
        $this->assertArrayNotHasKey('cout_unitaire_ht', $masquee['detail']);
        $this->assertArrayNotHasKey('montant_ht', $masquee['detail']);
        $this->assertEquals(-30.0, $masquee['detail']['quantite']);

        // Sans le droit de voir le stock, les mouvements de stock disparaissent ; les commandes restent.
        Role::where('name', 'Administratif')->where('guard_name', 'web')->firstOrFail()->revokePermissionTo('stock.voir');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $sansStock = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $achats = $this->lignes($chantier, $sansStock, ['famille' => 'achats']);
        $this->assertNotContains('stock', array_column(array_column($achats, 'objet'), 'type'));
        $this->assertContains('commande', array_column(array_column($achats, 'objet'), 'type'));

        // Le Salarié terrain ne voit pas les chantiers : refus. Une autre entreprise ne trouve pas le chantier.
        $this->fil($chantier, [], $this->salarie)->assertForbidden();
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->fil($chantier, [], $etranger)->assertNotFound();
    }

    public function test_ce_qui_change_de_chantier_et_ce_qui_est_supprime(): void
    {
        $chantier = $this->chantier();
        $autre = $this->chantier('Extension du garage');
        $types = fn (int $id, string $famille): array => array_column($this->lignes($id, null, ['famille' => $famille]), 'evenement');

        // Une commande en brouillon change de chantier : ses lignes suivent son chantier actuel.
        [$commande] = $this->commande($chantier);
        $this->assertContains('created', $types($chantier, 'achats'));
        $this->agirEn($this->conducteur)->putJson("/api/commandes-fournisseur/{$commande}", ['chantier_id' => $autre])->assertOk();
        $this->assertSame([], $types($chantier, 'achats'));
        $this->assertContains('created', $types($autre, 'achats'));
        $this->assertContains('updated', $types($autre, 'achats'));
        // Supprimée, elle reste au fil de son dernier chantier, avec son numéro.
        $this->agirEn($this->conducteur)->deleteJson("/api/commandes-fournisseur/{$commande}")->assertSuccessful();
        $supprimee = collect($this->lignes($autre, null, ['famille' => 'achats']))->firstWhere('evenement', 'deleted');
        $this->assertSame('commande', $supprimee['objet']['type']);
        $this->assertNotNull($supprimee['objet']['numero']);

        // Une intervention change de chantier : l'ancien chantier garde sa planification et son départ ;
        // le nouveau la suit entièrement.
        $intervention = $this->intervention($chantier, $this->salarie, 5, 6);
        $this->agirEn($this->conducteur)->putJson("/api/interventions/{$intervention}", ['chantier_id' => $autre])->assertOk();
        $this->agirEn($this->conducteur)->putJson("/api/interventions/{$intervention}", ['fin_le' => $this->h(6, 16)])->assertOk();
        $this->assertSame(['updated', 'created'], $types($chantier, 'planning'));
        $this->assertSame(['updated', 'updated', 'created'], $types($autre, 'planning'));
        $deplacement = $this->chez(fn () => Activity::query()->where('event', 'updated')->where('description', 'Intervention modifiée.')->orderBy('id')->first());
        $this->assertEquals($autre, $deplacement->properties['chantier_id']);
        $this->assertEquals($chantier, $deplacement->properties['chantier_avant_id']);
        // Supprimée, elle reste au fil.
        $this->agirEn($this->conducteur)->deleteJson("/api/interventions/{$intervention}")->assertSuccessful();
        $this->assertContains('deleted', $types($autre, 'planning'));
        $this->assertSame(['updated', 'created'], $types($chantier, 'planning'));

        // Un outil sur le chantier : sa panne et son retour sont au fil de ce chantier, pas à celui d'un autre.
        $outil = $this->outil();
        $this->evenement($outil, 'sortie', ['chantier_id' => $chantier])->assertCreated();
        $this->evenement($outil, 'panne', ['note' => 'Mandrin bloqué'])->assertCreated();
        $this->evenement($outil, 'retour')->assertCreated();
        $this->assertSame(['outil_retour', 'outil_panne', 'outil_sortie'], $types($chantier, 'outillage'));
        $this->assertSame([], $types($autre, 'outillage'));
        $retour = $this->chez(fn () => Activity::query()->where('event', 'outil_retour')->sole());
        $this->assertNull($retour->properties['chantier_id']);
        $this->assertEquals($chantier, $retour->properties['chantier_avant_id']);
        // Rentré au dépôt, ce qui lui arrive ensuite ne concerne plus le chantier.
        $this->evenement($outil, 'remise_en_service')->assertCreated();
        $this->assertSame(['outil_retour', 'outil_panne', 'outil_sortie'], $types($chantier, 'outillage'));

        // Un jour dont tous les pointages sont annulés n'a pas de ligne.
        $seul = $this->pointage($chantier, $this->salarie, -1, '08:00', '12:00');
        $this->assertSame(['pointages_du_jour'], $types($chantier, 'pointages'));
        $this->agirEn($this->direction)->postJson("/api/pointages/{$seul}/annuler", ['motif' => 'Erreur de saisie'])->assertOk();
        $this->assertSame([], $types($chantier, 'pointages'));
    }
}
