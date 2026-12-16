<?php

namespace App\Services\Achats;

use App\Models\CommandeFournisseur;
use App\Models\CommandeFournisseurLigne;
use App\Models\ReceptionCommande;
use App\Models\ReceptionCommandeLigne;
use App\Models\User;
use App\Services\Devis\AutomatisationsDevis;
use App\Services\Stock\GestionStock;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Vie d'une commande fournisseur après le brouillon (tâche 3.10, lot A2,
 * règles du 16 décembre 2026).
 *
 * Passages faits à la main :
 *  - Brouillon → Commandée (`commander`) : au moins une ligne ;
 *  - Commandée → Brouillon (`rouvrir`) : motif, et aucune réception ;
 *  - Brouillon ou Commandée → Annulée (`annuler`) : motif et confirmation.
 *
 * Passages faits tout seuls, par les réceptions :
 *  - Commandée → Reçue en partie → Reçue (`recevoir`) ;
 *  - retour en arrière quand une réception est annulée (`annulerReception`) ;
 *  - Reçue en partie → Reçue quand le reliquat est soldé (`solderReliquat`).
 *
 * Une commande peut être livrée en plusieurs fois. On ne reçoit jamais plus
 * que ce qui est commandé. Chaque ligne reçue dit sa destination : le
 * chantier de la commande, le stock, ou « hors stock ». « Annulée » est
 * définitif ; une commande reçue en partie ne s'annule pas, on solde son
 * reliquat.
 *
 * Lot A4 : une ligne reçue vers le stock crée une entrée de stock, au prix
 * de la commande. Seule une fourniture de la Base, non archivée, entre en
 * stock. Annuler la réception annule l'entrée, sauf si la marchandise est
 * déjà sortie.
 *
 * Chaque action s'écrit au journal, dans la même transaction.
 */
class CycleCommande
{
    /**
     * @param GestionStock $stock
     */
    public function __construct(private readonly GestionStock $stock)
    {
    }

    /**
     * Actions possibles sur une commande, selon son statut, pour que
     * l'interface ne propose que celles-là.
     *
     * @param CommandeFournisseur $commande
     * @return list<string>
     */
    public static function actions(CommandeFournisseur $commande): array
    {
        return match ((string) $commande->statut) {
            'brouillon' => ['commander', 'annuler'],
            'commandee' => ['recevoir', 'rouvrir', 'annuler'],
            'recue_partiellement' => ['recevoir', 'solder_reliquat'],
            default => [],
        };
    }

    /**
     * Brouillon → Commandée. La date de commande se pose toute seule si elle est vide.
     *
     * @param CommandeFournisseur $commande
     * @param User|null $auteur
     * @return CommandeFournisseur
     *
     * @throws ValidationException
     */
    public function commander(CommandeFournisseur $commande, ?User $auteur): CommandeFournisseur
    {
        $this->exiger($commande, ['brouillon'], 'se passe');

        $erreurs = [];
        if (! $commande->lignes()->exists()) {
            $erreurs['lignes'] = 'Ajoutez au moins une ligne avant de passer la commande.';
        }
        $fournisseur = $commande->fournisseur;
        if ($fournisseur === null || $fournisseur->trashed() || ! $fournisseur->actif) {
            $erreurs['fournisseur_id'] = 'Le fournisseur de cette commande est archivé ou inactif : choisissez-en un autre.';
        }
        $jour = $commande->commandee_le?->toDateString() ?? AutomatisationsDevis::aujourdhui()->toDateString();
        if ($commande->livraison_prevue_le !== null && $commande->livraison_prevue_le->toDateString() < $jour) {
            $erreurs['livraison_prevue_le'] = 'La livraison prévue précède la date de commande : corrigez-la avant de passer la commande.';
        }
        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        DB::transaction(function () use ($commande, $jour, $auteur): void {
            $commande->forceFill(['commandee_le' => $jour])->save();
            $this->passer($commande, 'commandee', $auteur);
        });

        return $commande;
    }

    /**
     * Commandée → Brouillon, pour corriger une commande. Motif obligatoire ;
     * refusé dès qu'une réception a existé, même annulée.
     *
     * @param CommandeFournisseur $commande
     * @param string|null $motif
     * @param User|null $auteur
     * @return CommandeFournisseur
     *
     * @throws ValidationException
     */
    public function rouvrir(CommandeFournisseur $commande, ?string $motif, ?User $auteur): CommandeFournisseur
    {
        $this->exiger($commande, ['commandee'], 'se rouvre');
        $motif = $this->motif($motif, 'rouvrir la commande');
        if ($commande->receptions()->exists()) {
            throw ValidationException::withMessages([
                'commande' => 'Cette commande a déjà eu une réception : elle ne revient plus en brouillon.',
            ]);
        }

        DB::transaction(fn () => $this->passer($commande, 'brouillon', $auteur, $motif));

        return $commande;
    }

    /**
     * Brouillon ou Commandée → Annulée. Motif et confirmation ; définitif.
     *
     * @param CommandeFournisseur $commande
     * @param string|null $motif
     * @param bool $confirmation
     * @param User|null $auteur
     * @return CommandeFournisseur
     *
     * @throws ValidationException Si le statut ne le permet pas, ou si le motif manque.
     * @throws HttpResponseException Si la confirmation manque (409).
     */
    public function annuler(CommandeFournisseur $commande, ?string $motif, bool $confirmation, ?User $auteur): CommandeFournisseur
    {
        if ((string) $commande->statut === 'recue_partiellement') {
            throw ValidationException::withMessages([
                'commande' => 'Une commande reçue en partie ne s\'annule pas : soldez son reliquat.',
            ]);
        }
        $this->exiger($commande, ['brouillon', 'commandee'], 's\'annule');
        $motif = $this->motif($motif, 'annuler la commande');

        if (! $confirmation) {
            throw new HttpResponseException(response()->json([
                'message' => sprintf('Confirmez l\'annulation de la commande %s. Elle est définitive.', $commande->numero),
                'motif' => 'confirmation_requise',
            ], 409));
        }

        DB::transaction(function () use ($commande, $motif, $auteur): void {
            $commande->forceFill(['annulee_motif' => $motif])->save();
            $this->passer($commande, 'annulee', $auteur, $motif);
        });

        return $commande;
    }

    /**
     * Enregistre une réception (une livraison).
     *
     * @param CommandeFournisseur $commande
     * @param array{recue_le?: string|null, bon_livraison?: string|null, notes?: string|null, lignes: list<array{ligne_id: int, quantite: float|int|string, destination?: string|null}>} $donnees
     * @param User|null $auteur
     * @return ReceptionCommande
     *
     * @throws ValidationException
     */
    public function recevoir(CommandeFournisseur $commande, array $donnees, ?User $auteur): ReceptionCommande
    {
        $this->exiger($commande, ['commandee', 'recue_partiellement'], 'se reçoit');

        $erreurs = [];
        $aujourdhui = AutomatisationsDevis::aujourdhui()->toDateString();
        $jour = empty($donnees['recue_le']) ? $aujourdhui : Carbon::parse((string) $donnees['recue_le'])->toDateString();
        if ($jour > $aujourdhui) {
            $erreurs['recue_le'] = 'Une réception ne peut pas être datée dans le futur.';
        } elseif ($commande->commandee_le !== null && $jour < $commande->commandee_le->toDateString()) {
            $erreurs['recue_le'] = 'Une réception ne peut pas précéder la date de commande.';
        }

        // Chaque ligne reçue : elle appartient à la commande, sa destination est possible, et le total ne dépasse pas le commandé.
        $lignes = $commande->lignes()->with('fourniture')->get()->keyBy(fn (CommandeFournisseurLigne $l): int => (int) $l->getKey());
        $recu = [];
        $cumul = [];
        foreach (array_values($donnees['lignes']) as $rang => $entree) {
            $ligne = $lignes->get((int) $entree['ligne_id']);
            if ($ligne === null) {
                $erreurs["lignes.{$rang}.ligne_id"] = 'Cette ligne n\'appartient pas à la commande.';

                continue;
            }

            // Lot A4 : seule une fourniture de la Base, non archivée, entre en stock.
            $stockable = $ligne->fourniture_id !== null && $ligne->fourniture !== null && ! $ligne->fourniture->trashed();
            $defaut = match (true) {
                $commande->chantier_id !== null => ReceptionCommandeLigne::CHANTIER,
                $stockable => ReceptionCommandeLigne::STOCK,
                default => ReceptionCommandeLigne::HORS_STOCK,
            };
            $destination = (string) ($entree['destination'] ?? $defaut);
            if ($destination === ReceptionCommandeLigne::CHANTIER && $commande->chantier_id === null) {
                $erreurs["lignes.{$rang}.destination"] = 'Cette commande n\'a pas de chantier : la marchandise va au stock, ou hors stock.';
            } elseif ($destination === ReceptionCommandeLigne::HORS_STOCK && $commande->chantier_id !== null) {
                $erreurs["lignes.{$rang}.destination"] = 'Cette commande a un chantier : la marchandise va au chantier, ou au stock.';
            } elseif ($destination === ReceptionCommandeLigne::STOCK && ! $stockable) {
                $erreurs["lignes.{$rang}.destination"] = $ligne->fourniture_id === null
                    ? 'Seule une fourniture de la Base entre en stock. Cette ligne est libre : créez d\'abord la fourniture dans la Base.'
                    : 'Cette fourniture est archivée : elle ne peut plus entrer en stock.';
            }

            $quantite = round((float) $entree['quantite'], 4);
            $id = (int) $ligne->getKey();
            $cumul[$id] = round(($cumul[$id] ?? 0.0) + $quantite, 4);
            if ($cumul[$id] > $ligne->restant()) {
                $erreurs["lignes.{$rang}.quantite"] = sprintf(
                    'On ne reçoit pas plus que ce qui est commandé : il reste %s %s à recevoir pour « %s ».',
                    rtrim(rtrim(number_format($ligne->restant(), 4, ',', ''), '0'), ','),
                    $ligne->unite,
                    $ligne->designation
                );
            }

            $cle = $id . '|' . $destination;
            if (isset($recu[$cle])) {
                $erreurs["lignes.{$rang}.ligne_id"] = 'Cette ligne est citée deux fois pour la même destination.';
            }
            $recu[$cle] = [$ligne, $quantite, $destination];
        }
        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        return DB::transaction(function () use ($commande, $donnees, $jour, $recu, $auteur): ReceptionCommande {
            $reception = new ReceptionCommande([
                'recue_le' => $jour,
                'bon_livraison' => $donnees['bon_livraison'] ?? null,
                'notes' => $donnees['notes'] ?? null,
            ]);
            $reception->forceFill(['commande_fournisseur_id' => $commande->getKey(), 'cree_par' => $auteur?->getKey()])->save();

            $montant = 0.0;
            $resume = [];
            foreach ($recu as [$ligne, $quantite, $destination]) {
                $part = round($quantite * ((float) $ligne->prix_unitaire_ht), 2);
                $entree = new ReceptionCommandeLigne([
                    'commande_fournisseur_ligne_id' => $ligne->getKey(),
                    'quantite' => $quantite,
                    'destination' => $destination,
                ]);
                $entree->forceFill(['reception_commande_id' => $reception->getKey(), 'montant_ht' => $part])->save();
                if ($destination === ReceptionCommandeLigne::STOCK) {
                    $this->stock->entrerParReception($entree, $ligne, $jour, $auteur);
                }
                $montant += $part;
                $resume[] = ['ligne_id' => $ligne->getKey(), 'designation' => $ligne->designation, 'quantite' => $quantite, 'destination' => $destination];
            }

            $this->recalculer($commande, $auteur);

            activity()
                ->performedOn($commande)
                ->causedBy($auteur)
                ->event('reception')
                ->withProperties([
                    'reception_id' => $reception->getKey(),
                    'recue_le' => $jour,
                    'bon_livraison' => $reception->bon_livraison,
                    'montant_ht' => round($montant, 2),
                    'lignes' => $resume,
                ])
                ->log(sprintf('Commande %s : réception du %s.', $commande->numero, Carbon::parse($jour)->format('d/m/Y')));

            return $reception;
        });
    }

    /**
     * Annule une réception, pour corriger une erreur de pointage. Elle reste
     * visible, marquée annulée ; le statut de la commande est recalculé.
     *
     * @param CommandeFournisseur $commande
     * @param ReceptionCommande $reception Une réception de cette commande.
     * @param string|null $motif
     * @param User|null $auteur
     * @return CommandeFournisseur
     *
     * @throws ValidationException
     */
    public function annulerReception(CommandeFournisseur $commande, ReceptionCommande $reception, ?string $motif, ?User $auteur): CommandeFournisseur
    {
        if ($reception->estAnnulee()) {
            throw ValidationException::withMessages(['reception' => 'Cette réception est déjà annulée.']);
        }
        if ($commande->reliquat_solde_le !== null) {
            throw ValidationException::withMessages([
                'reception' => 'Le reliquat de cette commande est soldé : ses réceptions ne s\'annulent plus.',
            ]);
        }
        $this->exiger($commande, ['recue_partiellement', 'recue'], 'a une réception à annuler');
        $motif = $this->motif($motif, 'annuler une réception');

        DB::transaction(function () use ($commande, $reception, $motif, $auteur): void {
            $reception->forceFill(['annulee_le' => now(), 'annulee_par' => $auteur?->getKey(), 'annulee_motif' => $motif])->save();
            // Lot A4 : ce qui était entré en stock en ressort ; refusé si la marchandise est déjà sortie.
            foreach ($reception->lignes()->where('destination', ReceptionCommandeLigne::STOCK)->get() as $recue) {
                $this->stock->annulerEntreeDeReception($recue, $motif, $auteur);
            }
            $this->recalculer($commande, $auteur);

            activity()
                ->performedOn($commande)
                ->causedBy($auteur)
                ->event('reception_annulee')
                ->withProperties(['reception_id' => $reception->getKey(), 'recue_le' => $reception->recue_le?->toDateString(), 'motif' => $motif])
                ->log(sprintf('Commande %s : réception du %s annulée.', $commande->numero, $reception->recue_le?->format('d/m/Y')));
        });

        return $commande;
    }

    /**
     * Solde le reliquat : ce qui reste à recevoir ne sera pas livré. La
     * commande passe à « Reçue » ; chaque ligne garde la quantité abandonnée.
     *
     * @param CommandeFournisseur $commande
     * @param string|null $motif
     * @param User|null $auteur
     * @return CommandeFournisseur
     *
     * @throws ValidationException
     */
    public function solderReliquat(CommandeFournisseur $commande, ?string $motif, ?User $auteur): CommandeFournisseur
    {
        if ((string) $commande->statut === 'commandee') {
            throw ValidationException::withMessages([
                'commande' => 'Rien n\'a été reçu : il n\'y a pas de reliquat à solder. Annulez la commande.',
            ]);
        }
        $this->exiger($commande, ['recue_partiellement'], 'a un reliquat à solder');
        $motif = $this->motif($motif, 'solder le reliquat');

        DB::transaction(function () use ($commande, $motif, $auteur): void {
            $abandons = [];
            foreach ($commande->lignes()->get() as $ligne) {
                $reste = $ligne->restant();
                if ($reste > 0) {
                    $ligne->forceFill(['quantite_abandonnee' => round(((float) $ligne->quantite_abandonnee) + $reste, 4)])->save();
                    $abandons[] = ['ligne_id' => $ligne->getKey(), 'designation' => $ligne->designation, 'quantite' => $reste];
                }
            }
            $commande->forceFill(['reliquat_solde_le' => now(), 'reliquat_motif' => $motif])->save();

            activity()
                ->performedOn($commande)
                ->causedBy($auteur)
                ->event('reliquat_solde')
                ->withProperties(['motif' => $motif, 'lignes' => $abandons])
                ->log(sprintf('Commande %s : reliquat soldé.', $commande->numero));

            $this->recalculer($commande, $auteur);
        });

        return $commande;
    }

    /**
     * Recompte ce qui est reçu sur chaque ligne (réceptions non annulées),
     * puis pose le statut qui en découle.
     *
     * @param CommandeFournisseur $commande
     * @param User|null $auteur
     * @return void
     */
    private function recalculer(CommandeFournisseur $commande, ?User $auteur): void
    {
        $recus = ReceptionCommandeLigne::query()
            ->whereIn('reception_commande_id', ReceptionCommande::query()
                ->where('commande_fournisseur_id', $commande->getKey())
                ->whereNull('annulee_le')
                ->select('id'))
            ->selectRaw('commande_fournisseur_ligne_id, SUM(quantite) AS total')
            ->groupBy('commande_fournisseur_ligne_id')
            ->pluck('total', 'commande_fournisseur_ligne_id');

        $recu = 0.0;
        $reste = 0.0;
        foreach ($commande->lignes()->get() as $ligne) {
            $quantite = round((float) ($recus[$ligne->getKey()] ?? 0), 4);
            if ($quantite !== round((float) $ligne->quantite_recue, 4)) {
                $ligne->forceFill(['quantite_recue' => $quantite])->save();
            }
            $recu += $quantite;
            $reste += max($ligne->restant(), 0.0);
        }

        $statut = match (true) {
            $recu <= 0 && $commande->reliquat_solde_le === null => 'commandee',
            round($reste, 4) > 0 => 'recue_partiellement',
            default => 'recue',
        };

        $commande->forceFill(['recue_le' => $statut === 'recue' ? ($commande->recue_le ?? now()) : null])->save();
        if ($statut !== (string) $commande->statut) {
            $this->passer($commande, $statut, $auteur);
        }
    }

    /**
     * Pose le statut et l'écrit au journal.
     *
     * @param CommandeFournisseur $commande
     * @param string $vers
     * @param User|null $auteur
     * @param string|null $motif
     * @return void
     */
    private function passer(CommandeFournisseur $commande, string $vers, ?User $auteur, ?string $motif = null): void
    {
        $depuis = (string) $commande->statut;
        $commande->forceFill(['statut' => $vers, 'statut_change_le' => now()])->save();

        activity()
            ->performedOn($commande)
            ->causedBy($auteur)
            ->event('statut')
            ->withProperties(['de' => $depuis, 'vers' => $vers, 'motif' => $motif])
            ->log(sprintf(
                'Commande %s : %s → %s.',
                $commande->numero,
                StatutsCommande::libelle($depuis),
                StatutsCommande::libelle($vers)
            ));
    }

    /**
     * Refuse (422) l'action si la commande n'est pas dans un des statuts attendus.
     *
     * @param CommandeFournisseur $commande
     * @param list<string> $statuts
     * @param string $verbe Pour le message : « se passe », « se reçoit »...
     * @return void
     *
     * @throws ValidationException
     */
    private function exiger(CommandeFournisseur $commande, array $statuts, string $verbe): void
    {
        if (! in_array((string) $commande->statut, $statuts, true)) {
            throw ValidationException::withMessages([
                'commande' => sprintf(
                    'Seule une commande « %s » %s. Cette commande est « %s ».',
                    implode(' » ou « ', array_map(StatutsCommande::libelle(...), $statuts)),
                    $verbe,
                    StatutsCommande::libelle((string) $commande->statut)
                ),
            ]);
        }
    }

    /**
     * @param string|null $motif
     * @param string $pour
     * @return string Le motif, sans espaces autour.
     *
     * @throws ValidationException Si le motif est vide.
     */
    private function motif(?string $motif, string $pour): string
    {
        $motif = trim((string) $motif);
        if ($motif === '') {
            throw ValidationException::withMessages(['motif' => sprintf('Un motif est obligatoire pour %s.', $pour)]);
        }

        return $motif;
    }
}
