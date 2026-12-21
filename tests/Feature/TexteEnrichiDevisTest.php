<?php

namespace Tests\Feature;

use App\Models\ArticlePrix;
use App\Models\Client;
use App\Models\LigneDevis;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Texte mis en forme et couleur dans le devis (règles du 21 décembre 2026).
 *
 * Quatre zones du devis l'acceptent : le descriptif d'une ligne, le mot
 * d'introduction au client, « Nos engagements » et les mentions libres. Le
 * descriptif d'un article de la Bibliothèque passe par le même nettoyeur.
 * Le moteur de PDF est simulé : les tests regardent la page HTML envoyée.
 */
class TexteEnrichiDevisTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithTenants;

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

    private function chez(callable $action): mixed
    {
        return $this->dansEntreprise($this->entreprise, $action);
    }

    /** La page envoyée au moteur pour ce devis. */
    private function page(int $devisId): string
    {
        $this->agirEn($this->commercial)->get("/api/devis/{$devisId}/pdf")->assertOk();

        return (string) Http::recorded()->last()[0]->body();
    }

    /** Devis d'entreprise, sans ligne. */
    private function devis(): int
    {
        $client = $this->chez(fn () => Client::create(['type' => 'particulier', 'nom' => 'Martin', 'prenom' => 'Claire']));

        return (int) $this->agirEn($this->commercial)->postJson('/api/devis', [
            'client_id' => $client->id, 'titre' => 'Rénovation de la cuisine', 'portee' => 'entreprise',
        ])->assertCreated()->json('id');
    }

    /** Ajoute une ligne et rend son descriptif tel qu'il est enregistré. */
    private function descriptifEnregistre(int $devisId, ?string $descriptif, string $libelle = 'Pose du plan de travail'): ?string
    {
        $this->agirEn($this->commercial)->postJson("/api/devis/{$devisId}/lignes", [
            'libelle' => $libelle, 'descriptif' => $descriptif, 'quantite' => 1, 'prix_unitaire_ht' => 500,
        ])->assertCreated();

        return $this->chez(fn () => LigneDevis::query()->where('devis_id', $devisId)->orderByDesc('id')->firstOrFail()->descriptif);
    }

    public function test_le_descriptif_d_une_ligne_garde_la_mise_en_forme_de_la_liste_fermee(): void
    {
        $devis = $this->devis();

        // Gras, couleur de la palette : gardés. Script, lien, attribut, couleur hors palette : retirés, le texte reste.
        $this->assertSame(
            '<p>Plan en <strong>chêne massif</strong>, <span data-couleur="rouge">délai : 4 semaines</span>.</p>Voir la notice. Teinte au choix.',
            $this->descriptifEnregistre($devis, '<p onclick="x()">Plan en <b>chêne massif</b>, <span data-couleur="rouge" style="color:red">délai : 4 semaines</span>.</p>'
                . '<script>alert(1)</script><a href="https://exemple.test">Voir la notice.</a> <span data-couleur="bleu">Teinte au choix.</span>'),
        );
        // Un texte simple reste un texte simple, avec ses retours à la ligne.
        $this->assertSame("Fourniture et pose.\nJoints compris.", $this->descriptifEnregistre($devis, "Fourniture et pose.\nJoints compris."));
        $this->assertNull($this->descriptifEnregistre($devis, null));

        // La longueur compte le texte, pas la mise en forme : 5 000 caractères au plus.
        $this->assertSame(
            '<span data-couleur="vert"><strong>' . str_repeat('a', 5000) . '</strong></span>',
            $this->descriptifEnregistre($devis, '<span data-couleur="vert"><strong>' . str_repeat('a', 5000) . '</strong></span>'),
        );
        $this->agirEn($this->commercial)->postJson("/api/devis/{$devis}/lignes", [
            'libelle' => 'Trop long', 'descriptif' => '<strong>' . str_repeat('a', 5001) . '</strong>', 'quantite' => 1, 'prix_unitaire_ht' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('descriptif');

        // Toute écriture passe par le nettoyeur, même hors de l'API : ligne de devis et article de la Bibliothèque.
        $this->assertSame('<strong>ok</strong>', (new LigneDevis())->forceFill(['descriptif' => '<b onclick="x()">ok</b><script>alert(1)</script>'])->descriptif);
        $article = new ArticlePrix();
        $article->description = '<p style="color:red">Pose <b>soignée</b><script>alert(1)</script></p><a href="#">lien</a>';
        $this->assertSame('<p>Pose <strong>soignée</strong></p>lien', $article->description);
        $article->description = null;
        $this->assertNull($article->description);
    }

    public function test_le_mot_au_client_et_deux_blocs_acceptent_la_mise_en_forme_les_mentions_legales_non(): void
    {
        $devis = $this->devis();
        $riche = 'Un <b>chantier propre</b>, <span data-couleur="marque">chaque soir</span><script>alert(1)</script>.';
        $propre = 'Un <strong>chantier propre</strong>, <span data-couleur="marque">chaque soir</span>.';

        // « Nos engagements » et les mentions libres : mise en forme gardée. Gestion des déchets : texte simple.
        $this->agirEn($this->direction)->putJson('/api/entreprise/blocs-texte', [
            'engagements' => ['contenu' => $riche], 'mentions_libres' => ['contenu' => $riche], 'dechets' => ['contenu' => 'Tri <b>sélectif</b> sur le chantier.'],
        ])->assertOk()
            ->assertJsonPath('engagements.contenu', $propre)
            ->assertJsonPath('mentions_libres.contenu', $propre)
            ->assertJsonPath('dechets.contenu', 'Tri sélectif sur le chantier.')
            ->assertJsonPath('mise_en_forme', ['engagements', 'mentions_libres'])
            ->assertJsonPath('couleurs', ['marque', 'rouge', 'vert', 'gris']);

        // 4 000 caractères de texte au plus, mise en forme non comptée.
        $this->agirEn($this->direction)->putJson('/api/entreprise/blocs-texte', ['engagements' => ['contenu' => '<strong>' . str_repeat('a', 4000) . '</strong>']])
            ->assertOk()->assertJsonPath('engagements.contenu', '<strong>' . str_repeat('a', 4000) . '</strong>');
        $this->agirEn($this->direction)->putJson('/api/entreprise/blocs-texte', ['engagements' => ['contenu' => '<strong>' . str_repeat('a', 4001) . '</strong>']])
            ->assertUnprocessable()->assertJsonValidationErrors('engagements.contenu');

        // Le mot d'introduction au client : mise en forme gardée. Le texte des déchets du devis : texte simple.
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis}/textes", ['commentaire_client' => $riche, 'dechets_texte' => 'Benne <i>dans la cour</i>.'])
            ->assertOk()
            ->assertJsonPath('commentaire_client', $propre)
            ->assertJsonPath('dechets_texte', 'Benne dans la cour.');
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis}/textes", ['commentaire_client' => '<em>' . str_repeat('a', 2000) . '</em>'])->assertOk();
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis}/textes", ['commentaire_client' => '<em>' . str_repeat('a', 2001) . '</em>'])
            ->assertUnprocessable()->assertJsonValidationErrors('commentaire_client');
        // Une mise en forme qui n'entoure rien : le champ est vidé.
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis}/textes", ['commentaire_client' => '<p><strong></strong></p>'])
            ->assertOk()->assertJsonPath('commentaire_client', null);
    }

    public function test_le_pdf_affiche_la_mise_en_forme_dans_les_quatre_zones_et_seulement_la(): void
    {
        $devis = $this->devis();
        $this->descriptifEnregistre($devis, 'Plan en <strong>chêne</strong>, <span data-couleur="rouge">délai d\'un mois</span>.', 'Plan <b>de travail</b>');
        $this->agirEn($this->direction)->putJson('/api/entreprise/blocs-texte', [
            'engagements' => ['contenu' => '<ul><li>Un chantier <em>propre</em></li><li>Des délais tenus</li></ul>'],
            'mentions_libres' => ['contenu' => 'Devis <span data-couleur="vert">gratuit</span>.'],
            'dechets' => ['contenu' => 'Tri <b>sélectif</b>.'],
        ])->assertOk();
        $this->agirEn($this->commercial)->putJson("/api/devis/{$devis}/textes", [
            'commentaire_client' => "Madame,\nvoici <u>notre proposition</u> <span data-couleur=\"marque\">ferme</span>.",
        ])->assertOk();

        $page = $this->page($devis);
        foreach ([
            // Les quatre zones, avec leur mise en forme.
            'Plan en <strong>chêne</strong>, <span data-couleur="rouge">délai d&#039;un mois</span>.',
            '<ul><li>Un chantier <em>propre</em></li><li>Des délais tenus</li></ul>',
            'Devis <span data-couleur="vert">gratuit</span>.',
            "Madame,\nvoici <u>notre proposition</u> <span data-couleur=\"marque\">ferme</span>.",
            // La palette est dans la feuille de style de la page.
            '[data-couleur="marque"]', '[data-couleur="rouge"]', '[data-couleur="vert"]', '[data-couleur="gris"]',
            // Hors de ces zones, rien n'est interprété : le libellé est écrit tel quel, le texte des déchets est simple.
            'Plan &lt;b&gt;de travail&lt;/b&gt;',
            'Tri sélectif.',
        ] as $attendu) {
            $this->assertStringContainsString($attendu, $page);
        }
        $this->assertStringNotContainsString('Plan <b>de travail</b>', $page);

        // Second nettoyage à l'affichage : une valeur écrite en base sans passer par l'application est nettoyée aussi.
        $this->chez(function () use ($devis): void {
            DB::table('lignes_devis')->where('devis_id', $devis)->update([
                'descriptif' => '<script>alert(1)</script><span data-couleur="rouge" onclick="x()">Texte gardé</span><img src=x onerror="alert(2)">',
            ]);
            DB::table('devis')->where('id', $devis)->update(['commentaire_client' => '<a href="javascript:alert(3)">Mot gardé</a>']);
            DB::table('blocs_texte')->where('type', 'mentions_libres')->update(['contenu' => '<style>body{display:none}</style><b>Mention gardée</b>']);
        });
        $page = $this->page($devis);
        foreach (['<span data-couleur="rouge">Texte gardé</span>', 'Mot gardé', '<strong>Mention gardée</strong>'] as $attendu) {
            $this->assertStringContainsString($attendu, $page);
        }
        foreach (['alert(', 'onclick', 'onerror', 'javascript:', 'display:none'] as $absent) {
            $this->assertStringNotContainsString($absent, $page);
        }
    }
}
