<?php

namespace Tests\Unit;

use App\Support\TexteEnrichi;
use PHPUnit\Framework\TestCase;

/**
 * Le nettoyeur du texte mis en forme (règles du 21 décembre 2026) : liste
 * fermée de balises, palette de quatre couleurs, tout le reste retiré.
 */
class TexteEnrichiTest extends TestCase
{
    public function test_un_texte_simple_reste_un_texte_simple(): void
    {
        $this->assertSame('Texte simple.', TexteEnrichi::nettoyer('Texte simple.'));
        $this->assertSame("Bonjour,\nvoici notre proposition.", TexteEnrichi::nettoyer("Bonjour,\nvoici notre proposition."));
        // Comme avant : fins de ligne unifiées, espaces de fin retirés, pas plus d'une ligne vide.
        $this->assertSame("Un chantier propre.\nDes délais tenus.", TexteEnrichi::nettoyer("Un chantier propre.\r\nDes délais tenus.  "));
        $this->assertSame("a\n\nb", TexteEnrichi::nettoyer("a\n\n\n\nb"));
        // Les apostrophes et les guillemets sont gardés tels quels ; &, < et > sont protégés.
        $this->assertSame('L\'entreprise dit "oui"', TexteEnrichi::nettoyer('L\'entreprise dit "oui"'));
        $this->assertSame('épaisseur &lt; 5 mm &amp; largeur &gt; 2 m', TexteEnrichi::nettoyer('épaisseur < 5 mm & largeur > 2 m'));
        // Rien d'imprimable : vide.
        foreach ([null, '', '   ', '<p></p>', '<p><br></p>', '<p>&nbsp;</p>'] as $vide) {
            $this->assertSame('', TexteEnrichi::nettoyer($vide));
        }
    }

    public function test_la_liste_fermee_garde_la_mise_en_forme_et_retire_le_reste(): void
    {
        $cas = [
            // Gardé, et ramené aux balises de la liste.
            '<b>gras</b> <i>italique</i> <u>souligné</u>' => '<strong>gras</strong> <em>italique</em> <u>souligné</u>',
            '<p>Un</p>  <p>Deux</p>' => '<p>Un</p><p>Deux</p>',
            "<ul>\n  <li>a</li>\n  <li>b</li>\n</ul>" => '<ul><li>a</li><li>b</li></ul>',
            'ligne<br>suite<br/>fin' => 'ligne<br>suite<br>fin',
            '<div>bloc</div><h2>titre</h2>' => '<p>bloc</p><p>titre</p>',
            // Les attributs sont retirés.
            '<strong onmouseover="alert(1)" style="color:red">gras</strong>' => '<strong>gras</strong>',
            // Balise inconnue : retirée, le texte est gardé.
            '<a href="https://exemple.test" onclick="x()">lien</a>' => 'lien',
            '<img src=x onerror=alert(1)>image' => 'image',
            '<table><tr><td>cellule</td></tr></table>' => 'cellule',
            // Script, feuille de style et commentaire : retirés avec leur contenu.
            'Devis <b>gratuit</b><script>alert(1)</script>.' => 'Devis <strong>gratuit</strong>.',
            '<style>p{color:red}</style>visible' => 'visible',
            '<!-- commentaire -->visible' => 'visible',
            '<SCRIPT SRC=//x></SCRIPT>visible' => 'visible',
            // Un texte qui ressemble à une balise mais qui est déjà protégé reste du texte.
            '&lt;script&gt;alert(1)&lt;/script&gt;' => '&lt;script&gt;alert(1)&lt;/script&gt;',
            // Les balises sont remises d'aplomb.
            '<strong>non fermé' => '<strong>non fermé</strong>',
            'fermé sans ouverture</strong>' => 'fermé sans ouverture',
            '<strong><em>croisé</strong></em>' => '<strong><em>croisé</em></strong>',
            '<p>a<p>b' => '<p>a</p><p>b</p>',
        ];
        foreach ($cas as $entree => $attendu) {
            $this->assertSame($attendu, TexteEnrichi::nettoyer($entree), $entree);
        }
    }

    public function test_la_couleur_vient_de_la_palette_ou_elle_est_retiree(): void
    {
        $this->assertSame(['marque', 'rouge', 'vert', 'gris'], TexteEnrichi::COULEURS);
        foreach (TexteEnrichi::COULEURS as $couleur) {
            $this->assertSame('<span data-couleur="' . $couleur . '">mot</span>', TexteEnrichi::nettoyer('<span data-couleur="' . $couleur . '">mot</span>'));
        }
        $cas = [
            "<span data-couleur='VERT'>ok</span>" => '<span data-couleur="vert">ok</span>',
            // La couleur se combine avec le gras et l'italique.
            '<span data-couleur="rouge"><strong><em>les trois</em></strong></span>' => '<span data-couleur="rouge"><strong><em>les trois</em></strong></span>',
            // Hors palette, style libre, attributs ajoutés : la couleur est retirée, le texte est gardé.
            '<span data-couleur="bleu">hors palette</span>' => 'hors palette',
            '<span style="color:#ff0000">style libre</span>' => 'style libre',
            '<font color="red">ancienne balise</font>' => 'ancienne balise',
            '<span data-couleur="rouge" onclick="x()" style="color:red">a</span>' => '<span data-couleur="rouge">a</span>',
            '<span data-couleur="rouge&quot; onclick=&quot;x">a</span>' => 'a',
            '<span>a<span data-couleur="vert">b</span>c</span>' => 'a<span data-couleur="vert">b</span>c',
            '<span data-couleur="rouge"></span>vide' => 'vide',
        ];
        foreach ($cas as $entree => $attendu) {
            $this->assertSame($attendu, TexteEnrichi::nettoyer($entree), $entree);
        }
    }

    public function test_un_second_nettoyage_ne_change_rien_et_l_affichage_protege_les_guillemets(): void
    {
        $textes = [
            "Bonjour,\nvoici notre proposition.", 'épaisseur < 5 mm & largeur > 2 m', 'L\'entreprise dit "oui"',
            '<p>Un <b>mot</b></p><ul><li>a</li><li><span data-couleur="vert">b</span></li></ul>',
            'Devis <b>gratuit</b><script>alert(1)</script>.', "a<br>\nb", '<strong>non fermé', "a\n\n<strong></strong>\n\nb",
        ];
        foreach ($textes as $texte) {
            $propre = TexteEnrichi::nettoyer($texte);
            $this->assertSame($propre, TexteEnrichi::nettoyer($propre), $texte);
            $this->assertSame(TexteEnrichi::html($texte), TexteEnrichi::html($propre), $texte);
            $this->assertSame($propre, TexteEnrichi::nettoyer(TexteEnrichi::html($texte)), $texte);
        }

        // Un texte simple s'affiche comme avec l'échappement habituel des pages.
        $this->assertSame('L&#039;entreprise dit &quot;oui&quot;', TexteEnrichi::html('L\'entreprise dit "oui"'));
        $this->assertSame('A &amp; B', TexteEnrichi::html('A & B'));
        $this->assertSame('<span data-couleur="rouge">l&#039;essentiel</span>', TexteEnrichi::html('<span data-couleur="rouge" title="x">l\'essentiel</span>'));
    }

    public function test_la_longueur_ne_compte_ni_la_mise_en_forme_ni_la_couleur(): void
    {
        $this->assertSame(2400, TexteEnrichi::longueur('<p><strong>' . str_repeat('a', 2400) . '</strong></p>'));
        $this->assertSame(3, TexteEnrichi::longueur('<span data-couleur="rouge">a&amp;b</span>'));
        $this->assertSame(2001, TexteEnrichi::longueur(str_repeat('a', 2001)));
        $this->assertSame("Un\na\nb & c\nfin\nx", TexteEnrichi::texte('<p>Un</p><ul><li>a</li><li>b &amp; c</li></ul>fin<br>x'));

        $messages = [];
        $regle = TexteEnrichi::regleLongueur(5, 'Le descriptif');
        $regle('descriptif', '<strong>12345</strong>', function (string $message) use (&$messages): void {
            $messages[] = $message;
        });
        $this->assertSame([], $messages);
        $regle('descriptif', '<strong>123456</strong>', function (string $message) use (&$messages): void {
            $messages[] = $message;
        });
        $this->assertSame(['Le descriptif ne doit pas dépasser 5 caractères (mise en forme non comptée).'], $messages);
    }
}
