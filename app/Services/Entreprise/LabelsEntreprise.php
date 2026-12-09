<?php

namespace App\Services\Entreprise;

use App\Models\Label;
use App\Support\ImageEnvoyee;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Labels de l'entreprise courante et leurs visuels (lot P3a).
 *
 * Les visuels suivent les règles du logo : PNG ou JPEG, 2 Mo au plus, image
 * recréée, rangée dans le dossier de l'entreprise.
 */
final class LabelsEntreprise
{
    /** Au-delà, le visuel est réduit (largeur et hauteur, en pixels). */
    public const TAILLE_MAX = 400;

    /**
     * @return Collection<int, Label> Les labels de l'entreprise, dans l'ordre de création.
     */
    public static function tous(): Collection
    {
        return Label::query()->orderBy('id')->get();
    }

    /**
     * @param Label $label
     * @return array<string, mixed> Le label tel que l'API le rend.
     */
    public static function fiche(Label $label): array
    {
        return [
            'id' => $label->getKey(),
            'nom' => $label->nom,
            'numero' => $label->numero,
            'date_fin' => $label->date_fin?->toDateString(),
            'expire' => $label->expire(),
            'visuel' => $label->visuel !== null,
        ];
    }

    /**
     * Les labels à imprimer : ceux qui ne sont pas expirés.
     *
     * @return list<array{nom: string, numero: string|null, visuel: string|null}> Visuel prêt pour la page (« data:image/png;base64,... »).
     */
    public static function pourDocument(): array
    {
        return self::tous()
            ->reject(fn (Label $label): bool => $label->expire())
            ->map(function (Label $label): array {
                $visuel = self::lireVisuel($label);

                return [
                    'nom' => (string) $label->nom,
                    'numero' => $label->numero,
                    'visuel' => $visuel === null ? null : 'data:' . $visuel['mime'] . ';base64,' . base64_encode($visuel['contenu']),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param Label $label
     * @return array{contenu: string, mime: string}|null
     */
    public static function lireVisuel(Label $label): ?array
    {
        if ($label->visuel === null || ! isset(ImageEnvoyee::TYPES[$label->visuel])) {
            return null;
        }
        $contenu = Storage::disk()->get(self::chemin($label, $label->visuel));

        return is_string($contenu) && $contenu !== '' ? ['contenu' => $contenu, 'mime' => ImageEnvoyee::TYPES[$label->visuel]] : null;
    }

    /**
     * Recrée l'image, la range et retire l'ancien visuel.
     *
     * @param Label $label
     * @param UploadedFile $fichier Fichier déjà contrôlé (type et poids).
     * @return void
     *
     * @throws ValidationException Si le fichier n'est pas une vraie image PNG ou JPEG.
     */
    public static function enregistrerVisuel(Label $label, UploadedFile $fichier): void
    {
        $image = ImageEnvoyee::recreer($fichier, self::TAILLE_MAX, self::TAILLE_MAX, 'visuel');

        self::supprimerVisuel($label);
        Storage::disk()->put(self::chemin($label, $image['extension']), $image['contenu']);
        $label->forceFill(['visuel' => $image['extension']])->save();
    }

    /**
     * @param Label $label
     * @return void
     */
    public static function supprimerVisuel(Label $label): void
    {
        foreach (array_keys(ImageEnvoyee::TYPES) as $extension) {
            Storage::disk()->delete(self::chemin($label, $extension));
        }
        if ($label->visuel !== null) {
            $label->forceFill(['visuel' => null])->save();
        }
    }

    /**
     * @param Label $label
     * @param string $extension png ou jpg.
     * @return string
     */
    private static function chemin(Label $label, string $extension): string
    {
        return 'entreprises/' . $label->tenant_id . '/labels/' . $label->getKey() . '.' . $extension;
    }
}
