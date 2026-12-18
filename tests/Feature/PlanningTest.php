<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Chantier;
use App\Models\Client;
use App\Models\Intervention;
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
 * Tâche 3.11, lot PL1 : le planning des interventions (règles du 18 décembre
 * 2026). Une personne, un chantier, un créneau ; conflits ; « le sien » pour
 * le Salarié terrain, avec les outils de ses chantiers.
 *
 * Les créneaux sont pris par rapport à aujourd'hui, pour que « à venir »
 * reste vrai quel que soit le jour où les tests tournent.
 */
class PlanningTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $conducteur;

    private User $salarie;

    private User $macon;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->conducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $this->salarie = $this->creerUtilisateur($this->entreprise, 'Salarié terrain');
        $this->macon = $this->creerUtilisateur($this->entreprise, 'Salarié terrain');
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    private function chantier(): int
    {
        [$client, $adresse] = $this->chez(function (): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']);
            $adresse = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [(int) $client->id, (int) $adresse->id];
        });

        return (int) $this->agirEn($this->conducteur)->postJson('/api/chantiers', [
            'titre' => 'Rénovation de la cuisine', 'client_id' => $client, 'adresse_chantier_id' => $adresse,
        ])->assertCreated()->json('id');
    }

    /** Un instant à l'heure de Paris : dans `$jours` jours, à `$heure` heures. */
    private function h(int $jours, int $heure): string
    {
        return Carbon::now('Europe/Paris')->addDays($jours)->setTime($heure, 0)->toIso8601String();
    }

    /** Le jour (à Paris) dans `$jours` jours. */
    private function jour(int $jours): string
    {
        return Carbon::now('Europe/Paris')->addDays($jours)->toDateString();
    }

    private function planifier(array $corps, ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->postJson('/api/interventions', $corps);
    }

    /** Planifie une intervention pour une personne et rend son identifiant. */
    private function intervention(int $chantier, User $personne, string $debut, string $fin, bool $confirmation = false): int
    {
        return (int) $this->planifier([
            'chantier_id' => $chantier, 'utilisateur_ids' => [$personne->id], 'debut_le' => $debut, 'fin_le' => $fin, 'confirmation' => $confirmation,
        ])->assertCreated()->json('interventions.0.id');
    }

    private function planning(string $du, string $au, string $filtres = '', ?User $lecteur = null): TestResponse
    {
        return $this->agirEn($lecteur ?? $this->conducteur)->getJson("/api/planning?du={$du}&au={$au}{$filtres}");
    }

    private function fiche(int $intervention, ?User $lecteur = null): TestResponse
    {
        return $this->agirEn($lecteur ?? $this->conducteur)->getJson("/api/interventions/{$intervention}");
    }

    private function modifier(int $intervention, array $corps, ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->putJson("/api/interventions/{$intervention}", $corps);
    }

    private function action(int $intervention, string $action, array $corps = [], ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->postJson("/api/interventions/{$intervention}/{$action}", $corps);
    }

    private function journal(string $evenement, string $description = 'Intervention %'): int
    {
        return (int) $this->chez(fn () => Activity::query()->where('event', $evenement)->where('description', 'like', $description)->count());
    }

    public function test_une_intervention_se_planifie_pour_une_equipe(): void
    {
        $chantier = $this->chantier();
        $numero = (string) $this->chez(fn () => Chantier::query()->findOrFail($chantier)->numero);
        $debut = $this->h(30, 8);
        $fin = $this->h(34, 17);

        // Trois personnes choisies en une fois : trois interventions, une par personne.
        $reponse = $this->planifier([
            'chantier_id' => $chantier, 'utilisateur_ids' => [$this->salarie->id, $this->macon->id, $this->conducteur->id],
            'debut_le' => $debut, 'fin_le' => $fin, 'notes' => 'Démolition puis évacuation',
        ])->assertCreated()->assertJsonCount(3, 'interventions');
        foreach ([$this->salarie, $this->macon, $this->conducteur] as $rang => $personne) {
            $reponse->assertJsonPath("interventions.{$rang}.utilisateur.id", $personne->id)
                ->assertJsonPath("interventions.{$rang}.statut", 'planifiee')->assertJsonPath("interventions.{$rang}.statut_libelle", 'Planifiée')
                ->assertJsonPath("interventions.{$rang}.debut_le", $debut)->assertJsonPath("interventions.{$rang}.fin_le", $fin)
                ->assertJsonPath("interventions.{$rang}.chantier.id", $chantier)->assertJsonPath("interventions.{$rang}.chantier.numero", $numero)
                ->assertJsonPath("interventions.{$rang}.chantier.ville", 'Lyon')->assertJsonPath("interventions.{$rang}.chantier.adresse.ligne1", '24 chemin des Vignes')
                ->assertJsonPath("interventions.{$rang}.notes", 'Démolition puis évacuation')
                ->assertJsonPath("interventions.{$rang}.en_conflit", false)
                ->assertJsonPath("interventions.{$rang}.createur", $this->conducteur->name)
                ->assertJsonPath("interventions.{$rang}.actions_possibles", ['modifier', 'annuler', 'supprimer']);
        }
        $this->assertSame(3, $this->journal('created', 'Intervention planifiée%'));
        $creation = $this->chez(fn () => Activity::query()->where('event', 'created')->where('description', 'like', 'Intervention planifiée%')->orderBy('id')->firstOrFail());
        $this->assertEquals($this->conducteur->id, $creation->causer_id);
        $this->assertFalse($creation->properties['conflit_confirme']);
        $this->assertEquals($chantier, $creation->properties['chantier_id']);
        $this->assertSame($debut, $creation->properties['debut_le']);

        // On peut planifier dans le passé, pour régulariser. Une intervention commencée peut être marquée réalisée.
        $this->planifier(['chantier_id' => $chantier, 'utilisateur_ids' => [$this->salarie->id], 'debut_le' => $this->h(-300, 8), 'fin_le' => $this->h(-300, 17)])->assertCreated()
            ->assertJsonPath('interventions.0.actions_possibles', ['modifier', 'annuler', 'realiser']);

        // Le créneau : la fin vient après le début ; 31 jours au plus.
        $corps = fn (array $plus): array => array_merge(['chantier_id' => $chantier, 'utilisateur_ids' => [$this->macon->id], 'debut_le' => $this->h(60, 8), 'fin_le' => $this->h(60, 17)], $plus);
        $this->planifier($corps(['fin_le' => $this->h(60, 8)]))->assertUnprocessable()->assertJsonValidationErrors('fin_le');
        $this->planifier($corps(['fin_le' => $this->h(59, 17)]))->assertUnprocessable()->assertJsonValidationErrors('fin_le');
        $this->planifier($corps(['fin_le' => $this->h(92, 17)]))->assertUnprocessable()->assertJsonValidationErrors('fin_le');
        $this->planifier($corps(['debut_le' => null]))->assertUnprocessable()->assertJsonValidationErrors('debut_le');

        // Le chantier : connu, ni annulé ni clos.
        $this->planifier($corps(['chantier_id' => 999999]))->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        foreach (['annule', 'clos'] as $statut) {
            $ferme = $this->chantier();
            $this->chez(fn () => Chantier::query()->findOrFail($ferme)->forceFill(['statut' => $statut])->save());
            $this->planifier($corps(['chantier_id' => $ferme]))->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        }

        // Les personnes : au moins une, sans doublon, de l'entreprise.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Salarié terrain');
        $this->planifier($corps(['utilisateur_ids' => []]))->assertUnprocessable()->assertJsonValidationErrors('utilisateur_ids');
        $this->planifier($corps(['utilisateur_ids' => [$this->macon->id, $this->macon->id]]))->assertUnprocessable()->assertJsonValidationErrors('utilisateur_ids.0');
        $this->planifier($corps(['utilisateur_ids' => [$this->macon->id, $etranger->id]]))->assertUnprocessable()->assertJsonValidationErrors('utilisateur_ids');
        $this->assertSame(4, $this->chez(fn () => Intervention::query()->count()));

        // Planifier ne change pas le statut du chantier.
        $this->assertSame('cree', $this->chez(fn () => (string) Chantier::query()->findOrFail($chantier)->statut));
    }

    public function test_un_conflit_de_planning_demande_une_confirmation(): void
    {
        $chantier = $this->chantier();
        $autreChantier = $this->chantier();
        $matin = $this->intervention($chantier, $this->salarie, $this->h(30, 8), $this->h(30, 17));

        // La même personne sur un créneau qui chevauche : sans confirmation, rien n'est créé, pour personne.
        $equipe = ['chantier_id' => $autreChantier, 'utilisateur_ids' => [$this->salarie->id, $this->macon->id], 'debut_le' => $this->h(30, 13), 'fin_le' => $this->h(30, 18)];
        $this->planifier($equipe)->assertStatus(409)
            ->assertJsonPath('motif', 'conflit_planning')
            ->assertJsonCount(1, 'conflits')
            ->assertJsonPath('conflits.0.utilisateur.id', $this->salarie->id)->assertJsonPath('conflits.0.utilisateur.name', $this->salarie->name)
            ->assertJsonPath('conflits.0.interventions.0.id', $matin)->assertJsonPath('conflits.0.interventions.0.chantier.id', $chantier)
            ->assertJsonPath('conflits.0.interventions.0.debut_le', $this->h(30, 8));
        $this->assertSame(1, $this->chez(fn () => Intervention::query()->count()));

        // Avec confirmation : c'est enregistré, signalé, et écrit au journal.
        $creees = $this->planifier(array_merge($equipe, ['confirmation' => true]))->assertCreated()
            ->assertJsonPath('interventions.0.utilisateur.id', $this->salarie->id)->assertJsonPath('interventions.0.en_conflit', true)
            ->assertJsonPath('interventions.1.utilisateur.id', $this->macon->id)->assertJsonPath('interventions.1.en_conflit', false);
        $apresMidi = (int) $creees->json('interventions.0.id');
        $this->fiche($matin)->assertOk()->assertJsonPath('en_conflit', true);
        $confirmee = $this->chez(fn () => Activity::query()->where('event', 'created')->where('subject_id', $apresMidi)->where('description', 'like', 'Intervention planifiée%')->sole());
        $this->assertTrue($confirmee->properties['conflit_confirme']);
        $this->assertEquals([$matin], $confirmee->properties['en_conflit_avec']);

        // Deux créneaux qui se touchent ne se chevauchent pas.
        $soir = $this->intervention($autreChantier, $this->salarie, $this->h(30, 18), $this->h(30, 20));
        $this->fiche($soir)->assertOk()->assertJsonPath('en_conflit', false);

        // La vue du planning signale les conflits.
        $vue = collect($this->planning($this->jour(30), $this->jour(30))->assertOk()->json('interventions'))->keyBy('id');
        $this->assertTrue($vue[$matin]['en_conflit']);
        $this->assertTrue($vue[$apresMidi]['en_conflit']);
        $this->assertFalse($vue[$soir]['en_conflit']);

        // Déplacer une intervention sur un créneau pris redemande confirmation.
        $this->modifier($soir, ['debut_le' => $this->h(30, 17), 'fin_le' => $this->h(30, 19)])->assertStatus(409)->assertJsonPath('motif', 'conflit_planning')
            ->assertJsonPath('conflits.0.interventions.0.id', $apresMidi);
        $this->fiche($soir)->assertJsonPath('debut_le', $this->h(30, 18));
        $this->modifier($soir, ['debut_le' => $this->h(30, 17), 'fin_le' => $this->h(30, 19), 'confirmation' => true])->assertOk()
            ->assertJsonPath('debut_le', $this->h(30, 17))->assertJsonPath('en_conflit', true);
        // Changer seulement les notes d'une intervention déjà en conflit ne redemande rien.
        $this->modifier($soir, ['notes' => 'Finitions'])->assertOk()->assertJsonPath('notes', 'Finitions')->assertJsonPath('en_conflit', true);

        // Une intervention annulée ne compte plus dans les conflits.
        $this->action($apresMidi, 'annuler', ['motif' => 'Livraison reportée'])->assertOk()->assertJsonPath('en_conflit', false);
        $this->action($soir, 'annuler', ['motif' => 'Livraison reportée'])->assertOk();
        $this->fiche($matin)->assertOk()->assertJsonPath('en_conflit', false);
        $this->intervention($autreChantier, $this->salarie, $this->h(30, 17), $this->h(30, 19));
    }

    public function test_une_intervention_se_modifie_s_annule_se_realise_et_se_supprime(): void
    {
        $chantier = $this->chantier();
        $autreChantier = $this->chantier();
        $id = $this->intervention($chantier, $this->salarie, $this->h(20, 8), $this->h(20, 17));

        // Une intervention planifiée se modifie : chantier, personne, créneau, notes.
        $this->modifier($id, ['chantier_id' => $autreChantier, 'utilisateur_id' => $this->macon->id, 'debut_le' => $this->h(21, 9), 'fin_le' => $this->h(21, 16), 'notes' => 'Pose du plan de travail'])->assertOk()
            ->assertJsonPath('chantier.id', $autreChantier)->assertJsonPath('utilisateur.id', $this->macon->id)
            ->assertJsonPath('debut_le', $this->h(21, 9))->assertJsonPath('fin_le', $this->h(21, 16))->assertJsonPath('notes', 'Pose du plan de travail')
            ->assertJsonPath('statut', 'planifiee');
        $modification = $this->chez(fn () => Activity::query()->where('event', 'updated')->where('description', 'Intervention modifiée.')->sole());
        $this->assertEquals(['chantier_id' => $chantier, 'utilisateur_id' => $this->salarie->id, 'debut_le' => $this->h(20, 8), 'fin_le' => $this->h(20, 17)], $modification->properties['avant']);
        $this->assertEquals(['chantier_id' => $autreChantier, 'utilisateur_id' => $this->macon->id, 'debut_le' => $this->h(21, 9), 'fin_le' => $this->h(21, 16)], $modification->properties['apres']);
        $this->assertTrue($modification->properties['notes_modifiees']);
        // Une modification qui ne change rien n'écrit rien.
        $this->modifier($id, ['notes' => 'Pose du plan de travail', 'debut_le' => $this->h(21, 9)])->assertOk();
        $this->assertSame(1, $this->journal('updated', 'Intervention modifiée.'));

        // Les contrôles d'une modification.
        $this->modifier($id, ['fin_le' => $this->h(21, 9)])->assertUnprocessable()->assertJsonValidationErrors('fin_le');
        $this->modifier($id, ['chantier_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        $ferme = $this->chantier();
        $this->chez(fn () => Chantier::query()->findOrFail($ferme)->forceFill(['statut' => 'clos'])->save());
        $this->modifier($id, ['chantier_id' => $ferme])->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Salarié terrain');
        $this->modifier($id, ['utilisateur_id' => $etranger->id])->assertUnprocessable()->assertJsonValidationErrors('utilisateur_id');

        // Réalisée : seulement quand le créneau a commencé. Ensuite, elle ne change plus.
        $this->action($id, 'realiser')->assertUnprocessable()->assertJsonValidationErrors('intervention');
        $passee = $this->intervention($chantier, $this->salarie, $this->h(-300, 8), $this->h(-300, 17));
        $this->action($passee, 'realiser')->assertOk()->assertJsonPath('statut', 'realisee')->assertJsonPath('statut_libelle', 'Réalisée')->assertJsonPath('actions_possibles', []);
        $this->modifier($passee, ['notes' => 'Trop tard'])->assertUnprocessable()->assertJsonValidationErrors('intervention');
        $this->action($passee, 'annuler', ['motif' => 'Erreur'])->assertUnprocessable()->assertJsonValidationErrors('intervention');
        $this->action($passee, 'realiser')->assertUnprocessable()->assertJsonValidationErrors('intervention');
        $this->agirEn($this->conducteur)->deleteJson("/api/interventions/{$passee}")->assertUnprocessable()->assertJsonValidationErrors('intervention');

        // Annuler : motif obligatoire. Ensuite, elle ne change plus.
        $this->action($id, 'annuler')->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->action($id, 'annuler', ['motif' => 'Client absent'])->assertOk()
            ->assertJsonPath('statut', 'annulee')->assertJsonPath('statut_libelle', 'Annulée')->assertJsonPath('annulee_motif', 'Client absent')->assertJsonPath('actions_possibles', []);
        $this->action($id, 'annuler', ['motif' => 'Encore'])->assertUnprocessable()->assertJsonValidationErrors('intervention');
        $this->modifier($id, ['notes' => 'Trop tard'])->assertUnprocessable()->assertJsonValidationErrors('intervention');
        $this->agirEn($this->conducteur)->deleteJson("/api/interventions/{$id}")->assertUnprocessable()->assertJsonValidationErrors('intervention');

        // Supprimer : seulement une intervention planifiée et à venir.
        $aVenir = $this->intervention($chantier, $this->salarie, $this->h(25, 8), $this->h(25, 17));
        $commencee = $this->intervention($chantier, $this->macon, $this->h(-200, 8), $this->h(-200, 17));
        $this->agirEn($this->conducteur)->deleteJson("/api/interventions/{$commencee}")->assertUnprocessable()->assertJsonValidationErrors('intervention');
        $this->agirEn($this->conducteur)->deleteJson("/api/interventions/{$aVenir}")->assertNoContent();
        $this->fiche($aVenir)->assertNotFound();

        $this->assertSame(1, $this->journal('intervention_realisee'));
        $this->assertSame(1, $this->journal('intervention_annulee'));
        $this->assertSame(1, $this->journal('deleted', 'Intervention supprimée.'));
    }

    public function test_la_vue_du_planning_par_periode(): void
    {
        $chantier = $this->chantier();
        $autreChantier = $this->chantier();
        // Une intervention de plusieurs jours, deux d'une journée, une annulée, une plus lointaine.
        $longue = $this->intervention($autreChantier, $this->macon, $this->h(7, 8), $this->h(9, 12));
        $premiere = $this->intervention($chantier, $this->salarie, $this->h(10, 8), $this->h(10, 17));
        $annulee = $this->intervention($chantier, $this->macon, $this->h(11, 8), $this->h(11, 17));
        $this->action($annulee, 'annuler', ['motif' => 'Pluie'])->assertOk();
        $seconde = $this->intervention($autreChantier, $this->macon, $this->h(12, 8), $this->h(12, 17));
        $lointaine = $this->intervention($chantier, $this->salarie, $this->h(40, 8), $this->h(40, 17));
        $ids = fn (TestResponse $reponse): array => array_column($reponse->assertOk()->json('interventions'), 'id');

        // La période : tout ce qui la touche, dans l'ordre, sans les interventions annulées.
        $vue = $this->planning($this->jour(9), $this->jour(13));
        $vue->assertOk()->assertJsonPath('du', $this->jour(9))->assertJsonPath('au', $this->jour(13))->assertJsonPath('perimetre', 'tout')
            ->assertJsonPath('interventions.0.chantier.id', $autreChantier)->assertJsonPath('interventions.0.utilisateur.id', $this->macon->id)
            ->assertJsonPath('interventions.0.outils', null);
        $this->assertSame([$longue, $premiere, $seconde], $ids($vue));
        $this->assertSame([$premiere], $ids($this->planning($this->jour(10), $this->jour(10))));
        $this->assertSame([], $ids($this->planning($this->jour(14), $this->jour(20))));
        $this->assertSame([$lointaine], $ids($this->planning($this->jour(14), $this->jour(75))));

        // Les filtres.
        $this->assertSame([$premiere], $ids($this->planning($this->jour(9), $this->jour(13), '&utilisateur_id=' . $this->salarie->id)));
        $this->assertSame([$longue, $seconde], $ids($this->planning($this->jour(9), $this->jour(13), "&chantier_id={$autreChantier}")));
        $this->assertSame([$annulee], $ids($this->planning($this->jour(9), $this->jour(13), '&statut=annulee')));
        $this->assertSame([$longue, $premiere, $seconde], $ids($this->planning($this->jour(9), $this->jour(13), '&statut=planifiee')));

        // Les bornes : obligatoires, dans l'ordre, 62 jours au plus.
        $this->agirEn($this->conducteur)->getJson('/api/planning')->assertUnprocessable()->assertJsonValidationErrors(['du', 'au']);
        $this->planning($this->jour(13), $this->jour(9))->assertUnprocessable()->assertJsonValidationErrors('au');
        $this->planning($this->jour(0), $this->jour(62))->assertUnprocessable()->assertJsonValidationErrors('au');
        $this->planning($this->jour(0), $this->jour(61))->assertOk();
        $this->planning($this->jour(9), $this->jour(13), '&statut=reportee')->assertUnprocessable()->assertJsonValidationErrors('statut');

        // La fiche d'un chantier donne ses interventions à venir, non annulées.
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()
            ->assertJsonCount(2, 'interventions')
            ->assertJsonPath('interventions.0.id', $premiere)->assertJsonPath('interventions.0.utilisateur.id', $this->salarie->id)
            ->assertJsonPath('interventions.0.debut_le', $this->h(10, 8))->assertJsonPath('interventions.1.id', $lointaine);
    }

    public function test_le_salarie_terrain_ne_voit_que_le_sien_avec_les_outils_de_ses_chantiers(): void
    {
        $chantier = $this->chantier();
        $outil = (int) $this->agirEn($this->conducteur)->postJson('/api/outils', ['designation' => 'Perforateur SDS', 'prix_achat_ht' => 349.9])->assertCreated()->json('id');
        $this->agirEn($this->conducteur)->postJson("/api/outils/{$outil}/evenements", ['type' => 'sortie', 'chantier_id' => $chantier])->assertCreated();
        $mienne = $this->intervention($chantier, $this->salarie, $this->h(10, 8), $this->h(10, 17));
        $ancienne = $this->intervention($chantier, $this->salarie, $this->h(-300, 8), $this->h(-300, 17));
        $collegue = $this->intervention($chantier, $this->macon, $this->h(10, 8), $this->h(10, 17));

        // Il ne voit que ses interventions ; le filtre par personne est ignoré.
        foreach (['', '&utilisateur_id=' . $this->macon->id] as $filtre) {
            $this->planning($this->jour(5), $this->jour(15), $filtre, $this->salarie)->assertOk()
                ->assertJsonPath('perimetre', 'le_sien')->assertJsonCount(1, 'interventions')->assertJsonPath('interventions.0.id', $mienne);
        }

        // Pour une intervention à venir : l'adresse du chantier et ses outils, sans prix, en lecture seule.
        $vue = $this->planning($this->jour(5), $this->jour(15), '', $this->salarie)->assertOk()
            ->assertJsonPath('interventions.0.chantier.ville', 'Lyon')
            ->assertJsonPath('interventions.0.chantier.adresse', ['ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon'])
            ->assertJsonCount(1, 'interventions.0.outils')
            ->assertJsonPath('interventions.0.outils.0', ['id' => $outil, 'numero' => 'OU-0001', 'designation' => 'Perforateur SDS', 'etat' => 'en_service', 'etat_libelle' => 'En service'])
            ->assertJsonPath('interventions.0.createur', null)->assertJsonPath('interventions.0.actions_possibles', []);
        $this->assertStringNotContainsString('349', (string) $vue->getContent());
        $this->fiche($mienne, $this->salarie)->assertOk()->assertJsonPath('id', $mienne)->assertJsonCount(1, 'outils')->assertJsonPath('outils.0.numero', 'OU-0001');

        // Pour une intervention passée : plus d'adresse, plus d'outils.
        $this->planning($this->jour(-305), $this->jour(-295), '', $this->salarie)->assertOk()
            ->assertJsonCount(1, 'interventions')->assertJsonPath('interventions.0.id', $ancienne)
            ->assertJsonPath('interventions.0.chantier.ville', 'Lyon')->assertJsonPath('interventions.0.chantier.adresse', null)->assertJsonPath('interventions.0.outils', null);

        // L'intervention d'un autre n'existe pas pour lui ; il ne modifie rien.
        $this->fiche($collegue, $this->salarie)->assertNotFound();
        $this->planifier(['chantier_id' => $chantier, 'utilisateur_ids' => [$this->salarie->id], 'debut_le' => $this->h(50, 8), 'fin_le' => $this->h(50, 17)], $this->salarie)->assertForbidden();
        $this->modifier($mienne, ['notes' => 'Je change'], $this->salarie)->assertForbidden();
        $this->action($mienne, 'annuler', ['motif' => 'Je ne viens pas'], $this->salarie)->assertForbidden();
        $this->action($ancienne, 'realiser', [], $this->salarie)->assertForbidden();
        $this->agirEn($this->salarie)->deleteJson("/api/interventions/{$mienne}")->assertForbidden();
        // Il n'a toujours accès ni aux chantiers, ni à l'outillage.
        $this->agirEn($this->salarie)->getJson("/api/chantiers/{$chantier}")->assertForbidden();
        $this->agirEn($this->salarie)->getJson('/api/outils')->assertForbidden();

        // Celui qui voit tout : pas d'outils dans la liste, mais dans la fiche s'il voit l'outillage.
        $this->planning($this->jour(5), $this->jour(15))->assertOk()->assertJsonCount(2, 'interventions')->assertJsonPath('interventions.0.outils', null);
        $this->fiche($collegue)->assertOk()->assertJsonCount(1, 'outils');
    }

    public function test_les_droits_et_le_cloisonnement(): void
    {
        $chantier = $this->chantier();
        $id = $this->intervention($chantier, $this->salarie, $this->h(10, 8), $this->h(10, 17));
        $corps = ['chantier_id' => $chantier, 'utilisateur_ids' => [$this->macon->id], 'debut_le' => $this->h(11, 8), 'fin_le' => $this->h(11, 17)];

        // Commercial et Administratif voient tout le planning, sans le modifier.
        foreach (['Commercial', 'Administratif'] as $role) {
            $lecteur = $this->creerUtilisateur($this->entreprise, $role);
            $this->planning($this->jour(5), $this->jour(15), '', $lecteur)->assertOk()->assertJsonPath('perimetre', 'tout')->assertJsonCount(1, 'interventions')
                ->assertJsonPath('interventions.0.actions_possibles', []);
            $this->fiche($id, $lecteur)->assertOk();
            $this->planifier($corps, $lecteur)->assertForbidden();
            $this->modifier($id, ['notes' => 'Essai'], $lecteur)->assertForbidden();
            $this->action($id, 'annuler', ['motif' => 'Essai'], $lecteur)->assertForbidden();
            $this->agirEn($lecteur)->deleteJson("/api/interventions/{$id}")->assertForbidden();
        }
        // Les Ressources Humaines n'ont pas accès au planning dans ce lot.
        $rh = $this->creerUtilisateur($this->entreprise, 'Ressources Humaines');
        $this->planning($this->jour(5), $this->jour(15), '', $rh)->assertForbidden();
        $this->fiche($id, $rh)->assertForbidden();
        // La Direction fait tout.
        $deLaDirection = (int) $this->planifier($corps, $this->direction)->assertCreated()->json('interventions.0.id');
        $this->modifier($deLaDirection, ['notes' => 'Vu'], $this->direction)->assertOk();
        $this->agirEn($this->direction)->deleteJson("/api/interventions/{$deLaDirection}")->assertNoContent();

        // Un chantier qui a des interventions ne s'efface pas.
        $this->agirEn($this->conducteur)->deleteJson("/api/chantiers/{$chantier}")->assertUnprocessable()->assertJsonValidationErrors('chantier');
        $vide = $this->chantier();
        $this->agirEn($this->conducteur)->deleteJson("/api/chantiers/{$vide}")->assertNoContent();

        // Une autre entreprise ne voit rien et n'atteint rien.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $salarieAilleurs = $this->creerUtilisateur($ailleurs, 'Salarié terrain');
        $this->planning($this->jour(5), $this->jour(15), '', $etranger)->assertOk()->assertJsonCount(0, 'interventions');
        $this->fiche($id, $etranger)->assertNotFound();
        $this->modifier($id, ['notes' => 'Essai'], $etranger)->assertNotFound();
        $this->action($id, 'annuler', ['motif' => 'Essai'], $etranger)->assertNotFound();
        $this->agirEn($etranger)->deleteJson("/api/interventions/{$id}")->assertNotFound();
        $this->planifier(array_merge($corps, ['utilisateur_ids' => [$salarieAilleurs->id]]), $etranger)->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        $this->assertSame(0, $this->chez(fn () => Intervention::query()->count(), $ailleurs));
        $this->assertSame(1, $this->chez(fn () => Intervention::query()->count()));

        // La base refuse elle-même un créneau inversé et un statut inconnu.
        foreach (['interventions_creneau_check' => ['fin_le' => '2000-01-01 00:00:00'], 'interventions_statut_check' => ['statut' => 'reportee']] as $contrainte => $valeurs) {
            try {
                DB::transaction(fn () => DB::table('interventions')->where('id', $id)->update($valeurs));
                $this->fail("La base a accepté : {$contrainte}.");
            } catch (QueryException $refus) {
                $this->assertStringContainsString($contrainte, $refus->getMessage());
            }
        }

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/planning?du=' . $this->jour(5) . '&au=' . $this->jour(15))->assertUnauthorized();
        $this->getJson("/api/interventions/{$id}")->assertUnauthorized();
        $this->postJson('/api/interventions', $corps)->assertUnauthorized();
        $this->putJson("/api/interventions/{$id}", ['notes' => 'X'])->assertUnauthorized();
    }
}
