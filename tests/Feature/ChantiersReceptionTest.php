<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Chantier;
use App\Models\Client;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.8, lot C2 bis : correction d'une réception enregistrée (règles du
 * 11 décembre 2026). La date de réception fait démarrer les garanties : elle
 * se corrige avec un motif, et la correction est journalisée.
 */
class ChantiersReceptionTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $conducteur;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->conducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    /**
     * Chantier créé par l'API, puis placé dans un état donné sans passer par les règles.
     */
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
        if ($etat !== []) {
            $this->chez(fn () => Chantier::query()->findOrFail($id)->forceFill($etat)->save());
        }

        return $id;
    }

    /** Chantier réceptionné le 10 janvier 2026, sans réserves ; travaux du 5 au 9 janvier. */
    private function receptionne(array $plus = []): int
    {
        return $this->chantier(array_merge([
            'statut' => 'receptionne', 'debut_reel_le' => '2026-01-05', 'fin_reelle_le' => '2026-01-09',
            'receptionne_le' => '2026-01-10', 'reception_avec_reserves' => false, 'reserves' => null,
        ], $plus));
    }

    private function corriger(int $id, array $corps, ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->putJson("/api/chantiers/{$id}/reception", $corps);
    }

    private function corrections(int $id): \Illuminate\Support\Collection
    {
        return $this->chez(fn () => Activity::query()->where('event', 'reception_corrigee')->where('subject_id', $id)->orderBy('id')->get());
    }

    public function test_une_reception_se_corrige_avec_un_motif_et_la_correction_est_journalisee(): void
    {
        $id = $this->receptionne();

        // La date et les réserves, d'un coup. Le statut ne change pas.
        $this->corriger($id, [
            'motif' => 'Erreur de saisie : la réception a eu lieu le 8', 'date_reception' => '2026-01-09',
            'reserves' => true, 'reserves_texte' => 'Plinthe à reposer dans l\'entrée',
        ])->assertOk()
            ->assertJsonPath('statut', 'receptionne')
            ->assertJsonPath('receptionne_le', '2026-01-09')
            ->assertJsonPath('reception_avec_reserves', true)
            ->assertJsonPath('reserves', 'Plinthe à reposer dans l\'entrée');

        $journal = $this->corrections($id);
        $this->assertCount(1, $journal);
        $this->assertSame($this->conducteur->id, (int) $journal[0]->causer_id);
        $this->assertSame('Erreur de saisie : la réception a eu lieu le 8', $journal[0]->properties['motif']);
        $this->assertSame(['avant' => '2026-01-10', 'apres' => '2026-01-09'], $journal[0]->properties['changements']['receptionne_le']);
        $this->assertSame(['avant' => false, 'apres' => true], $journal[0]->properties['changements']['reception_avec_reserves']);
        $this->assertSame(['avant' => null, 'apres' => 'Plinthe à reposer dans l\'entrée'], $journal[0]->properties['changements']['reserves']);

        // Un seul champ : seul ce champ est journalisé. La Direction corrige aussi.
        $this->corriger($id, ['motif' => 'Texte précisé', 'reserves_texte' => 'Plinthe et joint de l\'évier'], $this->direction)->assertOk()
            ->assertJsonPath('reserves', 'Plinthe et joint de l\'évier')->assertJsonPath('receptionne_le', '2026-01-09');
        $journal = $this->corrections($id);
        $this->assertCount(2, $journal);
        $this->assertSame(['reserves'], array_keys($journal[1]->properties['changements']));

        // Sans changement : rien n'est écrit.
        $this->corriger($id, ['motif' => 'Rien à changer', 'date_reception' => '2026-01-09', 'reserves' => true])->assertOk();
        $this->assertCount(2, $this->corrections($id));

        // Revenir à « sans réserves » efface leur texte.
        $this->corriger($id, ['motif' => 'La réserve était sur un autre chantier', 'reserves' => false])->assertOk()
            ->assertJsonPath('reception_avec_reserves', false)->assertJsonPath('reserves', null);
        $this->assertCount(3, $this->corrections($id));

        // Un chantier soldé ou clos se corrige aussi : les garanties courent toujours.
        $clos = $this->receptionne(['statut' => 'clos']);
        $this->corriger($clos, ['motif' => 'Date du procès-verbal', 'date_reception' => '2026-01-12'])->assertOk()
            ->assertJsonPath('receptionne_le', '2026-01-12')->assertJsonPath('statut', 'clos');
    }

    public function test_les_controles_d_une_correction(): void
    {
        $id = $this->receptionne();

        // Le motif est obligatoire.
        $this->corriger($id, ['date_reception' => '2026-01-09'])->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->corriger($id, ['motif' => '   ', 'date_reception' => '2026-01-09'])->assertUnprocessable()->assertJsonValidationErrors('motif');
        // La date : ni dans le futur, ni avant le début des travaux, et c'est une date.
        $this->corriger($id, ['motif' => 'Erreur', 'date_reception' => '2999-01-01'])->assertUnprocessable()->assertJsonValidationErrors('date_reception');
        $this->corriger($id, ['motif' => 'Erreur', 'date_reception' => '2026-01-02'])->assertUnprocessable()->assertJsonValidationErrors('date_reception');
        $this->corriger($id, ['motif' => 'Erreur', 'date_reception' => 'hier'])->assertUnprocessable()->assertJsonValidationErrors('date_reception');
        // Des réserves sans texte.
        $this->corriger($id, ['motif' => 'Erreur', 'reserves' => true])->assertUnprocessable()->assertJsonValidationErrors('reserves_texte');
        $this->corriger($id, ['motif' => 'Erreur', 'reserves' => true, 'reserves_texte' => '  '])->assertUnprocessable()->assertJsonValidationErrors('reserves_texte');
        $this->assertCount(0, $this->corrections($id));
        $this->assertSame('2026-01-10', $this->chez(fn () => Chantier::query()->findOrFail($id)->receptionne_le->toDateString()));

        // Réserves déjà levées : la réception ne passe pas après la levée, et ne devient pas « sans réserves ».
        $leve = $this->receptionne(['reception_avec_reserves' => true, 'reserves' => 'Plinthe à reposer', 'reserves_levees_le' => '2026-02-03']);
        $this->corriger($leve, ['motif' => 'Erreur', 'date_reception' => '2026-02-04'])->assertUnprocessable()->assertJsonValidationErrors('date_reception');
        $this->corriger($leve, ['motif' => 'Erreur', 'reserves' => false])->assertUnprocessable()->assertJsonValidationErrors('reserves');
        $this->corriger($leve, ['motif' => 'Erreur', 'reserves_texte' => ''])->assertUnprocessable()->assertJsonValidationErrors('reserves_texte');
        $this->corriger($leve, ['motif' => 'Date du procès-verbal', 'date_reception' => '2026-02-03'])->assertOk()
            ->assertJsonPath('receptionne_le', '2026-02-03')->assertJsonPath('reserves_levees_le', '2026-02-03');

        // Un chantier qui n'est pas réceptionné n'a rien à corriger.
        $this->corriger($this->chantier(), ['motif' => 'Erreur', 'date_reception' => '2026-01-09'])->assertUnprocessable()->assertJsonValidationErrors('chantier');
        $this->corriger($this->chantier(['statut' => 'termine']), ['motif' => 'Erreur', 'reserves' => false])->assertUnprocessable()->assertJsonValidationErrors('chantier');
    }

    public function test_les_droits_et_le_cloisonnement(): void
    {
        $id = $this->receptionne();
        $corps = ['motif' => 'Erreur de saisie', 'date_reception' => '2026-01-09'];

        foreach (['Commercial', 'Administratif', 'Salarié terrain', 'Ressources Humaines'] as $role) {
            $utilisateur = $this->creerUtilisateur($this->entreprise, $role);
            $this->corriger($id, $corps, $utilisateur)->assertForbidden();
        }

        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->corriger($id, $corps, $etranger)->assertNotFound();

        $this->assertCount(0, $this->corrections($id));
        $this->assertSame('2026-01-10', $this->chez(fn () => Chantier::query()->findOrFail($id)->receptionne_le->toDateString()));

        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->putJson("/api/chantiers/{$id}/reception", $corps)->assertUnauthorized();
    }
}
