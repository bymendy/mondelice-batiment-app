<?php

namespace App\Services\Devis;

use App\Models\Devis;
use App\Models\EtapePipeline;
use App\Models\Motif;
use App\Models\Opportunite;
use App\Models\User;
use App\Notifications\AutomatisationDevis;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Propositions de l'application autour d'un devis et de son affaire
 * (tâche 3.7, lot A, décisions du 2 décembre 2026).
 *
 * L'application propose, un humain décide :
 *  - affaire gagnée : annuler (ou supprimer, pour un brouillon) les autres
 *    devis encore ouverts de la même affaire ;
 *  - affaire ouverte dont plus aucun devis n'est ouvert ni accepté : la
 *    classer « Perdu » ou « Sans suite ».
 *
 * Rien n'est enregistré : les propositions sont calculées à la lecture, à
 * partir de l'état réel. Une proposition disparaît donc d'elle-même dès que
 * la situation change. Seules les propositions que l'utilisateur a le droit
 * d'appliquer lui sont montrées. Les avenants ne comptent pas (ils vivent
 * sur une affaire déjà gagnée).
 */
final class PropositionsDevis
{
    /**
     * Statuts « encore ouverts » : brouillon ou envoyé.
     *
     * @return list<string>
     */
    public static function statutsOuverts(): array
    {
        return array_merge(StatutsDevis::BROUILLON, StatutsDevis::ENVOYE);
    }

    /**
     * Propositions pour une affaire.
     *
     * @param Opportunite $affaire
     * @param User $utilisateur
     * @param bool $voitAffaire L'utilisateur a-t-il accès à l'affaire elle-même ?
     * @return list<array<string, mixed>>
     */
    public static function pourAffaire(Opportunite $affaire, User $utilisateur, bool $voitAffaire = true): array
    {
        $affaire->loadMissing('etape');
        $etape = $affaire->etape;
        if ($etape === null) {
            return [];
        }

        $devis = Devis::query()
            ->where('opportunite_id', $affaire->getKey())
            ->whereNull('devis_parent_id')
            ->orderBy('id')
            ->get();
        $ouverts = $devis->filter(fn (Devis $d): bool => in_array((string) $d->statut, self::statutsOuverts(), true));

        if ($etape->type === EtapePipeline::TYPE_GAGNEE) {
            return self::autresDevisOuverts($devis, $ouverts, $utilisateur);
        }

        $accepte = $devis->contains(fn (Devis $d): bool => (string) $d->statut === 'accepte');
        if ($etape->type !== EtapePipeline::TYPE_OUVERTE || $devis->isEmpty() || $ouverts->isNotEmpty() || $accepte
            || ! $voitAffaire || ! $utilisateur->can('opportunites.modifier')) {
            return [];
        }

        return self::cloture($affaire, $devis);
    }

    /**
     * Propositions à montrer sur la fiche d'un devis : celles de son affaire.
     *
     * @param Devis $devis
     * @param User|null $utilisateur
     * @return array{propositions: list<array<string, mixed>>}
     */
    public static function pour(Devis $devis, ?User $utilisateur): array
    {
        if ($utilisateur === null || $devis->opportunite_id === null || $devis->devis_parent_id !== null) {
            return ['propositions' => []];
        }

        $affaire = Opportunite::query()->with('etape')->find($devis->opportunite_id);
        if ($affaire === null) {
            return ['propositions' => []];
        }

        return ['propositions' => self::pourAffaire($affaire, $utilisateur, self::voitAffaire($affaire, $utilisateur))];
    }

    /**
     * Même règle que la liste des affaires : la sienne, ou toutes pour la Direction.
     *
     * @param Opportunite $affaire
     * @param User $utilisateur
     * @return bool
     */
    public static function voitAffaire(Opportunite $affaire, User $utilisateur): bool
    {
        return $utilisateur->can('opportunites.voir')
            && ($utilisateur->can('opportunites.voir_toutes')
                || (int) $affaire->commercial_id === (int) $utilisateur->getKey());
    }

    /**
     * À l'acceptation d'un devis : prévient les auteurs des autres devis
     * encore ouverts de la même affaire (sauf la personne qui vient d'agir,
     * qui voit la proposition à l'écran). Chacun ne reçoit que la liste de
     * ses propres devis : rien n'est révélé d'un devis privé.
     *
     * @param Devis $accepte
     * @param User|null $auteur Personne qui a enregistré l'acceptation.
     * @return void
     */
    public static function signalerAutresOuverts(Devis $accepte, ?User $auteur): void
    {
        if ($accepte->opportunite_id === null || $accepte->devis_parent_id !== null) {
            return;
        }

        $racine = (int) ($accepte->version_origine_id ?? $accepte->getKey());
        $autres = Devis::query()
            ->where('opportunite_id', $accepte->opportunite_id)
            ->whereNull('devis_parent_id')
            ->whereKeyNot($accepte->getKey())
            ->whereIn('statut', self::statutsOuverts())
            ->whereNotNull('auteur_id')
            ->orderBy('id')
            ->get()
            ->filter(fn (Devis $d): bool => (int) ($d->version_origine_id ?? $d->getKey()) !== $racine);

        foreach ($autres->groupBy('auteur_id') as $auteurId => $siens) {
            if ($auteur !== null && (int) $auteurId === (int) $auteur->getKey()) {
                continue;
            }

            $destinataire = User::query()->where('tenant_id', $accepte->tenant_id)->find($auteurId);
            if ($destinataire === null) {
                continue;
            }

            try {
                $destinataire->notify(new AutomatisationDevis($siens->first(), AutomatisationDevis::AUTRES_DEVIS_OUVERTS, [
                    'devis' => $siens->pluck('numero')->filter()->values()->all(),
                    'devis_ids' => $siens->map(fn (Devis $d): int => (int) $d->getKey())->values()->all(),
                ]));
            } catch (Throwable $erreur) {
                report($erreur);
            }
        }
    }

    /**
     * Affaire gagnée : une proposition par autre devis encore ouvert, que
     * l'utilisateur voit et peut fermer.
     *
     * @param Collection<int, Devis> $devis
     * @param Collection<int, Devis> $ouverts
     * @param User $utilisateur
     * @return list<array<string, mixed>>
     */
    private static function autresDevisOuverts(Collection $devis, Collection $ouverts, User $utilisateur): array
    {
        $racines = $devis
            ->filter(fn (Devis $d): bool => (string) $d->statut === 'accepte')
            ->map(fn (Devis $d): int => (int) ($d->version_origine_id ?? $d->getKey()))
            ->all();
        $propositions = [];

        foreach ($ouverts as $element) {
            if (in_array((int) ($element->version_origine_id ?? $element->getKey()), $racines, true)
                || ! AccesDevis::peutVoir($utilisateur, $element)) {
                continue;
            }

            $brouillon = in_array((string) $element->statut, StatutsDevis::BROUILLON, true);
            $autorise = $brouillon
                ? $utilisateur->can('devis.supprimer_brouillon')
                    && ((int) $element->auteur_id === (int) $utilisateur->getKey() || $utilisateur->can('devis.supprimer_brouillon_autres'))
                : $utilisateur->can('devis.changer_statut_manuel');
            if (! $autorise) {
                continue;
            }

            $propositions[] = [
                'type' => $brouillon ? 'supprimer_brouillon' : 'annuler_devis',
                'libelle' => $brouillon
                    ? sprintf('Supprimer le brouillon %s : un autre devis de l\'affaire est accepté.', $element->numero)
                    : sprintf('Annuler le devis %s : un autre devis de l\'affaire est accepté.', $element->numero),
                'devis_id' => $element->getKey(),
                'devis_numero' => $element->numero,
                'devis_titre' => $element->titre,
                'statut' => (string) $element->statut,
                'statut_libelle' => StatutsDevis::libelle((string) $element->statut),
                'action' => $brouillon
                    ? ['methode' => 'DELETE', 'url' => '/api/devis/' . $element->getKey(), 'corps' => null]
                    : ['methode' => 'POST', 'url' => '/api/devis/' . $element->getKey() . '/statut', 'corps' => ['statut' => 'annule']],
            ];
        }

        return $propositions;
    }

    /**
     * Affaire ouverte sans devis ouvert ni accepté : proposer de la classer.
     * « Perdu » vient en premier si le client a refusé un devis.
     *
     * @param Opportunite $affaire
     * @param Collection<int, Devis> $devis
     * @return list<array<string, mixed>>
     */
    private static function cloture(Opportunite $affaire, Collection $devis): array
    {
        $refuse = $devis->contains(fn (Devis $d): bool => (string) $d->statut === 'refuse');
        $raison = $refuse
            ? 'Le client a refusé le devis et aucun autre devis n\'est en cours.'
            : 'Plus aucun devis n\'est en cours sur cette affaire.';
        $codes = $refuse ? ['perdu', 'sans_suite'] : ['sans_suite', 'perdu'];
        $etapes = EtapePipeline::query()->whereIn('code', $codes)->get()->keyBy('code');
        $propositions = [];

        foreach ($codes as $code) {
            $etape = $etapes->get($code);
            if ($etape === null) {
                continue;
            }

            $propositions[] = [
                'type' => $code === 'perdu' ? 'classer_perdu' : 'classer_sans_suite',
                'libelle' => sprintf('Classer l\'affaire « %s ». %s', $etape->nom, $raison),
                'opportunite_id' => $affaire->getKey(),
                'etape_id' => $etape->getKey(),
                'motif_requis' => $code === 'perdu' ? Motif::TYPE_PERTE : Motif::TYPE_ECART_DEMANDE,
                'action' => [
                    'methode' => 'POST',
                    'url' => '/api/opportunites/' . $affaire->getKey() . '/etape',
                    'corps' => ['etape_id' => $etape->getKey(), 'motif_perte_id' => null],
                ],
            ];
        }

        return $propositions;
    }
}
