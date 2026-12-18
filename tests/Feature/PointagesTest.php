<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Client;
use App\Models\Pointage;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.12 : les pointages d'heures (règles du 18 décembre 2026).
 * Pointer, corriger sans jamais écraser, annuler, et qui voit quoi.
 *
 * Les jours sont pris par rapport à aujourd'hui, et toujours dans le passé :
 * on ne pointe pas dans le futur, quelle que soit l'heure où les tests tournent.
 */
class PointagesTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $rh;

    private User $conducteur;

    private User $salarie;

    private User $macon;

    /** Un chantier en cours, dont le conducteur est responsable. */
    private int $chantier;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->rh = $this->creerUtilisateur($this->entreprise, 'Ressources Humaines');
        $this->conducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $this->salarie = $this->creerUtilisateur($this->entreprise, 'Salarié terrain');
        $this->macon = $this->creerUtilisateur($this->entreprise, 'Salarié terrain');
        $this->chantier = $this->chantier('Rénovation de la cuisine', $this->conducteur);
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    /** Le jour (à Paris) dans `$jours` jours. */
    private function jour(int $jours): string
    {
        return Carbon::now('Europe/Paris')->addDays($jours)->toDateString();
    }

    /** Un instant à l'heure de Paris : dans `$jours` jours, à `$heure` heures. */
    private function h(int $jours, int $heure): string
    {
        return Carbon::now('Europe/Paris')->addDays($jours)->setTime($heure, 0)->toIso8601String();
    }

    /** Crée un chantier ; avec un responsable, il passe « En cours ». Sans, il reste « Créé ». */
    private function chantier(string $titre, ?User $responsable): int
    {
        [$client, $adresse] = $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });
        $id = (int) $this->agirEn($this->conducteur)->postJson('/api/chantiers', [
            'titre' => $titre, 'client_id' => $client, 'adresse_chantier_id' => $adresse,
        ])->assertCreated()->json('id');
        if ($responsable !== null) {
            $this->chez(fn () => DB::table('chantiers')->where('id', $id)->update(['statut' => 'en_cours', 'responsable_id' => $responsable->id]));
        }

        return $id;
    }

    /** Ce que la fiche d'un pointage dit de son chantier. */
    private function resume(int $chantier): array
    {
        $ligne = $this->chez(fn () => DB::table('chantiers')->where('id', $chantier)->first());

        return ['id' => $chantier, 'numero' => $ligne->numero, 'titre' => $ligne->titre];
    }

    /** Planifie une intervention, du jour `$du` (8 h) au jour `$au` (17 h), et rend son identifiant. */
    private function intervention(User $personne, int $du, int $au, ?int $chantier = null): int
    {
        return (int) $this->agirEn($this->conducteur)->postJson('/api/interventions', [
            'chantier_id' => $chantier ?? $this->chantier, 'utilisateur_ids' => [$personne->id],
            'debut_le' => $this->h($du, 8), 'fin_le' => $this->h($au, 17), 'confirmation' => true,
        ])->assertCreated()->json('interventions.0.id');
    }

    private function pointer(User $auteur, array $corps): TestResponse
    {
        return $this->agirEn($auteur)->postJson('/api/pointages', $corps);
    }

    /** Le salarié pointe depuis son intervention, et rend l'identifiant du pointage. */
    private function pointage(User $auteur, int $intervention, int $jour, string $debut = '08:00', string $fin = '12:00'): int
    {
        return (int) $this->pointer($auteur, ['intervention_id' => $intervention, 'jour' => $this->jour($jour), 'debut' => $debut, 'fin' => $fin])->assertCreated()->json('id');
    }

    private function fiche(int $pointage, User $lecteur): TestResponse
    {
        return $this->agirEn($lecteur)->getJson("/api/pointages/{$pointage}");
    }

    private function action(int $pointage, string $action, User $auteur, array $corps = []): TestResponse
    {
        return $this->agirEn($auteur)->postJson("/api/pointages/{$pointage}/{$action}", $corps);
    }

    private function liste(User $lecteur, string $plus = '', int $du = -30): TestResponse
    {
        return $this->agirEn($lecteur)->getJson("/api/pointages?du={$this->jour($du)}&au={$this->jour(0)}{$plus}");
    }

    private function journal(string $evenement): int
    {
        return (int) $this->chez(fn () => Activity::query()->where('event', $evenement)->count());
    }

    public function test_un_salarie_pointe_depuis_son_intervention(): void
    {
        $intervention = $this->intervention($this->salarie, -10, -1);

        // Début, fin et pause : la durée est calculée.
        $matin = (int) $this->pointer($this->salarie, ['intervention_id' => $intervention, 'jour' => $this->jour(-1), 'debut' => '08:00', 'fin' => '12:00'])->assertCreated()
            ->assertJsonPath('utilisateur.id', $this->salarie->id)
            ->assertJsonPath('chantier', $this->resume($this->chantier))
            ->assertJsonPath('intervention_id', $intervention)
            ->assertJsonPath('jour', $this->jour(-1))->assertJsonPath('debut', '08:00')->assertJsonPath('fin', '12:00')
            ->assertJsonPath('debut_le', $this->h(-1, 8))->assertJsonPath('fin_le', $this->h(-1, 12))
            ->assertJsonPath('pause_minutes', 0)->assertJsonPath('duree_minutes', 240)
            ->assertJsonPath('statut', 'actif')->assertJsonPath('statut_libelle', 'Actif')
            ->assertJsonPath('signale_longue_journee', false)->assertJsonPath('pendant_conge', false)
            ->assertJsonPath('saisi_par', null)->assertJsonPath('remplace_par_id', null)->assertJsonPath('remplace_id', null)
            ->assertJsonPath('note', null)
            // Il peut l'annuler lui-même, le jour de la saisie ; il ne corrige pas.
            ->assertJsonPath('actions_possibles', ['annuler'])
            ->json('id');
        $this->assertEquals(4.0, $this->fiche($matin, $this->salarie)->assertOk()->json('duree_heures'));

        $this->pointer($this->salarie, ['intervention_id' => $intervention, 'jour' => $this->jour(-1), 'debut' => '13:00', 'fin' => '17:30', 'pause_minutes' => 15, 'note' => ' Pose du carrelage '])->assertCreated()
            ->assertJsonPath('pause_minutes', 15)->assertJsonPath('duree_minutes', 255)->assertJsonPath('note', 'Pose du carrelage');
        // Deux pointages qui se touchent ne se chevauchent pas.
        $this->pointer($this->salarie, ['intervention_id' => $intervention, 'jour' => $this->jour(-1), 'debut' => '12:00', 'fin' => '13:00'])->assertCreated()
            ->assertJsonPath('duree_minutes', 60)->assertJsonPath('signale_longue_journee', false);

        // La liste et ses totaux.
        $this->liste($this->salarie)->assertOk()
            ->assertJsonPath('perimetre', 'le_sien')->assertJsonCount(3, 'pointages')
            ->assertJsonPath('pointages.0.id', $matin)->assertJsonPath('pointages.1.debut', '12:00')->assertJsonPath('pointages.2.debut', '13:00')
            ->assertJsonPath('totaux.minutes', 555)
            ->assertJsonPath('totaux.par_personne', [['utilisateur' => ['id' => $this->salarie->id, 'name' => $this->salarie->name], 'minutes' => 555]])
            ->assertJsonPath('totaux.par_chantier', [['chantier' => $this->resume($this->chantier), 'minutes' => 555]]);

        // Chaque pointage est écrit au journal, sans recopier la note.
        $this->assertSame(3, $this->journal('pointage_cree'));
        $traces = $this->chez(fn () => Activity::query()->where('event', 'pointage_cree')->orderBy('id')->get());
        $this->assertEquals($this->salarie->id, $traces[0]->causer_id);
        $this->assertEquals($matin, $traces[0]->subject_id);
        $this->assertEquals(240, $traces[0]->properties['duree_minutes']);
        $this->assertEquals('08:00', $traces[0]->properties['debut']);
        $this->assertFalse($traces[0]->properties['note']);
        $this->assertFalse($traces[0]->properties['saisi_pour_un_autre']);
        $this->assertTrue($traces[1]->properties['note']);
    }

    public function test_les_controles_d_un_pointage(): void
    {
        $intervention = $this->intervention($this->salarie, -10, -1);
        $unJour = $this->intervention($this->salarie, -3, -3);
        $duMacon = $this->intervention($this->macon, -10, -1);
        $ferme = $this->chantier('Chantier pas encore lancé', null);
        $corps = fn (array $plus): array => array_merge(['intervention_id' => $intervention, 'jour' => $this->jour(-2), 'debut' => '08:00', 'fin' => '12:00'], $plus);

        // Le salarié pointe pour lui-même, depuis une de ses interventions.
        $this->pointer($this->salarie, array_merge($corps([]), ['intervention_id' => null, 'chantier_id' => $this->chantier]))->assertUnprocessable()->assertJsonValidationErrors('intervention_id');
        $this->pointer($this->salarie, $corps(['intervention_id' => $duMacon]))->assertUnprocessable()->assertJsonValidationErrors('intervention_id');
        $this->pointer($this->salarie, $corps(['intervention_id' => 999999]))->assertUnprocessable()->assertJsonValidationErrors('intervention_id');
        $this->pointer($this->salarie, $corps(['utilisateur_id' => $this->macon->id, 'intervention_id' => $duMacon]))->assertForbidden();
        $this->pointer($this->salarie, $corps(['chantier_id' => $ferme]))->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        // Le jour : pas dans le futur, un jour de l'intervention, et 7 jours de retard au plus.
        $this->pointer($this->salarie, $corps(['jour' => $this->jour(1)]))->assertUnprocessable()->assertJsonValidationErrors('jour');
        $this->pointer($this->salarie, $corps(['intervention_id' => $unJour, 'jour' => $this->jour(-2)]))->assertUnprocessable()->assertJsonValidationErrors('jour');
        $this->pointer($this->salarie, $corps(['jour' => $this->jour(-8)]))->assertUnprocessable()->assertJsonValidationErrors('jour');
        $this->pointer($this->salarie, $corps(['jour' => $this->jour(-7)]))->assertCreated();
        $this->pointer($this->salarie, $corps(['jour' => 'hier']))->assertUnprocessable()->assertJsonValidationErrors('jour');
        // Une journée qui n'est pas finie ne se pointe pas en entier.
        $this->pointer($this->salarie, $corps(['intervention_id' => $this->intervention($this->salarie, 0, 0), 'jour' => $this->jour(0), 'debut' => '00:00', 'fin' => '23:59']))->assertUnprocessable();
        // Les heures.
        $this->pointer($this->salarie, $corps(['debut' => '12:00', 'fin' => '08:00']))->assertUnprocessable()->assertJsonValidationErrors('fin');
        $this->pointer($this->salarie, $corps(['debut' => '08:00', 'fin' => '08:00']))->assertUnprocessable()->assertJsonValidationErrors('fin');
        $this->pointer($this->salarie, $corps(['debut' => '8h']))->assertUnprocessable()->assertJsonValidationErrors('debut');
        $this->pointer($this->salarie, $corps(['fin' => '25:00']))->assertUnprocessable()->assertJsonValidationErrors('fin');
        $this->pointer($this->salarie, $corps(['fin' => '09:00', 'pause_minutes' => 60]))->assertUnprocessable()->assertJsonValidationErrors('pause_minutes');
        $this->pointer($this->salarie, $corps(['pause_minutes' => -5]))->assertUnprocessable()->assertJsonValidationErrors('pause_minutes');
        $this->pointer($this->salarie, $corps(['jour' => $this->jour(-4), 'debut' => '00:00', 'fin' => '17:00']))->assertUnprocessable()->assertJsonValidationErrors('fin');
        $this->pointer($this->salarie, $corps(['jour' => $this->jour(-4), 'debut' => '00:00', 'fin' => '17:00', 'pause_minutes' => 60]))->assertCreated()->assertJsonPath('duree_minutes', 960);
        // Deux pointages de la même personne ne se chevauchent pas : c'est un refus.
        $this->pointer($this->salarie, $corps([]))->assertCreated();
        $this->pointer($this->salarie, $corps(['debut' => '11:00', 'fin' => '13:00']))->assertUnprocessable()->assertJsonValidationErrors('debut');
        $this->pointer($this->salarie, $corps(['debut' => '07:00', 'fin' => '18:00']))->assertUnprocessable()->assertJsonValidationErrors('debut');
        // Un autre salarié, aux mêmes heures : permis.
        $this->pointer($this->macon, $corps(['intervention_id' => $duMacon]))->assertCreated();
        // Une intervention annulée ne reçoit plus de pointage.
        $this->agirEn($this->conducteur)->postJson("/api/interventions/{$unJour}/annuler", ['motif' => 'Reportée'])->assertOk();
        $this->pointer($this->salarie, $corps(['intervention_id' => $unJour, 'jour' => $this->jour(-3)]))->assertUnprocessable()->assertJsonValidationErrors('intervention_id');

        // Plus de 10 heures dans la journée : accepté, mais signalé.
        $this->pointer($this->salarie, $corps(['jour' => $this->jour(-5), 'debut' => '06:00', 'fin' => '12:00']))->assertCreated()->assertJsonPath('signale_longue_journee', false);
        $this->pointer($this->salarie, $corps(['jour' => $this->jour(-5), 'debut' => '12:00', 'fin' => '17:00']))->assertCreated()->assertJsonPath('signale_longue_journee', true);
        // La journée de 16 heures est signalée aussi.
        $this->liste($this->salarie, '&signales=1')->assertOk()->assertJsonCount(2, 'pointages');

        // Celui qui régularise : le chantier n'est ni « Créé », ni inconnu ; la personne est de l'entreprise.
        $regularise = fn (array $plus): array => array_merge(['utilisateur_id' => $this->macon->id, 'chantier_id' => $this->chantier, 'jour' => $this->jour(-20), 'debut' => '08:00', 'fin' => '12:00'], $plus);
        $this->pointer($this->rh, $regularise(['chantier_id' => $ferme]))->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        $this->pointer($this->rh, $regularise(['chantier_id' => 999999]))->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        $this->pointer($this->rh, $regularise(['chantier_id' => null]))->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        $this->pointer($this->rh, $regularise(['utilisateur_id' => 999999]))->assertUnprocessable()->assertJsonValidationErrors('utilisateur_id');
        $this->pointer($this->rh, $regularise(['intervention_id' => $intervention]))->assertUnprocessable()->assertJsonValidationErrors('intervention_id');
        $this->pointer($this->rh, $regularise(['jour' => $this->jour(1)]))->assertUnprocessable()->assertJsonValidationErrors('jour');

        // Seuls les pointages acceptés sont enregistrés.
        $this->assertSame(6, $this->chez(fn () => Pointage::query()->count()));
    }

    public function test_les_rh_et_la_direction_regularisent(): void
    {
        $ferme = $this->chantier('Chantier pas encore lancé', null);

        // Les RH pointent pour un salarié, sans délai, sur un chantier : le pointage dit qui l'a saisi.
        $id = (int) $this->pointer($this->rh, ['utilisateur_id' => $this->macon->id, 'chantier_id' => $this->chantier, 'jour' => $this->jour(-20), 'debut' => '08:00', 'fin' => '12:00'])->assertCreated()
            ->assertJsonPath('utilisateur.id', $this->macon->id)->assertJsonPath('intervention_id', null)
            ->assertJsonPath('chantier', $this->resume($this->chantier))
            ->assertJsonPath('saisi_par', ['id' => $this->rh->id, 'name' => $this->rh->name])
            ->assertJsonPath('actions_possibles', ['corriger', 'annuler'])
            ->json('id');
        $trace = $this->chez(fn () => Activity::query()->where('event', 'pointage_cree')->sole());
        $this->assertTrue($trace->properties['saisi_pour_un_autre']);
        $this->assertEquals($this->rh->id, $trace->causer_id);
        // Le salarié le voit ; il ne l'annule pas : il ne l'a pas saisi.
        $this->fiche($id, $this->macon)->assertOk()->assertJsonPath('saisi_par.id', $this->rh->id)->assertJsonPath('actions_possibles', []);

        // La liste courte des chantiers, pour régulariser sans voir les chantiers.
        foreach ([$this->rh, $this->direction] as $lecteur) {
            $this->agirEn($lecteur)->getJson('/api/pointages/chantiers')->assertOk()->assertJsonPath('chantiers', [$this->resume($this->chantier)]);
        }
        $this->agirEn($this->salarie)->getJson('/api/pointages/chantiers')->assertForbidden();
        $this->agirEn($this->conducteur)->getJson('/api/pointages/chantiers')->assertForbidden();
        $this->agirEn($this->rh)->getJson("/api/chantiers/{$this->chantier}")->assertForbidden();

        // La Direction pointe pour elle-même, ou pour un autre.
        $this->pointer($this->direction, ['chantier_id' => $this->chantier, 'jour' => $this->jour(-2), 'debut' => '09:00', 'fin' => '11:00'])->assertCreated()
            ->assertJsonPath('utilisateur.id', $this->direction->id)->assertJsonPath('saisi_par', null);
        $this->pointer($this->direction, ['utilisateur_id' => $this->salarie->id, 'chantier_id' => $this->chantier, 'jour' => $this->jour(-40), 'debut' => '09:00', 'fin' => '11:00'])->assertCreated()
            ->assertJsonPath('saisi_par.id', $this->direction->id);

        // Pointer pendant un congé validé : accepté, mais signalé.
        $conge = (int) $this->agirEn($this->rh)->postJson('/api/conges', ['utilisateur_id' => $this->macon->id, 'type' => 'conge_paye', 'premier_jour' => $this->jour(-5), 'dernier_jour' => $this->jour(-5)])->assertCreated()->json('id');
        $this->agirEn($this->rh)->postJson("/api/conges/{$conge}/valider")->assertOk();
        $pendant = (int) $this->pointer($this->rh, ['utilisateur_id' => $this->macon->id, 'chantier_id' => $this->chantier, 'jour' => $this->jour(-5), 'debut' => '08:00', 'fin' => '12:00'])->assertCreated()
            ->assertJsonPath('pendant_conge', true)->assertJsonPath('signale_longue_journee', false)->json('id');
        $this->pointer($this->rh, ['utilisateur_id' => $this->macon->id, 'chantier_id' => $this->chantier, 'jour' => $this->jour(-6), 'debut' => '08:00', 'fin' => '12:00'])->assertCreated()->assertJsonPath('pendant_conge', false);
        $this->liste($this->rh, '&signales=1')->assertOk()->assertJsonCount(1, 'pointages')->assertJsonPath('pointages.0.id', $pendant);

        $this->assertSame(0, $this->chez(fn () => Pointage::query()->where('chantier_id', $ferme)->count()));
    }

    public function test_un_pointage_se_corrige_sans_jamais_etre_ecrase(): void
    {
        $intervention = $this->intervention($this->salarie, -10, -1);
        $autre = $this->chantier('Salle de bains', $this->conducteur);
        $ancien = $this->pointage($this->salarie, $intervention, -1);
        $apresMidi = $this->pointage($this->salarie, $intervention, -1, '13:00', '17:00');

        // Corriger demande le droit, et un motif.
        $this->action($ancien, 'corriger', $this->salarie, ['motif' => 'Erreur', 'fin' => '11:00'])->assertForbidden();
        $this->action($ancien, 'corriger', $this->conducteur, ['motif' => 'Erreur', 'fin' => '11:00'])->assertForbidden();
        $this->action($ancien, 'corriger', $this->rh, ['fin' => '11:00'])->assertUnprocessable()->assertJsonValidationErrors('motif');
        // La correction suit les mêmes contrôles qu'un pointage.
        $this->action($ancien, 'corriger', $this->rh, ['motif' => 'Erreur', 'fin' => '14:00'])->assertUnprocessable()->assertJsonValidationErrors('debut');
        $this->action($ancien, 'corriger', $this->rh, ['motif' => 'Erreur', 'fin' => '07:00'])->assertUnprocessable()->assertJsonValidationErrors('fin');
        $this->assertSame(0, $this->journal('pointage_corrige'));

        // Un nouveau pointage remplace l'ancien ; ce qui n'est pas redonné est repris.
        $nouveau = (int) $this->action($ancien, 'corriger', $this->rh, ['motif' => 'Parti à 11 h', 'fin' => '11:00'])->assertCreated()
            ->assertJsonPath('statut', 'actif')->assertJsonPath('jour', $this->jour(-1))
            ->assertJsonPath('debut', '08:00')->assertJsonPath('fin', '11:00')->assertJsonPath('duree_minutes', 180)
            ->assertJsonPath('utilisateur.id', $this->salarie->id)->assertJsonPath('intervention_id', $intervention)
            ->assertJsonPath('chantier.id', $this->chantier)
            ->assertJsonPath('saisi_par.id', $this->rh->id)
            ->assertJsonPath('remplace_id', $ancien)->assertJsonPath('remplace_par_id', null)
            ->json('id');
        $this->assertNotSame($ancien, $nouveau);

        // L'ancien reste visible, marqué « corrigé », avec le motif et l'auteur. Il ne change plus.
        foreach ([$this->rh, $this->salarie] as $lecteur) {
            $this->fiche($ancien, $lecteur)->assertOk()
                ->assertJsonPath('statut', 'corrige')->assertJsonPath('statut_libelle', 'Corrigé')
                ->assertJsonPath('fin', '12:00')->assertJsonPath('duree_minutes', 240)
                ->assertJsonPath('remplace_par_id', $nouveau)->assertJsonPath('clos_motif', 'Parti à 11 h')->assertJsonPath('clos_par', $this->rh->name)
                ->assertJsonPath('actions_possibles', []);
        }
        $this->action($ancien, 'corriger', $this->rh, ['motif' => 'Encore', 'fin' => '10:00'])->assertUnprocessable()->assertJsonValidationErrors('pointage');
        $this->action($ancien, 'annuler', $this->rh, ['motif' => 'Encore'])->assertUnprocessable()->assertJsonValidationErrors('pointage');

        // Un pointage corrigé ne compte plus dans les totaux.
        $this->liste($this->rh)->assertOk()->assertJsonCount(2, 'pointages')->assertJsonPath('totaux.minutes', 420);
        $this->liste($this->rh, '&statut=tous')->assertOk()->assertJsonCount(3, 'pointages')->assertJsonPath('totaux.minutes', 420);
        $this->liste($this->rh, '&statut=corrige')->assertOk()->assertJsonCount(1, 'pointages')->assertJsonPath('pointages.0.id', $ancien);

        // Le journal garde l'avant et l'après.
        $trace = $this->chez(fn () => Activity::query()->where('event', 'pointage_corrige')->sole());
        $this->assertEquals($ancien, $trace->subject_id);
        $this->assertEquals($this->rh->id, $trace->causer_id);
        $this->assertEquals('Parti à 11 h', $trace->properties['motif']);
        $this->assertEquals('12:00', $trace->properties['avant']['fin']);
        $this->assertEquals('11:00', $trace->properties['apres']['fin']);
        $this->assertEquals($nouveau, $trace->properties['remplace_par_id']);

        // La Direction corrige aussi : un autre chantier, et le lien avec l'intervention tombe.
        $surAutre = (int) $this->action($apresMidi, 'corriger', $this->direction, ['motif' => 'Mauvais chantier', 'chantier_id' => $autre, 'note' => 'Dépannage'])->assertCreated()
            ->assertJsonPath('chantier', $this->resume($autre))->assertJsonPath('intervention_id', null)
            ->assertJsonPath('debut', '13:00')->assertJsonPath('fin', '17:00')->assertJsonPath('note', 'Dépannage')
            ->assertJsonPath('remplace_id', $apresMidi)
            ->json('id');
        $this->liste($this->direction, "&chantier_id={$autre}")->assertOk()->assertJsonCount(1, 'pointages')->assertJsonPath('pointages.0.id', $surAutre)->assertJsonPath('totaux.minutes', 240);
        $this->assertSame(2, $this->journal('pointage_corrige'));
        $this->assertSame(4, $this->chez(fn () => Pointage::query()->count()));

        // La base refuse elle-même un statut inconnu, une durée nulle et une clôture incohérente.
        foreach (['pointages_statut_check' => ['statut' => 'peut_etre'], 'pointages_duree_check' => ['duree_minutes' => 0], 'pointages_cloture_check' => ['statut' => 'annule']] as $contrainte => $valeurs) {
            try {
                DB::transaction(fn () => DB::table('pointages')->where('id', $nouveau)->update($valeurs));
                $this->fail("La base a accepté : {$contrainte}.");
            } catch (QueryException $refus) {
                $this->assertStringContainsString($contrainte, $refus->getMessage());
            }
        }
        // Une intervention qui porte des pointages ne s'efface pas : ni par la base, ni par l'application.
        try {
            DB::transaction(fn () => DB::table('interventions')->where('id', $intervention)->delete());
            $this->fail('La base a effacé une intervention qui porte des pointages.');
        } catch (QueryException $refus) {
            $this->assertStringContainsString('pointages_intervention_id_fkey', $refus->getMessage());
        }
        $this->chez(fn () => DB::table('interventions')->where('id', $intervention)->update(['debut_le' => now()->addDays(2), 'fin_le' => now()->addDays(3)]));
        $this->agirEn($this->conducteur)->deleteJson("/api/interventions/{$intervention}")->assertUnprocessable()->assertJsonValidationErrors('intervention');
    }

    public function test_un_pointage_s_annule_et_reste_visible(): void
    {
        $intervention = $this->intervention($this->salarie, -10, -1);

        // Le salarié rattrape sa propre erreur le jour de la saisie, sans motif.
        $erreur = $this->pointage($this->salarie, $intervention, -1);
        $this->action($erreur, 'annuler', $this->macon)->assertNotFound();
        $this->action($erreur, 'annuler', $this->conducteur)->assertForbidden();
        $this->action($erreur, 'annuler', $this->salarie)->assertOk()
            ->assertJsonPath('statut', 'annule')->assertJsonPath('statut_libelle', 'Annulé')
            ->assertJsonPath('clos_motif', null)->assertJsonPath('clos_par', $this->salarie->name)->assertJsonPath('actions_possibles', []);
        $this->action($erreur, 'annuler', $this->salarie)->assertUnprocessable()->assertJsonValidationErrors('pointage');
        // Il le refait : un pointage annulé ne bloque plus ses heures.
        $refait = $this->pointage($this->salarie, $intervention, -1, '08:00', '12:30');

        // Passé le jour de la saisie, il ne l'annule plus : il demande aux RH.
        $this->chez(fn () => DB::table('pointages')->where('id', $refait)->update(['created_at' => now()->subDays(2)]));
        $this->fiche($refait, $this->salarie)->assertOk()->assertJsonPath('actions_possibles', []);
        $this->action($refait, 'annuler', $this->salarie, ['motif' => 'Erreur'])->assertUnprocessable()->assertJsonValidationErrors('pointage');
        // Un pointage saisi pour lui par les RH : il ne l'annule pas non plus.
        $parLesRh = (int) $this->pointer($this->rh, ['utilisateur_id' => $this->salarie->id, 'chantier_id' => $this->chantier, 'jour' => $this->jour(-3), 'debut' => '08:00', 'fin' => '12:00'])->assertCreated()->json('id');
        $this->action($parLesRh, 'annuler', $this->salarie)->assertUnprocessable()->assertJsonValidationErrors('pointage');

        // Les RH et la Direction annulent, avec un motif.
        $this->action($refait, 'annuler', $this->rh)->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->action($refait, 'annuler', $this->rh, ['motif' => 'Jour non travaillé'])->assertOk()
            ->assertJsonPath('statut', 'annule')->assertJsonPath('clos_motif', 'Jour non travaillé')->assertJsonPath('clos_par', $this->rh->name);
        $this->action($parLesRh, 'annuler', $this->direction, ['motif' => 'Doublon'])->assertOk()->assertJsonPath('statut', 'annule');
        $this->action($parLesRh, 'corriger', $this->rh, ['motif' => 'Trop tard', 'fin' => '11:00'])->assertUnprocessable()->assertJsonValidationErrors('pointage');

        // Rien n'est effacé ; plus rien ne compte dans les totaux.
        $this->liste($this->rh)->assertOk()->assertJsonCount(0, 'pointages')->assertJsonPath('totaux.minutes', 0)->assertJsonPath('totaux.par_personne', []);
        $this->liste($this->rh, '&statut=annule')->assertOk()->assertJsonCount(3, 'pointages');
        $this->assertSame(3, $this->chez(fn () => Pointage::query()->count()));
        $this->assertSame(3, $this->journal('pointage_annule'));
        $trace = $this->chez(fn () => Activity::query()->where('event', 'pointage_annule')->where('subject_id', $refait)->sole());
        $this->assertEquals('Jour non travaillé', $trace->properties['motif']);
        $this->assertEquals($this->rh->id, $trace->causer_id);
    }

    public function test_les_droits_et_le_cloisonnement(): void
    {
        $second = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $ailleurs = $this->chantier('Extension', $second);
        $intervention = $this->intervention($this->salarie, -10, -1);
        $duSalarie = $this->pointage($this->salarie, $intervention, -1);
        $duMacon = (int) $this->pointer($this->rh, ['utilisateur_id' => $this->macon->id, 'chantier_id' => $ailleurs, 'jour' => $this->jour(-2), 'debut' => '08:00', 'fin' => '10:00'])->assertCreated()->json('id');

        // Le Salarié terrain : les siens seulement ; le filtre par personne est ignoré.
        $this->liste($this->salarie)->assertOk()->assertJsonPath('perimetre', 'le_sien')->assertJsonCount(1, 'pointages')->assertJsonPath('pointages.0.id', $duSalarie);
        $this->liste($this->salarie, '&utilisateur_id=' . $this->macon->id)->assertOk()->assertJsonCount(1, 'pointages')->assertJsonPath('pointages.0.id', $duSalarie);
        $this->fiche($duMacon, $this->salarie)->assertNotFound();

        // Le Conducteur de travaux : son équipe, c'est-à-dire les chantiers dont il est responsable. Il ne pointe pas.
        $this->liste($this->conducteur)->assertOk()->assertJsonPath('perimetre', 'equipe')->assertJsonCount(1, 'pointages')->assertJsonPath('pointages.0.id', $duSalarie)->assertJsonPath('totaux.minutes', 240);
        $this->fiche($duSalarie, $this->conducteur)->assertOk()->assertJsonPath('actions_possibles', []);
        $this->fiche($duMacon, $this->conducteur)->assertNotFound();
        $this->liste($second)->assertOk()->assertJsonCount(1, 'pointages')->assertJsonPath('pointages.0.id', $duMacon);
        $this->pointer($this->conducteur, ['chantier_id' => $this->chantier, 'jour' => $this->jour(-1), 'debut' => '08:00', 'fin' => '12:00'])->assertForbidden();

        // Les Ressources Humaines et la Direction : tout.
        foreach ([$this->rh, $this->direction] as $lecteur) {
            $this->liste($lecteur)->assertOk()->assertJsonPath('perimetre', 'tout')->assertJsonCount(2, 'pointages')->assertJsonPath('totaux.minutes', 360)
                ->assertJsonCount(2, 'totaux.par_personne')->assertJsonCount(2, 'totaux.par_chantier');
            $this->liste($lecteur, '&utilisateur_id=' . $this->macon->id)->assertOk()->assertJsonCount(1, 'pointages')->assertJsonPath('pointages.0.id', $duMacon)->assertJsonPath('totaux.minutes', 120);
            $this->liste($lecteur, "&chantier_id={$this->chantier}")->assertOk()->assertJsonCount(1, 'pointages')->assertJsonPath('pointages.0.id', $duSalarie);
            $this->fiche($duMacon, $lecteur)->assertOk();
        }

        // Le Commercial et l'Administratif : aucun accès.
        foreach ([$commercial, $administratif] as $sansAcces) {
            $this->liste($sansAcces)->assertForbidden();
            $this->fiche($duSalarie, $sansAcces)->assertForbidden();
            $this->pointer($sansAcces, ['chantier_id' => $this->chantier, 'jour' => $this->jour(-1), 'debut' => '08:00', 'fin' => '12:00'])->assertForbidden();
            $this->action($duSalarie, 'annuler', $sansAcces, ['motif' => 'Essai'])->assertForbidden();
            $this->action($duSalarie, 'corriger', $sansAcces, ['motif' => 'Essai'])->assertForbidden();
        }

        // La fiche du chantier donne les heures pointées, à ceux qui les voient.
        $this->agirEn($this->direction)->getJson("/api/chantiers/{$this->chantier}")->assertOk()->assertJsonPath('pointages.minutes', 240)->assertJsonPath('pointages.personnes', 1);
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$this->chantier}")->assertOk()->assertJsonPath('pointages.minutes', 240);
        $this->agirEn($second)->getJson("/api/chantiers/{$this->chantier}")->assertOk()->assertJsonPath('pointages', null);
        $this->agirEn($commercial)->getJson("/api/chantiers/{$this->chantier}")->assertOk()->assertJsonPath('pointages', null);

        // Les bornes de la période.
        $this->agirEn($this->rh)->getJson('/api/pointages')->assertUnprocessable()->assertJsonValidationErrors(['du', 'au']);
        $this->agirEn($this->rh)->getJson("/api/pointages?du={$this->jour(0)}&au={$this->jour(-5)}")->assertUnprocessable()->assertJsonValidationErrors('au');
        $this->agirEn($this->rh)->getJson("/api/pointages?du={$this->jour(-62)}&au={$this->jour(0)}")->assertUnprocessable()->assertJsonValidationErrors('au');
        $this->liste($this->rh, '&statut=peut_etre')->assertUnprocessable()->assertJsonValidationErrors('statut');

        // Une autre entreprise ne voit rien et n'atteint rien.
        $autre = $this->creerEntreprise();
        $rhAilleurs = $this->creerUtilisateur($autre, 'Ressources Humaines');
        $this->liste($rhAilleurs)->assertOk()->assertJsonCount(0, 'pointages')->assertJsonPath('totaux.minutes', 0);
        $this->agirEn($rhAilleurs)->getJson('/api/pointages/chantiers')->assertOk()->assertJsonPath('chantiers', []);
        $this->fiche($duSalarie, $rhAilleurs)->assertNotFound();
        $this->action($duSalarie, 'corriger', $rhAilleurs, ['motif' => 'Essai', 'fin' => '11:00'])->assertNotFound();
        $this->action($duSalarie, 'annuler', $rhAilleurs, ['motif' => 'Essai'])->assertNotFound();
        $this->pointer($rhAilleurs, ['chantier_id' => $this->chantier, 'jour' => $this->jour(-1), 'debut' => '08:00', 'fin' => '12:00'])->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        $this->pointer($rhAilleurs, ['utilisateur_id' => $this->macon->id, 'chantier_id' => $this->chantier, 'jour' => $this->jour(-1), 'debut' => '08:00', 'fin' => '12:00'])->assertUnprocessable()->assertJsonValidationErrors('utilisateur_id');
        $this->assertSame(0, $this->chez(fn () => Pointage::query()->count(), $autre));
        $this->assertSame(2, $this->chez(fn () => Pointage::query()->count()));

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/pointages?du={$this->jour(-5)}&au={$this->jour(0)}")->assertUnauthorized();
        $this->getJson("/api/pointages/{$duSalarie}")->assertUnauthorized();
        $this->getJson('/api/pointages/chantiers')->assertUnauthorized();
        $this->postJson('/api/pointages', ['chantier_id' => $this->chantier, 'jour' => $this->jour(-1), 'debut' => '08:00', 'fin' => '12:00'])->assertUnauthorized();
        $this->postJson("/api/pointages/{$duSalarie}/annuler")->assertUnauthorized();
    }
}
