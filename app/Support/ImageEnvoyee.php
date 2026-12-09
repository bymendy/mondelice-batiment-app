<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Image envoyée par un utilisateur (logo, visuel d'un label), recréée avant
 * d'être rangée (lots P2 et P3a).
 *
 *  - PNG ou JPEG seulement. Le SVG est refusé : il peut contenir du code.
 *  - L'image est toujours redessinée : ses données cachées (auteur, lieu,
 *    appareil) disparaissent, et un fichier qui n'est pas une vraie image
 *    est refusé.
 *  - Au-delà de la taille demandée, elle est réduite.
 */
final class ImageEnvoyee
{
    /** Taille maximale du fichier envoyé, en kilo-octets. */
    public const POIDS_MAX_KO = 2048;

    /**
     * Types acceptés : extension de rangement => type MIME.
     *
     * @var array<string, string>
     */
    public const TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg'];

    /**
     * Règles de validation d'un champ de formulaire qui porte une image.
     *
     * @param bool $obligatoire
     * @return list<string>
     */
    public static function regles(bool $obligatoire = true): array
    {
        return [$obligatoire ? 'required' : 'nullable', 'file', 'mimes:png,jpg,jpeg', 'max:' . self::POIDS_MAX_KO];
    }

    /**
     * Messages de validation, en français.
     *
     * @param string $champ Nom du champ de formulaire.
     * @return array<string, string>
     */
    public static function messages(string $champ): array
    {
        return [
            $champ . '.required' => 'Choisissez un fichier.',
            $champ . '.file' => 'Choisissez un fichier.',
            $champ . '.mimes' => 'L\'image doit être au format PNG ou JPEG (le SVG n\'est pas accepté).',
            $champ . '.max' => 'L\'image ne doit pas dépasser 2 Mo.',
        ];
    }

    /**
     * @param UploadedFile $fichier Fichier déjà contrôlé (type et poids).
     * @param int $largeurMax
     * @param int $hauteurMax
     * @param string $champ Nom du champ, pour le message d'erreur.
     * @return array{contenu: string, extension: string, mime: string, largeur: int, hauteur: int}
     *
     * @throws ValidationException Si le fichier n'est pas une vraie image PNG ou JPEG.
     */
    public static function recreer(UploadedFile $fichier, int $largeurMax, int $hauteurMax, string $champ): array
    {
        $refus = ValidationException::withMessages([$champ => 'Ce fichier n\'est pas une image PNG ou JPEG lisible.']);

        $brut = (string) file_get_contents($fichier->getRealPath());
        $infos = @getimagesizefromstring($brut);
        $extension = match ($infos[2] ?? null) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            default => throw $refus,
        };

        $image = @imagecreatefromstring($brut);
        if ($image === false) {
            throw $refus;
        }

        $largeur = imagesx($image);
        $hauteur = imagesy($image);
        $rapport = min(1, $largeurMax / $largeur, $hauteurMax / $hauteur);
        $nouvelleLargeur = max(1, (int) round($largeur * $rapport));
        $nouvelleHauteur = max(1, (int) round($hauteur * $rapport));

        // L'image est toujours redessinée : seuls les points de l'image sont gardés.
        $copie = imagecreatetruecolor($nouvelleLargeur, $nouvelleHauteur);
        if ($extension === 'png') {
            imagealphablending($copie, false);
            imagesavealpha($copie, true);
            imagefill($copie, 0, 0, imagecolorallocatealpha($copie, 255, 255, 255, 127));
        } else {
            imagefill($copie, 0, 0, imagecolorallocate($copie, 255, 255, 255));
        }
        imagecopyresampled($copie, $image, 0, 0, 0, 0, $nouvelleLargeur, $nouvelleHauteur, $largeur, $hauteur);

        ob_start();
        $extension === 'png' ? imagepng($copie, null, 6) : imagejpeg($copie, null, 88);
        $contenu = (string) ob_get_clean();

        if ($contenu === '') {
            throw $refus;
        }

        return ['contenu' => $contenu, 'extension' => $extension, 'mime' => self::TYPES[$extension], 'largeur' => $nouvelleLargeur, 'hauteur' => $nouvelleHauteur];
    }
}
