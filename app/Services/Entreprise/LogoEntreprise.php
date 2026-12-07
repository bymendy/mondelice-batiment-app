<?php

namespace App\Services\Entreprise;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Logo de l'entreprise courante, imprimé sur ses documents (lot P2).
 *
 *  - PNG ou JPEG seulement, 2 Mo au plus. Le SVG est refusé : il peut
 *    contenir du code.
 *  - L'image est toujours recréée avant d'être rangée : ses données cachées
 *    (auteur, lieu, appareil) disparaissent, et un fichier qui n'est pas une
 *    vraie image est refusé.
 *  - Elle est rangée sur le disque de fichiers de l'application
 *    (`FILESYSTEM_DISK`), dans un dossier propre à l'entreprise : rien
 *    d'important ne dépend du disque du serveur.
 */
final class LogoEntreprise
{
    /** Taille maximale du fichier envoyé, en kilo-octets. */
    public const POIDS_MAX_KO = 2048;

    /** Au-delà, l'image est réduite (largeur et hauteur, en pixels). */
    public const LARGEUR_MAX = 1200;

    public const HAUTEUR_MAX = 600;

    /**
     * Types acceptés : extension de rangement => type MIME.
     *
     * @var array<string, string>
     */
    private const TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg'];

    /**
     * @param string $extension png ou jpg.
     * @return string Chemin du logo de l'entreprise courante.
     */
    private static function chemin(string $extension): string
    {
        $entreprise = tenant();
        abort_if($entreprise === null, 404);

        return 'entreprises/' . $entreprise->getTenantKey() . '/logo.' . $extension;
    }

    /**
     * @return array{contenu: string, mime: string}|null Le logo, ou rien s'il n'y en a pas.
     */
    public static function lire(): ?array
    {
        foreach (self::TYPES as $extension => $mime) {
            $contenu = Storage::disk()->get(self::chemin($extension));
            if (is_string($contenu) && $contenu !== '') {
                return ['contenu' => $contenu, 'mime' => $mime];
            }
        }

        return null;
    }

    /**
     * @return string|null Le logo sous la forme attendue par une page HTML (« data:image/png;base64,... »).
     */
    public static function pourDocument(): ?string
    {
        $logo = self::lire();

        return $logo === null ? null : 'data:' . $logo['mime'] . ';base64,' . base64_encode($logo['contenu']);
    }

    /**
     * Recrée l'image, la range et retire l'ancien logo.
     *
     * @param UploadedFile $fichier Fichier déjà contrôlé (type et poids).
     * @return array{mime: string, largeur: int, hauteur: int, poids: int}
     *
     * @throws ValidationException Si le fichier n'est pas une vraie image PNG ou JPEG.
     */
    public static function enregistrer(UploadedFile $fichier): array
    {
        $refus = ValidationException::withMessages(['logo' => 'Ce fichier n\'est pas une image PNG ou JPEG lisible.']);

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
        $rapport = min(1, self::LARGEUR_MAX / $largeur, self::HAUTEUR_MAX / $hauteur);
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

        self::supprimer();
        Storage::disk()->put(self::chemin($extension), $contenu);

        return ['mime' => self::TYPES[$extension], 'largeur' => $nouvelleLargeur, 'hauteur' => $nouvelleHauteur, 'poids' => strlen($contenu)];
    }

    /**
     * @return bool Vrai si un logo a été retiré.
     */
    public static function supprimer(): bool
    {
        $retire = false;
        foreach (array_keys(self::TYPES) as $extension) {
            if (Storage::disk()->exists(self::chemin($extension))) {
                Storage::disk()->delete(self::chemin($extension));
                $retire = true;
            }
        }

        return $retire;
    }
}
