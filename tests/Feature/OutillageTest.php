<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Chantier;
use App\Models\Client;
use App\Models\Fournisseur;
use App\Models\Outil;
use App\Models\OutilEvenement;
use App\Models\Parametre;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Devis\AutomatisationsDevis;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.10, lot A5 : l'outillage (règles du 16 décembre 2026). Fiche d'un
 * outil, mouvements, états, contrôles, création depuis une ligne de
 * commande, et droits réglés par la Direction.
 */
class OutillageTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private Tenant $entreprise;

    private User $direction;

    private User $conducteur;

    private User $administratif;

    private int $fournisseur;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->conducteur = $this->creerUtilisateur($this->entreprise, 'Conducteur travaux');
        $this->administratif = $this->creerUtilisateur($this->entreprise, 'Administratif');
        $this->fournisseur = (int) $this->chez(fn () => Fournisseur::create(['nom' => 'Loxam'])->id);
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

    private function creer(array $corps = [], ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->postJson('/api/outils', array_merge(['designation' => 'Perforateur SDS'], $corps));
    }

    private function outil(array $corps = []): int
    {
        return (int) $this->creer($corps)->assertCreated()->json('id');
    }

    private function evenement(int $outil, string $type, array $corps = [], ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->conducteur)->postJson("/api/outils/{$outil}/evenements", array_merge(['type' => $type], $corps));
    }

    private function fiche(int $outil, ?User $lecteur = null): TestResponse
    {
        return $this->agirEn($lecteur ?? $this->conducteur)->getJson("/api/outils/{$outil}");
    }

    private function regler(string $cle, bool $valeur, ?User $auteur = null): TestResponse
    {
        return $this->agirEn($auteur ?? $this->direction)->putJson("/api/parametres/{$cle}", ['valeur' => $valeur]);
    }

    private function journal(string $evenement, string $description = '%'): int
    {
        return (int) $this->chez(fn () => Activity::query()->where('event', $evenement)->where('description', 'like', $description)->count());
    }

    public function test_un_outil_se_cree_se_modifie_et_se_supprime(): void
    {
        // La désignation est obligatoire.
        $this->agirEn($this->conducteur)->postJson('/api/outils', ['marque' => 'Bosch'])->assertUnprocessable()->assertJsonValidationErrors('designation');

        // Un outil naît « en service », « au dépôt », avec son numéro.
        $id = (int) $this->creer([
            'marque' => 'Bosch', 'modele' => 'GBH 2-26', 'numero_serie' => 'SN-0042', 'categorie' => 'Électroportatif',
            'date_achat' => '2026-03-02', 'prix_achat_ht' => 349.9, 'fournisseur_id' => $this->fournisseur, 'notes' => 'Coffret complet',
            'etat' => 'rebut', 'place' => 'chantier',
        ])->assertCreated()
            ->assertJsonPath('numero', 'OU-0001')->assertJsonPath('designation', 'Perforateur SDS')
            ->assertJsonPath('marque', 'Bosch')->assertJsonPath('numero_serie', 'SN-0042')->assertJsonPath('date_achat', '2026-03-02')
            ->assertJsonPath('prix_achat_ht', '349.90')->assertJsonPath('fournisseur.nom', 'Loxam')->assertJsonPath('notes', 'Coffret complet')
            ->assertJsonPath('etat', 'en_service')->assertJsonPath('etat_libelle', 'En service')
            ->assertJsonPath('place', 'depot')->assertJsonPath('place_libelle', 'Au dépôt')
            ->assertJsonPath('a_l_inventaire', true)->assertJsonPath('chantier', null)->assertJsonPath('detenteur', null)
            ->assertJsonPath('createur.id', $this->conducteur->id)
            ->assertJsonPath('actions_possibles', ['sortie', 'reparation', 'panne', 'perte', 'rebut', 'controle'])
            ->assertJsonPath('supprimable', true)->assertJsonPath('historique', [])
            ->json('id');
        $this->assertSame(1, $this->journal('created', 'Outil %'));

        // Les contrôles de la fiche.
        $this->creer(['numero_serie' => 'sn-0042'])->assertUnprocessable()->assertJsonValidationErrors('numero_serie');
        $this->creer(['date_achat' => '2999-01-01'])->assertUnprocessable()->assertJsonValidationErrors('date_achat');
        $this->creer(['fournisseur_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('fournisseur_id');
        $this->creer(['prix_achat_ht' => -1])->assertUnprocessable()->assertJsonValidationErrors('prix_achat_ht');
        $this->creer(['controle_periodicite_mois' => 0])->assertUnprocessable()->assertJsonValidationErrors('controle_periodicite_mois');
        $second = (int) $this->creer(['designation' => 'Bétonnière 160 L', 'numero_serie' => 'BT-7'])->assertCreated()->assertJsonPath('numero', 'OU-0002')->json('id');

        // La fiche se modifie ; l'état et la place ne se changent pas ainsi.
        $this->agirEn($this->conducteur)->putJson("/api/outils/{$id}", ['designation' => 'Perforateur SDS-plus', 'numero_serie' => 'SN-0042', 'etat' => 'rebut', 'place' => 'reparation'])->assertOk()
            ->assertJsonPath('designation', 'Perforateur SDS-plus')->assertJsonPath('etat', 'en_service')->assertJsonPath('place', 'depot')->assertJsonPath('numero', 'OU-0001');
        $this->agirEn($this->conducteur)->putJson("/api/outils/{$id}", ['numero_serie' => 'bt-7'])->assertUnprocessable()->assertJsonValidationErrors('numero_serie');
        $this->agirEn($this->conducteur)->putJson("/api/outils/{$id}", ['designation' => ''])->assertUnprocessable()->assertJsonValidationErrors('designation');
        $modification = $this->chez(fn () => Activity::query()->where('event', 'updated')->where('description', 'like', 'Outil %')->sole());
        $this->assertEquals(['designation' => 'Perforateur SDS'], $modification->properties['avant']);
        $this->assertEquals(['designation' => 'Perforateur SDS-plus'], $modification->properties['apres']);
        // Une modification qui ne change rien n'écrit rien.
        $this->agirEn($this->conducteur)->putJson("/api/outils/{$id}", ['designation' => 'Perforateur SDS-plus'])->assertOk();
        $this->assertSame(1, $this->chez(fn () => Activity::query()->where('event', 'updated')->where('description', 'like', 'Outil %')->count()));

        // Une fiche sans historique se supprime ; son numéro n'est pas réutilisé, son numéro de série redevient libre.
        $this->agirEn($this->conducteur)->deleteJson("/api/outils/{$second}")->assertNoContent();
        $this->fiche($second)->assertNotFound();
        $this->creer(['designation' => 'Bétonnière 160 L', 'numero_serie' => 'BT-7'])->assertCreated()->assertJsonPath('numero', 'OU-0003');

        // Dès qu'il a un historique, un outil ne se supprime plus.
        $this->evenement($id, 'panne', ['note' => 'Mandrin bloqué'])->assertCreated()->assertJsonPath('supprimable', false);
        $this->agirEn($this->conducteur)->deleteJson("/api/outils/{$id}")->assertUnprocessable()->assertJsonValidationErrors('outil');
    }

    public function test_un_outil_sort_revient_et_part_en_reparation(): void
    {
        $id = $this->outil();
        $chantier = $this->chantier();
        $salarie = $this->creerUtilisateur($this->entreprise, 'Salarié terrain');

        // Une sortie va vers un chantier ou vers une personne.
        $this->evenement($id, 'sortie')->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        $this->evenement($id, 'sortie', ['chantier_id' => $chantier, 'detenteur_id' => $salarie->id])->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        $this->evenement($id, 'sortie', ['chantier_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        $this->evenement($id, 'sortie', ['chantier_id' => $chantier, 'date' => '2999-01-01'])->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->evenement($id, 'retour')->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->evenement($id, 'envol')->assertUnprocessable()->assertJsonValidationErrors('type');

        // Sortie vers le chantier.
        $this->evenement($id, 'sortie', ['chantier_id' => $chantier, 'note' => 'Pour la semaine'])->assertCreated()
            ->assertJsonPath('place', 'chantier')->assertJsonPath('place_libelle', 'Sur un chantier')->assertJsonPath('etat', 'en_service')
            ->assertJsonPath('chantier.id', $chantier)->assertJsonPath('detenteur', null)
            ->assertJsonPath('actions_possibles', ['sortie', 'retour', 'reparation', 'panne', 'perte', 'rebut', 'controle'])
            ->assertJsonCount(1, 'historique')
            ->assertJsonPath('historique.0.type', 'sortie')->assertJsonPath('historique.0.type_libelle', 'Sortie')
            ->assertJsonPath('historique.0.date', AutomatisationsDevis::aujourdhui()->toDateString())
            ->assertJsonPath('historique.0.place_avant', 'depot')->assertJsonPath('historique.0.place_apres', 'chantier')
            ->assertJsonPath('historique.0.chantier.id', $chantier)->assertJsonPath('historique.0.note', 'Pour la semaine')
            ->assertJsonPath('historique.0.auteur', $this->conducteur->name);
        $this->evenement($id, 'sortie', ['chantier_id' => $chantier])->assertUnprocessable()->assertJsonValidationErrors('chantier_id');

        // La fiche du chantier donne ses outils, à ceux qui voient l'outillage.
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()
            ->assertJsonCount(1, 'outils')->assertJsonPath('outils.0.id', $id)->assertJsonPath('outils.0.numero', 'OU-0001')->assertJsonPath('outils.0.etat', 'en_service');
        $commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->agirEn($commercial)->getJson("/api/chantiers/{$chantier}")->assertOk()->assertJsonPath('outils', null);

        // Du chantier à une personne, sans repasser par le dépôt.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Salarié terrain');
        $this->evenement($id, 'sortie', ['detenteur_id' => $etranger->id])->assertUnprocessable()->assertJsonValidationErrors('detenteur_id');
        $this->evenement($id, 'sortie', ['detenteur_id' => $salarie->id])->assertCreated()
            ->assertJsonPath('place', 'personne')->assertJsonPath('chantier', null)->assertJsonPath('detenteur.id', $salarie->id)
            ->assertJsonPath('historique.1.place_avant', 'chantier')->assertJsonPath('historique.1.place_apres', 'personne')->assertJsonPath('historique.1.detenteur.id', $salarie->id);
        $this->evenement($id, 'sortie', ['detenteur_id' => $salarie->id])->assertUnprocessable()->assertJsonValidationErrors('detenteur_id');
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()->assertJsonPath('outils', []);

        // On ne sort pas un outil pour un chantier annulé ou clos.
        foreach (['annule', 'clos'] as $statut) {
            $ferme = $this->chantier();
            $this->chez(fn () => Chantier::query()->findOrFail($ferme)->forceFill(['statut' => $statut])->save());
            $this->evenement($id, 'sortie', ['chantier_id' => $ferme])->assertUnprocessable()->assertJsonValidationErrors('chantier_id');
        }

        // Retour au dépôt.
        $this->evenement($id, 'retour', ['date' => '2026-01-06'])->assertCreated()
            ->assertJsonPath('place', 'depot')->assertJsonPath('detenteur', null)->assertJsonPath('historique.2.date', '2026-01-06')
            ->assertJsonPath('actions_possibles', ['sortie', 'reparation', 'panne', 'perte', 'rebut', 'controle']);

        // Envoi en réparation, puis retour : l'outil redevient « en service ».
        $this->evenement($id, 'reparation')->assertUnprocessable()->assertJsonValidationErrors('reparateur');
        $this->evenement($id, 'reparation', ['reparateur' => 'Atelier Durand', 'note' => 'Charbons à changer'])->assertCreated()
            ->assertJsonPath('etat', 'en_reparation')->assertJsonPath('place', 'reparation')->assertJsonPath('reparateur', 'Atelier Durand')
            ->assertJsonPath('actions_possibles', ['retour', 'perte', 'rebut'])
            ->assertJsonPath('historique.3.reparateur', 'Atelier Durand')->assertJsonPath('historique.3.etat_apres', 'en_reparation');
        $this->evenement($id, 'sortie', ['chantier_id' => $chantier])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->evenement($id, 'retour')->assertCreated()
            ->assertJsonPath('etat', 'en_service')->assertJsonPath('place', 'depot')->assertJsonPath('reparateur', null)
            ->assertJsonPath('historique.4.etat_avant', 'en_reparation')->assertJsonPath('historique.4.etat_apres', 'en_service');

        // Le journal, et un historique qui ne se réécrit pas.
        $this->assertSame(2, $this->journal('outil_sortie'));
        $this->assertSame(2, $this->journal('outil_retour'));
        $sortie = $this->chez(fn () => Activity::query()->where('event', 'outil_sortie')->orderBy('id')->firstOrFail());
        $this->assertEquals(['de' => 'depot', 'vers' => 'chantier'], $sortie->properties['place']);
        $this->assertEquals($chantier, $sortie->properties['chantier_id']);
        $premier = $this->chez(fn () => OutilEvenement::query()->orderBy('id')->firstOrFail());
        foreach ([fn () => $premier->forceFill(['note' => 'Réécrit'])->save(), fn () => $premier->delete()] as $interdit) {
            try {
                $this->chez($interdit);
                $this->fail('Un événement de l\'historique a pu être modifié ou effacé.');
            } catch (LogicException $refus) {
                $this->assertStringContainsString('historique', $refus->getMessage());
            }
        }
        $this->assertSame(5, $this->chez(fn () => OutilEvenement::query()->count()));
    }

    public function test_les_etats_d_un_outil(): void
    {
        $chantier = $this->chantier();
        $id = $this->outil(['prix_achat_ht' => 300]);
        $autre = $this->outil(['designation' => 'Bétonnière 160 L', 'prix_achat_ht' => 450]);
        $this->evenement($id, 'sortie', ['chantier_id' => $chantier])->assertCreated();

        // Une panne se déclare avec une note ; l'outil reste où il est et ne sort plus.
        $this->evenement($id, 'panne')->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->evenement($id, 'panne', ['note' => 'Ne démarre plus'])->assertCreated()
            ->assertJsonPath('etat', 'en_panne')->assertJsonPath('etat_libelle', 'En panne')->assertJsonPath('place', 'chantier')
            ->assertJsonPath('actions_possibles', ['retour', 'reparation', 'remise_en_service', 'perte', 'rebut', 'controle']);
        $this->evenement($id, 'sortie', ['chantier_id' => $this->chantier()])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->evenement($id, 'panne', ['note' => 'Encore'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()->assertJsonPath('outils.0.etat', 'en_panne');
        $this->evenement($id, 'retour')->assertCreated()->assertJsonPath('etat', 'en_panne')->assertJsonPath('place', 'depot');
        $this->evenement($id, 'remise_en_service', ['note' => 'Fusible changé'])->assertCreated()->assertJsonPath('etat', 'en_service');

        // Perdu ou volé : note et confirmation. L'outil sort de l'inventaire, sa fiche reste.
        $this->evenement($id, 'sortie', ['chantier_id' => $chantier])->assertCreated();
        $this->evenement($id, 'perte', ['confirmation' => true])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->evenement($id, 'perte', ['note' => 'Vol sur le chantier'])->assertStatus(409)->assertJsonPath('motif', 'confirmation_requise');
        $this->fiche($id)->assertJsonPath('etat', 'en_service');
        $this->evenement($id, 'perte', ['note' => 'Vol sur le chantier', 'confirmation' => true])->assertCreated()
            ->assertJsonPath('etat', 'perdu')->assertJsonPath('etat_libelle', 'Perdu ou volé')->assertJsonPath('a_l_inventaire', false)
            ->assertJsonPath('actions_possibles', ['retrouve', 'rebut']);
        // Un outil perdu n'est plus compté sur le chantier.
        $this->agirEn($this->conducteur)->getJson("/api/chantiers/{$chantier}")->assertOk()->assertJsonPath('outils', []);
        $this->agirEn($this->conducteur)->getJson('/api/outils')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('totaux.outils_a_l_inventaire', 1)->assertJsonPath('totaux.valeur_achat_ht', '450.00');

        // Un outil perdu peut être retrouvé : il revient en service, au dépôt.
        $this->evenement($id, 'retrouve')->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->evenement($id, 'retrouve', ['note' => 'Retrouvé dans le camion'])->assertCreated()
            ->assertJsonPath('etat', 'en_service')->assertJsonPath('place', 'depot')->assertJsonPath('chantier', null)->assertJsonPath('a_l_inventaire', true);
        $this->agirEn($this->conducteur)->getJson('/api/outils')->assertOk()
            ->assertJsonPath('totaux.outils_a_l_inventaire', 2)->assertJsonPath('totaux.valeur_achat_ht', '750.00');

        // Mis au rebut : note et confirmation. C'est définitif.
        $this->evenement($id, 'rebut', ['note' => 'Moteur grillé'])->assertStatus(409)->assertJsonPath('motif', 'confirmation_requise');
        $this->evenement($id, 'rebut', ['note' => 'Moteur grillé', 'confirmation' => true])->assertCreated()
            ->assertJsonPath('etat', 'rebut')->assertJsonPath('etat_libelle', 'Mis au rebut')->assertJsonPath('a_l_inventaire', false)->assertJsonPath('actions_possibles', []);
        foreach (['sortie' => ['chantier_id' => $chantier], 'retrouve' => ['note' => 'Erreur'], 'controle' => ['resultat' => 'conforme'], 'rebut' => ['note' => 'Encore', 'confirmation' => true]] as $type => $corps) {
            $this->evenement($id, $type, $corps)->assertUnprocessable()->assertJsonValidationErrors('type');
        }

        // Les filtres de la liste.
        $this->evenement($autre, 'sortie', ['chantier_id' => $chantier])->assertCreated();
        $liste = fn (string $filtre): TestResponse => $this->agirEn($this->administratif)->getJson("/api/outils?{$filtre}")->assertOk();
        $liste('etat=rebut')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $liste('inventaire=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $autre);
        $liste('place=chantier')->assertJsonCount(1, 'data')->assertJsonPath('data.0.chantier.id', $chantier);
        $liste("chantier_id={$chantier}")->assertJsonCount(1, 'data');
        $liste('recherche=tonni')->assertJsonCount(1, 'data')->assertJsonPath('data.0.designation', 'Bétonnière 160 L');
        $liste('recherche=OU-0001')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $liste('place=reparation')->assertJsonCount(0, 'data')->assertJsonPath('totaux.outils_a_l_inventaire', 1);
        $this->assertSame(1, $this->journal('outil_perte'));
        $this->assertSame(1, $this->journal('outil_rebut'));
    }

    public function test_les_controles_d_un_outil(): void
    {
        // Un outil dont le contrôle est dépassé est signalé.
        $id = $this->outil(['designation' => 'Échafaudage roulant', 'controle_periodicite_mois' => 12, 'prochain_controle_le' => '2026-01-10']);
        $sans = $this->outil(['designation' => 'Niveau laser']);
        $this->fiche($id)->assertOk()->assertJsonPath('controle_periodicite_mois', 12)->assertJsonPath('prochain_controle_le', '2026-01-10')->assertJsonPath('controle_depasse', true);
        $this->fiche($sans)->assertOk()->assertJsonPath('prochain_controle_le', null)->assertJsonPath('controle_depasse', false);
        $this->agirEn($this->conducteur)->getJson('/api/outils?controle_depasse=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('totaux.controles_depasses', 1);

        // Un contrôle a un résultat.
        $this->evenement($id, 'controle')->assertUnprocessable()->assertJsonValidationErrors('resultat');
        $this->evenement($id, 'controle', ['resultat' => 'bof'])->assertUnprocessable()->assertJsonValidationErrors('resultat');

        // La date suivante se calcule avec la périodicité : 12 mois après le contrôle.
        $this->evenement($id, 'controle', ['resultat' => 'conforme', 'date' => '2026-06-15', 'note' => 'Vérification annuelle'])->assertCreated()
            ->assertJsonPath('prochain_controle_le', '2027-06-15')->assertJsonPath('controle_depasse', false)
            ->assertJsonPath('etat', 'en_service')->assertJsonPath('place', 'depot')
            ->assertJsonPath('historique.0.type', 'controle')->assertJsonPath('historique.0.date', '2026-06-15')
            ->assertJsonPath('historique.0.resultat', 'conforme')->assertJsonPath('historique.0.resultat_libelle', 'Conforme')
            ->assertJsonPath('historique.0.note', 'Vérification annuelle');
        $this->agirEn($this->conducteur)->getJson('/api/outils?controle_depasse=1')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('totaux.controles_depasses', 0);

        // Une date donnée l'emporte sur le calcul ; elle vient après le contrôle.
        $this->evenement($id, 'controle', ['resultat' => 'a_surveiller', 'date' => '2026-09-01', 'prochain_controle_le' => '2026-09-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('prochain_controle_le');
        $this->evenement($id, 'controle', ['resultat' => 'a_surveiller', 'date' => '2026-09-01', 'prochain_controle_le' => '2026-12-01'])->assertCreated()
            ->assertJsonPath('prochain_controle_le', '2026-12-01')->assertJsonPath('controle_depasse', true)
            ->assertJsonPath('historique.1.resultat', 'a_surveiller')->assertJsonPath('historique.1.resultat_libelle', 'À surveiller');

        // Un résultat non conforme ne change pas l'état tout seul : c'est à l'utilisateur de déclarer la panne.
        $this->evenement($id, 'controle', ['resultat' => 'non_conforme', 'date' => '2026-12-02'])->assertCreated()
            ->assertJsonPath('etat', 'en_service')->assertJsonPath('prochain_controle_le', '2027-12-02');

        // Sans périodicité, la date suivante n'est pas inventée.
        $this->evenement($sans, 'controle', ['resultat' => 'conforme'])->assertCreated()->assertJsonPath('prochain_controle_le', null);
        $this->evenement($sans, 'controle', ['resultat' => 'conforme', 'prochain_controle_le' => '2999-01-01'])->assertCreated()->assertJsonPath('prochain_controle_le', '2999-01-01');
        $this->assertSame(5, $this->journal('outil_controle'));
    }

    public function test_un_outil_se_cree_depuis_une_ligne_de_commande_recue(): void
    {
        // Commande de 2 perforateurs à 349,90 €, en ligne libre.
        $commande = $this->agirEn($this->conducteur)->postJson('/api/commandes-fournisseur', ['fournisseur_id' => $this->fournisseur])->assertCreated();
        $id = (int) $commande->json('id');
        $numero = (string) $commande->json('numero');
        $ligne = (int) $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/lignes", [
            'designation' => 'Perforateur SDS-plus 800 W', 'unite' => 'u', 'quantite' => 2, 'prix_unitaire_ht' => 349.9,
        ])->assertCreated()->json('lignes.0.id');
        $proposition = fn (int $de): TestResponse => $this->agirEn($this->conducteur)->getJson("/api/outils/proposition?commande_fournisseur_ligne_id={$de}");

        // Tant que la ligne n'est pas reçue, on ne crée pas la fiche.
        $proposition($ligne)->assertUnprocessable()->assertJsonValidationErrors('commande_fournisseur_ligne_id');
        $this->creer(['commande_fournisseur_ligne_id' => $ligne])->assertUnprocessable()->assertJsonValidationErrors('commande_fournisseur_ligne_id');
        $proposition(999999)->assertUnprocessable()->assertJsonValidationErrors('commande_fournisseur_ligne_id');
        $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/commander")->assertOk();
        $this->agirEn($this->conducteur)->postJson("/api/commandes-fournisseur/{$id}/receptions", ['lignes' => [['ligne_id' => $ligne, 'quantite' => 2]]])->assertCreated();

        // La proposition : la fiche pré-remplie. Rien n'est créé.
        $proposition($ligne)->assertOk()
            ->assertJsonPath('commande.id', $id)->assertJsonPath('commande.numero', $numero)
            ->assertJsonPath('quantite_recue', '2.0000')->assertJsonPath('outils_deja_crees', 0)
            ->assertJsonPath('outil.designation', 'Perforateur SDS-plus 800 W')->assertJsonPath('outil.fournisseur_id', $this->fournisseur)
            ->assertJsonPath('outil.date_achat', AutomatisationsDevis::aujourdhui()->toDateString())->assertJsonPath('outil.prix_achat_ht', '349.90');
        $this->assertSame(0, $this->chez(fn () => Outil::query()->count()));

        // L'utilisateur complète le numéro de série et valide. Deux perforateurs : deux fiches.
        $this->agirEn($this->conducteur)->postJson('/api/outils', ['commande_fournisseur_ligne_id' => $ligne, 'numero_serie' => 'SN-A'])->assertCreated()
            ->assertJsonPath('numero', 'OU-0001')->assertJsonPath('designation', 'Perforateur SDS-plus 800 W')->assertJsonPath('numero_serie', 'SN-A')
            ->assertJsonPath('prix_achat_ht', '349.90')->assertJsonPath('fournisseur.nom', 'Loxam')
            ->assertJsonPath('date_achat', AutomatisationsDevis::aujourdhui()->toDateString())
            ->assertJsonPath('commande.id', $id)->assertJsonPath('commande.numero', $numero)
            ->assertJsonPath('etat', 'en_service')->assertJsonPath('place', 'depot');
        // Ce qui est saisi l'emporte sur ce que propose la ligne.
        $this->agirEn($this->conducteur)->postJson('/api/outils', ['commande_fournisseur_ligne_id' => $ligne, 'designation' => 'Perforateur n° 2', 'numero_serie' => 'SN-B', 'prix_achat_ht' => 340])->assertCreated()
            ->assertJsonPath('numero', 'OU-0002')->assertJsonPath('designation', 'Perforateur n° 2')->assertJsonPath('prix_achat_ht', '340.00')->assertJsonPath('commande.id', $id);
        $proposition($ligne)->assertOk()->assertJsonPath('outils_deja_crees', 2);
        $this->assertSame($numero, $this->chez(fn () => Activity::query()->where('event', 'created')->where('description', 'like', 'Outil OU-0001 %')->sole())->properties['commande']);
    }

    public function test_les_droits_les_reglages_et_le_cloisonnement(): void
    {
        $id = $this->outil(['prix_achat_ht' => 300]);
        $commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $rh = $this->creerUtilisateur($this->entreprise, 'Ressources Humaines');
        $salarie = $this->creerUtilisateur($this->entreprise, 'Salarié terrain');
        $voit = fn (User $u): TestResponse => $this->agirEn($u)->getJson('/api/outils');

        // Au départ : la Direction et le Conducteur voient et gèrent ; l'Administratif voit ; les autres n'ont pas accès.
        $voit($this->direction)->assertOk()->assertJsonCount(1, 'data');
        $this->creer(['designation' => 'Meuleuse'], $this->direction)->assertCreated();
        $voit($this->administratif)->assertOk()->assertJsonCount(2, 'data');
        $this->fiche($id, $this->administratif)->assertOk()->assertJsonPath('actions_possibles', [])->assertJsonPath('prix_achat_ht', '300.00');
        $this->creer([], $this->administratif)->assertForbidden();
        $this->agirEn($this->administratif)->putJson("/api/outils/{$id}", ['marque' => 'Bosch'])->assertForbidden();
        $this->agirEn($this->administratif)->deleteJson("/api/outils/{$id}")->assertForbidden();
        $this->evenement($id, 'panne', ['note' => 'Essai'], $this->administratif)->assertForbidden();
        $this->agirEn($this->administratif)->getJson('/api/outils/proposition?commande_fournisseur_ligne_id=1')->assertForbidden();
        foreach ([$commercial, $rh, $salarie] as $sansAcces) {
            $voit($sansAcces)->assertForbidden();
            $this->fiche($id, $sansAcces)->assertForbidden();
            $this->creer([], $sansAcces)->assertForbidden();
            $this->evenement($id, 'panne', ['note' => 'Essai'], $sansAcces)->assertForbidden();
        }

        // Seule la Direction règle ces droits. Le Salarié terrain n'a pas de réglage : il n'a jamais accès.
        $this->regler('outillage_voir_commercial', true, $this->administratif)->assertForbidden();
        $this->regler('outillage_voir_commercial', true, $this->conducteur)->assertForbidden();
        $this->agirEn($this->direction)->putJson('/api/parametres/outillage_voir_commercial', ['valeur' => 'oui'])->assertUnprocessable();
        $this->regler('outillage_voir_salarie', true)->assertNotFound();
        $cles = collect($this->agirEn($this->direction)->getJson('/api/parametres')->assertOk()->json())->keyBy('cle');
        $this->assertSame([true, true, true, false, false, false, false, false], array_map(fn (string $cle): bool => $cles[$cle]['valeur'], [
            'outillage_voir_conducteur', 'outillage_gerer_conducteur', 'outillage_voir_administratif', 'outillage_gerer_administratif',
            'outillage_voir_commercial', 'outillage_gerer_commercial', 'outillage_voir_rh', 'outillage_gerer_rh',
        ]));

        // La Direction ouvre la lecture au Commercial.
        $this->regler('outillage_voir_commercial', true)->assertOk();
        $voit($commercial)->assertOk()->assertJsonCount(2, 'data');
        $this->creer([], $commercial)->assertForbidden();

        // Elle ouvre la gestion aux Ressources Humaines : gérer suppose voir. Sans le droit de voir les prix d'achat, pas de prix.
        $this->regler('outillage_gerer_rh', true)->assertOk();
        $voit($rh)->assertOk()->assertJsonPath('totaux.outils_a_l_inventaire', 2)->assertJsonPath('totaux.valeur_achat_ht', null)->assertJsonPath('data.1.prix_achat_ht', null);
        $this->fiche($id, $rh)->assertOk()->assertJsonPath('prix_achat_ht', null)->assertJsonPath('actions_possibles.0', 'sortie');
        $this->evenement($id, 'panne', ['note' => 'Câble abîmé'], $rh)->assertCreated()->assertJsonPath('etat', 'en_panne');

        // Elle retire ses droits au Conducteur de travaux et à l'Administratif. Elle-même garde toujours les siens.
        foreach (['outillage_voir_conducteur', 'outillage_gerer_conducteur', 'outillage_voir_administratif'] as $cle) {
            $this->regler($cle, false)->assertOk();
        }
        $voit($this->conducteur)->assertForbidden();
        $this->creer([], $this->conducteur)->assertForbidden();
        $voit($this->administratif)->assertForbidden();
        $voit($this->direction)->assertOk();
        $this->creer(['designation' => 'Scie sabre'], $this->direction)->assertCreated();
        $voit($salarie)->assertForbidden();
        // Chaque changement de réglage est écrit au journal, avec son auteur.
        $this->assertSame(5, $this->journal('reglage_outillage'));
        $reglage = $this->chez(fn () => Activity::query()->where('event', 'reglage_outillage')->orderBy('id')->firstOrFail());
        $this->assertEquals($this->direction->id, $reglage->causer_id);
        $this->assertEquals(['cle' => 'outillage_voir_commercial', 'valeur' => true], $reglage->properties->all());

        // Une autre entreprise : ses propres réglages, et rien de nos outils.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $conducteurAilleurs = $this->creerUtilisateur($ailleurs, 'Conducteur travaux');
        $voit($conducteurAilleurs)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('totaux.outils_a_l_inventaire', 0);
        $this->fiche($id, $etranger)->assertNotFound();
        $this->agirEn($etranger)->putJson("/api/outils/{$id}", ['marque' => 'Bosch'])->assertNotFound();
        $this->evenement($id, 'rebut', ['note' => 'Essai', 'confirmation' => true], $etranger)->assertNotFound();
        $this->creer(['designation' => 'Outil d\'ailleurs'], $etranger)->assertCreated()->assertJsonPath('numero', 'OU-0001');
        $this->assertFalse($this->chez(fn () => Parametre::lire('outillage_voir_commercial'), $ailleurs));
        $this->assertSame(3, $this->chez(fn () => Outil::query()->count()));

        // Sans connexion : refus.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/outils')->assertUnauthorized();
        $this->getJson("/api/outils/{$id}")->assertUnauthorized();
        $this->postJson('/api/outils', ['designation' => 'X'])->assertUnauthorized();
        $this->postJson("/api/outils/{$id}/evenements", ['type' => 'panne', 'note' => 'X'])->assertUnauthorized();
    }
}
