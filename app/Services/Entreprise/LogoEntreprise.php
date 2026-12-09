<?php

namespace App\Services\Entreprise;

use App\Support\ImageEnvoyee;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Logo de l'entreprise courante, imprimé sur ses documents (lot P2).
 *
 *  - PNG ou JPEG seulement, 2 Mo au plus. Le SVG est refusé : il peut
 *    contenir du code.
 *  - L'image est toujours recréée avant d'être rangée (voir ImageEnvoyee).
 *  - Elle est rangée sur le disque de fichiers de l'application
 *    (`FILESYSTEM_DISK`), dans un dossier propre à l'entreprise : rien
 *    d'important ne dépend du disque du serveur.
 */
final class LogoEntreprise
{
    /** Taille maximale du fichier envoyé, en kilo-octets. */
    public const POIDS_MAX_KO = ImageEnvoyee::POIDS_MAX_KO;

    /** Au-delà, l'image est réduite (largeur et hauteur, en pixels). */
    public const LARGEUR_MAX = 1200;

    public const HAUTEUR_MAX = 600;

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
        foreach (ImageEnvoyee::TYPES as $extension => $mime) {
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
        $image = ImageEnvoyee::recreer($fichier, self::LARGEUR_MAX, self::HAUTEUR_MAX, 'logo');

        self::supprimer();
        Storage::disk()->put(self::chemin($image['extension']), $image['contenu']);

        return ['mime' => $image['mime'], 'largeur' => $image['largeur'], 'hauteur' => $image['hauteur'], 'poids' => strlen($image['contenu'])];
    }

    /**
     * @return bool Vrai si un logo a été retiré.
     */
    public static function supprimer(): bool
    {
        $retire = false;
        foreach (array_keys(ImageEnvoyee::TYPES) as $extension) {
            if (Storage::disk()->exists(self::chemin($extension))) {
                Storage::disk()->delete(self::chemin($extension));
                $retire = true;
            }
        }

        return $retire;
    }
}
