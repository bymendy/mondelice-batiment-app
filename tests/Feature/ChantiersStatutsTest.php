<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Chantier;
use App\Models\ChantierStatut;
use App\Models\Client;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Chantiers\ChangementStatutChantier;
use App\Services\Chantiers\StatutsChantier;
use App\Services\Devis\AutomatisationsDevis;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.8, lot C2 : les 15 statuts du chantier, les passages permis, les
 * conditions, les motifs, les confirmations, la réception et l'historique
 * (règles du 11 décembre 2026).
 */
class ChantiersStatutsTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    /**
     * Les passages permis, écrits ici une seconde fois : si la machine à
     * états change sans que ce tableau change, le test échoue.
     *
     * @var array<string, list<string>>
     */
    private const PASSAGES = [
        'cree' => ['a_planifier', 'planifie', 'confirme', 'pret_a_demarrer', 'en_cours', 'annule'],
        'a_planifier' => ['planifie', 'confirme', 'pret_a_demarrer', 'en_cours', 'annule'],
        'planifie' => ['a_planifier', 'confirme', 'pret_a_demarrer', 'en_cours', 'annule'],
        'confirme' => ['planifie', 'pret_a_demarrer', 'en_cours', 'annule'],
        'pret_a_demarrer' => ['confirme', 'en_cours', 'annule'],
        'en_cours' => ['en_pause', 'bloque', 'en_attente_validation', 'termine', 'annule'],
        'en_pause' => ['en_cours', 'annule'],
        'bloque' => ['en_cours', 'annule'],
        'en_attente_validation' => ['en_cours', 'termine'],
        'termine' => ['receptionne'],
        'receptionne' => ['solde', 'sav'],
        'solde' => ['sav', 'clos'],
        'sav' => ['solde', 'clos'],
        'clos' => ['sav'],
        'annule' => [],
    ];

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
     * Chantier « Créé ». Par défaut, il a un responsable et des dates prévues ; `$plus` remplace ces valeurs.
     */
    private function chantier(array $plus = []): int
    {
        [$client, $adresse] = $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });

        return (int) $this->agirEn($this->conducteur)->postJson('/api/chantiers', array_merge([
            'titre' => 'Rénovation de la cuisine', 'client_id' => $client, 'adresse_chantier_id' => $adresse,
            'responsable_id' => $this->conducteur->id, 'debut_prevu_le' => '2027-01-11', 'fin_prevue_le' => '2027-01-29',
        ], $plus))->assertCreated()->json('id');
    }

    /** Place le chantier dans un statut, sans passer par les règles. */
    private function placer(int $id, string $statut, array $plus = []): void
    {
        $this->chez(fn () => Chantier::query()->findOrFail($id)->forceFill(array_merge(['statut' => $statut], $plus))->save());
    }

    private function passer(int $id, string $statut, array $plus = [], ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->postJson("/api/chantiers/{$id}/statut", array_merge(['statut' => $statut], $plus));
    }

    private function statut(int $id): string
    {
        return (string) $this->chez(fn () => Chantier::query()->findOrFail($id)->statut);
    }

    private function aujourdhui(): string
    {
        return AutomatisationsDevis::aujourdhui()->toDateString();
    }

    public function test_les_quinze_statuts_et_les_passages_permis(): void
    {
        $statuts = array_keys(StatutsChantier::LIBELLES);
        $this->assertCount(15, $statuts);
        $this->assertSame($statuts, array_keys(self::PASSAGES));

        $permis = 0;
        foreach ($statuts as $depuis) {
            foreach ($statuts as $vers) {
                $attendu = in_array($vers, self::PASSAGES[$depuis], true);
                $this->assertSame($attendu, ChangementStatutChantier::permis($depuis, $vers), "Passage {$depuis} → {$vers}.");
                $permis += $attendu ? 1 : 0;
            }
        }
        $this->assertSame(42, $permis);
        $this->assertFalse(ChangementStatutChantier::permis('cree', 'inconnu'));

        // Motif : pause, blocage, annulation et tout retour en arrière. Confirmation : bloquer, annuler, réceptionner, clore.
        foreach ([['en_cours', 'en_pause'], ['en_cours', 'bloque'], ['cree', 'annule'], ['planifie', 'a_planifier'], ['en_attente_validation', 'en_cours'], ['clos', 'sav']] as [$de, $vers]) {
            $this->assertTrue(ChangementStatutChantier::motifRequis($de, $vers), "Motif attendu pour {$de} → {$vers}.");
        }
        foreach ([['cree', 'planifie'], ['en_pause', 'en_cours'], ['termine', 'receptionne'], ['solde', 'clos'], ['receptionne', 'sav']] as [$de, $vers]) {
            $this->assertFalse(ChangementStatutChantier::motifRequis($de, $vers), "Pas de motif pour {$de} → {$vers}.");
        }
        $this->assertSame(
            ['bloque', 'receptionne', 'clos', 'annule'],
            array_values(array_filter($statuts, fn (string $s): bool => ChangementStatutChantier::confirmationRequise($s)))
        );
    }

    public function test_un_chantier_suit_son_parcours_complet(): void
    {
        $id = $this->chantier();

        // La fiche propose les passages possibles depuis « Créé ».
        $fiche = $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$id}")->assertOk()
            ->assertJsonPath('statut_famille', 'preparation')->assertJsonPath('historique_statuts', []);
        $this->assertSame(self::PASSAGES['cree'], array_column($fiche->json('passages_possibles'), 'statut'));
        $annulation = collect($fiche->json('passages_possibles'))->firstWhere('statut', 'annule');
        $this->assertTrue($annulation['motif_requis']);
        $this->assertTrue($annulation['confirmation_requise']);

        // Préparation : on peut sauter « À planifier ».
        $this->passer($id, 'planifie')->assertOk()->assertJsonPath('statut', 'planifie')->assertJsonPath('statut_libelle', 'Planifié');
        $this->passer($id, 'confirme')->assertOk();
        $this->passer($id, 'pret_a_demarrer')->assertOk();

        // Travaux : « En cours » pose la date réelle de début, « Terminé » la date réelle de fin.
        $this->passer($id, 'en_cours')->assertOk()->assertJsonPath('debut_reel_le', $this->aujourdhui())->assertJsonPath('statut_famille', 'travaux');
        $this->passer($id, 'en_attente_validation')->assertOk();
        $this->passer($id, 'termine')->assertOk()->assertJsonPath('fin_reelle_le', $this->aujourdhui())->assertJsonPath('statut_famille', 'fin');

        // Fin : réception sans réserves, solde, clôture.
        $this->passer($id, 'receptionne', ['confirmation' => true, 'reserves' => false])->assertOk()
            ->assertJsonPath('receptionne_le', $this->aujourdhui())
            ->assertJsonPath('reception_avec_reserves', false)
            ->assertJsonPath('reserves', null);
        $solde = $this->passer($id, 'solde')->assertOk();
        $this->assertNotNull($solde->json('solde_le'));
        $clos = $this->passer($id, 'clos', ['confirmation' => true])->assertOk()->assertJsonPath('statut', 'clos');
        $this->assertSame(['sav'], array_column($clos->json('passages_possibles'), 'statut'));

        // L'historique garde chaque passage, dans l'ordre, avec son auteur.
        $attendus = ['planifie', 'confirme', 'pret_a_demarrer', 'en_cours', 'en_attente_validation', 'termine', 'receptionne', 'solde', 'clos'];
        $this->assertSame($attendus, array_column($clos->json('historique_statuts'), 'vers'));
        $this->assertSame('cree', $clos->json('historique_statuts.0.de'));
        $this->assertSame($this->conducteur->name, $clos->json('historique_statuts.0.auteur'));
        $this->assertSame(9, $this->chez(fn () => ChantierStatut::query()->where('chantier_id', $id)->count()));

        // Le journal aussi.
        $journal = $this->chez(fn () => Activity::query()->where('event', 'statut')->where('subject_id', $id)
            ->where('description', 'like', 'Chantier %')->orderBy('id')->get());
        $this->assertCount(9, $journal);
        $this->assertSame('cree', $journal[0]->properties['de']);
        $this->assertSame('planifie', $journal[0]->properties['vers']);
        $this->assertStringContainsString('Créé → Planifié', $journal[0]->description);

        // Un chantier clos se rouvre pour un SAV, avec un motif ; il ne se supprime plus.
        $this->passer($id, 'sav')->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->passer($id, 'sav', ['motif' => 'Fuite sous l\'évier'])->assertOk()->assertJsonPath('statut', 'sav');
        $this->agirEn($this->direction)->deleteJson("/api/chantiers/{$id}")->assertUnprocessable();
    }

    public function test_les_conditions_d_un_passage_sont_controlees(): void
    {
        // Sans date ni responsable : « À planifier » passe, pas « Planifié ».
        $id = $this->chantier(['responsable_id' => null, 'debut_prevu_le' => null, 'fin_prevue_le' => null]);
        $this->passer($id, 'a_planifier')->assertOk();
        $this->passer($id, 'planifie')->assertUnprocessable()->assertJsonValidationErrors(['debut_prevu_le', 'fin_prevue_le', 'responsable_id']);
        $this->passer($id, 'pret_a_demarrer')->assertUnprocessable()->assertJsonValidationErrors(['debut_prevu_le', 'fin_prevue_le', 'responsable_id']);

        // Un dépannage : directement « En cours », avec un responsable seulement.
        $this->passer($id, 'en_cours')->assertUnprocessable()->assertJsonValidationErrors('responsable_id')->assertJsonMissingValidationErrors('debut_prevu_le');
        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$id}", ['responsable_id' => $this->conducteur->id])->assertOk();
        $this->passer($id, 'en_cours')->assertOk()->assertJsonPath('statut', 'en_cours');

        // Un passage interdit, un statut inconnu, un statut absent.
        $this->passer($id, 'receptionne', ['confirmation' => true, 'reserves' => false])->assertUnprocessable()->assertJsonValidationErrors('statut');
        $this->passer($id, 'planifie')->assertUnprocessable()->assertJsonValidationErrors('statut');
        $this->passer($id, 'nimporte')->assertUnprocessable()->assertJsonValidationErrors('statut');
        $this->agirEn($this->conducteur)->postJson("/api/chantiers/{$id}/statut", [])->assertUnprocessable()->assertJsonValidationErrors('statut');
        $this->assertSame('en_cours', $this->statut($id));

        // Une date réelle de début déjà saisie n'est pas écrasée.
        $autre = $this->chantier();
        $this->agirEn($this->conducteur)->putJson("/api/chantiers/{$autre}", ['debut_reel_le' => '2026-01-05'])->assertOk();
        $this->passer($autre, 'en_cours')->assertOk()->assertJsonPath('debut_reel_le', '2026-01-05');
    }

    public function test_les_interruptions_demandent_un_motif_et_bloquer_une_confirmation(): void
    {
        $id = $this->chantier();
        $this->placer($id, 'en_cours');

        // En pause : motif obligatoire, pas de confirmation.
        $this->passer($id, 'en_pause')->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->passer($id, 'en_pause', ['motif' => '   '])->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->passer($id, 'en_pause', ['motif' => 'Congés de fin d\'année'])->assertOk()->assertJsonPath('statut', 'en_pause')
            ->assertJsonPath('historique_statuts.0.motif', 'Congés de fin d\'année');
        // D'une interruption, on ne va que vers « En cours » (ou l'annulation).
        $this->passer($id, 'termine')->assertUnprocessable()->assertJsonValidationErrors('statut');
        $this->passer($id, 'bloque', ['motif' => 'Impayé', 'confirmation' => true])->assertUnprocessable()->assertJsonValidationErrors('statut');
        $this->passer($id, 'en_cours')->assertOk();

        // Bloqué : motif, puis confirmation (409 tant qu'elle manque).
        $this->passer($id, 'bloque', ['confirmation' => true])->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->passer($id, 'bloque', ['motif' => 'Acompte impayé'])->assertStatus(409)
            ->assertJsonPath('motif', 'confirmation_requise')->assertJsonPath('statut', 'bloque');
        $this->assertSame('en_cours', $this->statut($id));
        $this->passer($id, 'bloque', ['motif' => 'Acompte impayé', 'confirmation' => true])->assertOk()->assertJsonPath('statut', 'bloque');
        $this->passer($id, 'en_cours')->assertOk()->assertJsonPath('statut', 'en_cours');

        $this->assertSame(
            [['en_cours', 'en_pause'], ['en_pause', 'en_cours'], ['en_cours', 'bloque'], ['bloque', 'en_cours']],
            $this->chez(fn () => ChantierStatut::query()->where('chantier_id', $id)->orderBy('id')->get()
                ->map(fn (ChantierStatut $l): array => [$l->statut_depuis, $l->statut_vers])->all())
        );
    }

    public function test_un_retour_en_arriere_demande_un_motif(): void
    {
        $id = $this->chantier();
        $this->placer($id, 'confirme');

        // Un pas en arrière, pas deux.
        $this->passer($id, 'a_planifier', ['motif' => 'Tout est à revoir'])->assertUnprocessable()->assertJsonValidationErrors('statut');
        $this->passer($id, 'planifie')->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->passer($id, 'planifie', ['motif' => 'Le client décale les dates'])->assertOk()->assertJsonPath('statut', 'planifie');
        // Le retour ne redemande ni dates ni responsable.
        $this->placer($id, 'planifie', ['debut_prevu_le' => null, 'fin_prevue_le' => null]);
        $this->passer($id, 'a_planifier', ['motif' => 'Dates annulées'])->assertOk()->assertJsonPath('statut', 'a_planifier');

        // Des reprises après un contrôle.
        $this->placer($id, 'en_attente_validation');
        $this->passer($id, 'en_cours')->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->passer($id, 'en_cours', ['motif' => 'Joints à refaire'])->assertOk();

        $retours = $this->chez(fn () => Activity::query()->where('event', 'statut')->where('subject_id', $id)
            ->where('description', 'like', 'Chantier %')->orderBy('id')->get()->map(fn (Activity $a): bool => (bool) $a->properties['retour_arriere'])->all());
        $this->assertSame([true, true, true], $retours);
    }

    public function test_l_annulation_demande_motif_et_confirmation_et_elle_est_definitive(): void
    {
        $id = $this->chantier();
        $this->placer($id, 'planifie');

        $this->passer($id, 'annule', ['confirmation' => true])->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->passer($id, 'annule', ['motif' => 'Le client se désiste'])->assertStatus(409)->assertJsonPath('motif', 'confirmation_requise');
        $this->assertSame('planifie', $this->statut($id));
        $annule = $this->passer($id, 'annule', ['motif' => 'Le client se désiste', 'confirmation' => true])->assertOk()
            ->assertJsonPath('statut', 'annule')->assertJsonPath('statut_famille', 'arret')->assertJsonPath('passages_possibles', []);
        $this->assertSame('Le client se désiste', $annule->json('historique_statuts.0.motif'));

        // Annulé est définitif ; le chantier reste lisible et ne se supprime pas.
        foreach (['cree', 'planifie', 'en_cours'] as $vers) {
            $this->passer($id, $vers, ['motif' => 'Reprise', 'confirmation' => true])->assertUnprocessable()->assertJsonValidationErrors('statut');
        }
        $this->agirEn($this->direction)->getJson("/api/chantiers/{$id}")->assertOk()->assertJsonPath('statut_libelle', 'Annulé');
        $this->agirEn($this->direction)->deleteJson("/api/chantiers/{$id}")->assertUnprocessable();

        // Des travaux finis ne s'annulent plus.
        foreach (['en_attente_validation', 'termine', 'receptionne', 'solde', 'clos'] as $statut) {
            $fini = $this->chantier();
            $this->placer($fini, $statut);
            $this->passer($fini, 'annule', ['motif' => 'Trop tard', 'confirmation' => true])->assertUnprocessable()->assertJsonValidationErrors('statut');
        }
    }

    public function test_la_reception_enregistre_la_date_et_les_reserves(): void
    {
        $id = $this->chantier();
        $this->placer($id, 'termine', ['debut_reel_le' => '2026-01-05', 'fin_reelle_le' => '2026-01-20']);

        // Les réserves doivent être dites ; leur texte est obligatoire s'il y en a ; la date n'est pas dans le futur, ni avant le début.
        $this->passer($id, 'receptionne', ['confirmation' => true])->assertUnprocessable()->assertJsonValidationErrors('reserves');
        $this->passer($id, 'receptionne', ['confirmation' => true, 'reserves' => true])->assertUnprocessable()->assertJsonValidationErrors('reserves_texte');
        $this->passer($id, 'receptionne', ['confirmation' => true, 'reserves' => false, 'date_reception' => '2999-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('date_reception');
        $this->passer($id, 'receptionne', ['confirmation' => true, 'reserves' => false, 'date_reception' => '2026-01-02'])
            ->assertUnprocessable()->assertJsonValidationErrors('date_reception');
        // Tout est juste, mais la confirmation manque.
        $corps = ['reserves' => true, 'reserves_texte' => 'Plinthe à reposer dans l\'entrée', 'date_reception' => '2026-01-22'];
        $this->passer($id, 'receptionne', $corps)->assertStatus(409)->assertJsonPath('motif', 'confirmation_requise');
        $this->assertSame('termine', $this->statut($id));

        $this->passer($id, 'receptionne', array_merge($corps, ['confirmation' => true]))->assertOk()
            ->assertJsonPath('statut', 'receptionne')
            ->assertJsonPath('receptionne_le', '2026-01-22')
            ->assertJsonPath('reception_avec_reserves', true)
            ->assertJsonPath('reserves', 'Plinthe à reposer dans l\'entrée')
            ->assertJsonPath('reserves_levees_le', null);

        // La levée des réserves : ni avant la réception, ni dans le futur, une seule fois ; le statut ne change pas.
        $lever = fn (array $corps = []) => $this->agirEn($this->conducteur)->postJson("/api/chantiers/{$id}/reserves/levee", $corps);
        $lever(['date' => '2026-01-10'])->assertUnprocessable()->assertJsonValidationErrors('date');
        $lever(['date' => '2999-01-01'])->assertUnprocessable()->assertJsonValidationErrors('date');
        $lever(['date' => '2026-02-03'])->assertOk()->assertJsonPath('reserves_levees_le', '2026-02-03')->assertJsonPath('statut', 'receptionne');
        $lever()->assertUnprocessable()->assertJsonValidationErrors('chantier');
        $this->assertSame(1, $this->chez(fn () => Activity::query()->where('event', 'reserves_levees')->where('subject_id', $id)->count()));

        // Un chantier réceptionné sans réserves n'a rien à lever ; un chantier non réceptionné non plus.
        $sans = $this->chantier();
        $this->placer($sans, 'termine');
        $this->passer($sans, 'receptionne', ['confirmation' => true, 'reserves' => false])->assertOk();
        $this->agirEn($this->conducteur)->postJson("/api/chantiers/{$sans}/reserves/levee")->assertUnprocessable()->assertJsonValidationErrors('chantier');
        $this->agirEn($this->conducteur)->postJson('/api/chantiers/' . $this->chantier() . '/reserves/levee')->assertUnprocessable()->assertJsonValidationErrors('chantier');

        // Après la réception : solde et SAV, dans les deux sens ; puis clôture, avec confirmation.
        $this->passer($id, 'sav')->assertOk();
        $this->passer($id, 'solde')->assertOk();
        $this->passer($id, 'clos')->assertStatus(409);
        $this->passer($id, 'clos', ['confirmation' => true])->assertOk();
    }

    public function test_les_droits_et_le_cloisonnement(): void
    {
        $id = $this->chantier();

        foreach (['Direction', 'Commercial', 'Conducteur travaux', 'Administratif', 'Salarié terrain', 'Ressources Humaines'] as $role) {
            $utilisateur = $this->creerUtilisateur($this->entreprise, $role);
            $peut = $this->chez(fn (): bool => $utilisateur->can('chantiers.modifier'));
            $this->assertSame(in_array($role, ['Direction', 'Conducteur travaux'], true), $peut, "Droit du rôle {$role}.");
            if (! $peut) {
                $this->passer($id, 'a_planifier', [], $utilisateur)->assertForbidden();
                $this->agirEn($utilisateur)->postJson("/api/chantiers/{$id}/reserves/levee")->assertForbidden();
            }
        }
        $this->assertSame('cree', $this->statut($id));

        // Qui voit sans pouvoir modifier ne reçoit aucun passage possible.
        $commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->agirEn($commercial)->getJson("/api/chantiers/{$id}")->assertOk()->assertJsonPath('passages_possibles', []);

        // La Direction change le statut comme le conducteur.
        $this->passer($id, 'a_planifier', [], $this->direction)->assertOk();

        // Une autre entreprise ne trouve pas le chantier.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->passer($id, 'planifie', [], $etranger)->assertNotFound();
        $this->agirEn($etranger)->postJson("/api/chantiers/{$id}/reserves/levee")->assertNotFound();
        $this->assertSame(0, $this->chez(fn () => ChantierStatut::query()->count(), $ailleurs));
        $this->assertSame('a_planifier', $this->statut($id));

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/chantiers/{$id}/statut", ['statut' => 'planifie'])->assertUnauthorized();
        $this->postJson("/api/chantiers/{$id}/reserves/levee")->assertUnauthorized();
    }
}
