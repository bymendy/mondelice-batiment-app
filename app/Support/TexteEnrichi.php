<?php

namespace App\Support;

use Closure;

/**
 * Le texte mis en forme de l'application (règles validées le 21 décembre 2026).
 *
 * Un seul nettoyeur, avec une liste fermée :
 *  - gras, italique, souligné, retour à la ligne, paragraphe, listes ;
 *  - une couleur parmi quatre, donnée par son nom : `<span data-couleur="rouge">`.
 * Tout le reste est retiré et le texte est gardé : balise inconnue, style libre,
 * lien, attribut, couleur hors de la palette. Un script, une feuille de style
 * et un commentaire sont retirés avec leur contenu.
 *
 * Le texte est nettoyé à l'enregistrement (`nettoyer`) et une seconde fois à
 * l'affichage (`html`). Un texte simple reste un texte simple : ses retours à
 * la ligne sont gardés. Dans la valeur enregistrée, les caractères &, < et >
 * du texte sont écrits sous leur forme protégée (&amp;, &lt;, &gt;) : la valeur
 * est du HTML, à afficher comme tel.
 *
 * Zones concernées : descriptif d'une ligne de devis, mot d'introduction au
 * client, « Nos engagements », mentions libres, descriptif d'un article de la
 * Bibliothèque. Les libellés, les mentions légales et les conditions générales
 * restent du texte simple.
 */
final class TexteEnrichi
{
    /** La palette fermée. `marque` est la couleur de l'entreprise. */
    public const COULEURS = ['marque', 'rouge', 'vert', 'gris'];

    /** Taille maximale de la valeur enregistrée, balises comprises. */
    public const TAILLE_MAX = 20000;

    /** Balises gardées. */
    private const BALISES = ['strong', 'em', 'u', 'br', 'p', 'ul', 'ol', 'li', 'span'];

    /** Balises équivalentes, ramenées à celles de la liste. */
    private const EQUIVALENTS = ['b' => 'strong', 'i' => 'em', 'div' => 'p', 'h1' => 'p', 'h2' => 'p', 'h3' => 'p', 'h4' => 'p', 'h5' => 'p', 'h6' => 'p'];

    /** Balises de bloc : les espaces et retours à la ligne qui les entourent ne comptent pas. */
    private const BLOCS = 'p|ul|ol|li';

    /**
     * La valeur à enregistrer.
     *
     * @param string|null $texte
     * @return string Vide si le texte ne contient rien d'imprimable.
     */
    public static function nettoyer(?string $texte): string
    {
        return self::construire($texte, false);
    }

    /**
     * La valeur à afficher dans une page : nettoyée une seconde fois, guillemets
     * et apostrophes protégés. À écrire sans échappement supplémentaire.
     *
     * @param string|null $texte
     * @return string
     */
    public static function html(?string $texte): string
    {
        return self::construire($texte, true);
    }

    /**
     * Le texte seul, sans mise en forme : un paragraphe, un élément de liste ou
     * un retour forcé donne un retour à la ligne.
     *
     * @param string|null $texte
     * @return string
     */
    public static function texte(?string $texte): string
    {
        $html = self::nettoyer($texte);
        $html = (string) preg_replace('/<br>|<\/(?:p|li)>/', "\n", $html);
        $brut = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\n{3,}/', "\n\n", $brut));
    }

    /**
     * Le nombre de caractères du texte : la mise en forme et la couleur ne comptent pas.
     *
     * @param string|null $texte
     * @return int
     */
    public static function longueur(?string $texte): int
    {
        return mb_strlen(trim(html_entity_decode(strip_tags(self::nettoyer($texte)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * Règle de validation : au plus `$maximum` caractères de texte, mise en forme non comptée.
     *
     * @param int $maximum
     * @param string $nom Nom du champ dans le message, par exemple « Le descriptif ».
     * @return Closure(string, mixed, Closure): void
     */
    public static function regleLongueur(int $maximum, string $nom = 'Ce texte'): Closure
    {
        return function (string $attribut, mixed $valeur, Closure $echec) use ($maximum, $nom): void {
            if (is_string($valeur) && self::longueur($valeur) > $maximum) {
                $echec(sprintf('%s ne doit pas dépasser %s caractères (mise en forme non comptée).', $nom, number_format($maximum, 0, ',', ' ')));
            }
        };
    }

    /**
     * @param string|null $texte
     * @param bool $affichage Vrai : guillemets et apostrophes protégés, pour une page.
     * @return string
     */
    private static function construire(?string $texte, bool $affichage): string
    {
        $texte = mb_scrub((string) $texte, 'UTF-8');
        $texte = str_replace(["\r\n", "\r"], "\n", $texte);
        // Caractères de commande, sauf la tabulation et le retour à la ligne.
        $texte = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $texte);
        // Retirés avec leur contenu : commentaires, scripts, feuilles de style.
        $texte = (string) preg_replace('/<!--.*?(?:-->|$)/s', '', $texte);
        $texte = (string) preg_replace('/<(script|style)\b[^<>]*>.*?(?:<\/\1\s*>|$)/is', '', $texte);

        $morceaux = preg_split('/(<\/?[a-zA-Z][^<>]*>)/', $texte, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        // Même protection que l'échappement habituel des pages (apostrophe : &#039;).
        $mode = ($affichage ? ENT_QUOTES : ENT_NOQUOTES) | ENT_SUBSTITUTE;

        $sortie = '';
        // Pile des balises ouvertes : [nom, écrite dans la sortie ?].
        $pile = [];
        $fermer = function (string $nom) use (&$pile, &$sortie): void {
            while ($pile !== []) {
                [$ouverte, $ecrite] = array_pop($pile);
                if ($ecrite) {
                    $sortie .= '</' . $ouverte . '>';
                }
                if ($ouverte === $nom) {
                    return;
                }
            }
        };
        $ouvertes = function () use (&$pile): array {
            return array_column($pile, 0);
        };

        foreach ($morceaux as $rang => $morceau) {
            if ($rang % 2 === 0) {
                // Du texte : relu puis protégé de nouveau, pour qu'un second passage ne change rien.
                $sortie .= htmlspecialchars(html_entity_decode($morceau, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $mode, 'UTF-8');

                continue;
            }

            preg_match('/^<(\/?)([a-zA-Z][a-zA-Z0-9]*)/', $morceau, $trouve);
            $fermante = $trouve[1] === '/';
            $nom = strtolower($trouve[2]);
            $nom = self::EQUIVALENTS[$nom] ?? $nom;
            if (! in_array($nom, self::BALISES, true)) {
                continue;
            }

            if ($nom === 'br') {
                $sortie .= $fermante ? '' : '<br>';

                continue;
            }

            if ($fermante) {
                if (in_array($nom, $ouvertes(), true)) {
                    $fermer($nom);
                }

                continue;
            }

            // Un paragraphe ou une liste ferme le paragraphe en cours.
            if (in_array($nom, ['p', 'ul', 'ol'], true) && in_array('p', $ouvertes(), true)) {
                $fermer('p');
            }

            if ($nom === 'span') {
                $couleur = self::couleur($morceau);
                $pile[] = ['span', $couleur !== null];
                $sortie .= $couleur !== null ? '<span data-couleur="' . $couleur . '">' : '';

                continue;
            }

            $pile[] = [$nom, true];
            $sortie .= '<' . $nom . '>';
        }
        $fermer('');

        do {
            $avant = $sortie;
            // Une mise en forme qui n'entoure rien est retirée.
            $sortie = (string) preg_replace('/<(strong|em|u|p|li|ul|ol)><\/\1>|<span data-couleur="[a-z]+"><\/span>/', '', $sortie);
            // Comme pour un texte simple : espaces de fin de ligne retirés, pas plus d'une ligne vide.
            $sortie = (string) preg_replace('/[ \t]+\n/', "\n", $sortie);
            $sortie = (string) preg_replace('/\n{3,}/', "\n\n", $sortie);
            // Autour d'un bloc et juste après un retour forcé, le retour à la ligne ne compte pas.
            $sortie = (string) preg_replace('/\s*(<\/?(?:' . self::BLOCS . ')>)\s*/', '$1', $sortie);
            $sortie = (string) preg_replace('/<br>\n(?!\n)/', '<br>', $sortie);
        } while ($sortie !== $avant);
        $sortie = trim($sortie);

        return trim(str_replace("\u{A0}", ' ', html_entity_decode(strip_tags($sortie), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) === '' ? '' : $sortie;
    }

    /**
     * @param string $balise Une balise `<span ...>` telle qu'elle a été reçue.
     * @return string|null La couleur demandée si elle est dans la palette.
     */
    private static function couleur(string $balise): ?string
    {
        if (! preg_match('/\sdata-couleur\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'<>]+))/i', $balise, $trouve)) {
            return null;
        }
        $couleur = strtolower(trim((string) ($trouve[1] ?? '') . (string) ($trouve[2] ?? '') . (string) ($trouve[3] ?? '')));

        return in_array($couleur, self::COULEURS, true) ? $couleur : null;
    }
}
