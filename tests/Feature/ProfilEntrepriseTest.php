<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Assurance;
use App\Models\Client;
use App\Models\ConditionsReglement;
use App\Models\Devis;
use App\Models\Entreprise;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Lot P1 : profil de l'entreprise (décisions du 4 décembre 2026).
 * Coordonnées et mentions légales, assurances, conditions de règlement.
 */
class ProfilEntrepriseTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private const SIRET = '73282932000074';

    private const TVA = 'FR44732829320';

    private const IBAN = 'FR7630006000011234567890189';

    private Tenant $entreprise;

    private User $direction;

    private User $commercial;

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
     * @return array<string, mixed>
     */
    private function profilFrancais(array $champs = []): array
    {
        return array_merge([
            'raison_sociale' => 'Dupont Rénovation', 'forme_juridique' => 'SARL', 'capital' => 10000,
            'adresse' => '12 rue des Lilas', 'code_postal' => '75011', 'ville' => 'Paris',
            'telephone' => '01 02 03 04 05', 'email' => 'contact@dupont-renovation.test',
            'identifiant' => self::SIRET, 'code_ape' => '4120A',
        ], $champs);
    }

    /**
     * @return list<string>
     */
    private function champsManquants($reponse): array
    {
        return collect($reponse->json('manquants'))->pluck('champ')->all();
    }

    public function test_un_profil_vide_a_ses_valeurs_par_defaut_et_dit_ce_qui_manque(): void
    {
        $reponse = $this->agirEn($this->commercial)->getJson('/api/entreprise')->assertOk()
            ->assertJsonPath('raison_sociale', null)
            ->assertJsonPath('pays', 'FR')
            ->assertJsonPath('monnaie', 'EUR')
            ->assertJsonPath('fuseau', 'Europe/Paris')
            ->assertJsonPath('langue', 'fr')
            ->assertJsonPath('regime_tva', 'normal')
            ->assertJsonPath('complet', false)
            ->assertJsonPath('modifiable', false)
            ->assertJsonPath('conditions_reglement.type_delai', 'net')
            ->assertJsonCount(0, 'assurances');

        $this->assertSame(
            ['raison_sociale', 'adresse', 'code_postal', 'ville', 'telephone', 'identifiant', 'assurance_decennale'],
            $this->champsManquants($reponse)
        );
        // Lire le profil ne crée rien.
        $this->assertSame(0, $this->chez(fn () => Entreprise::query()->count()));
    }

    public function test_la_direction_renseigne_le_profil_qui_devient_complet(): void
    {
        $reponse = $this->agirEn($this->direction)->putJson('/api/entreprise', $this->profilFrancais(['identifiant' => '732 829 320 00074']))
            ->assertOk()
            ->assertJsonPath('raison_sociale', 'Dupont Rénovation')
            ->assertJsonPath('identifiant', self::SIRET)
            ->assertJsonPath('tva_intracom_calculee', self::TVA)
            ->assertJsonPath('modifiable', true)
            ->assertJsonPath('complet', false);
        $this->assertEquals(10000, $reponse->json('capital'));
        $this->assertSame(['assurance_decennale'], $this->champsManquants($reponse));

        $this->agirEn($this->direction)->postJson('/api/entreprise/assurances', [
            'type' => 'decennale', 'assureur' => 'Assurances du Bâtiment', 'numero_contrat' => 'DEC-2026-001',
            'activites' => 'Maçonnerie, plâtrerie, peinture', 'zone' => 'France métropolitaine', 'date_fin' => now()->addYear()->toDateString(),
        ])->assertCreated()->assertJsonPath('type_libelle', 'décennale')->assertJsonPath('expiree', false);

        $this->agirEn($this->direction)->getJson('/api/entreprise')->assertOk()
            ->assertJsonPath('complet', true)
            ->assertJsonCount(0, 'manquants')
            ->assertJsonCount(0, 'avertissements')
            ->assertJsonCount(1, 'assurances');

        // Une modification partielle ne touche pas les autres champs.
        $this->agirEn($this->direction)->putJson('/api/entreprise', ['ville' => 'Montreuil', 'tva_intracom' => self::TVA])->assertOk()
            ->assertJsonPath('ville', 'Montreuil')
            ->assertJsonPath('tva_intracom', self::TVA)
            ->assertJsonPath('raison_sociale', 'Dupont Rénovation');
        $this->assertSame(1, $this->chez(fn () => Entreprise::query()->count()));
    }

    public function test_les_controles_francais(): void
    {
        $envoi = fn (array $champs) => $this->agirEn($this->direction)->putJson('/api/entreprise', $champs);

        $envoi(['identifiant' => '73282932000075'])->assertUnprocessable()->assertJsonValidationErrors('identifiant');
        $envoi(['identifiant' => '1234'])->assertUnprocessable()->assertJsonValidationErrors('identifiant');
        $envoi(['code_postal' => '7501'])->assertUnprocessable()->assertJsonValidationErrors('code_postal');
        $envoi(['code_ape' => '412A'])->assertUnprocessable()->assertJsonValidationErrors('code_ape');
        $envoi(['tva_intracom' => 'FR123'])->assertUnprocessable()->assertJsonValidationErrors('tva_intracom');
        // Un numéro de TVA bien formé, mais qui ne correspond pas au SIRET.
        $envoi(['identifiant' => self::SIRET, 'tva_intracom' => 'FR00732829320'])->assertUnprocessable()->assertJsonValidationErrors('tva_intracom');

        $envoi(['regime_tva' => 'inconnu'])->assertUnprocessable()->assertJsonValidationErrors('regime_tva');
        $envoi(['fuseau' => 'Paris'])->assertUnprocessable()->assertJsonValidationErrors('fuseau');
        $envoi(['pays' => 'France'])->assertUnprocessable()->assertJsonValidationErrors('pays');
        $envoi(['monnaie' => 'EURO'])->assertUnprocessable()->assertJsonValidationErrors('monnaie');
        $envoi(['email' => 'pas-une-adresse'])->assertUnprocessable()->assertJsonValidationErrors('email');

        // Rien n'a été enregistré.
        $this->assertSame(0, $this->chez(fn () => Entreprise::query()->count()));

        $envoi(['identifiant' => self::SIRET, 'tva_intracom' => 'fr 44 732 829 320', 'code_ape' => '41.20a', 'pays' => 'fr'])->assertOk()
            ->assertJsonPath('tva_intracom', self::TVA)
            ->assertJsonPath('code_ape', '4120A')
            ->assertJsonPath('pays', 'FR');
    }

    public function test_un_autre_pays_se_saisit_librement(): void
    {
        $this->agirEn($this->direction)->putJson('/api/entreprise', [
            'raison_sociale' => 'Bâtisseurs d\'Abidjan', 'pays' => 'ci', 'monnaie' => 'xof', 'fuseau' => 'Africa/Abidjan',
            'adresse' => 'Cocody, rue des Jardins', 'code_postal' => '01 BP 1234', 'ville' => 'Abidjan',
            'telephone' => '+225 27 22 00 00 00', 'identifiant' => 'CI-ABJ-2020-B-12345', 'tva_intracom' => null,
        ])->assertOk()
            ->assertJsonPath('pays', 'CI')
            ->assertJsonPath('monnaie', 'XOF')
            ->assertJsonPath('fuseau', 'Africa/Abidjan')
            ->assertJsonPath('code_postal', '01 BP 1234')
            ->assertJsonPath('identifiant', 'CI-ABJ-2020-B-12345')
            ->assertJsonPath('tva_intracom_calculee', null);

        // Revenir à la France applique de nouveau les contrôles français au profil entier.
        $this->agirEn($this->direction)->putJson('/api/entreprise', ['pays' => 'FR'])
            ->assertUnprocessable()->assertJsonValidationErrors(['code_postal', 'identifiant']);
    }

    public function test_la_monnaie_ne_change_plus_des_qu_un_devis_existe(): void
    {
        $this->agirEn($this->direction)->putJson('/api/entreprise', ['monnaie' => 'XOF'])->assertOk()->assertJsonPath('monnaie', 'XOF');
        $this->agirEn($this->direction)->putJson('/api/entreprise', ['monnaie' => 'EUR'])->assertOk();

        $this->chez(function (): void {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Dupont']);
            Devis::create(['client_id' => $client->id, 'titre' => 'Salle de bain', 'auteur_id' => $this->commercial->id])->delete();
        });

        // Même un devis archivé verrouille la monnaie.
        $this->agirEn($this->direction)->putJson('/api/entreprise', ['monnaie' => 'XOF'])
            ->assertUnprocessable()->assertJsonValidationErrors('monnaie');
        $this->agirEn($this->direction)->putJson('/api/entreprise', ['monnaie' => 'EUR', 'ville' => 'Paris'])->assertOk()
            ->assertJsonPath('monnaie', 'EUR')->assertJsonPath('ville', 'Paris');
    }

    public function test_les_droits_sur_le_profil(): void
    {
        $administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $assurance = ['type' => 'decennale', 'assureur' => 'Assurances du Bâtiment', 'numero_contrat' => 'DEC-1'];

        // Lecture : tout utilisateur connecté. Écriture : Direction et Administratif.
        foreach (['Commercial', 'Conducteur travaux', 'Salarié terrain'] as $role) {
            $utilisateur = $role === 'Commercial' ? $this->commercial : $this->creerUtilisateur($this->entreprise, $role);
            $this->agirEn($utilisateur)->getJson('/api/entreprise')->assertOk()->assertJsonPath('modifiable', false);
            $this->agirEn($utilisateur)->putJson('/api/entreprise', ['ville' => 'Lyon'])->assertForbidden();
            $this->agirEn($utilisateur)->putJson('/api/entreprise/conditions-reglement', ['acompte_pct' => 30])->assertForbidden();
            $this->agirEn($utilisateur)->postJson('/api/entreprise/assurances', $assurance)->assertForbidden();
        }

        $this->agirEn($administratif)->putJson('/api/entreprise', ['ville' => 'Lyon'])->assertOk()->assertJsonPath('modifiable', true);
        $this->agirEn($administratif)->putJson('/api/entreprise/conditions-reglement', ['acompte_pct' => 30])->assertOk();
        $id = $this->agirEn($administratif)->postJson('/api/entreprise/assurances', $assurance)->assertCreated()->json('id');
        $this->agirEn($this->commercial)->putJson("/api/entreprise/assurances/{$id}", ['zone' => 'Europe'])->assertForbidden();
        $this->agirEn($this->commercial)->deleteJson("/api/entreprise/assurances/{$id}")->assertForbidden();
    }

    public function test_un_visiteur_non_connecte_est_refuse(): void
    {
        tenancy()->end();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/entreprise')->assertUnauthorized();
        $this->putJson('/api/entreprise', ['ville' => 'Lyon'])->assertUnauthorized();
        $this->putJson('/api/entreprise/conditions-reglement', ['acompte_pct' => 30])->assertUnauthorized();
        $this->postJson('/api/entreprise/assurances', [])->assertUnauthorized();
    }

    public function test_chaque_entreprise_a_son_profil(): void
    {
        $voisine = $this->creerEntreprise();
        $voisin = $this->creerUtilisateur($voisine, 'Direction');

        $this->agirEn($this->direction)->putJson('/api/entreprise', $this->profilFrancais())->assertOk();
        $this->agirEn($this->direction)->putJson('/api/entreprise/conditions-reglement', ['iban' => self::IBAN])->assertOk();
        $id = $this->agirEn($this->direction)->postJson('/api/entreprise/assurances', [
            'type' => 'decennale', 'assureur' => 'Assurances du Bâtiment', 'numero_contrat' => 'DEC-1',
        ])->assertCreated()->json('id');

        $this->agirEn($voisin)->getJson('/api/entreprise')->assertOk()
            ->assertJsonPath('raison_sociale', null)
            ->assertJsonPath('conditions_reglement.iban', null)
            ->assertJsonPath('conditions_reglement.iban_masque', null)
            ->assertJsonCount(0, 'assurances');
        $this->agirEn($voisin)->putJson("/api/entreprise/assurances/{$id}", ['zone' => 'Europe'])->assertNotFound();
        $this->agirEn($voisin)->deleteJson("/api/entreprise/assurances/{$id}")->assertNotFound();

        // La voisine enregistre son propre profil, sans toucher au premier.
        $this->agirEn($voisin)->putJson('/api/entreprise', ['raison_sociale' => 'Martin Bâtiment'])->assertOk();
        $this->agirEn($this->direction)->getJson('/api/entreprise')->assertOk()->assertJsonPath('raison_sociale', 'Dupont Rénovation');
        $this->assertSame(1, $this->chez(fn () => Entreprise::query()->count()));
        $this->assertSame(1, $this->chez(fn () => Entreprise::query()->count(), $voisine));
    }

    public function test_les_conditions_de_reglement_et_l_iban_masque(): void
    {
        $envoi = fn (array $champs) => $this->agirEn($this->direction)->putJson('/api/entreprise/conditions-reglement', $champs);

        $envoi(['iban' => 'FR7630006000011234567890188'])->assertUnprocessable()->assertJsonValidationErrors('iban');
        $envoi(['iban' => 'FR76'])->assertUnprocessable()->assertJsonValidationErrors('iban');
        $envoi(['bic' => 'AB'])->assertUnprocessable()->assertJsonValidationErrors('bic');
        $envoi(['modes' => ['virement', 'troc']])->assertUnprocessable()->assertJsonValidationErrors('modes.1');
        $envoi(['type_delai' => 'trimestre'])->assertUnprocessable()->assertJsonValidationErrors('type_delai');
        $envoi(['acompte_pct' => 120])->assertUnprocessable()->assertJsonValidationErrors('acompte_pct');
        $this->assertSame(0, $this->chez(fn () => ConditionsReglement::query()->count()));

        $envoi([
            'modes' => ['virement', 'cheque'], 'iban' => 'fr76 3000 6000 0112 3456 7890 189', 'bic' => 'agrifrpp',
            'ordre_cheque' => 'Dupont Rénovation', 'delai_jours' => 30, 'type_delai' => 'net',
            'taux_penalites' => 12.5, 'indemnite_recouvrement' => 40, 'mention_escompte' => 'Pas d\'escompte pour paiement anticipé.', 'acompte_pct' => 40,
        ])->assertOk()
            ->assertJsonPath('conditions_reglement.modes', ['virement', 'cheque'])
            ->assertJsonPath('conditions_reglement.iban', self::IBAN)
            ->assertJsonPath('conditions_reglement.iban_masque', 'FR** **** 0189')
            ->assertJsonPath('conditions_reglement.bic', 'AGRIFRPP')
            ->assertJsonPath('conditions_reglement.delai_jours', 30)
            ->assertJsonCount(0, 'avertissements');

        // Sans le droit de gérer les réglages : l'IBAN est masqué.
        $lecture = $this->agirEn($this->commercial)->getJson('/api/entreprise')->assertOk()
            ->assertJsonPath('conditions_reglement.iban', null)
            ->assertJsonPath('conditions_reglement.iban_masque', 'FR** **** 0189')
            ->assertJsonPath('conditions_reglement.ordre_cheque', 'Dupont Rénovation');
        $this->assertEquals(40, $lecture->json('conditions_reglement.acompte_pct'));
        $this->assertEquals(12.5, $lecture->json('conditions_reglement.taux_penalites'));

        // Un délai au-delà du plafond habituel est accepté, avec un avertissement.
        $reponse = $envoi(['delai_jours' => 90])->assertOk();
        $this->assertSame(['delai_paiement_long'], collect($reponse->json('avertissements'))->pluck('code')->all());
        $envoi(['delai_jours' => 45, 'type_delai' => 'fin_de_mois'])->assertOk()->assertJsonCount(0, 'avertissements');

        $this->assertSame(1, $this->chez(fn () => ConditionsReglement::query()->count()));
    }

    public function test_les_assurances_se_gerent_et_une_assurance_expiree_est_signalee(): void
    {
        $this->agirEn($this->direction)->postJson('/api/entreprise/assurances', ['type' => 'vol', 'assureur' => 'X', 'numero_contrat' => '1'])
            ->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->agirEn($this->direction)->postJson('/api/entreprise/assurances', ['type' => 'decennale'])
            ->assertUnprocessable()->assertJsonValidationErrors(['assureur', 'numero_contrat']);

        $id = $this->agirEn($this->direction)->postJson('/api/entreprise/assurances', [
            'type' => 'decennale', 'assureur' => 'Assurances du Bâtiment', 'numero_contrat' => 'DEC-1', 'date_fin' => now()->subDay()->toDateString(),
        ])->assertCreated()->assertJsonPath('expiree', true)->json('id');
        $this->agirEn($this->direction)->postJson('/api/entreprise/assurances', [
            'type' => 'responsabilite_civile', 'assureur' => 'Mutuelle des Artisans', 'numero_contrat' => 'RC-9',
        ])->assertCreated()->assertJsonPath('type_libelle', 'responsabilité civile');

        $fiche = $this->agirEn($this->direction)->getJson('/api/entreprise')->assertOk()->assertJsonCount(2, 'assurances');
        $this->assertSame(['assurance_expiree'], collect($fiche->json('avertissements'))->pluck('code')->all());
        $this->assertNotContains('assurance_decennale', $this->champsManquants($fiche));

        // Date prolongée, sans zone : l'avertissement change.
        $this->agirEn($this->direction)->putJson("/api/entreprise/assurances/{$id}", ['date_fin' => now()->addYear()->toDateString()])
            ->assertOk()->assertJsonPath('expiree', false)->assertJsonPath('assureur', 'Assurances du Bâtiment');
        $fiche = $this->agirEn($this->direction)->getJson('/api/entreprise')->assertOk();
        $this->assertSame(['assurance_zone_absente'], collect($fiche->json('avertissements'))->pluck('code')->all());

        $this->agirEn($this->direction)->putJson("/api/entreprise/assurances/{$id}", ['zone' => 'France métropolitaine'])->assertOk();
        $this->agirEn($this->direction)->getJson('/api/entreprise')->assertOk()->assertJsonCount(0, 'avertissements');

        // La suppression est un archivage ; la décennale manque de nouveau.
        $this->agirEn($this->direction)->deleteJson("/api/entreprise/assurances/{$id}")->assertNoContent();
        $fiche = $this->agirEn($this->direction)->getJson('/api/entreprise')->assertOk()->assertJsonCount(1, 'assurances');
        $this->assertContains('assurance_decennale', $this->champsManquants($fiche));
        $this->assertSame(1, $this->chez(fn () => Assurance::onlyTrashed()->count()));
        $this->agirEn($this->direction)->deleteJson("/api/entreprise/assurances/{$id}")->assertNotFound();
    }

    public function test_la_franchise_de_tva_est_signalee_si_le_taux_par_defaut_n_est_pas_nul(): void
    {
        $reponse = $this->agirEn($this->direction)->putJson('/api/entreprise', ['regime_tva' => 'franchise'])->assertOk()
            ->assertJsonPath('regime_tva', 'franchise');
        $this->assertSame(['franchise_tva'], collect($reponse->json('avertissements'))->pluck('code')->all());

        $this->agirEn($this->direction)->putJson('/api/parametres/tva_defaut', ['valeur' => 0])->assertOk();
        $this->agirEn($this->direction)->getJson('/api/entreprise')->assertOk()->assertJsonCount(0, 'avertissements');
    }

    public function test_chaque_modification_est_journalisee_et_l_iban_y_est_masque(): void
    {
        $this->agirEn($this->direction)->putJson('/api/entreprise', $this->profilFrancais())->assertOk();
        $this->agirEn($this->direction)->putJson('/api/entreprise', ['ville' => 'Montreuil', 'capital' => '10000.00'])->assertOk();
        // Rien ne change : rien n'est écrit.
        $this->agirEn($this->direction)->putJson('/api/entreprise', ['ville' => 'Montreuil'])->assertOk();

        $entrees = $this->chez(fn () => Activity::query()->where('event', 'profil_entreprise')->orderBy('id')->get());
        $this->assertCount(2, $entrees);
        $this->assertSame(['ville'], $entrees[1]->properties['champs']);
        $this->assertSame('Paris', $entrees[1]->properties['avant']['ville']);
        $this->assertSame('Montreuil', $entrees[1]->properties['apres']['ville']);
        $this->assertEquals($this->direction->id, $entrees[1]->causer_id);

        $this->agirEn($this->direction)->putJson('/api/entreprise/conditions-reglement', ['iban' => self::IBAN, 'acompte_pct' => 40])->assertOk();
        $entree = $this->chez(fn () => Activity::query()->where('event', 'conditions_reglement')->firstOrFail());
        $this->assertEqualsCanonicalizing(['iban', 'acompte_pct'], $entree->properties['champs']);
        $this->assertSame('FR** **** 0189', $entree->properties['apres']['iban']);
        $this->assertStringNotContainsString(self::IBAN, json_encode($entree->properties));

        $id = $this->agirEn($this->direction)->postJson('/api/entreprise/assurances', [
            'type' => 'decennale', 'assureur' => 'Assurances du Bâtiment', 'numero_contrat' => 'DEC-1',
        ])->assertCreated()->json('id');
        $this->agirEn($this->direction)->putJson("/api/entreprise/assurances/{$id}", ['zone' => 'Europe'])->assertOk();
        $this->agirEn($this->direction)->deleteJson("/api/entreprise/assurances/{$id}")->assertNoContent();
        $this->assertSame(
            ['assurance_creee', 'assurance_modifiee', 'assurance_archivee'],
            $this->chez(fn () => Activity::query()->where('event', 'like', 'assurance_%')->orderBy('id')->pluck('event')->all())
        );
    }
}
