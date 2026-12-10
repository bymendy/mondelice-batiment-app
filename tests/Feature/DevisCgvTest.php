<?php

namespace Tests\Feature;

use App\Enums\TypeClient;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Entreprise\Cgv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Lot P3b : conditions générales versionnées, variables, clauses selon le
 * client, acompte par devis (règles du 9 décembre 2026). Le moteur de PDF est
 * simulé : les tests regardent la page HTML qui lui est envoyée.
 */
class DevisCgvTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private const IBAN = 'FR7630006000011234567890189';

    /** Trois clauses : une pour tous, une pour le particulier (avec un titre), une pour le professionnel. */
    private const CLAUSES = [
        ['titre' => 'A. Paiement', 'texte' => 'Acompte de {{acompte_pct}}. Offre valable {{validite_offre}}. Indice : {{indice_revision}}.', 'public' => 'tous'],
        ['titre' => 'B. Litiges', 'texte' => 'Texte du particulier, rétractation de {{delai_retractation_jours}}.', 'public' => 'particulier'],
        ['titre' => null, 'texte' => 'Texte du professionnel.', 'public' => 'professionnel'],
    ];

    private Tenant $entreprise;

    private User $direction;

    private User $commercial;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake();
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 exemple', 200, ['Content-Type' => 'application/pdf'])]);
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    /** La page envoyée au moteur pour ce devis ; tous les espaces (insécables compris) deviennent des espaces simples. */
    private function page(int $devisId): string
    {
        $this->agirEn($this->commercial)->get("/api/devis/{$devisId}/pdf")->assertOk();

        return (string) preg_replace('/\s/u', ' ', (string) Http::recorded()->last()[0]->body());
    }

    private function devis(?Client $client = null): int
    {
        $client ??= $this->chez(fn () => Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']));
        $id = (int) $this->agirEn($this->commercial)->postJson('/api/devis', [
            'client_id' => $client->id, 'titre' => 'Rénovation de la cuisine', 'portee' => 'entreprise',
        ])->assertCreated()->json('id');
        $this->agirEn($this->commercial)->postJson("/api/devis/{$id}/lignes", [
            'libelle' => 'Pose du plan de travail', 'quantite' => 1, 'prix_unitaire_ht' => 1000, 'prix_revient_unitaire' => 600,
        ])->assertCreated();

        return $id;
    }

    private function societe(): Client
    {
        $type = collect(TypeClient::cases())->first(fn (TypeClient $t): bool => $t !== TypeClient::Particulier);

        return $this->chez(fn () => Client::create(['type' => $type->value, 'raison_sociale' => 'Atelier Durand']));
    }

    private function conditions(array $champs): void
    {
        $this->agirEn($this->direction)->putJson('/api/entreprise/conditions-reglement', $champs)->assertOk();
    }

    private function cgv(array $clauses = self::CLAUSES)
    {
        return $this->agirEn($this->direction)->putJson('/api/entreprise/cgv', ['clauses' => $clauses]);
    }

    public function test_chaque_enregistrement_cree_une_version(): void
    {
        // Rien au départ ; lisible par tous.
        $this->agirEn($this->commercial)->getJson('/api/entreprise/cgv')->assertOk()
            ->assertJsonPath('version', null)->assertJsonCount(0, 'clauses')->assertJsonPath('modifiable', false);

        // Seul parametres.gerer écrit.
        $this->agirEn($this->commercial)->putJson('/api/entreprise/cgv', ['clauses' => self::CLAUSES])->assertForbidden();
        $this->cgv()->assertOk()->assertJsonPath('version', 1)->assertJsonCount(3, 'clauses')
            ->assertJsonPath('clauses.1.titre', 'B. Litiges')->assertJsonPath('clauses.2.public', 'professionnel')
            ->assertJsonPath('validee', null)->assertJsonPath('en_vigueur', true)->assertJsonPath('modifiable', true);

        // Le même texte ne crée rien ; un texte différent crée la version 2.
        $this->cgv()->assertOk()->assertJsonPath('version', 1);
        $nouvelles = self::CLAUSES;
        $nouvelles[2]['texte'] = 'Texte du professionnel, <b>modifié</b>.';
        $this->cgv($nouvelles)->assertOk()->assertJsonPath('version', 2)->assertJsonPath('clauses.2.texte', 'Texte du professionnel, modifié.');

        // L'ancienne version reste lisible, telle qu'elle a été écrite.
        $this->agirEn($this->commercial)->getJson('/api/entreprise/cgv/versions')->assertOk()
            ->assertJsonCount(2, 'versions')->assertJsonPath('versions.0.version', 2)->assertJsonPath('versions.1.nombre_de_clauses', 3);
        $this->agirEn($this->commercial)->getJson('/api/entreprise/cgv/versions/1')->assertOk()
            ->assertJsonPath('clauses.2.texte', 'Texte du professionnel.')->assertJsonPath('en_vigueur', false);
        $this->agirEn($this->commercial)->getJson('/api/entreprise/cgv/versions/9')->assertNotFound();

        // Refus : variable inconnue, public inconnu, clause sans texte, aucune clause.
        $this->cgv([['titre' => null, 'texte' => 'Acompte de {{acompt_pct}}.', 'public' => 'tous']])
            ->assertUnprocessable()->assertJsonValidationErrors('clauses');
        $this->cgv([['titre' => null, 'texte' => 'Texte.', 'public' => 'artisan']])->assertUnprocessable()->assertJsonValidationErrors('clauses.0.public');
        $this->cgv([['titre' => 'Titre', 'texte' => '   ', 'public' => 'tous']])->assertUnprocessable()->assertJsonValidationErrors('clauses.0.texte');
        $this->cgv([])->assertUnprocessable()->assertJsonValidationErrors('clauses');
        $this->agirEn($this->commercial)->getJson('/api/entreprise/cgv')->assertOk()->assertJsonPath('version', 2);

        // Journal : deux versions.
        $this->assertSame([1, 2], $this->chez(fn () => Activity::query()->where('event', 'cgv_version')->orderBy('id')->get()
            ->map(fn (Activity $ligne): int => (int) data_get($ligne->properties, 'version'))->all()));

        // Une autre entreprise a ses propres conditions générales.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->agirEn($etranger)->getJson('/api/entreprise/cgv')->assertOk()->assertJsonPath('version', null);
        $this->agirEn($etranger)->getJson('/api/entreprise/cgv/versions/1')->assertNotFound();

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/entreprise/cgv')->assertUnauthorized();
    }

    public function test_le_modele_de_depart_et_les_variables_manquantes(): void
    {
        $this->agirEn($this->commercial)->postJson('/api/entreprise/cgv/modele')->assertForbidden();
        $reponse = $this->agirEn($this->direction)->postJson('/api/entreprise/cgv/modele')->assertCreated()
            ->assertJsonPath('version', 1)->assertJsonPath('validee', null);
        $this->assertCount(count(Cgv::modele('fr')), $reponse->json('clauses'));
        $this->assertSame([], array_diff(Cgv::variablesDe(Cgv::modele('fr')), array_keys(Cgv::VARIABLES)));

        // Rien n'est encore réglé : ces valeurs manquent. La validité de l'offre vient du devis : elle ne manque pas.
        $manquantes = $reponse->json('variables_manquantes');
        foreach (['indice_revision', 'delai_paiement_acompte', 'majoration_impaye_pct', 'tribunal_competent',
            'indemnite_annulation_pct', 'tarif_regie'] as $attendue) {
            $this->assertContains($attendue, $manquantes);
        }
        $this->assertNotContains('validite_offre', $manquantes);
        $this->assertNotContains('delai_retractation_jours', $manquantes);

        // Les six nouveaux champs des conditions de règlement se règlent et se relisent.
        $this->conditions([
            'indice_revision' => 'l\'indice BT01', 'delai_paiement_acompte' => 'comptant', 'majoration_impaye_pct' => 10,
            'indemnite_annulation_pct' => 12.5, 'tribunal_competent' => 'le tribunal de commerce de Paris', 'tarif_regie' => '55 € HT de l\'heure',
            'acompte_pct' => 30, 'delai_jours' => 45, 'type_delai' => 'fin_de_mois', 'taux_penalites' => 12, 'indemnite_recouvrement' => 40,
        ]);
        $this->agirEn($this->direction)->getJson('/api/entreprise')->assertOk()
            ->assertJsonPath('conditions_reglement.indice_revision', 'l\'indice BT01')
            ->assertJsonPath('conditions_reglement.indemnite_annulation_pct', 12.5)
            ->assertJsonPath('conditions_reglement.tribunal_competent', 'le tribunal de commerce de Paris');
        $this->agirEn($this->direction)->putJson('/api/entreprise/conditions-reglement', ['majoration_impaye_pct' => 150])
            ->assertUnprocessable()->assertJsonValidationErrors('majoration_impaye_pct');

        $fiche = $this->agirEn($this->commercial)->getJson('/api/entreprise/cgv')->assertOk();
        // La médiation n'est plus dans le modèle : sa mention est imprimée automatiquement sur le devis.
        $this->assertSame([], $fiche->json('variables_manquantes'));
        $this->assertNotContains('mediateur_consommation', Cgv::variablesDe(Cgv::modele('fr')));
        $valeurs = collect($fiche->json('variables'))->pluck('valeur', 'nom');
        $this->assertSame('45 jours fin de mois', $valeurs['delai_paiement_situations']);
        $this->assertSame('14 jours', $valeurs['delai_retractation_jours']);
        $this->assertSame('comptant', $valeurs['delai_paiement_acompte']);

        // Charger de nouveau le modèle ne crée pas de version : le texte est le même.
        $this->agirEn($this->direction)->postJson('/api/entreprise/cgv/modele')->assertCreated()->assertJsonPath('version', 1);

        // Correctif du 10 décembre 2026 : les huit paragraphes de l'article VIII portent son numéro, comme ceux des articles II et V.
        $textes = array_column(Cgv::modele('fr'), 'texte');
        foreach (range(1, 8) as $rang) {
            $this->assertCount(1, array_filter($textes, fn (string $texte): bool => str_starts_with($texte, 'VIII.' . $rang . ' ')));
        }
        // Particulier : l'article IV n'est pas imprimé, l'article VIII devient VII, ses paragraphes aussi.
        $page = $this->page($this->devis());
        foreach (['<h3>VII. Droit de rétractation', 'VII.1 Champ d', 'VII.8 Dispositions protectrices du consommateur.'] as $attendu) {
            $this->assertStringContainsString($attendu, $page);
        }
        $this->assertStringNotContainsString('VIII.', $page);
    }

    public function test_la_validation_par_un_juriste(): void
    {
        // Sans conditions générales, rien à valider.
        $this->agirEn($this->direction)->postJson('/api/entreprise/cgv/validation', ['juriste' => 'Maître Leroy'])->assertNotFound();
        $this->cgv()->assertOk();

        $this->agirEn($this->commercial)->postJson('/api/entreprise/cgv/validation', ['juriste' => 'Maître Leroy'])->assertForbidden();
        $this->agirEn($this->direction)->postJson('/api/entreprise/cgv/validation', [])->assertUnprocessable()->assertJsonValidationErrors('juriste');
        $this->agirEn($this->direction)->postJson('/api/entreprise/cgv/validation', ['juriste' => 'Maître Leroy', 'date' => now()->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('date');

        $this->agirEn($this->direction)->postJson('/api/entreprise/cgv/validation', ['juriste' => 'Maître Leroy', 'date' => '2026-12-01'])
            ->assertOk()->assertJsonPath('validee.juriste', 'Maître Leroy')->assertJsonPath('validee.date', '2026-12-01');
        $this->agirEn($this->commercial)->getJson('/api/entreprise/cgv/versions')->assertOk()->assertJsonPath('versions.0.validee.juriste', 'Maître Leroy');

        // Une nouvelle version repart non validée ; l'ancienne garde sa marque.
        $nouvelles = self::CLAUSES;
        $nouvelles[0]['titre'] = 'A. Paiement et acompte';
        $this->cgv($nouvelles)->assertOk()->assertJsonPath('version', 2)->assertJsonPath('validee', null);
        $this->agirEn($this->commercial)->getJson('/api/entreprise/cgv/versions/1')->assertOk()->assertJsonPath('validee.juriste', 'Maître Leroy');

        // La marque se retire.
        $this->agirEn($this->direction)->postJson('/api/entreprise/cgv/validation', ['juriste' => 'Maître Leroy'])->assertOk()
            ->assertJsonPath('validee.date', now()->toDateString());
        $this->agirEn($this->commercial)->deleteJson('/api/entreprise/cgv/validation')->assertForbidden();
        $this->agirEn($this->direction)->deleteJson('/api/entreprise/cgv/validation')->assertOk()->assertJsonPath('validee', null);

        $this->assertSame(3, $this->chez(fn () => Activity::query()->where('event', 'cgv_validation')->count()));
    }

    public function test_le_pdf_joint_les_clauses_qui_visent_le_client(): void
    {
        $particulier = $this->devis();

        // Sans conditions générales : pas d'annexe.
        $page = $this->page($particulier);
        $this->assertStringNotContainsString('class="cgv"', $page);
        $this->assertStringNotContainsString('conditions générales jointes', $page);

        $this->conditions(['acompte_pct' => 30]);
        $this->cgv()->assertOk();

        // Particulier : clauses « tous » et « particulier » ; variables remplacées ; variable vide signalée.
        $page = $this->page($particulier);
        foreach (['class="cgv"', 'Conditions générales', 'Version 1', '<h3>A. Paiement</h3>', 'Acompte de 30 %. Offre valable 30 jours. Indice : [à compléter].',
            '<h3>B. Litiges</h3>', 'Texte du particulier, rétractation de 14 jours.', 'conditions générales jointes à ce devis (version 1)'] as $attendu) {
            $this->assertStringContainsString($attendu, $page);
        }
        $this->assertStringNotContainsString('Texte du professionnel.', $page);
        $this->assertStringNotContainsString('{{', $page);

        // Professionnel : clauses « tous » et « professionnel » ; le titre de l'article passe à la clause imprimée.
        $page = $this->page($this->devis($this->societe()));
        $this->assertStringContainsString('Texte du professionnel.', $page);
        $this->assertStringContainsString('<h3>B. Litiges</h3>', $page);
        $this->assertStringNotContainsString('Texte du particulier', $page);

        // Un devis peut ne pas joindre les conditions générales.
        $this->agirEn($this->commercial)->putJson("/api/devis/{$particulier}/textes", ['cgv_jointes' => false])->assertOk()->assertJsonPath('cgv_jointes', false);
        $page = $this->page($particulier);
        $this->assertStringNotContainsString('class="cgv"', $page);
        $this->assertStringNotContainsString('conditions générales jointes', $page);

        // Le devis imprime toujours la version en vigueur (le figement vient au lot P4).
        $this->agirEn($this->commercial)->putJson("/api/devis/{$particulier}/textes", ['cgv_jointes' => true])->assertOk();
        $nouvelles = self::CLAUSES;
        $nouvelles[0]['texte'] = 'Nouveau texte pour tous.';
        $this->cgv($nouvelles)->assertOk();
        $page = $this->page($particulier);
        $this->assertStringContainsString('Version 2', $page);
        $this->assertStringContainsString('Nouveau texte pour tous.', $page);
    }

    public function test_les_articles_sont_renumerotes_a_l_impression(): void
    {
        $clauses = [
            ['titre' => 'I. Paiement', 'texte' => 'I.1 Acompte à la commande.', 'public' => 'tous'],
            ['titre' => 'II. Tribunal', 'texte' => 'II.1 Texte du professionnel.', 'public' => 'professionnel'],
            ['titre' => 'III. Annulation', 'texte' => 'III.1 Voir article I et article III, puis article L.221-18.', 'public' => 'tous'],
            ['titre' => null, 'texte' => 'III.2 Suite.', 'public' => 'tous'],
            ['titre' => 'Clause libre', 'texte' => 'Sans numéro.', 'public' => 'tous'],
        ];
        $this->cgv($clauses)->assertOk();

        // Particulier : l'article II n'est pas imprimé, l'article III devient II (titre, paragraphes, renvois).
        $page = $this->page($this->devis());
        foreach (['<h3>I. Paiement</h3>', 'I.1 Acompte à la commande.', '<h3>II. Annulation</h3>',
            'II.1 Voir article I et article II, puis article L.221-18.', 'II.2 Suite.', '<h3>Clause libre</h3>'] as $attendu) {
            $this->assertStringContainsString($attendu, $page);
        }
        $this->assertStringNotContainsString('III.', $page);
        $this->assertStringNotContainsString('Tribunal', $page);

        // Professionnel : tous les articles sont imprimés, rien ne bouge.
        $page = $this->page($this->devis($this->societe()));
        foreach (['<h3>II. Tribunal</h3>', '<h3>III. Annulation</h3>', 'III.1 Voir article I et article III, puis article L.221-18.', 'III.2 Suite.'] as $attendu) {
            $this->assertStringContainsString($attendu, $page);
        }

        // Le texte enregistré ne change pas.
        $this->agirEn($this->commercial)->getJson('/api/entreprise/cgv')->assertOk()->assertJsonPath('clauses.2.titre', 'III. Annulation');

        // Des titres qui ne forment pas la suite I, II, III... sont imprimés tels quels.
        $this->cgv([
            ['titre' => 'C. Divers', 'texte' => 'Texte C.', 'public' => 'tous'],
            ['titre' => 'D. Fin', 'texte' => 'Texte D.', 'public' => 'tous'],
        ])->assertOk();
        $page = $this->page($this->devis());
        $this->assertStringContainsString('<h3>C. Divers</h3>', $page);
        $this->assertStringContainsString('<h3>D. Fin</h3>', $page);
    }

    public function test_l_acompte_se_regle_par_devis(): void
    {
        $this->conditions(['modes' => ['virement'], 'iban' => self::IBAN, 'acompte_pct' => 30]);
        $this->cgv()->assertOk();
        $devis = $this->devis();

        // Rien de réglé sur le devis : l'acompte de l'entreprise.
        $page = $this->page($devis);
        foreach (['Acompte à la commande (30 %)', 'Acompte de 30 % à la commande.', 'Acompte de 30 %. Offre valable', 'IBAN FR76'] as $attendu) {
            $this->assertStringContainsString($attendu, $page);
        }

        // Acompte propre au devis : les totaux, les mentions et les conditions générales disent la même chose.
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis}/textes", ['acompte_pct' => 35.5])->assertOk()->assertJsonPath('acompte_pct', 35.5);
        $page = $this->page($devis);
        foreach (['Acompte à la commande (35,5 %)', 'Acompte de 35,5 % à la commande.', 'Acompte de 35,5 %. Offre valable', 'IBAN FR76'] as $attendu) {
            $this->assertStringContainsString($attendu, $page);
        }
        $this->assertStringNotContainsString('30 %', $page);

        // Zéro : pas d'acompte sur ce devis, donc pas d'IBAN.
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis}/textes", ['acompte_pct' => 0])->assertOk();
        $page = $this->page($devis);
        $this->assertStringNotContainsString('Acompte à la commande', $page);
        $this->assertStringNotContainsString('IBAN', $page);
        $this->assertStringContainsString('Acompte de 0 %. Offre valable', $page);

        // Une nouvelle version garde l'acompte du devis et le choix de joindre les conditions générales.
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis}/textes", ['acompte_pct' => 35.5, 'cgv_jointes' => false])->assertOk();
        $versionId = (int) $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/versions", ['mode' => 'en_plus'])->assertCreated()->json('id');
        $this->agirEn($this->commercial)->getJson("/api/devis/{$versionId}")->assertOk()
            ->assertJsonPath('acompte_pct', '35.50')->assertJsonPath('cgv_jointes', false);

        // Vidé : le devis reprend l'acompte de l'entreprise. Hors bornes : refus.
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis}/textes", ['acompte_pct' => null, 'cgv_jointes' => true])->assertOk()->assertJsonPath('acompte_pct', null);
        $this->assertStringContainsString('Acompte à la commande (30 %)', $this->page($devis));
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis}/textes", ['acompte_pct' => 150])->assertUnprocessable()->assertJsonValidationErrors('acompte_pct');
    }
}
