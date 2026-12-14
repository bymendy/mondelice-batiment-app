<?php

namespace App\Services\Chantiers;

use App\Models\Chantier;
use App\Models\ChantierStatut;
use App\Models\Devis;
use App\Models\User;
use App\Notifications\DevisAccepteChantier;
use App\Services\Entreprise\ProfilEntreprise;
use App\Support\OrigineAction;
use Throwable;

/**
 * Tâche 3.9 : devis accepté → chantier (règles validées le 11 décembre 2026).
 *
 * À l'acceptation d'un devis d'origine, l'application crée son chantier dans
 * la même transaction : un devis accepté n'existe jamais sans chantier. Le
 * chantier naît « À planifier » et reprend le client, l'adresse, l'affaire
 * et le titre du devis. Un avenant accepté ne crée rien : il appartient au
 * chantier de son devis.
 *
 * S'il existe un seul chantier sans devis, non annulé, sur la même affaire
 * et pour le même client (travaux commencés avant la signature), le devis
 * s'y rattache au lieu d'en créer un second.
 *
 * L'écriture est faite au nom du système (règle `devis_accepte`). Une entrée
 * « système » n'a pas d'auteur humain au journal : la personne qui a accepté
 * le devis est notée dans l'entrée (`declenche_par`) et sur le chantier
 * (`cree_par`). Aucun droit sur les chantiers
 * ne lui est demandé : c'est l'application qui crée.
 *
 * L'acompte n'est pas facturé ici (tâche 3.14) : la Direction et
 * l'Administratif sont prévenus qu'un acompte est à émettre. Le dossier de
 * documents viendra avec la tâche 3.16.
 */
class ChantierDepuisDevis
{
    public const REGLE = 'devis_accepte';

    public const CREE = 'cree';

    public const RATTACHE = 'rattache';

    public const EXISTANT = 'existant';

    /**
     * Dernier résultat, pour la réponse de l'API et les notifications.
     *
     * @var array{devis_id: int, chantier_id: int, origine: string}|null
     */
    private static ?array $dernier = null;

    /**
     * Crée, ou rattache, le chantier d'un devis qui vient d'être accepté. À
     * appeler dans la transaction de l'acceptation.
     *
     * @param Devis $devis Devis qui passe à « Accepté ».
     * @param User|null $auteur Personne qui a enregistré l'acceptation.
     * @return Chantier|null Le chantier, ou null pour un avenant.
     */
    public function pour(Devis $devis, ?User $auteur): ?Chantier
    {
        self::$dernier = null;
        if ($devis->devis_parent_id !== null) {
            return null;
        }

        [$chantier, $origine] = OrigineAction::systeme(self::REGLE, function () use ($devis, $auteur): array {
            $existant = Chantier::query()->where('devis_id', $devis->getKey())->first();
            if ($existant !== null) {
                return [$existant, self::EXISTANT];
            }

            $candidat = $this->chantierSansDevis($devis);

            return $candidat !== null
                ? [$this->rattacher($candidat, $devis, $auteur), self::RATTACHE]
                : [$this->creer($devis, $auteur), self::CREE];
        });

        self::$dernier = ['devis_id' => (int) $devis->getKey(), 'chantier_id' => (int) $chantier->getKey(), 'origine' => $origine];

        return $chantier;
    }

    /**
     * Prévient les personnes concernées, après la transaction. Un envoi en
     * échec ne bloque rien. La personne qui a accepté le devis n'est pas
     * prévenue : elle voit le chantier dans la réponse.
     *
     *  - chantier créé : ceux qui peuvent modifier les chantiers (Direction,
     *    Conducteur de travaux) apprennent qu'un chantier est à planifier ;
     *  - acompte prévu : la Direction et l'Administratif apprennent qu'un
     *    acompte est à émettre.
     *
     * @param Devis $devis
     * @param User|null $auteur
     * @return void
     */
    public function prevenir(Devis $devis, ?User $auteur): void
    {
        $resultat = self::$dernier;
        if ($resultat === null || $resultat['devis_id'] !== (int) $devis->getKey() || $resultat['origine'] === self::EXISTANT) {
            return;
        }

        try {
            $chantier = Chantier::query()->find($resultat['chantier_id']);
            if ($chantier === null) {
                return;
            }

            $taux = (float) ($devis->acompte_pct ?? ProfilEntreprise::conditions()->acompte_pct ?? 0);
            $montant = round(((float) $devis->total_ttc) * $taux / 100, 2);
            $collegues = User::query()->where('tenant_id', $devis->tenant_id)->get()
                ->reject(fn (User $u): bool => $auteur !== null && (int) $u->getKey() === (int) $auteur->getKey());

            foreach ($collegues as $destinataire) {
                if ($resultat['origine'] === self::CREE && $destinataire->can('chantiers.modifier')) {
                    $this->envoyer($destinataire, new DevisAccepteChantier($chantier, $devis, DevisAccepteChantier::CHANTIER_A_PLANIFIER));
                }
                if ($taux > 0 && $montant > 0 && $destinataire->hasAnyRole(['Direction', 'Administratif'])) {
                    $this->envoyer($destinataire, new DevisAccepteChantier($chantier, $devis, DevisAccepteChantier::ACOMPTE_A_EMETTRE, [
                        'acompte_pct' => $taux,
                        'acompte_ttc' => $montant,
                    ]));
                }
            }
        } catch (Throwable $erreur) {
            report($erreur);
        }
    }

    /**
     * Le chantier d'un devis, pour la réponse de l'API : celui du devis, ou
     * celui du devis d'origine pour un avenant. `origine` dit ce que
     * l'acceptation vient de faire (`cree`, `rattache`), ou null.
     *
     * @param Devis $devis
     * @param User|null $utilisateur
     * @return array<string, mixed>|null Null sans chantier, ou sans le droit de voir les chantiers.
     */
    public static function resume(Devis $devis, ?User $utilisateur): ?array
    {
        $resultat = self::$dernier;
        $recent = $resultat !== null && $resultat['devis_id'] === (int) $devis->getKey();
        if ($recent) {
            self::$dernier = null;
        }
        if ($utilisateur === null || ! $utilisateur->can('chantiers.voir')) {
            return null;
        }

        $chantier = Chantier::query()->where('devis_id', $devis->devis_parent_id ?? $devis->getKey())->first();
        if ($chantier === null) {
            return null;
        }

        return [
            'id' => $chantier->getKey(),
            'numero' => $chantier->numero,
            'titre' => $chantier->titre,
            'statut' => (string) $chantier->statut,
            'statut_libelle' => StatutsChantier::libelle((string) $chantier->statut),
            'origine' => $recent && $resultat['chantier_id'] === (int) $chantier->getKey() && $resultat['origine'] !== self::EXISTANT
                ? $resultat['origine']
                : null,
        ];
    }

    /**
     * Le seul chantier sans devis, non annulé, de la même affaire et du même
     * client. Null s'il n'y en a pas, ou s'il y en a plusieurs.
     *
     * @param Devis $devis
     * @return Chantier|null
     */
    private function chantierSansDevis(Devis $devis): ?Chantier
    {
        if ($devis->opportunite_id === null) {
            return null;
        }

        $candidats = Chantier::query()
            ->where('opportunite_id', $devis->opportunite_id)
            ->where('client_id', $devis->client_id)
            ->whereNull('devis_id')
            ->where('statut', '!=', 'annule')
            ->orderBy('id')
            ->limit(2)
            ->get();

        return $candidats->count() === 1 ? $candidats->first() : null;
    }

    /**
     * @param Chantier $chantier
     * @param Devis $devis
     * @param User|null $auteur
     * @return Chantier
     */
    private function rattacher(Chantier $chantier, Devis $devis, ?User $auteur): Chantier
    {
        $chantier->forceFill(['devis_id' => $devis->getKey()])->save();

        activity()
            ->performedOn($chantier)
            ->causedBy($auteur)
            ->event('devis_rattache')
            // Une entrée « système » n'a pas d'auteur humain : la personne qui a accepté est notée ici.
            ->withProperties(['devis_id' => $devis->getKey(), 'devis_numero' => $devis->numero, 'declenche_par' => $auteur?->getKey()])
            ->log(sprintf('Chantier %s : rattaché au devis %s, accepté.', $chantier->numero, $devis->numero));

        return $chantier;
    }

    /**
     * @param Devis $devis
     * @param User|null $auteur
     * @return Chantier
     */
    private function creer(Devis $devis, ?User $auteur): Chantier
    {
        $chantier = new Chantier();
        $chantier->forceFill([
            'titre' => trim((string) $devis->titre) !== '' ? mb_substr((string) $devis->titre, 0, 200) : 'Chantier du devis ' . $devis->numero,
            'client_id' => $devis->client_id,
            'adresse_chantier_id' => $devis->adresse_chantier_id,
            'opportunite_id' => $devis->opportunite_id,
            'devis_id' => $devis->getKey(),
            'statut' => 'a_planifier',
            'statut_change_le' => now(),
            'cree_par' => $auteur?->getKey(),
        ])->save();
        app(NumerotationChantiers::class)->attribuer($chantier);

        // Le client a signé : le chantier est retenu, il attend ses dates.
        $ligne = new ChantierStatut();
        $ligne->forceFill([
            'chantier_id' => $chantier->getKey(),
            'statut_depuis' => StatutsChantier::INITIAL,
            'statut_vers' => 'a_planifier',
            'motif' => sprintf('Devis %s accepté.', $devis->numero),
            'auteur_id' => $auteur?->getKey(),
            'change_le' => now(),
        ])->save();

        activity()
            ->performedOn($chantier)
            ->causedBy($auteur)
            ->event('created')
            // Une entrée « système » n'a pas d'auteur humain : la personne qui a accepté est notée ici.
            ->withProperties(['devis_id' => $devis->getKey(), 'devis_numero' => $devis->numero, 'client_id' => $chantier->client_id, 'statut' => 'a_planifier', 'declenche_par' => $auteur?->getKey()])
            ->log(sprintf('Chantier %s créé à l\'acceptation du devis %s.', $chantier->numero, $devis->numero));

        return $chantier;
    }

    /**
     * @param User $destinataire
     * @param DevisAccepteChantier $alerte
     * @return void
     */
    private function envoyer(User $destinataire, DevisAccepteChantier $alerte): void
    {
        try {
            $destinataire->notify($alerte);
        } catch (Throwable $erreur) {
            report($erreur);
        }
    }
}
