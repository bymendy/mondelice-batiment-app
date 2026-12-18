<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Client;
use App\Models\Conge;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\CongeNotification;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.11, lot PL2 : les demandes de congés (règles du 18 décembre 2026).
 * Demande, validation ou refus, annulation, absences dans le planning.
 *
 * Les jours sont pris par rapport à aujourd'hui, pour que « à venir » reste
 * vrai quel que soit le jour où les tests tournent.
 */
class CongesTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $rh;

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
        $this->rh = $this->creerUtilisateur($this->entreprise, 'Ressources Humaines');
        $this->conducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $this->salarie = $this->creerUtilisateur($this->entreprise, 'Salarié terrain');
        $this->macon = $this->creerUtilisateur($this->entreprise, 'Salarié terrain');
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

    private function demander(User $auteur, int $du, int $au, array $plus = []): TestResponse
    {
        return $this->agirEn($auteur)->postJson('/api/conges', array_merge(['type' => 'conge_paye', 'premier_jour' => $this->jour($du), 'dernier_jour' => $this->jour($au)], $plus));
    }

    /** Pose une demande et rend son identifiant. */
    private function conge(User $auteur, int $du, int $au, array $plus = []): int
    {
        return (int) $this->demander($auteur, $du, $au, $plus)->assertCreated()->json('id');
    }

    private function decider(int $conge, string $action, User $auteur, array $corps = []): TestResponse
    {
        return $this->agirEn($auteur)->postJson("/api/conges/{$conge}/{$action}", $corps);
    }

    private function fiche(int $conge, User $lecteur): TestResponse
    {
        return $this->agirEn($lecteur)->getJson("/api/conges/{$conge}");
    }

    private function prevenu(User $qui, int $conge, string $evenement): void
    {
        Notification::assertSentTo($qui, CongeNotification::class, fn (CongeNotification $n): bool => $n->evenement === $evenement && (int) $n->conge->getKey() === $conge);
    }

    private function pasPrevenu(User $qui, int $conge, string $evenement): void
    {
        Notification::assertNotSentTo($qui, CongeNotification::class, fn (CongeNotification $n): bool => $n->evenement === $evenement && (int) $n->conge->getKey() === $conge);
    }

    private function journal(string $evenement): int
    {
        return (int) $this->chez(fn () => Activity::query()->where('event', $evenement)->count());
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

    private function planifier(int $chantier, User $personne, string $debut, string $fin, bool $confirmation = false): TestResponse
    {
        return $this->agirEn($this->conducteur)->postJson('/api/interventions', [
            'chantier_id' => $chantier, 'utilisateur_ids' => [$personne->id], 'debut_le' => $debut, 'fin_le' => $fin, 'confirmation' => $confirmation,
        ]);
    }

    public function test_un_conge_se_demande_se_valide_ou_se_refuse(): void
    {
        // Le salarié choisit ses jours et envoie sa demande.
        $id = (int) $this->demander($this->salarie, 20, 24, ['commentaire' => 'Mariage de ma sœur'])->assertCreated()
            ->assertJsonPath('utilisateur.id', $this->salarie->id)->assertJsonPath('type', 'conge_paye')->assertJsonPath('type_libelle', 'Congé payé')
            ->assertJsonPath('premier_jour', $this->jour(20))->assertJsonPath('dernier_jour', $this->jour(24))
            ->assertJsonPath('debut_apres_midi', false)->assertJsonPath('fin_matin', false)
            ->assertJsonPath('commentaire', 'Mariage de ma sœur')
            ->assertJsonPath('statut', 'en_attente')->assertJsonPath('statut_libelle', 'En attente')
            ->assertJsonPath('saisi_par', null)->assertJsonPath('validation_directe', false)->assertJsonPath('interventions', null)
            ->assertJsonPath('actions_possibles', ['annuler'])
            ->json('id');
        $this->assertEquals(5, $this->fiche($id, $this->salarie)->json('jours'));
        // La Direction et les Ressources Humaines sont prévenues ; les autres, non.
        $this->prevenu($this->direction, $id, CongeNotification::A_VALIDER);
        $this->prevenu($this->rh, $id, CongeNotification::A_VALIDER);
        $this->pasPrevenu($this->conducteur, $id, CongeNotification::A_VALIDER);

        // Une demi-journée : l'après-midi seulement ; puis le matin du même jour, qui ne la chevauche pas.
        $apresMidi = (int) $this->demander($this->salarie, 30, 30, ['debut_apres_midi' => true, 'type' => 'recuperation'])->assertCreated()
            ->assertJsonPath('debut_apres_midi', true)->assertJsonPath('type_libelle', 'Récupération')->json('id');
        $this->assertEquals(0.5, $this->fiche($apresMidi, $this->salarie)->json('jours'));
        $this->demander($this->salarie, 30, 30, ['fin_matin' => true, 'type' => 'autre'])->assertCreated();

        // Les contrôles d'une demande.
        $this->demander($this->salarie, 40, 41, ['type' => 'maladie'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->demander($this->salarie, 41, 40)->assertUnprocessable()->assertJsonValidationErrors('dernier_jour');
        $this->demander($this->salarie, 40, 40, ['debut_apres_midi' => true, 'fin_matin' => true])->assertUnprocessable()->assertJsonValidationErrors('fin_matin');
        $this->demander($this->salarie, -2, 1)->assertUnprocessable()->assertJsonValidationErrors('premier_jour');
        $this->demander($this->salarie, 40, 100)->assertUnprocessable()->assertJsonValidationErrors('dernier_jour');
        $this->demander($this->salarie, 40, 99)->assertCreated();
        // Deux demandes en cours de la même personne ne se chevauchent pas.
        $this->demander($this->salarie, 24, 26)->assertUnprocessable()->assertJsonValidationErrors('premier_jour');
        $this->demander($this->macon, 24, 26)->assertCreated();

        // Chacun voit ses demandes, et pas celles des autres.
        $this->agirEn($this->salarie)->getJson('/api/conges')->assertOk()->assertJsonCount(4, 'data');
        $this->agirEn($this->macon)->getJson('/api/conges')->assertOk()->assertJsonCount(1, 'data');
        $this->fiche($id, $this->macon)->assertNotFound();
        $this->fiche($id, $this->conducteur)->assertNotFound();

        // Un valideur voit tout, avec le type et le commentaire, et décide.
        $this->agirEn($this->rh)->getJson('/api/conges')->assertOk()->assertJsonCount(5, 'data');
        $this->agirEn($this->rh)->getJson('/api/conges?utilisateur_id=' . $this->macon->id)->assertOk()->assertJsonCount(1, 'data');
        $this->agirEn($this->rh)->getJson('/api/conges?a_traiter=1')->assertOk()->assertJsonCount(5, 'data');
        $this->fiche($id, $this->rh)->assertOk()->assertJsonPath('commentaire', 'Mariage de ma sœur')->assertJsonPath('interventions', [])
            ->assertJsonPath('actions_possibles', ['valider', 'refuser', 'annuler']);
        $this->decider($id, 'valider', $this->salarie)->assertForbidden();
        $this->decider($id, 'valider', $this->conducteur)->assertForbidden();
        $this->decider($id, 'valider', $this->rh)->assertOk()
            ->assertJsonPath('statut', 'validee')->assertJsonPath('statut_libelle', 'Validée')->assertJsonPath('decide_par', $this->rh->name)
            ->assertJsonPath('actions_possibles', ['annuler']);
        $this->prevenu($this->salarie, $id, CongeNotification::VALIDE);
        $this->decider($id, 'valider', $this->direction)->assertUnprocessable()->assertJsonValidationErrors('conge');
        $this->decider($id, 'refuser', $this->direction, ['motif' => 'Trop tard'])->assertUnprocessable()->assertJsonValidationErrors('conge');
        $this->fiche($id, $this->salarie)->assertOk()->assertJsonPath('actions_possibles', ['demander_annulation']);

        // Un refus demande un motif.
        $this->decider($apresMidi, 'refuser', $this->direction)->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->decider($apresMidi, 'refuser', $this->direction, ['motif' => 'Chantier à livrer ce jour-là'])->assertOk()
            ->assertJsonPath('statut', 'refusee')->assertJsonPath('refus_motif', 'Chantier à livrer ce jour-là')->assertJsonPath('actions_possibles', []);
        $this->prevenu($this->salarie, $apresMidi, CongeNotification::REFUSE);
        // Une demande refusée ne bloque plus la période.
        $this->demander($this->salarie, 30, 30, ['debut_apres_midi' => true])->assertCreated();

        // Le journal garde la demande et la décision, sans recopier le commentaire.
        $demande = $this->chez(fn () => Activity::query()->where('event', 'conge_demande')->where('subject_id', $id)->sole());
        $this->assertEquals($this->salarie->id, $demande->causer_id);
        $this->assertTrue($demande->properties['commentaire']);
        $this->assertFalse($demande->properties['saisi_pour_un_autre']);
        $this->assertStringNotContainsString('Mariage', (string) json_encode($demande->properties, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $this->journal('conge_valide'));
        $this->assertSame(1, $this->journal('conge_refuse'));
    }

    public function test_personne_ne_decide_de_sa_propre_demande(): void
    {
        $autreRh = $this->creerUtilisateur($this->entreprise, 'Ressources Humaines');
        $autreDirection = $this->creerUtilisateur($this->entreprise, 'Direction');

        // Le congé d'une personne des Ressources Humaines : seule la Direction décide.
        $duRh = $this->conge($this->rh, 20, 22);
        $this->prevenu($this->direction, $duRh, CongeNotification::A_VALIDER);
        $this->pasPrevenu($autreRh, $duRh, CongeNotification::A_VALIDER);
        $this->fiche($duRh, $this->rh)->assertOk()->assertJsonPath('actions_possibles', ['annuler']);
        $this->decider($duRh, 'valider', $this->rh)->assertUnprocessable()->assertJsonValidationErrors('conge');
        $this->decider($duRh, 'valider', $autreRh)->assertUnprocessable()->assertJsonValidationErrors('conge');
        $this->decider($duRh, 'refuser', $autreRh, ['motif' => 'Non'])->assertUnprocessable()->assertJsonValidationErrors('conge');
        $this->fiche($duRh, $autreRh)->assertOk()->assertJsonPath('actions_possibles', []);

        // Le congé d'une personne de la Direction : une autre personne de la Direction décide.
        $deLaDirection = $this->conge($this->direction, 30, 32);
        $this->prevenu($autreDirection, $deLaDirection, CongeNotification::A_VALIDER);
        $this->pasPrevenu($this->rh, $deLaDirection, CongeNotification::A_VALIDER);
        $this->fiche($deLaDirection, $this->direction)->assertOk()->assertJsonPath('statut', 'en_attente')->assertJsonPath('validation_directe', false);
        $this->decider($deLaDirection, 'valider', $this->direction)->assertUnprocessable()->assertJsonValidationErrors('conge');
        $this->decider($deLaDirection, 'valider', $this->rh)->assertUnprocessable()->assertJsonValidationErrors('conge');

        // Ce qui attend chacun : les RH ne voient à traiter que ce qu'elles peuvent décider.
        $duSalarie = $this->conge($this->salarie, 20, 22);
        $aTraiter = fn (User $u): array => array_column($this->agirEn($u)->getJson('/api/conges?a_traiter=1')->assertOk()->json('data'), 'id');
        $this->assertEqualsCanonicalizing([$duSalarie], $aTraiter($autreRh));
        $this->assertEqualsCanonicalizing([$duSalarie, $duRh, $deLaDirection], $aTraiter($autreDirection));
        $this->assertEqualsCanonicalizing([$duSalarie, $duRh], $aTraiter($this->direction));

        $this->decider($duRh, 'valider', $this->direction)->assertOk()->assertJsonPath('statut', 'validee')->assertJsonPath('decide_par', $this->direction->name);
        $this->decider($deLaDirection, 'valider', $autreDirection)->assertOk()->assertJsonPath('statut', 'validee');

        // La seule personne de la Direction d'une entreprise : son congé est validé directement, et c'est écrit.
        $petite = $this->creerEntreprise();
        $patron = $this->creerUtilisateur($petite, 'Direction');
        $this->creerUtilisateur($petite, 'Ressources Humaines');
        $duPatron = (int) $this->demander($patron, 20, 22)->assertCreated()
            ->assertJsonPath('statut', 'validee')->assertJsonPath('validation_directe', true)->assertJsonPath('decide_par', null)->json('id');
        $entree = $this->chez(fn () => Activity::query()->where('event', 'conge_demande')->where('subject_id', $duPatron)->sole(), $petite);
        $this->assertTrue($entree->properties['validation_directe']);
        $this->assertSame('validee', $entree->properties['statut']);
    }

    public function test_un_valideur_saisit_un_conge_pour_un_salarie(): void
    {
        // Le salarié a prévenu par téléphone : les RH saisissent pour lui, même pour un jour passé.
        $id = (int) $this->demander($this->rh, -3, -2, ['utilisateur_id' => $this->salarie->id, 'type' => 'autre'])->assertCreated()
            ->assertJsonPath('utilisateur.id', $this->salarie->id)->assertJsonPath('saisi_par.id', $this->rh->id)->assertJsonPath('saisi_par.name', $this->rh->name)
            ->assertJsonPath('statut', 'en_attente')->assertJsonPath('actions_possibles', ['valider', 'refuser', 'annuler'])
            ->json('id');
        // Le salarié est prévenu et voit la demande ; celui qui a saisi n'est pas prévenu de sa propre saisie.
        $this->prevenu($this->salarie, $id, CongeNotification::SAISI_POUR_VOUS);
        $this->prevenu($this->direction, $id, CongeNotification::A_VALIDER);
        $this->pasPrevenu($this->rh, $id, CongeNotification::A_VALIDER);
        $this->fiche($id, $this->salarie)->assertOk()->assertJsonPath('saisi_par.id', $this->rh->id);
        // Celui qui a saisi peut valider : ce n'est pas son propre congé.
        $this->decider($id, 'valider', $this->rh)->assertOk()->assertJsonPath('statut', 'validee');
        $saisie = $this->chez(fn () => Activity::query()->where('event', 'conge_demande')->where('subject_id', $id)->sole());
        $this->assertTrue($saisie->properties['saisi_pour_un_autre']);
        $this->assertEquals($this->rh->id, $saisie->causer_id);
        $this->assertEquals($this->salarie->id, $saisie->properties['utilisateur_id']);

        // Seul un valideur saisit pour un autre ; la personne fait partie de l'entreprise.
        $this->demander($this->conducteur, 20, 21, ['utilisateur_id' => $this->salarie->id])->assertForbidden();
        $this->demander($this->salarie, 20, 21, ['utilisateur_id' => $this->macon->id])->assertForbidden();
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Salarié terrain');
        $this->demander($this->rh, 20, 21, ['utilisateur_id' => $etranger->id])->assertUnprocessable()->assertJsonValidationErrors('utilisateur_id');
        // Son propre identifiant : c'est une demande ordinaire.
        $this->demander($this->salarie, 20, 21, ['utilisateur_id' => $this->salarie->id])->assertCreated()->assertJsonPath('saisi_par', null);

        // Les RH peuvent saisir pour la Direction, sans pouvoir décider.
        $pourLaDirection = (int) $this->demander($this->rh, 20, 21, ['utilisateur_id' => $this->direction->id])->assertCreated()->assertJsonPath('actions_possibles', ['annuler'])->json('id');
        $this->decider($pourLaDirection, 'valider', $this->rh)->assertUnprocessable()->assertJsonValidationErrors('conge');
    }

    public function test_un_conge_s_annule_selon_son_statut(): void
    {
        // En attente : le demandeur annule librement.
        $enAttente = $this->conge($this->salarie, 20, 22);
        $this->decider($enAttente, 'annuler', $this->macon)->assertNotFound();
        $this->decider($enAttente, 'annuler', $this->salarie)->assertOk()->assertJsonPath('statut', 'annulee')->assertJsonPath('statut_libelle', 'Annulée')->assertJsonPath('actions_possibles', []);
        $this->decider($enAttente, 'annuler', $this->salarie)->assertUnprocessable()->assertJsonValidationErrors('conge');
        $this->decider($enAttente, 'valider', $this->rh)->assertUnprocessable()->assertJsonValidationErrors('conge');

        // Validé, pas encore commencé : le demandeur demande l'annulation, un valideur décide.
        $valide = $this->conge($this->salarie, 30, 32);
        $this->decider($valide, 'annulation', $this->rh, ['accepter' => true])->assertUnprocessable()->assertJsonValidationErrors('conge');
        $this->decider($valide, 'valider', $this->rh)->assertOk();
        $this->decider($valide, 'annulation', $this->rh, ['accepter' => true])->assertUnprocessable()->assertJsonValidationErrors('conge');
        $this->decider($valide, 'annuler', $this->salarie)->assertOk()
            ->assertJsonPath('statut', 'validee')->assertJsonPath('annulation_demandee', true)->assertJsonPath('actions_possibles', []);
        $this->prevenu($this->rh, $valide, CongeNotification::ANNULATION_DEMANDEE);
        $this->prevenu($this->direction, $valide, CongeNotification::ANNULATION_DEMANDEE);
        $this->decider($valide, 'annuler', $this->salarie)->assertUnprocessable()->assertJsonValidationErrors('conge');
        $this->fiche($valide, $this->rh)->assertOk()->assertJsonPath('actions_possibles', ['annuler', 'repondre_annulation']);
        $this->agirEn($this->rh)->getJson('/api/conges?a_traiter=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $valide);
        $this->decider($valide, 'annulation', $this->salarie, ['accepter' => true])->assertForbidden();

        // L'annulation est refusée, avec un motif : le congé reste validé.
        $this->decider($valide, 'annulation', $this->rh, ['accepter' => false])->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->decider($valide, 'annulation', $this->rh)->assertUnprocessable()->assertJsonValidationErrors('accepter');
        $this->decider($valide, 'annulation', $this->rh, ['accepter' => false, 'motif' => 'Remplaçant déjà prévu'])->assertOk()
            ->assertJsonPath('statut', 'validee')->assertJsonPath('annulation_demandee', false);
        $this->prevenu($this->salarie, $valide, CongeNotification::ANNULATION_REFUSEE);
        // Elle est redemandée, puis acceptée.
        $this->decider($valide, 'annuler', $this->salarie)->assertOk()->assertJsonPath('annulation_demandee', true);
        $this->decider($valide, 'annulation', $this->direction, ['accepter' => true])->assertOk()
            ->assertJsonPath('statut', 'annulee_apres_validation')->assertJsonPath('statut_libelle', 'Annulée après validation')
            ->assertJsonPath('annulation_demandee', false)->assertJsonPath('actions_possibles', []);
        $this->prevenu($this->salarie, $valide, CongeNotification::ANNULE);
        // La période est de nouveau libre.
        $this->demander($this->salarie, 30, 32)->assertCreated();

        // Un valideur annule un congé validé, avec un motif.
        $impose = $this->conge($this->macon, 40, 42);
        $this->decider($impose, 'valider', $this->rh)->assertOk();
        $this->decider($impose, 'annuler', $this->rh)->assertUnprocessable()->assertJsonValidationErrors('motif');
        $this->decider($impose, 'annuler', $this->rh, ['motif' => 'Chantier urgent, accord du salarié'])->assertOk()
            ->assertJsonPath('statut', 'annulee_apres_validation')->assertJsonPath('annulee_motif', 'Chantier urgent, accord du salarié');
        $this->prevenu($this->macon, $impose, CongeNotification::ANNULE);

        // Un congé déjà commencé : le demandeur ne l'annule plus, seul un valideur le corrige.
        $commence = (int) $this->demander($this->rh, -1, 3, ['utilisateur_id' => $this->macon->id])->assertCreated()->json('id');
        $this->decider($commence, 'valider', $this->rh)->assertOk();
        $this->fiche($commence, $this->macon)->assertOk()->assertJsonPath('actions_possibles', []);
        $this->decider($commence, 'annuler', $this->macon)->assertUnprocessable()->assertJsonValidationErrors('conge');
        $this->decider($commence, 'annuler', $this->direction, ['motif' => 'Il est revenu plus tôt'])->assertOk()->assertJsonPath('statut', 'annulee_apres_validation');

        // Une demande refusée ne s'annule pas.
        $refuse = $this->conge($this->macon, 50, 51);
        $this->decider($refuse, 'refuser', $this->rh, ['motif' => 'Non'])->assertOk();
        $this->decider($refuse, 'annuler', $this->macon)->assertUnprocessable()->assertJsonValidationErrors('conge');

        $this->assertSame(2, $this->journal('conge_annulation_demandee'));
        $this->assertSame(1, $this->journal('conge_annulation_refusee'));
        $this->assertSame(4, $this->journal('conge_annule'));
    }

    public function test_les_conges_et_le_planning(): void
    {
        $chantier = $this->chantier();
        $intervention = (int) $this->planifier($chantier, $this->salarie, $this->h(20, 8), $this->h(20, 17))->assertCreated()
            ->assertJsonPath('interventions.0.en_conflit', false)->assertJsonPath('interventions.0.absent', false)->json('interventions.0.id');
        $conge = $this->conge($this->salarie, 19, 21, ['commentaire' => 'Personnel']);
        $absence = ['utilisateur' => ['id' => $this->salarie->id, 'name' => $this->salarie->name], 'premier_jour' => $this->jour(19), 'dernier_jour' => $this->jour(21), 'debut_apres_midi' => false, 'fin_matin' => false,
            // Trois jours entiers : de minuit à minuit, à l'heure de Paris.
            'absent_du' => $this->h(19, 0), 'absent_au' => $this->h(22, 0)];

        // Tant qu'il n'est pas validé, un congé n'est pas une absence.
        $this->agirEn($this->conducteur)->getJson("/api/absences?du={$this->jour(15)}&au={$this->jour(25)}")->assertOk()->assertJsonPath('absences', []);

        // Le valideur voit les interventions touchées ; sans confirmation, rien n'est validé.
        $this->fiche($conge, $this->rh)->assertOk()->assertJsonCount(1, 'interventions')->assertJsonPath('interventions.0.id', $intervention)->assertJsonPath('interventions.0.chantier.id', $chantier);
        $this->decider($conge, 'valider', $this->rh)->assertStatus(409)
            ->assertJsonPath('motif', 'interventions_pendant_conge')->assertJsonCount(1, 'interventions')
            ->assertJsonPath('interventions.0.id', $intervention)->assertJsonPath('interventions.0.debut_le', $this->h(20, 8));
        $this->fiche($conge, $this->salarie)->assertJsonPath('statut', 'en_attente');
        $this->decider($conge, 'valider', $this->rh, ['confirmation' => true])->assertOk()->assertJsonPath('statut', 'validee');
        $validation = $this->chez(fn () => Activity::query()->where('event', 'conge_valide')->sole());
        $this->assertEquals([$intervention], $validation->properties['interventions_confirmees']);

        // L'intervention reste au planning, marquée en conflit : quelqu'un décidera.
        $this->agirEn($this->conducteur)->getJson("/api/interventions/{$intervention}")->assertOk()
            ->assertJsonPath('statut', 'planifiee')->assertJsonPath('en_conflit', true)->assertJsonPath('absent', true);
        $this->agirEn($this->conducteur)->getJson("/api/planning?du={$this->jour(15)}&au={$this->jour(25)}")->assertOk()
            ->assertJsonPath('interventions.0.id', $intervention)->assertJsonPath('interventions.0.en_conflit', true)->assertJsonPath('interventions.0.absent', true)
            // La vue du planning dit qui est absent, sans le type ni le commentaire.
            ->assertJsonPath('absences', [$absence]);

        // Planifier quelqu'un pendant son congé : le même avertissement qu'un conflit.
        $this->planifier($chantier, $this->salarie, $this->h(21, 8), $this->h(21, 12))->assertStatus(409)
            ->assertJsonPath('motif', 'conflit_planning')->assertJsonPath('conflits.0.utilisateur.id', $this->salarie->id)
            ->assertJsonPath('conflits.0.interventions', [])
            ->assertJsonPath('conflits.0.absences', [array_diff_key($absence, ['utilisateur' => true])]);
        $pendant = (int) $this->planifier($chantier, $this->salarie, $this->h(21, 8), $this->h(21, 12), true)->assertCreated()
            ->assertJsonPath('interventions.0.en_conflit', true)->assertJsonPath('interventions.0.absent', true)->json('interventions.0.id');
        $planifiee = $this->chez(fn () => Activity::query()->where('event', 'created')->where('subject_id', $pendant)->where('description', 'like', 'Intervention planifiée%')->sole());
        $this->assertTrue($planifiee->properties['pendant_absence']);
        $this->assertTrue($planifiee->properties['conflit_confirme']);
        // Déplacer une intervention dans un congé redemande confirmation.
        $apres = (int) $this->planifier($chantier, $this->salarie, $this->h(23, 8), $this->h(23, 12))->assertCreated()->assertJsonPath('interventions.0.absent', false)->json('interventions.0.id');
        $this->agirEn($this->conducteur)->putJson("/api/interventions/{$apres}", ['debut_le' => $this->h(19, 8), 'fin_le' => $this->h(19, 12)])->assertStatus(409)->assertJsonPath('motif', 'conflit_planning');

        // Une demi-journée : le matin en congé, l'après-midi libre.
        $matin = $this->conge($this->macon, 40, 40, ['fin_matin' => true]);
        $this->decider($matin, 'valider', $this->direction)->assertOk();
        $this->planifier($chantier, $this->macon, $this->h(40, 13), $this->h(40, 17))->assertCreated()->assertJsonPath('interventions.0.absent', false);
        $this->planifier($chantier, $this->macon, $this->h(40, 8), $this->h(40, 12))->assertStatus(409);

        // Les absences : les RH et ceux qui voient tout le planning voient celles de tous ; les autres, les leurs.
        $periode = "du={$this->jour(15)}&au={$this->jour(45)}";
        foreach ([$this->rh, $this->conducteur, $this->direction] as $lecteur) {
            $this->agirEn($lecteur)->getJson("/api/absences?{$periode}")->assertOk()->assertJsonCount(2, 'absences')->assertJsonPath('absences.0', $absence);
        }
        $this->agirEn($this->rh)->getJson("/api/absences?{$periode}&utilisateur_id=" . $this->macon->id)->assertOk()->assertJsonCount(1, 'absences')->assertJsonPath('absences.0.fin_matin', true);
        $this->agirEn($this->salarie)->getJson("/api/absences?{$periode}")->assertOk()->assertJsonPath('absences', [$absence]);
        $this->agirEn($this->salarie)->getJson("/api/absences?{$periode}&utilisateur_id=" . $this->macon->id)->assertOk()->assertJsonPath('absences', [$absence]);
        $this->agirEn($this->salarie)->getJson("/api/planning?{$periode}")->assertOk()->assertJsonPath('perimetre', 'le_sien')->assertJsonPath('absences', [$absence]);
        // Les RH voient les absences, pas les interventions ni les chantiers.
        $this->agirEn($this->rh)->getJson("/api/planning?{$periode}")->assertForbidden();
        $this->agirEn($this->rh)->getJson("/api/chantiers/{$chantier}")->assertForbidden();
        // Les bornes de la période.
        $this->agirEn($this->rh)->getJson('/api/absences')->assertUnprocessable()->assertJsonValidationErrors(['du', 'au']);
        $this->agirEn($this->rh)->getJson("/api/absences?du={$this->jour(25)}&au={$this->jour(15)}")->assertUnprocessable()->assertJsonValidationErrors('au');
        $this->agirEn($this->rh)->getJson("/api/absences?du={$this->jour(0)}&au={$this->jour(62)}")->assertUnprocessable()->assertJsonValidationErrors('au');

        // Le congé est annulé : l'intervention n'est plus en conflit.
        $this->decider($conge, 'annuler', $this->rh, ['motif' => 'Reporté'])->assertOk();
        $this->agirEn($this->conducteur)->getJson("/api/interventions/{$intervention}")->assertOk()->assertJsonPath('en_conflit', false)->assertJsonPath('absent', false);
        $this->agirEn($this->conducteur)->getJson("/api/absences?{$periode}")->assertOk()->assertJsonCount(1, 'absences');
    }

    public function test_l_heure_de_coupure_d_une_demi_journee_se_regle(): void
    {
        $administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $regler = fn (User $auteur, mixed $valeur): TestResponse => $this->agirEn($auteur)->putJson('/api/parametres/conges_heure_coupure', ['valeur' => $valeur]);
        $reglage = fn (User $lecteur): mixed => collect($this->agirEn($lecteur)->getJson('/api/parametres')->assertOk()->json())->keyBy('cle')['conges_heure_coupure']['valeur'];
        $onzeHeuresTrente = Carbon::now('Europe/Paris')->addDays(34)->setTime(11, 30)->toIso8601String();

        // Sans réglage : midi.
        $this->assertSame('12:00', $reglage($this->direction));
        $aMidi = (int) $this->demander($this->macon, 30, 30, ['fin_matin' => true])->assertCreated()
            ->assertJsonPath('absent_du', $this->h(30, 0))->assertJsonPath('absent_au', $this->h(30, 12))->json('id');

        // La Direction et l'Administratif règlent l'heure ; les autres, non. Les heures sont une liste fermée.
        foreach ([$this->rh, $this->conducteur, $this->salarie] as $autre) {
            $regler($autre, '13:00')->assertForbidden();
        }
        foreach (['10:30', '12:15', '14:30', 'midi', '13h'] as $refusee) {
            $regler($this->direction, $refusee)->assertUnprocessable();
        }
        $this->assertSame(0, $this->journal('reglage_conges'));
        $regler($administratif, '13:00')->assertOk();
        $this->assertSame('13:00', $reglage($this->direction));
        $this->assertSame(1, $this->journal('reglage_conges'));
        $trace = $this->chez(fn () => Activity::query()->where('event', 'reglage_conges')->sole());
        $this->assertEquals(['cle' => 'conges_heure_coupure', 'valeur' => '13:00'], $trace->properties->all());

        // Un congé déjà posé garde son heure : le réglage ne le déplace pas.
        $this->fiche($aMidi, $this->macon)->assertOk()->assertJsonPath('absent_au', $this->h(30, 12));

        // Une nouvelle demande prend la nouvelle heure : l'après-midi commence à 13 h.
        $aTreize = (int) $this->demander($this->macon, 32, 32, ['debut_apres_midi' => true])->assertCreated()
            ->assertJsonPath('absent_du', $this->h(32, 13))->assertJsonPath('absent_au', $this->h(33, 0))->json('id');
        $this->assertEquals(0.5, $this->fiche($aTreize, $this->macon)->json('jours'));
        $this->decider($aTreize, 'valider', $this->direction)->assertOk();
        // Le planning suit : libre jusqu'à 13 h, absent ensuite.
        $chantier = $this->chantier();
        $this->planifier($chantier, $this->macon, $this->h(32, 8), $this->h(32, 13))->assertCreated()->assertJsonPath('interventions.0.absent', false);
        $this->planifier($chantier, $this->macon, $this->h(32, 13), $this->h(32, 17))->assertStatus(409)->assertJsonPath('motif', 'conflit_planning');
        $this->agirEn($this->conducteur)->getJson("/api/absences?du={$this->jour(31)}&au={$this->jour(33)}")->assertOk()
            ->assertJsonCount(1, 'absences')->assertJsonPath('absences.0.absent_du', $this->h(32, 13));

        // Une demi-heure se règle aussi : le matin finit à 11 h 30.
        $regler($this->direction, '11:30')->assertOk();
        $this->demander($this->macon, 34, 34, ['fin_matin' => true])->assertCreated()
            ->assertJsonPath('absent_du', $this->h(34, 0))->assertJsonPath('absent_au', $onzeHeuresTrente);
        $this->assertSame(2, $this->journal('reglage_conges'));

        // Chaque entreprise a son heure : une autre garde midi.
        $ailleurs = $this->creerEntreprise();
        $directionAilleurs = $this->creerUtilisateur($ailleurs, 'Direction');
        $maconAilleurs = $this->creerUtilisateur($ailleurs, 'Salarié terrain');
        $this->assertSame('12:00', $reglage($directionAilleurs));
        $this->demander($maconAilleurs, 34, 34, ['fin_matin' => true])->assertCreated()->assertJsonPath('absent_au', $this->h(34, 12));
        $this->assertSame(0, (int) $this->chez(fn () => Activity::query()->where('event', 'reglage_conges')->count(), $ailleurs));
    }

    public function test_les_droits_et_le_cloisonnement(): void
    {
        // Tous les rôles posent des congés.
        $demandes = [];
        foreach (['Direction', 'Commercial', 'Conducteur travaux', 'Administratif', 'Salarié terrain', 'Ressources Humaines'] as $rang => $role) {
            $personne = $this->creerUtilisateur($this->entreprise, $role);
            $demandes[$role] = [$personne, $this->conge($personne, 20 + $rang, 20 + $rang)];
        }

        // Seuls la Direction et les Ressources Humaines décident ; les autres ne voient que leurs demandes.
        [$commercial, $duCommercial] = $demandes['Commercial'];
        foreach (['Commercial', 'Conducteur travaux', 'Administratif', 'Salarié terrain'] as $role) {
            [$personne, $sienne] = $demandes[$role];
            $this->agirEn($personne)->getJson('/api/conges')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $sienne);
            $this->agirEn($personne)->getJson('/api/conges?utilisateur_id=' . $commercial->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $sienne);
            $this->decider($sienne, 'valider', $personne)->assertForbidden();
            $this->decider($sienne, 'refuser', $personne, ['motif' => 'Non'])->assertForbidden();
            $this->decider($sienne, 'annulation', $personne, ['accepter' => true])->assertForbidden();
        }
        $this->agirEn($this->rh)->getJson('/api/conges')->assertOk()->assertJsonCount(6, 'data');
        $this->agirEn($this->rh)->getJson('/api/conges?les_miennes=1')->assertOk()->assertJsonCount(0, 'data');
        $this->agirEn($this->rh)->getJson('/api/conges?statut=validee')->assertOk()->assertJsonCount(0, 'data');
        $this->decider($duCommercial, 'valider', $this->rh)->assertOk();
        $this->agirEn($this->direction)->getJson('/api/conges?statut=validee')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $duCommercial);

        // Une autre entreprise ne voit rien et n'atteint rien.
        $ailleurs = $this->creerEntreprise();
        $rhAilleurs = $this->creerUtilisateur($ailleurs, 'Ressources Humaines');
        $this->agirEn($rhAilleurs)->getJson('/api/conges')->assertOk()->assertJsonCount(0, 'data');
        $this->fiche($duCommercial, $rhAilleurs)->assertNotFound();
        $this->decider($duCommercial, 'annuler', $rhAilleurs, ['motif' => 'Essai'])->assertNotFound();
        $this->decider($demandes['Administratif'][1], 'valider', $rhAilleurs)->assertNotFound();
        $this->agirEn($rhAilleurs)->getJson("/api/absences?du={$this->jour(15)}&au={$this->jour(30)}")->assertOk()->assertJsonPath('absences', []);
        $this->assertSame(0, $this->chez(fn () => Conge::query()->count(), $ailleurs));
        $this->assertSame(6, $this->chez(fn () => Conge::query()->count()));

        // La base refuse elle-même un type « maladie », un statut inconnu et une période inversée.
        foreach (['conges_type_check' => ['type' => 'maladie'], 'conges_statut_check' => ['statut' => 'peut_etre'], 'conges_periode_check' => ['dernier_jour' => '2000-01-01']] as $contrainte => $valeurs) {
            try {
                DB::transaction(fn () => DB::table('conges')->where('id', $duCommercial)->update($valeurs));
                $this->fail("La base a accepté : {$contrainte}.");
            } catch (QueryException $refus) {
                $this->assertStringContainsString($contrainte, $refus->getMessage());
            }
        }

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/conges')->assertUnauthorized();
        $this->getJson("/api/conges/{$duCommercial}")->assertUnauthorized();
        $this->postJson('/api/conges', ['type' => 'conge_paye', 'premier_jour' => $this->jour(20), 'dernier_jour' => $this->jour(20)])->assertUnauthorized();
        $this->postJson("/api/conges/{$duCommercial}/valider")->assertUnauthorized();
        $this->getJson("/api/absences?du={$this->jour(15)}&au={$this->jour(30)}")->assertUnauthorized();
    }
}
