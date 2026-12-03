<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Client;
use App\Models\DerogationDevis;
use App\Models\Devis;
use App\Models\EtapePipeline;
use App\Models\Motif;
use App\Models\Opportunite;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AutomatisationDevis;
use App\Services\Devis\AutomatisationsDevis;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.7, lot A : automatisations des devis (décisions du 2 décembre 2026).
 *
 * Expiration des devis et des dérogations, alertes de relance et de fin de
 * validité, relance notée par le commercial, filtre « À relancer »,
 * propositions d'annulation et de clôture. Aucun e-mail ne part vers le client.
 */
class DevisAutomatisationsTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $commercial;

    private int $compteur = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    /**
     * Un instant donné à l'heure de Paris, rendu en UTC (comme en base).
     */
    private function paris(string $date, string $heure = '10:00'): Carbon
    {
        return Carbon::parse($date . ' ' . $heure, 'Europe/Paris')->utc();
    }

    /**
     * Devis créé directement en base, dans le statut voulu.
     *
     * @param array<string, mixed> $forces Colonnes forcées (statut, envoye_le, date_expiration...).
     */
    private function devis(array $forces = [], ?User $auteur = null, ?Tenant $entreprise = null, array $client = []): Devis
    {
        $auteur ??= $this->commercial;

        return $this->chez(function () use ($forces, $auteur, $client): Devis {
            $fiche = Client::create(array_merge(['type' => 'particulier', 'nom' => 'Dupont'], $client));
            $devis = Devis::create([
                'client_id' => $fiche->id,
                'titre' => 'Salle de bain',
                'numero' => 'D-TEST-' . (++$this->compteur),
                'auteur_id' => $auteur->id,
                'portee' => 'entreprise',
            ]);
            $devis->forceFill(array_merge(['date_expiration' => '2027-06-30'], $forces))->save();

            return $devis;
        }, $entreprise);
    }

    private function relire(Devis $devis, ?Tenant $entreprise = null): Devis
    {
        return $this->chez(fn () => Devis::withTrashed()->findOrFail($devis->id), $entreprise);
    }

    private function nuit(string $date): void
    {
        tenancy()->end();
        $this->artisan('devis:automatisations', ['--date' => $date])->assertSuccessful();
    }

    private function affaire(?User $commercial = null): Opportunite
    {
        return $this->chez(function () use ($commercial): Opportunite {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin']);

            return Opportunite::create([
                'client_id' => $client->id,
                'titre' => 'Rénovation',
                'commercial_id' => ($commercial ?? $this->commercial)->id,
                'prochaine_action' => 'Appeler le client',
                'prochaine_action_le' => now()->addDays(3)->toDateString(),
            ]);
        });
    }

    /**
     * @return list<string>
     */
    private function types(mixed $propositions): array
    {
        return collect($propositions)->pluck('type')->all();
    }

    public function test_un_devis_envoye_expire_apres_sa_date_et_le_journal_dit_systeme(): void
    {
        $devis = $this->devis(['statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-09'), 'date_expiration' => '2026-12-09']);
        $autre = $this->devis(['statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-09')]);

        $this->nuit('2026-12-10');

        $this->assertSame('expire', $this->relire($devis)->statut);
        $this->assertSame('envoye', $this->relire($autre)->statut);

        $entree = $this->chez(fn () => Activity::query()
            ->where('event', 'statut')->where('subject_id', $devis->id)->where('properties->vers', 'expire')->firstOrFail());
        $this->assertSame('system', $entree->triggered_by);
        $this->assertSame('devis_expiration', $entree->automation_rule);
        $this->assertNull($entree->causer_id);

        Notification::assertSentTo($this->commercial, AutomatisationDevis::class, fn (AutomatisationDevis $n): bool => $n->evenement === AutomatisationDevis::DEVIS_EXPIRE
            && $n->devis->is($devis) && $n->via($this->commercial) === ['database', 'mail']);

        // Une action humaine faite ensuite reste « humaine » dans le journal.
        $this->agirEn($this->commercial)->postJson("/api/devis/{$autre->id}/relancer")->assertOk();
        $humaine = $this->chez(fn () => Activity::query()
            ->where('event', 'statut')->where('subject_id', $autre->id)->where('properties->vers', 'relance_1')->firstOrFail());
        $this->assertSame('human', $humaine->triggered_by);
        $this->assertNull($humaine->automation_rule);
        $this->assertSame($this->commercial->id, (int) $humaine->causer_id);
    }

    public function test_le_dernier_jour_un_brouillon_et_une_negociation_n_expirent_pas(): void
    {
        $dernierJour = $this->devis(['statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-09'), 'date_expiration' => '2026-12-10']);
        $brouillon = $this->devis(['date_expiration' => '2026-11-01']);
        $negociation = $this->devis(['statut' => 'negociation', 'envoye_le' => $this->paris('2026-12-09'), 'date_expiration' => '2026-12-01']);
        $relance = $this->devis(['statut' => 'relance_2', 'envoye_le' => $this->paris('2026-12-09'), 'date_expiration' => '2026-12-01']);

        $this->nuit('2026-12-10');

        $this->assertSame('envoye', $this->relire($dernierJour)->statut);
        $this->assertSame('en_preparation', $this->relire($brouillon)->statut);
        $this->assertSame('negociation', $this->relire($negociation)->statut);
        $this->assertSame('expire', $this->relire($relance)->statut);

        // Le lendemain du dernier jour, le devis expire.
        $this->nuit('2026-12-11');
        $this->assertSame('expire', $this->relire($dernierJour)->statut);
    }

    public function test_chaque_entreprise_est_traitee_et_reste_isolee(): void
    {
        $voisine = $this->creerEntreprise();
        $voisin = $this->creerUtilisateur($voisine, 'Commercial');

        $ici = $this->devis(['statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-09'), 'date_expiration' => '2026-12-01']);
        $labas = $this->devis(['statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-09'), 'date_expiration' => '2026-12-01'], $voisin, $voisine);

        $this->nuit('2026-12-10');

        $this->assertSame('expire', $this->relire($ici)->statut);
        $this->assertSame('expire', $this->relire($labas, $voisine)->statut);

        Notification::assertSentToTimes($this->commercial, AutomatisationDevis::class, 1);
        Notification::assertSentToTimes($voisin, AutomatisationDevis::class, 1);
        Notification::assertSentTo($voisin, AutomatisationDevis::class, fn (AutomatisationDevis $n): bool => $n->devis->is($labas));

        $this->assertSame(1, $this->chez(fn () => Activity::query()->where('automation_rule', 'devis_expiration')->count()));
        $this->assertSame(1, $this->chez(fn () => Activity::query()->where('automation_rule', 'devis_expiration')->count(), $voisine));
    }

    public function test_chaque_version_et_chaque_avenant_a_sa_propre_date(): void
    {
        $v1 = $this->devis(['statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-09'), 'date_expiration' => '2026-12-05']);
        $v2 = $this->devis(['statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-09'), 'date_expiration' => '2026-12-31', 'version_origine_id' => $v1->id, 'rang_version' => 2]);

        $signe = $this->devis(['statut' => 'accepte', 'envoye_le' => $this->paris('2026-11-01'), 'date_expiration' => '2026-11-30']);
        $avenant = $this->devis(['statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-09'), 'date_expiration' => '2026-12-05', 'devis_parent_id' => $signe->id, 'rang_avenant' => 1]);

        $this->nuit('2026-12-10');

        $this->assertSame('expire', $this->relire($v1)->statut);
        $this->assertSame('envoye', $this->relire($v2)->statut);
        $this->assertSame('accepte', $this->relire($signe)->statut);
        $this->assertSame('expire', $this->relire($avenant)->statut);
    }

    public function test_les_alertes_de_relance_partent_une_seule_fois_par_niveau(): void
    {
        $devis = $this->devis(['statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-01')]);
        $relance = fn (string $evenement): \Closure => fn (AutomatisationDevis $n): bool => $n->evenement === $evenement && $n->devis->is($devis);

        $this->nuit('2026-12-03');
        Notification::assertNothingSent();

        $this->nuit('2026-12-04');
        $this->nuit('2026-12-04');
        $this->nuit('2026-12-06');
        Notification::assertSentToTimes($this->commercial, AutomatisationDevis::class, 1);
        Notification::assertSentTo($this->commercial, AutomatisationDevis::class, fn (AutomatisationDevis $n): bool => $relance(AutomatisationDevis::RELANCE_1)($n) && $n->contexte['jours'] === 3);

        $this->nuit('2026-12-08');
        Notification::assertSentTo($this->commercial, AutomatisationDevis::class, $relance(AutomatisationDevis::RELANCE_2));

        $this->nuit('2026-12-11');
        $this->nuit('2026-12-20');
        Notification::assertSentTo($this->commercial, AutomatisationDevis::class, $relance(AutomatisationDevis::RELANCE_3));
        Notification::assertSentToTimes($this->commercial, AutomatisationDevis::class, 3);

        // Le statut ne change pas tout seul : c'est le commercial qui note la relance.
        $this->assertSame('envoye', $this->relire($devis)->statut);
        $this->assertSame(3, (int) $this->relire($devis)->relance_alerte_niveau);

        $entrees = $this->chez(fn () => Activity::query()->where('event', 'alerte_relance')->where('subject_id', $devis->id)->get());
        $this->assertCount(3, $entrees);
        $this->assertSame(['system'], $entrees->pluck('triggered_by')->unique()->values()->all());
        $this->assertSame(['devis_relance'], $entrees->pluck('automation_rule')->unique()->values()->all());
    }

    public function test_pas_d_alerte_de_relance_si_ne_plus_demarcher_affaire_gagnee_ou_negociation(): void
    {
        $envoi = ['envoye_le' => $this->paris('2026-12-01')];

        $this->devis(array_merge($envoi, ['statut' => 'envoye']), null, null, ['ne_plus_demarcher_le' => '2026-11-15']);
        $this->devis(array_merge($envoi, ['statut' => 'negociation']));
        $this->devis(array_merge($envoi, ['statut' => 'accepte']));
        $this->devis($envoi);

        $gagnee = $this->affaire();
        $this->chez(fn () => $gagnee->forceFill(['etape_id' => EtapePipeline::query()->where('code', 'gagne')->value('id')])->save());
        $this->devis(array_merge($envoi, ['statut' => 'envoye', 'opportunite_id' => $gagnee->id]));

        $this->nuit('2026-12-12');

        Notification::assertNothingSent();
    }

    public function test_une_relance_deja_notee_ne_declenche_pas_l_alerte(): void
    {
        $devis = $this->devis(['statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-01')]);

        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis->id}/relancer")->assertOk();
        $this->nuit('2026-12-04');

        Notification::assertNothingSent();
        $this->assertSame(1, (int) $this->relire($devis)->relance_alerte_niveau);

        // La deuxième relance reste à faire : l'alerte du niveau 2 part.
        $this->nuit('2026-12-08');
        Notification::assertSentTo($this->commercial, AutomatisationDevis::class, fn (AutomatisationDevis $n): bool => $n->evenement === AutomatisationDevis::RELANCE_2);
    }

    public function test_le_commercial_note_ses_relances(): void
    {
        $devis = $this->devis(['statut' => 'envoye', 'envoye_le' => now()->subDays(4)]);

        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis->id}/relancer", ['note' => 'Message laissé sur le répondeur.'])
            ->assertOk()
            ->assertJsonPath('statut', 'relance_1')
            ->assertJsonPath('statut_libelle', 'Relance 1')
            ->assertJsonPath('relance.relances_faites', 1)
            ->assertJsonPath('relance.prochaine', 'relance_2')
            ->assertJsonPath('avertissement', null);

        $entree = $this->chez(fn () => Activity::query()->where('event', 'statut')->where('subject_id', $devis->id)->where('properties->vers', 'relance_1')->firstOrFail());
        $this->assertSame('Message laissé sur le répondeur.', $entree->properties['motif']);

        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis->id}/relancer")->assertOk()
            ->assertJsonPath('statut', 'relance_2')
            ->assertJsonPath('relance.prochaine', 'appel');

        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis->id}/relancer")
            ->assertUnprocessable()->assertJsonValidationErrors('statut');

        $brouillon = $this->devis();
        $this->agirEn($this->commercial)->postJson("/api/devis/{$brouillon->id}/relancer")
            ->assertUnprocessable()->assertJsonValidationErrors('statut');

        // Aucun e-mail ni message ne part vers qui que ce soit pour une relance notée.
        Notification::assertNothingSent();
    }

    public function test_noter_une_relance_respecte_les_droits_et_les_entreprises(): void
    {
        $devis = $this->devis(['statut' => 'envoye', 'envoye_le' => now()->subDays(4)]);
        $administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $voisine = $this->creerEntreprise();
        $voisin = $this->creerUtilisateur($voisine, 'Commercial');

        $this->agirEn($administratif)->postJson("/api/devis/{$devis->id}/relancer")->assertForbidden();
        $this->agirEn($voisin)->postJson("/api/devis/{$devis->id}/relancer")->assertNotFound();
        $this->assertSame('envoye', $this->relire($devis)->statut);

        // Un client « ne plus démarcher » : la relance reste possible, mais la note est obligatoire.
        $bloque = $this->devis(['statut' => 'envoye', 'envoye_le' => now()->subDays(4)], null, null, ['ne_plus_demarcher_le' => '2026-11-15']);
        $this->agirEn($this->commercial)->postJson("/api/devis/{$bloque->id}/relancer")
            ->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->agirEn($this->commercial)->postJson("/api/devis/{$bloque->id}/relancer", ['note' => '   '])
            ->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->assertSame('envoye', $this->relire($bloque)->statut);

        $reponse = $this->agirEn($this->commercial)->postJson("/api/devis/{$bloque->id}/relancer", ['note' => 'Le client a demandé à être rappelé.'])->assertOk();
        $this->assertSame('relance_1', $reponse->json('statut'));
        $this->assertNotNull($reponse->json('avertissement'));
        $entree = $this->chez(fn () => Activity::query()->where('event', 'statut')->where('subject_id', $bloque->id)->where('properties->vers', 'relance_1')->firstOrFail());
        $this->assertSame('Le client a demandé à être rappelé.', $entree->properties['motif']);
        $this->assertTrue($reponse->json('relance.exclue'));
        $this->assertFalse($reponse->json('relance.a_relancer'));
    }

    public function test_un_visiteur_non_connecte_est_refuse(): void
    {
        $devis = $this->devis(['statut' => 'envoye', 'envoye_le' => now()->subDays(4)]);
        tenancy()->end();
        $this->app['auth']->forgetGuards();

        $this->postJson("/api/devis/{$devis->id}/relancer")->assertUnauthorized();
        $this->getJson('/api/devis?a_relancer=1')->assertUnauthorized();
    }

    public function test_le_filtre_a_relancer_et_le_bloc_relance_de_la_fiche(): void
    {
        $a = $this->devis(['statut' => 'envoye', 'envoye_le' => now()->subDays(4)]);
        $this->devis(['statut' => 'envoye', 'envoye_le' => now()->subDays(1)]);
        $this->devis(['statut' => 'relance_1', 'envoye_le' => now()->subDays(4)]);
        $d = $this->devis(['statut' => 'relance_1', 'envoye_le' => now()->subDays(8)]);
        $e = $this->devis(['statut' => 'relance_2', 'envoye_le' => now()->subDays(11)]);
        $this->devis(['statut' => 'envoye', 'envoye_le' => now()->subDays(5)], null, null, ['ne_plus_demarcher_le' => '2026-11-15']);
        $this->devis(['statut' => 'negociation', 'envoye_le' => now()->subDays(20)]);
        $this->devis(['statut' => 'accepte', 'envoye_le' => now()->subDays(20)]);
        $this->devis();

        $liste = $this->agirEn($this->commercial)->getJson('/api/devis?a_relancer=1')->assertOk();
        $this->assertEqualsCanonicalizing([$a->id, $d->id, $e->id], collect($liste->json('data'))->pluck('id')->all());

        $this->agirEn($this->commercial)->getJson("/api/devis/{$a->id}")->assertOk()
            ->assertJsonPath('relance.jours_depuis_envoi', 4)
            ->assertJsonPath('relance.prochaine', 'relance_1')
            ->assertJsonPath('relance.prevue_a_jours', 3)
            ->assertJsonPath('relance.a_relancer', true);

        $this->agirEn($this->commercial)->getJson("/api/devis/{$e->id}")->assertOk()
            ->assertJsonPath('relance.prochaine', 'appel')
            ->assertJsonPath('relance.a_relancer', true);

        $brouillon = $this->devis();
        $this->agirEn($this->commercial)->getJson("/api/devis/{$brouillon->id}")->assertOk()
            ->assertJsonPath('relance', null);
    }

    public function test_l_alerte_de_fin_de_validite_part_une_seule_fois(): void
    {
        $envoye = $this->devis(['statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-09'), 'date_expiration' => '2026-12-15']);
        $negociation = $this->devis(['statut' => 'negociation', 'envoye_le' => $this->paris('2026-12-09'), 'date_expiration' => '2026-12-14']);
        $this->devis(['date_expiration' => '2026-12-12']);

        $this->nuit('2026-12-08');
        Notification::assertNothingSent();

        $this->nuit('2026-12-10');
        $this->nuit('2026-12-11');

        Notification::assertSentToTimes($this->commercial, AutomatisationDevis::class, 2);
        Notification::assertSentTo($this->commercial, AutomatisationDevis::class, fn (AutomatisationDevis $n): bool => $n->evenement === AutomatisationDevis::FIN_VALIDITE
            && $n->devis->is($envoye) && $n->contexte['jours'] === 5 && $n->contexte['date'] === '15/12/2026');
        Notification::assertSentTo($this->commercial, AutomatisationDevis::class, fn (AutomatisationDevis $n): bool => $n->evenement === AutomatisationDevis::FIN_VALIDITE
            && $n->devis->is($negociation) && $n->contexte['jours'] === 4);

        $entree = $this->chez(fn () => Activity::query()->where('event', 'alerte_fin_validite')->where('subject_id', $envoye->id)->firstOrFail());
        $this->assertSame('system', $entree->triggered_by);
        $this->assertSame('devis_fin_validite', $entree->automation_rule);
    }

    public function test_une_derogation_sans_reponse_expire_et_le_devis_revient_en_preparation(): void
    {
        $this->agirEn($this->direction)->putJson('/api/parametres/seuils/marge_globale_min', ['valeur' => 20])->assertOk();
        $devis = $this->devis();
        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis->id}/lignes", [
            'libelle' => 'Pose de carrelage', 'quantite' => 1, 'prix_unitaire_ht' => 100, 'prix_revient_unitaire' => 70,
        ])->assertCreated();
        $demande = fn (): int => $this->agirEn($this->commercial)->postJson("/api/devis/{$devis->id}/derogations", [
            'type_seuil' => 'marge_globale_min', 'valeur_demandee' => 15, 'motif' => 'Client fidèle, chantier de référence.',
        ])->assertCreated()->json('id');
        $dans = fn (int $jours): string => AutomatisationsDevis::aujourdhui()->addDays($jours)->toDateString();

        $premiere = $demande();
        $this->assertSame('en_attente_derogation', $this->relire($devis)->statut);

        $this->nuit($dans(6));
        $this->assertSame(DerogationDevis::EN_ATTENTE, $this->chez(fn () => DerogationDevis::query()->findOrFail($premiere)->statut));

        $this->nuit($dans(7));
        $this->assertSame(DerogationDevis::EXPIREE, $this->chez(fn () => DerogationDevis::query()->findOrFail($premiere)->statut));
        $this->assertSame('en_preparation', $this->relire($devis)->statut);
        Notification::assertSentTo($this->commercial, AutomatisationDevis::class, fn (AutomatisationDevis $n): bool => $n->evenement === AutomatisationDevis::DEROGATION_EXPIREE && $n->devis->is($devis));

        $entrees = $this->chez(fn () => Activity::query()->where('automation_rule', 'derogation_expiree')->where('subject_id', $devis->id)->get());
        $this->assertEqualsCanonicalizing(['derogation_expiree', 'statut'], $entrees->pluck('event')->all());
        $this->assertSame(['system'], $entrees->pluck('triggered_by')->unique()->values()->all());

        // Le commercial peut refaire une demande ; la Direction raccourcit le délai.
        $seconde = $demande();
        $this->agirEn($this->direction)->putJson('/api/parametres/derogation_expiration_jours', ['valeur' => 2])->assertOk();
        $this->nuit($dans(1));
        $this->assertSame(DerogationDevis::EN_ATTENTE, $this->chez(fn () => DerogationDevis::query()->findOrFail($seconde)->statut));
        $this->nuit($dans(2));
        $this->assertSame(DerogationDevis::EXPIREE, $this->chez(fn () => DerogationDevis::query()->findOrFail($seconde)->statut));
    }

    public function test_les_delais_sont_regles_par_la_direction_seulement(): void
    {
        $administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $cles = ['relance_devis_1_jours' => 3, 'relance_devis_2_jours' => 7, 'relance_devis_3_jours' => 10, 'devis_alerte_fin_validite_jours' => 5, 'derogation_expiration_jours' => 7];

        $liste = collect($this->agirEn($administratif)->getJson('/api/parametres')->assertOk()->json())->keyBy('cle');
        foreach ($cles as $cle => $defaut) {
            $this->assertEquals($defaut, $liste[$cle]['valeur'] ?? null, $cle);
        }

        $this->agirEn($administratif)->putJson('/api/parametres/relance_devis_1_jours', ['valeur' => 5])->assertForbidden();
        $this->agirEn($this->commercial)->putJson('/api/parametres/relance_devis_1_jours', ['valeur' => 5])->assertForbidden();
        $this->agirEn($this->direction)->putJson('/api/parametres/relance_devis_1_jours', ['valeur' => 0])->assertUnprocessable();
        $this->agirEn($this->direction)->putJson('/api/parametres/relance_devis_1_jours', ['valeur' => 5])->assertOk()->assertJsonPath('valeur', 5);

        $this->devis(['statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-01')]);
        $this->nuit('2026-12-05');
        Notification::assertNothingSent();
        $this->nuit('2026-12-06');
        Notification::assertSentTo($this->commercial, AutomatisationDevis::class, fn (AutomatisationDevis $n): bool => $n->evenement === AutomatisationDevis::RELANCE_1);
    }

    public function test_a_l_acceptation_les_autres_devis_ouverts_sont_proposes_a_l_annulation(): void
    {
        $collegue = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $affaire = $this->affaire();
        $lie = ['opportunite_id' => $affaire->id];
        $envoi = array_merge($lie, ['statut' => 'envoye', 'envoye_le' => now()->subDay()]);

        $signe = $this->devis($envoi);
        $version = $this->devis(array_merge($envoi, ['version_origine_id' => $signe->id, 'rang_version' => 2]));
        $envoye = $this->devis($envoi);
        $brouillon = $this->devis($lie);
        $prive = $this->devis(array_merge($lie, ['portee' => 'prive']), $collegue);

        $reponse = $this->agirEn($this->commercial)->postJson("/api/devis/{$signe->id}/statut", [
            'statut' => 'accepte', 'confirmation' => true, 'motif' => 'Accord du client', 'preuve_acceptation' => 'Bon pour accord reçu par e-mail.',
        ])->assertOk();

        // L'autre version est fermée toute seule ; les autres devis sont seulement proposés.
        $this->assertSame('non_retenu', $this->relire($version)->statut);
        $this->assertSame('envoye', $this->relire($envoye)->statut);
        $this->assertSame('en_preparation', $this->relire($brouillon)->statut);

        $propositions = collect($reponse->json('propositions'))->keyBy('devis_id');
        $this->assertEqualsCanonicalizing([$envoye->id, $brouillon->id], $propositions->keys()->all());
        $this->assertSame('annuler_devis', $propositions[$envoye->id]['type']);
        $this->assertSame('supprimer_brouillon', $propositions[$brouillon->id]['type']);

        // Le collègue est prévenu pour son devis ; la personne qui a signé ne l'est pas.
        Notification::assertSentTo($collegue, AutomatisationDevis::class, fn (AutomatisationDevis $n): bool => $n->evenement === AutomatisationDevis::AUTRES_DEVIS_OUVERTS
            && $n->devis->is($prive) && $n->contexte['devis'] === [$prive->numero]);
        Notification::assertNotSentTo($this->commercial, AutomatisationDevis::class);

        $this->agirEn($this->commercial)->getJson("/api/opportunites/{$affaire->id}")->assertOk()
            ->assertJsonPath('etape.code', 'gagne')
            ->assertJsonCount(2, 'propositions');
        $this->agirEn($this->commercial)->getJson("/api/devis/{$signe->id}")->assertOk()->assertJsonCount(2, 'propositions');
        $this->agirEn($this->direction)->getJson("/api/opportunites/{$affaire->id}")->assertOk()->assertJsonCount(3, 'propositions');

        // Le commercial applique les deux propositions : elles disparaissent.
        $this->agirEn($this->commercial)->postJson("/api/devis/{$envoye->id}/statut", ['statut' => 'annule', 'motif' => 'Autre devis accepté'])->assertOk();
        $this->agirEn($this->commercial)->deleteJson("/api/devis/{$brouillon->id}")->assertNoContent();
        $this->agirEn($this->commercial)->getJson("/api/opportunites/{$affaire->id}")->assertOk()->assertJsonCount(0, 'propositions');
    }

    public function test_apres_un_refus_ou_une_expiration_l_affaire_est_proposee_a_la_cloture(): void
    {
        $affaire = $this->affaire();
        $envoi = ['opportunite_id' => $affaire->id, 'statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-09')];
        $premier = $this->devis(array_merge($envoi, ['date_expiration' => '2026-12-09']));
        $second = $this->devis($envoi);

        // Un devis expire, l'autre est encore en cours : rien n'est proposé.
        $this->nuit('2026-12-10');
        $this->assertSame('expire', $this->relire($premier)->statut);
        $this->agirEn($this->commercial)->getJson("/api/opportunites/{$affaire->id}")->assertOk()->assertJsonCount(0, 'propositions');

        // Le client refuse le second : « Perdu » est proposé en premier.
        $reponse = $this->agirEn($this->commercial)->postJson("/api/devis/{$second->id}/statut", ['statut' => 'refuse', 'motif' => 'Trop cher'])->assertOk();
        $this->assertSame(['classer_perdu', 'classer_sans_suite'], $this->types($reponse->json('propositions')));

        $fiche = $this->agirEn($this->commercial)->getJson("/api/opportunites/{$affaire->id}")->assertOk();
        $this->assertSame(['classer_perdu', 'classer_sans_suite'], $this->types($fiche->json('propositions')));
        $this->assertSame('perte', $fiche->json('propositions.0.motif_requis'));

        // L'affaire d'un collègue n'est pas la sienne : rien ne lui est proposé sur le devis.
        $collegue = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->agirEn($collegue)->getJson("/api/devis/{$second->id}")->assertOk()->assertJsonCount(0, 'propositions');

        // Le commercial applique la proposition : l'affaire est perdue, plus rien n'est proposé.
        $motif = $this->chez(fn () => Motif::query()->where('type', Motif::TYPE_PERTE)->firstOrFail());
        $this->agirEn($this->commercial)->postJson("/api/opportunites/{$affaire->id}/etape", [
            'etape_id' => $fiche->json('propositions.0.etape_id'), 'motif_perte_id' => $motif->id,
        ])->assertOk()->assertJsonPath('etape.code', 'perdu');
        $this->agirEn($this->commercial)->getJson("/api/opportunites/{$affaire->id}")->assertOk()->assertJsonCount(0, 'propositions');
    }

    public function test_sans_refus_sans_suite_est_propose_en_premier(): void
    {
        $affaire = $this->affaire();
        $this->devis(['opportunite_id' => $affaire->id, 'statut' => 'envoye', 'envoye_le' => $this->paris('2026-12-01'), 'date_expiration' => '2026-12-09']);

        $this->nuit('2026-12-10');

        $fiche = $this->agirEn($this->commercial)->getJson("/api/opportunites/{$affaire->id}")->assertOk();
        $this->assertSame(['classer_sans_suite', 'classer_perdu'], $this->types($fiche->json('propositions')));
        $this->assertSame('ecart_demande', $fiche->json('propositions.0.motif_requis'));

        // Une affaire sans aucun devis ne reçoit aucune proposition.
        $vide = $this->affaire();
        $this->agirEn($this->commercial)->getJson("/api/opportunites/{$vide->id}")->assertOk()->assertJsonCount(0, 'propositions');
    }

    public function test_la_commande_refuse_une_date_mal_ecrite(): void
    {
        $this->artisan('devis:automatisations', ['--date' => '10/12/2026'])->assertFailed();
        $this->artisan('devis:automatisations', ['--date' => '2026-02-31'])->assertFailed();
    }
}
