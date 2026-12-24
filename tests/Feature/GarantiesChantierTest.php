<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Chantier;
use App\Models\Client;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AlerteGarantie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.15, lot B : les garanties légales (règles du 24 décembre 2026).
 * Parfait achèvement (1 an), bon fonctionnement (2 ans), décennale (10 ans),
 * calculées depuis la date de réception ; alerte interne quand des réserves
 * ne sont pas levées à l'approche de la fin du parfait achèvement.
 */
class GarantiesChantierTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $conducteur;

    private User $administratif;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->conducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $this->administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    private function aujourdhui(): Carbon
    {
        return Carbon::now('Europe/Paris')->startOfDay();
    }

    /** Chantier créé par l'API, dont le conducteur est responsable, puis placé dans un état donné sans passer par les règles. */
    private function chantier(array $etat = []): int
    {
        [$client, $adresse] = $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });
        $id = (int) $this->agirEn($this->conducteur)->postJson('/api/chantiers', [
            'titre' => 'Rénovation de la cuisine', 'client_id' => $client, 'adresse_chantier_id' => $adresse,
            'responsable_id' => $this->conducteur->id,
        ])->assertCreated()->json('id');
        $this->etat($id, $etat);

        return $id;
    }

    private function etat(int $id, array $etat): void
    {
        if ($etat !== []) {
            $this->chez(fn () => Chantier::query()->findOrFail($id)->forceFill($etat)->save());
        }
    }

    /** Une réception avec des réserves non levées, à la date donnée. */
    private function reception(string $date, array $plus = []): array
    {
        return array_merge(['statut' => 'receptionne', 'receptionne_le' => $date, 'reception_avec_reserves' => true, 'reserves' => 'Plinthe à reposer dans l\'entrée', 'reserves_levees_le' => null], $plus);
    }

    /** Le bloc des garanties, lu sur la fiche du chantier. */
    private function garanties(int $id, ?User $lecteur = null): ?array
    {
        return $this->agirEn($lecteur ?? $this->conducteur)->getJson("/api/chantiers/{$id}")->assertOk()->json('garanties');
    }

    /** La commande de nuit, pour le jour donné. */
    private function nuit(string $date): void
    {
        tenancy()->end();
        $this->artisan('chantiers:garanties', ['--date' => $date])->assertSuccessful();
    }

    /** Le nombre d'alertes reçues par le responsable du chantier et par la Direction. */
    private function alertesRecues(int $nombre): void
    {
        foreach ([$this->conducteur, $this->direction] as $destinataire) {
            if ($nombre === 0) {
                Notification::assertNotSentTo($destinataire, AlerteGarantie::class);
            } else {
                Notification::assertSentToTimes($destinataire, AlerteGarantie::class, $nombre);
            }
        }
        Notification::assertNotSentTo($this->administratif, AlerteGarantie::class);
    }

    public function test_les_trois_garanties_se_calculent_depuis_la_reception(): void
    {
        // Sans réception : pas de garantie.
        $id = $this->chantier();
        $this->assertNull($this->garanties($id));

        // Une réception un 29 février, sans réserves : les fins tombent un 28 février.
        $this->etat($id, ['statut' => 'receptionne', 'receptionne_le' => '2024-02-29', 'reception_avec_reserves' => false]);
        $bloc = $this->garanties($id);
        $this->assertSame('2024-02-29', $bloc['debut_le']);
        $this->assertFalse($bloc['reserves_non_levees']);
        $this->assertSame(
            [['parfait_achevement', 'Garantie de parfait achèvement', 1, '2025-02-28'], ['bon_fonctionnement', 'Garantie de bon fonctionnement', 2, '2026-02-28'], ['decennale', 'Garantie décennale', 10, '2034-02-28']],
            array_map(fn (array $g): array => [$g['garantie'], $g['libelle'], $g['duree_ans'], $g['fin_le']], $bloc['liste'])
        );
        // Chaque garantie est en cours jusqu'à sa fin, puis échue ; les jours restants se comptent.
        foreach ($bloc['liste'] as $garantie) {
            $fin = Carbon::parse($garantie['fin_le'], 'Europe/Paris');
            $enCours = $this->aujourdhui()->toDateString() <= $garantie['fin_le'];
            $this->assertSame($enCours ? 'en_cours' : 'echue', $garantie['etat']);
            $this->assertSame($enCours ? (int) round($this->aujourdhui()->diffInDays($fin, false)) : 0, $garantie['jours_restants']);
        }

        // Le dernier jour, la garantie est encore en cours ; le lendemain, elle est échue.
        $hier = $this->aujourdhui()->subDay();
        $this->etat($id, $this->reception($this->aujourdhui()->subYearNoOverflow()->toDateString()));
        $bloc = $this->garanties($id);
        $fin = Carbon::parse($bloc['debut_le'], 'Europe/Paris')->addYearNoOverflow()->toDateString();
        $this->assertSame($fin, $bloc['liste'][0]['fin_le']);
        $this->assertSame($this->aujourdhui()->toDateString() <= $fin ? 'en_cours' : 'echue', $bloc['liste'][0]['etat']);
        $this->assertTrue($bloc['reserves_non_levees']);
        $this->etat($id, $this->reception($hier->copy()->subYearNoOverflow()->subDays(3)->toDateString()));
        $bloc = $this->garanties($id);
        $this->assertSame(['echue', 0, 'en_cours', 'en_cours'], [$bloc['liste'][0]['etat'], $bloc['liste'][0]['jours_restants'], $bloc['liste'][1]['etat'], $bloc['liste'][2]['etat']]);
        $this->assertGreaterThan(300, $bloc['liste'][1]['jours_restants']);

        // Réception il y a cent jours : il reste environ 265 jours de parfait achèvement.
        $this->etat($id, $this->reception($this->aujourdhui()->subDays(100)->toDateString()));
        $bloc = $this->garanties($id);
        $this->assertSame('en_cours', $bloc['liste'][0]['etat']);
        $this->assertContains($bloc['liste'][0]['jours_restants'], [265, 266]);

        // Les réserves levées : le rappel disparaît.
        $this->etat($id, ['reserves_levees_le' => $this->aujourdhui()->subDays(10)->toDateString()]);
        $this->assertFalse($this->garanties($id)['reserves_non_levees']);

        // Tous ceux qui voient le chantier voient ses garanties ; une autre entreprise ne trouve pas le chantier.
        $this->assertSame(3, count($this->garanties($id, $this->administratif)['liste']));
        $this->assertSame(3, count($this->garanties($id, $this->direction)['liste']));
        $this->agirEn($this->creerUtilisateur($this->creerEntreprise(), 'Direction'))->getJson("/api/chantiers/{$id}")->assertNotFound();
    }

    public function test_l_alerte_part_une_fois_quand_des_reserves_ne_sont_pas_levees(): void
    {
        // Réception avec réserves : la garantie de parfait achèvement finit dans cent jours environ.
        $reception = $this->aujourdhui()->addDays(100)->subYearNoOverflow()->toDateString();
        $id = $this->chantier($this->reception($reception));
        $fin = Carbon::parse($reception, 'Europe/Paris')->addYearNoOverflow();
        $jour = fn (int $ecart): string => $fin->copy()->addDays($ecart)->toDateString();

        // Plus de trente jours avant la fin : rien.
        $this->nuit($jour(-31));
        $this->alertesRecues(0);

        // Trente jours avant : l'alerte, au responsable du chantier et à la Direction, à l'écran et par e-mail.
        $this->nuit($jour(-30));
        $this->alertesRecues(1);
        foreach ([$this->conducteur, $this->direction] as $destinataire) {
            Notification::assertSentTo($destinataire, AlerteGarantie::class, fn (AlerteGarantie $n): bool => $n->chantier->getKey() === $id && $n->fin === $fin->toDateString()
                && $n->jours === 30 && $n->via($destinataire) === ['database', 'mail']
                && $n->toArray($destinataire)['evenement'] === 'garantie_alerte' && $n->toArray($destinataire)['client'] === 'MARTIN Claire');
        }
        // Le journal dit que c'est une action du système, avec le nom de sa règle.
        $entree = $this->chez(fn () => Activity::query()->where('event', 'garantie_alerte')->where('subject_id', $id)->firstOrFail());
        $this->assertSame('system', $entree->triggered_by);
        $this->assertSame('garantie_reserves', $entree->automation_rule);
        $this->assertNull($entree->causer_id);
        $this->assertSame($fin->toDateString(), $entree->properties['fin_le']);

        // Les nuits suivantes : rien de plus.
        $this->nuit($jour(-29));
        $this->nuit($jour(0));
        $this->nuit($jour(1));
        $this->alertesRecues(1);

        // La date de réception corrigée : la fin change, l'alerte repart à son heure.
        $corrigee = Carbon::parse($reception, 'Europe/Paris')->addDays(60)->toDateString();
        $this->etat($id, ['receptionne_le' => $corrigee]);
        $nouvelleFin = Carbon::parse($corrigee, 'Europe/Paris')->addYearNoOverflow();
        $this->nuit($nouvelleFin->copy()->subDays(31)->toDateString());
        $this->alertesRecues(1);
        $this->nuit($nouvelleFin->copy()->subDays(10)->toDateString());
        $this->alertesRecues(2);
        Notification::assertSentTo($this->direction, AlerteGarantie::class, fn (AlerteGarantie $n): bool => $n->fin === $nouvelleFin->toDateString() && $n->jours === 10);

        // Pas d'alerte : réserves levées, réception sans réserves, chantier annulé, garantie déjà finie.
        $leve = $this->chantier($this->reception($reception, ['reserves_levees_le' => Carbon::parse($reception, 'Europe/Paris')->addDays(20)->toDateString()]));
        $sans = $this->chantier(['statut' => 'receptionne', 'receptionne_le' => $reception, 'reception_avec_reserves' => false]);
        $annule = $this->chantier($this->reception($reception, ['statut' => 'annule']));
        $fini = $this->chantier($this->reception(Carbon::parse($reception, 'Europe/Paris')->subDays(200)->toDateString()));
        $this->nuit($jour(-5));
        $this->alertesRecues(2);
        foreach ([$leve, $sans, $annule, $fini] as $autre) {
            $this->assertSame(0, $this->chez(fn () => Activity::query()->where('event', 'garantie_alerte')->where('subject_id', $autre)->count()));
        }

        // La commande refuse une date mal écrite.
        $this->artisan('chantiers:garanties', ['--date' => '10/12/2026'])->assertFailed();
        $this->artisan('chantiers:garanties', ['--date' => '2026-02-31'])->assertFailed();
    }
}
