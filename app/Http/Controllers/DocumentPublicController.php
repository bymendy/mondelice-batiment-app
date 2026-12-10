<?php

namespace App\Http\Controllers;

use App\Models\Devis;
use App\Models\EnvoiDocument;
use App\Models\Tenant;
use App\Services\Devis\EnvoiSuivi;
use App\Services\Entreprise\LogoEntreprise;
use App\Services\Pdf\ArchiveDevis;
use App\Support\VisiteurPublic;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * Page du client : son devis, sans compte ni mot de passe (lot 3.7-B1,
 * règles du 10 décembre 2026).
 *
 *  - L'accès se fait par un lien personnel. Le jeton désigne un seul envoi,
 *    donc une seule entreprise : la page ne montre rien d'autre.
 *  - Ouvrir la page est noté, mais ne compte pas comme une consultation.
 *  - Le bouton « Télécharger » sert le PDF figé à l'envoi, après contrôle de
 *    son empreinte : c'est la consultation.
 *  - Lien inconnu : erreur 404. Lien annulé, dépassé, ou devis qui n'est
 *    plus disponible : erreur 410, avec un message clair.
 *  - La page n'est pas indexée, n'est pas gardée en cache, et ne transmet pas
 *    son adresse aux autres sites.
 */
class DocumentPublicController extends Controller
{
    private const EN_TETES = [
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
        'Cache-Control' => 'private, no-store',
    ];

    /**
     * GET /documents/{jeton}
     *
     * @param Request $request
     * @param string $jeton
     * @return Response
     */
    public function show(Request $request, string $jeton): Response
    {
        [$envoi, $devis, $etat] = $this->charger($jeton);
        if ($etat !== 'valide') {
            return $this->indisponible($etat);
        }

        EnvoiSuivi::noter($envoi, 'page_ouverte', $request, VisiteurPublic::robot($request));

        return response()
            ->view('public.document', array_merge(EnvoiSuivi::presentation($devis), [
                'logo' => LogoEntreprise::pourDocument(),
                'action' => route('document.public.telecharger', ['jeton' => $jeton]),
            ]))
            ->withHeaders(self::EN_TETES);
    }

    /**
     * POST /documents/{jeton}/telecharger
     *
     * @param Request $request
     * @param string $jeton
     * @return Response
     */
    public function telecharger(Request $request, string $jeton): Response
    {
        [$envoi, $devis, $etat] = $this->charger($jeton);
        if ($etat !== 'valide') {
            return $this->indisponible($etat);
        }

        $contenu = ArchiveDevis::lire($envoi);
        if ($contenu === null) {
            report(new RuntimeException(sprintf('Document figé illisible ou modifié : envoi %d, devis %d.', $envoi->getKey(), $devis->getKey())));

            return $this->indisponible('illisible');
        }

        app(EnvoiSuivi::class)->consultation($envoi, $devis, $request);

        return response($contenu, 200, array_merge(self::EN_TETES, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $envoi->nom_fichier . '"',
            'X-Document-Empreinte' => $envoi->empreinte,
        ]));
    }

    /**
     * Retrouve l'envoi, puis se place dans son entreprise.
     *
     * @param string $jeton
     * @return array{0: EnvoiDocument|null, 1: Devis|null, 2: string} L'envoi, le devis, et l'état du lien (valide, inconnu, annule, expire, indisponible).
     */
    private function charger(string $jeton): array
    {
        $envoi = EnvoiSuivi::trouver($jeton);
        $entreprise = $envoi === null ? null : Tenant::query()->find($envoi->tenant_id);
        if ($envoi === null || $entreprise === null) {
            return [null, null, 'inconnu'];
        }

        tenancy()->initialize($entreprise);
        $devis = Devis::query()->find($envoi->devis_id);

        return [$envoi, $devis, EnvoiSuivi::etat($envoi, $devis)];
    }

    /**
     * @param string $etat inconnu, annule, expire, indisponible ou illisible.
     * @return Response
     */
    private function indisponible(string $etat): Response
    {
        $code = match ($etat) {
            'inconnu' => 404,
            'illisible' => 500,
            default => 410,
        };

        // Sans entreprise identifiée (lien inconnu), la page ne nomme personne.
        $entreprise = tenant() === null ? null : trim((string) \App\Services\Entreprise\ProfilEntreprise::entreprise()->raison_sociale);

        return response()
            ->view('public.indisponible', [
                't' => (array) trans('envoi.indisponible', [], 'fr'),
                'etat' => $etat,
                'entreprise' => $entreprise === '' ? null : $entreprise,
            ], $code)
            ->withHeaders(self::EN_TETES);
    }
}
