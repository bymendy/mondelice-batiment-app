<?php

namespace Tests\Feature;

use App\Mail\DevisEnvoye;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Devis;
use App\Models\DocumentEvenement;
use App\Models\EnvoiDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\DevisConsulte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Tâche 3.7, lot B1 : envoi suivi du devis (règles du 10 décembre 2026).
 * Lien personnel, e-mail facultatif, page du client, téléchargement,
 * statut « Consulté », notification, renvoi. Le moteur de PDF et les e-mails
 * sont simulés.
 */
class DevisEnvoiSuiviTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

    private const PDF = '%PDF-1.7 exemple';

    private const ADRESSE = 'claire.martin@example.test';

    private const NAVIGATEUR = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

    private Tenant $entreprise;

    private User $direction;

    private User $commercial;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Mail::fake();
        Storage::fake();
        Http::fake(['*/forms/chromium/convert/html' => Http::response(self::PDF, 200, ['Content-Type' => 'application/pdf'])]);
        // Les contrôles avant envoi et le document figé sont les vrais.
        $this->envoiReel();
        $this->seederRolesEtPermissions();
        $this->entreprise = $this->creerEntreprise();
        $this->direction = $this->creerUtilisateur($this->entreprise, 'Direction');
        $this->commercial = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->profilComplet($this->direction);
    }

    private function chez(callable $action, ?Tenant $entreprise = null): mixed
    {
        return $this->dansEntreprise($entreprise ?? $this->entreprise, $action);
    }

    private function profilComplet(User $direction): void
    {
        $this->agirEn($direction)->putJson('/api/entreprise', [
            'raison_sociale' => 'Dupont Rénovation', 'forme_juridique' => 'SARL', 'capital' => 10000,
            'adresse' => '12 rue des Lilas', 'code_postal' => '75011', 'ville' => 'Paris',
            'telephone' => '01 02 03 04 05', 'email' => 'contact@dupont-renovation.test',
            'identifiant' => '73282932000074', 'code_ape' => '4120A',
        ])->assertOk();
        $this->agirEn($direction)->postJson('/api/entreprise/assurances', [
            'type' => 'decennale', 'assureur' => 'Assurances du Bâtiment', 'numero_contrat' => 'DEC-118', 'zone' => 'France métropolitaine',
        ])->assertCreated();
    }

    /**
     * Devis d'une ligne, prêt à partir sans avertissement, pour un client avec ou sans adresse e-mail.
     */
    private function devis(?string $email = self::ADRESSE, ?User $auteur = null, string $portee = 'entreprise', ?Tenant $entreprise = null): int
    {
        $auteur ??= $this->commercial;
        [$client, $adresse] = $this->chez(function () use ($email): array {
            $client = Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire', 'email' => $email]);
            $chantier = $client->adresses()->create(['type' => 'chantier', 'ligne1' => '24 chemin des Vignes', 'code_postal' => '69009', 'ville' => 'Lyon']);

            return [$client, (int) $chantier->id];
        }, $entreprise);

        $id = (int) $this->agirEn($auteur)->postJson('/api/devis', [
            'client_id' => $client->id, 'adresse_chantier_id' => $adresse, 'titre' => 'Rénovation de la cuisine',
            'portee' => $portee, 'notes' => 'Note interne à ne pas montrer',
        ])->assertCreated()->json('id');
        $this->agirEn($auteur)->postJson("/api/devis/{$id}/lignes", [
            'libelle' => 'Pose du plan de travail', 'quantite' => 1, 'prix_unitaire_ht' => 1000.5, 'prix_revient_unitaire' => 600,
        ])->assertCreated();
        $this->agirEn($auteur)->putJson("/api/devis/{$id}/textes", ['dechets_quantite' => 2.5, 'dechets_unite' => 'm3'])->assertOk();

        return $id;
    }

    /** Envoie le devis et rend le chemin de la page du client (« /documents/... »). */
    private function envoyer(int $devisId, array $corps = [], ?User $auteur = null): string
    {
        $reponse = $this->agirEn($auteur ?? $this->commercial)->postJson("/api/devis/{$devisId}/envoyer", $corps)->assertOk();

        return $this->chemin((string) $reponse->json('envoi_suivi.lien'));
    }

    private function chemin(string $lien): string
    {
        $this->assertMatchesRegularExpression('#/documents/[A-Za-z0-9]{48}$#', $lien);

        return (string) parse_url($lien, PHP_URL_PATH);
    }

    /** Le client n'est pas connecté : la requête part sans utilisateur ni entreprise. */
    private function visiteur(string $navigateur = self::NAVIGATEUR): static
    {
        tenancy()->end();
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['User-Agent' => $navigateur]);
    }

    private function ouvrir(string $chemin, string $navigateur = self::NAVIGATEUR): TestResponse
    {
        return $this->visiteur($navigateur)->get($chemin);
    }

    private function telecharger(string $chemin, string $navigateur = self::NAVIGATEUR): TestResponse
    {
        return $this->visiteur($navigateur)->post($chemin . '/telecharger');
    }

    private function statut(int $devisId): string
    {
        return (string) $this->chez(fn () => Devis::query()->findOrFail($devisId)->statut);
    }

    /**
     * Les événements d'un devis, dans l'ordre.
     *
     * @return list<array{0: string, 1: bool}> Type et marque « suspect ».
     */
    private function evenements(int $devisId): array
    {
        return $this->chez(fn () => DocumentEvenement::query()
            ->whereIn('envoi_id', EnvoiDocument::query()->where('devis_id', $devisId)->pluck('id'))
            ->orderBy('id')->get()
            ->map(fn (DocumentEvenement $e): array => [$e->type, $e->suspect_robot])->all());
    }

    public function test_l_envoi_cree_un_lien_et_envoie_l_e_mail_sans_piece_jointe(): void
    {
        $devis = $this->devis();
        $numero = (string) $this->chez(fn () => Devis::query()->findOrFail($devis)->numero);

        $reponse = $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/envoyer")->assertOk()
            ->assertJsonPath('statut', 'envoye')
            ->assertJsonPath('envoi_suivi.destinataire_email', self::ADRESSE)
            ->assertJsonPath('envoi_suivi.email_demande', true)
            ->assertJsonPath('envoi_suivi.email_envoye', true);
        $lien = (string) $reponse->json('envoi_suivi.lien');
        $jeton = basename($this->chemin($lien));

        // L'e-mail : au client, au nom de l'entreprise, avec le lien, sans pièce jointe.
        Mail::assertSent(DevisEnvoye::class, 1);
        Mail::assertSent(DevisEnvoye::class, function (DevisEnvoye $message) use ($lien, $numero): bool {
            $page = $message->render();

            return $message->hasTo(self::ADRESSE)
                && $message->hasReplyTo('contact@dupont-renovation.test')
                && $message->hasSubject('Votre devis n° ' . $numero . ' — Dupont Rénovation')
                && str_contains($page, $lien)
                && str_contains($page, 'La consultation de ce document est signalée à Dupont Rénovation.')
                && ! str_contains($page, '<img')
                && $message->attachments === [] && $message->rawAttachments === [] && $message->diskAttachments === [];
        });

        // La base ne garde que l'empreinte du jeton, jamais le jeton.
        $envoi = $this->chez(fn () => EnvoiDocument::query()->where('devis_id', $devis)->firstOrFail());
        $this->assertSame(hash('sha256', $jeton), $envoi->jeton_hash);
        $this->assertSame(self::ADRESSE, $envoi->destinataire_email);
        $this->assertNotNull($envoi->email_envoye_le);
        $this->assertNotNull($envoi->expire_le);
        $this->assertNull($envoi->premiere_consultation_le);
        $this->assertSame([['lien_cree', false], ['email_envoye', false]], $this->evenements($devis));

        // Le suivi se lit sur la fiche ; ni le jeton ni son empreinte n'y sont.
        $suivi = $this->agirEn($this->commercial)->getJson("/api/devis/{$devis}/suivi")->assertOk()
            ->assertJsonCount(1, 'suivi')
            ->assertJsonPath('suivi.0.lien', 'valide')
            ->assertJsonPath('suivi.0.destinataire_email', self::ADRESSE)
            ->assertJsonPath('suivi.0.evenements.0.type', 'lien_cree')
            ->assertJsonPath('suivi.0.evenements.1.type', 'email_envoye');
        $this->assertStringNotContainsString($jeton, $suivi->getContent());
        $this->assertStringNotContainsString($envoi->jeton_hash, $suivi->getContent());
    }

    public function test_l_e_mail_est_facultatif(): void
    {
        // Client sans adresse : le devis part quand même, avec un lien à copier.
        $sansAdresse = $this->devis(null);
        $this->agirEn($this->commercial)->postJson("/api/devis/{$sansAdresse}/envoyer")->assertOk()
            ->assertJsonPath('statut', 'envoye')
            ->assertJsonPath('envoi_suivi.email_demande', false)
            ->assertJsonPath('envoi_suivi.email_envoye', false)
            ->assertJsonPath('envoi_suivi.destinataire_email', null);
        Mail::assertNothingSent();
        $this->assertSame([['lien_cree', false]], $this->evenements($sansAdresse));

        // E-mail demandé sans aucune adresse : refus, rien ne part.
        $refuse = $this->devis(null);
        $this->agirEn($this->commercial)->postJson("/api/devis/{$refuse}/envoyer", ['par_email' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('destinataire_email');
        $this->agirEn($this->commercial)->postJson("/api/devis/{$refuse}/envoyer", ['destinataire_email' => 'pas-une-adresse'])
            ->assertUnprocessable()->assertJsonValidationErrors('destinataire_email');
        $this->assertSame('en_preparation', $this->statut($refuse));

        // Une adresse saisie remplace celle du client.
        $this->agirEn($this->commercial)->postJson("/api/devis/{$refuse}/envoyer", ['destinataire_email' => 'autre@example.test'])->assertOk()
            ->assertJsonPath('envoi_suivi.destinataire_email', 'autre@example.test')->assertJsonPath('envoi_suivi.email_envoye', true);
        Mail::assertSent(DevisEnvoye::class, fn (DevisEnvoye $message): bool => $message->hasTo('autre@example.test'));

        // Le client a une adresse, mais l'e-mail n'est pas voulu.
        $sansEmail = $this->devis();
        $this->agirEn($this->commercial)->postJson("/api/devis/{$sansEmail}/envoyer", ['par_email' => false])->assertOk()
            ->assertJsonPath('envoi_suivi.email_envoye', false)->assertJsonPath('envoi_suivi.destinataire_email', null);
        Mail::assertSent(DevisEnvoye::class, 1);
    }

    public function test_un_e_mail_en_echec_n_annule_pas_l_envoi(): void
    {
        $devis = $this->devis();
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('Serveur d\'envoi injoignable'));

        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/envoyer")->assertOk()
            ->assertJsonPath('statut', 'envoye')
            ->assertJsonPath('envoi_suivi.email_demande', true)
            ->assertJsonPath('envoi_suivi.email_envoye', false);
        $this->assertSame([['lien_cree', false], ['email_echec', false]], $this->evenements($devis));
        $this->assertNull($this->chez(fn () => EnvoiDocument::query()->where('devis_id', $devis)->firstOrFail()->email_envoye_le));
    }

    public function test_ouvrir_la_page_ne_compte_pas_telecharger_compte(): void
    {
        $devis = $this->devis();
        $numero = (string) $this->chez(fn () => Devis::query()->findOrFail($devis)->numero);
        $chemin = $this->envoyer($devis);
        $this->travel(5)->minutes();

        // La page : le devis, le bouton, la mention de transparence ; rien d'interne.
        $page = $this->ouvrir($chemin)->assertOk()
            ->assertSee($numero)->assertSee('Dupont Rénovation')->assertSee('MARTIN Claire')->assertSee('Rénovation de la cuisine')
            ->assertSee('Télécharger le devis')
            ->assertSee('La consultation de ce document est signalée à Dupont Rénovation.')
            ->assertDontSee('Note interne')->assertDontSee('Pose du plan de travail');
        $this->assertSame('noindex, nofollow', $page->headers->get('X-Robots-Tag'));
        $this->assertSame('no-referrer', $page->headers->get('Referrer-Policy'));

        // Ouvrir ne change rien : ni statut, ni alerte.
        $this->assertSame('envoye', $this->statut($devis));
        Notification::assertNotSentTo($this->commercial, DevisConsulte::class);

        // Télécharger : le PDF figé, le statut « Consulté », l'auteur prévenu.
        $pdf = $this->telecharger($chemin)->assertOk();
        $this->assertSame(self::PDF, $pdf->getContent());
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $pdf->headers->get('Content-Disposition'));
        $this->assertSame(hash('sha256', self::PDF), $pdf->headers->get('X-Document-Empreinte'));
        $this->assertSame('consulte', $this->statut($devis));
        Notification::assertSentTo($this->commercial, DevisConsulte::class, function (DevisConsulte $alerte) use ($numero): bool {
            return $alerte->client === 'MARTIN Claire'
                && str_contains($alerte->toArray($this->commercial)['message'], 'Le devis ' . $numero . ' a été consulté par MARTIN Claire le ');
        });

        // Un deuxième téléchargement est servi et noté, sans nouvelle alerte.
        $this->telecharger($chemin)->assertOk();
        Notification::assertSentToTimes($this->commercial, DevisConsulte::class, 1);
        $this->assertSame(
            [['lien_cree', false], ['email_envoye', false], ['page_ouverte', false], ['telecharge', false], ['telecharge', false]],
            $this->evenements($devis)
        );

        // Journal : passage de « Envoyé » à « Consulté », et la consultation.
        $passage = $this->chez(fn () => Activity::query()->where('event', 'statut')->orderByDesc('id')->firstOrFail());
        $this->assertSame('consulte', $passage->properties['vers']);
        $this->assertSame('envoye', $passage->properties['de']);
        $this->assertSame(1, $this->chez(fn () => Activity::query()->where('event', 'devis_consulte')->count()));

        // Données minimisées : adresse tronquée, navigateur résumé.
        $visite = $this->chez(fn () => DocumentEvenement::query()->where('type', 'telecharge')->orderBy('id')->firstOrFail());
        $this->assertSame('127.0.0.0', $visite->ip_reduite);
        $this->assertSame('Chrome, Windows', $visite->agent_resume);

        // La fiche du devis, pour un utilisateur connecté, sert le même fichier.
        $this->assertSame(self::PDF, $this->agirEn($this->commercial)->get("/api/devis/{$devis}/pdf")->assertOk()->getContent());
    }

    public function test_un_robot_ou_un_clic_immediat_ne_compte_pas(): void
    {
        $devis = $this->devis();
        $chemin = $this->envoyer($devis);

        // Quelques secondes après l'envoi : le document est servi, mais ce n'est pas une consultation.
        $this->telecharger($chemin)->assertOk();
        $this->assertSame('envoye', $this->statut($devis));

        // Plus tard, un robot connu : pareil.
        $this->travel(5)->minutes();
        $this->ouvrir($chemin, 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')->assertOk();
        $this->telecharger($chemin, 'curl/8.4.0')->assertOk();
        $this->assertSame('envoye', $this->statut($devis));
        Notification::assertNotSentTo($this->commercial, DevisConsulte::class);
        $this->assertNull($this->chez(fn () => EnvoiDocument::query()->where('devis_id', $devis)->firstOrFail()->premiere_consultation_le));

        // Puis le client : cette fois, c'est une consultation.
        $this->telecharger($chemin)->assertOk();
        $this->assertSame('consulte', $this->statut($devis));
        Notification::assertSentToTimes($this->commercial, DevisConsulte::class, 1);
        $this->assertSame(
            [['lien_cree', false], ['email_envoye', false], ['telecharge', true], ['page_ouverte', true], ['telecharge', true], ['telecharge', false]],
            $this->evenements($devis)
        );
    }

    public function test_une_relance_deja_notee_n_est_pas_effacee_par_la_consultation(): void
    {
        $devis = $this->devis();
        $chemin = $this->envoyer($devis);
        $this->chez(fn () => Devis::query()->findOrFail($devis)->forceFill(['statut' => 'relance_1'])->save());
        $this->travel(5)->minutes();

        // Le client télécharge : l'auteur est prévenu, mais le statut « Relance 1 » reste.
        $this->telecharger($chemin)->assertOk();
        $this->assertSame('relance_1', $this->statut($devis));
        Notification::assertSentToTimes($this->commercial, DevisConsulte::class, 1);
    }

    public function test_un_lien_inconnu_depasse_ou_indisponible_est_refuse(): void
    {
        $devis = $this->devis();
        $chemin = $this->envoyer($devis);
        $this->travel(5)->minutes();

        // Jeton inconnu ou mal écrit : 404, sans rien dire de l'entreprise.
        $this->ouvrir('/documents/' . str_repeat('a', 48))->assertNotFound()->assertSee('Ce lien n\'est pas reconnu')->assertDontSee('Dupont');
        $this->telecharger('/documents/' . str_repeat('a', 48))->assertNotFound();
        $this->ouvrir('/documents/trop-court')->assertNotFound();

        // Devis annulé : le document n'est plus disponible.
        $this->chez(fn () => Devis::query()->findOrFail($devis)->forceFill(['statut' => 'annule'])->save());
        $this->ouvrir($chemin)->assertStatus(410)->assertSee('Ce document n\'est plus disponible.')->assertSee('contactez Dupont Rénovation');
        $this->telecharger($chemin)->assertStatus(410);
        $this->chez(fn () => Devis::query()->findOrFail($devis)->forceFill(['statut' => 'envoye'])->save());
        $this->ouvrir($chemin)->assertOk();

        // Après la fin de validité du devis : le lien est refusé, rien n'est servi.
        $this->travelTo(now()->addDays(45));
        $this->ouvrir($chemin)->assertStatus(410)->assertSee('la durée de validité du document est dépassée');
        $refus = $this->telecharger($chemin)->assertStatus(410);
        $this->assertStringNotContainsString('%PDF', (string) $refus->getContent());
        $this->assertSame('envoye', $this->statut($devis));
        $this->assertNotContains('telecharge', array_column($this->evenements($devis), 0));

        // Et le renvoi est refusé : il faut une nouvelle version du devis.
        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/renvoyer")->assertUnprocessable()->assertJsonValidationErrors('devis');
    }

    public function test_renvoyer_cree_un_nouveau_lien_et_annule_l_ancien(): void
    {
        $devis = $this->devis();
        $ancien = $this->envoyer($devis);
        $this->travel(5)->minutes();

        $reponse = $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/renvoyer", ['destinataire_email' => 'autre@example.test'])->assertOk()
            ->assertJsonPath('envoi_suivi.destinataire_email', 'autre@example.test')->assertJsonPath('envoi_suivi.email_envoye', true);
        $nouveau = $this->chemin((string) $reponse->json('envoi_suivi.lien'));
        $this->assertNotSame($ancien, $nouveau);
        Mail::assertSent(DevisEnvoye::class, 2);

        // L'ancien lien est annulé ; le nouveau sert le même document figé.
        $this->ouvrir($ancien)->assertStatus(410)->assertSee('Ce lien a été remplacé par un lien plus récent');
        $this->telecharger($ancien)->assertStatus(410);
        $this->travel(5)->minutes();
        $this->assertSame(self::PDF, $this->telecharger($nouveau)->assertOk()->getContent());
        $this->assertSame('consulte', $this->statut($devis));

        $envois = $this->chez(fn () => EnvoiDocument::query()->where('devis_id', $devis)->orderBy('id')->get());
        $this->assertCount(2, $envois);
        $this->assertSame($envois[0]->empreinte, $envois[1]->empreinte);
        $this->assertSame($envois[0]->chemin, $envois[1]->chemin);
        $this->assertNotNull($envois[0]->revoque_le);
        $this->assertNull($envois[1]->revoque_le);
        $this->assertSame(1, $this->chez(fn () => Activity::query()->where('event', 'lien_renvoye')->count()));

        $this->agirEn($this->commercial)->getJson("/api/devis/{$devis}/suivi")->assertOk()
            ->assertJsonCount(2, 'suivi')
            ->assertJsonPath('suivi.0.lien', 'valide')
            ->assertJsonPath('suivi.1.lien', 'annule');

        // Un devis encore en préparation ne se renvoie pas : il s'envoie.
        $brouillon = $this->devis();
        $this->agirEn($this->commercial)->postJson("/api/devis/{$brouillon}/renvoyer")->assertUnprocessable()->assertJsonValidationErrors('statut');
    }

    public function test_les_droits_et_le_cloisonnement(): void
    {
        $prive = $this->devis(self::ADRESSE, $this->commercial, 'prive');
        $commun = $this->devis();
        $cheminPrive = $this->envoyer($prive);
        $this->envoyer($commun);

        // Devis privé : suivi et renvoi introuvables pour un autre commercial.
        $autre = $this->creerUtilisateur($this->entreprise, 'Commercial');
        $this->agirEn($autre)->getJson("/api/devis/{$prive}/suivi")->assertNotFound();
        $this->agirEn($autre)->postJson("/api/devis/{$prive}/renvoyer")->assertNotFound();

        // Lire le suivi : devis.voir. Renvoyer : devis.envoyer.
        foreach (['Direction', 'Commercial', 'Conducteur travaux', 'Administratif', 'Salarié terrain', 'Ressources Humaines'] as $role) {
            $utilisateur = $this->creerUtilisateur($this->entreprise, $role);
            [$voit, $envoie] = $this->chez(fn (): array => [$utilisateur->can('devis.voir'), $utilisateur->can('devis.envoyer')]);
            $lecture = $this->agirEn($utilisateur)->getJson("/api/devis/{$commun}/suivi");
            $voit ? $lecture->assertOk() : $lecture->assertForbidden();
            if (! $envoie) {
                $this->agirEn($utilisateur)->postJson("/api/devis/{$commun}/renvoyer", ['par_email' => false])->assertForbidden();
            }
        }

        // Une autre entreprise ne voit rien par l'API.
        $ailleurs = $this->creerEntreprise();
        $etranger = $this->creerUtilisateur($ailleurs, 'Direction');
        $this->agirEn($etranger)->getJson("/api/devis/{$commun}/suivi")->assertNotFound();
        $this->agirEn($etranger)->postJson("/api/devis/{$commun}/renvoyer")->assertNotFound();

        // Le lien montre son seul devis, même à un utilisateur connecté d'une autre entreprise,
        // et ses événements restent dans l'entreprise du devis.
        $this->travel(5)->minutes();
        $this->agirEn($etranger)->withHeaders(['User-Agent' => self::NAVIGATEUR])->get($cheminPrive)->assertOk()->assertSee('Dupont Rénovation');
        $this->assertSame(0, $this->chez(fn () => DocumentEvenement::query()->count(), $ailleurs));
        $this->assertSame(0, $this->chez(fn () => EnvoiDocument::query()->count(), $ailleurs));
        $this->assertContains('page_ouverte', array_column($this->evenements($prive), 0));

        // Sans connexion, l'API reste fermée.
        tenancy()->end();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/devis/{$commun}/suivi")->assertUnauthorized();
        $this->postJson("/api/devis/{$commun}/renvoyer")->assertUnauthorized();
    }
}
