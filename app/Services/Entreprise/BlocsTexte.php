<?php

namespace App\Services\Entreprise;

use App\Models\BlocTexte;

/**
 * Les trois blocs de texte de l'entreprise courante (lot P3a).
 *
 * Un bloc qui n'a jamais été écrit n'a pas de ligne en base : il est rendu
 * vide, à la position « fin ».
 */
final class BlocsTexte
{
    /**
     * @return array<string, array{contenu: string, position: string}> Un bloc par type, dans l'ordre de BlocTexte::TYPES.
     */
    public static function tous(): array
    {
        $existants = BlocTexte::query()->get()->keyBy('type');

        $blocs = [];
        foreach (BlocTexte::TYPES as $type) {
            $bloc = $existants->get($type);
            $blocs[$type] = [
                'contenu' => (string) ($bloc?->contenu ?? ''),
                'position' => (string) ($bloc?->position ?? 'fin'),
            ];
        }

        return $blocs;
    }

    /**
     * Texte simple : fins de ligne unifiées, espaces de fin retirés, balises retirées.
     *
     * @param string|null $texte
     * @return string
     */
    public static function nettoyer(?string $texte): string
    {
        $texte = str_replace(["\r\n", "\r"], "\n", (string) $texte);
        $texte = strip_tags($texte);
        $texte = (string) preg_replace('/[ \t]+\n/', "\n", $texte);
        $texte = (string) preg_replace('/\n{3,}/', "\n\n", $texte);

        return trim($texte);
    }
}
