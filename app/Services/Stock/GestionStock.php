<?php

namespace App\Services\Stock;

use App\Models\Chantier;
use App\Models\CommandeFournisseurLigne;
use App\Models\Fourniture;
use App\Models\MouvementStock;
use App\Models\ReceptionCommandeLigne;
use App\Models\Stock;
use App\Models\User;
use App\Services\Devis\AutomatisationsDevis;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Le stock des fournitures (tâche 3.10, lot A4, règles du 16 décembre 2026).
 *
 *  - Seules les fournitures de la Base entrent en stock. Un seul lieu de stock.
 *  - Quatre mouvements : entrée (par une réception, ou à la main), sortie
 *    vers un chantier, retour d'un chantier, correction d'inventaire.
 *  - Le stock ne passe jamais sous zéro.
 *  - Coût moyen pondéré : recalculé à chaque entrée,
 *    (valeur avant + montant entré) ÷ (quantité avant + quantité entrée).
 *    Une sortie, un retour et une correction se font au coût moyen du moment
 *    et ne le changent pas.
 *  - Un mouvement ne se modifie pas et ne s'efface pas.
 *
 * Chaque mouvement met à jour l'état du stock et s'écrit au journal, dans la
 * même transaction. La ligne de stock est verrouillée pendant l'écriture :
 * deux mouvements simultanés ne se marchent pas dessus.
 */
class GestionStock
{
    /**
     * Entrée saisie à la main (stock de départ, achat hors commande).
     *
     * @param Fourniture $fourniture
     * @param float $quantite
     * @param float $coutUnitaire Prix d'achat unitaire HT.
     * @param string|null $date Aujourd'hui par défaut.
     * @param string|null $motif Note libre.
     * @param User|null $auteur
     * @return MouvementStock
     *
     * @throws ValidationException
     */
    public function entrer(Fourniture $fourniture, float $quantite, float $coutUnitaire, ?string $date, ?string $motif, ?User $auteur): MouvementStock
    {
        $this->exigerNonArchivee($fourniture);

        return $this->ecrire($fourniture, MouvementStock::ENTREE, 'manuelle', $quantite, $coutUnitaire, $this->jour($date), $auteur, ['motif' => $this->note($motif)]);
    }

    /**
     * Entrée née d'une réception : une ligne de commande reçue « vers le
     * stock », au prix de la commande. À appeler dans la transaction de la réception.
     *
     * @param ReceptionCommandeLigne $recue
     * @param CommandeFournisseurLigne $ligne Sa ligne de commande, qui vient de la Base.
     * @param string $jour Date de la réception.
     * @param User|null $auteur
     * @return MouvementStock
     *
     * @throws ValidationException
     */
    public function entrerParReception(ReceptionCommandeLigne $recue, CommandeFournisseurLigne $ligne, string $jour, ?User $auteur): MouvementStock
    {
        $fourniture = Fourniture::withTrashed()->findOrFail($ligne->fourniture_id);

        return $this->ecrire($fourniture, MouvementStock::ENTREE, 'reception', (float) $recue->quantite, (float) $ligne->prix_unitaire_ht, $jour, $auteur, [
            'reception_commande_ligne_id' => $recue->getKey(),
        ]);
    }

    /**
     * Annule l'entrée née d'une ligne reçue, par le mouvement inverse : même
     * quantité, même prix. Refusé si la marchandise est déjà sortie. À
     * appeler dans la transaction de l'annulation de la réception.
     *
     * @param ReceptionCommandeLigne $recue
     * @param string $motif
     * @param User|null $auteur
     * @return MouvementStock|null Rien si la ligne n'avait pas créé d'entrée.
     *
     * @throws ValidationException
     */
    public function annulerEntreeDeReception(ReceptionCommandeLigne $recue, string $motif, ?User $auteur): ?MouvementStock
    {
        $entree = MouvementStock::query()
            ->where('reception_commande_ligne_id', $recue->getKey())
            ->where('origine', 'reception')
            ->first();
        if ($entree === null) {
            return null;
        }
        $fourniture = Fourniture::withTrashed()->findOrFail($entree->fourniture_id);

        try {
            return $this->ecrire($fourniture, MouvementStock::ENTREE, 'annulation_reception', -((float) $entree->quantite), (float) $entree->cout_unitaire_ht,
                AutomatisationsDevis::aujourdhui()->toDateString(), $auteur, ['reception_commande_ligne_id' => $recue->getKey(), 'motif' => $motif]);
        } catch (ValidationException) {
            throw ValidationException::withMessages([
                'reception' => sprintf('« %s » est déjà sorti du stock : cette réception ne s\'annule plus. Faites d\'abord revenir la marchandise, ou corrigez l\'inventaire.', $fourniture->designation),
            ]);
        }
    }

    /**
     * Sortie vers un chantier, au coût moyen du moment.
     *
     * @param Fourniture $fourniture
     * @param Chantier $chantier Ni annulé, ni clos.
     * @param float $quantite
     * @param string|null $date
     * @param string|null $motif Note libre.
     * @param User|null $auteur
     * @return MouvementStock
     *
     * @throws ValidationException
     */
    public function sortir(Fourniture $fourniture, Chantier $chantier, float $quantite, ?string $date, ?string $motif, ?User $auteur): MouvementStock
    {
        if (in_array((string) $chantier->statut, ['annule', 'clos'], true)) {
            throw ValidationException::withMessages(['chantier_id' => 'On ne sort pas de marchandise pour un chantier annulé ou clos.']);
        }

        return $this->ecrire($fourniture, MouvementStock::SORTIE, 'manuelle', -$quantite, null, $this->jour($date), $auteur, [
            'chantier_id' => $chantier->getKey(), 'motif' => $this->note($motif),
        ]);
    }

    /**
     * Retour d'un chantier, au coût moyen du moment. On ne rend pas plus que
     * ce que ce chantier a pris.
     *
     * @param Fourniture $fourniture
     * @param Chantier $chantier
     * @param float $quantite
     * @param string|null $date
     * @param string|null $motif Note libre.
     * @param User|null $auteur
     * @return MouvementStock
     *
     * @throws ValidationException
     */
    public function retourner(Fourniture $fourniture, Chantier $chantier, float $quantite, ?string $date, ?string $motif, ?User $auteur): MouvementStock
    {
        $jour = $this->jour($date);

        return DB::transaction(function () use ($fourniture, $chantier, $quantite, $jour, $motif, $auteur): MouvementStock {
            $this->verrouiller($fourniture);
            $pris = self::prisParChantier($fourniture, $chantier);
            if (round($quantite, 4) > $pris) {
                throw ValidationException::withMessages([
                    'quantite' => sprintf('Ce chantier n\'a pris que %s %s de « %s » : on ne rend pas davantage.', self::lisible($pris), $fourniture->unite, $fourniture->designation),
                ]);
            }

            return $this->ecrire($fourniture, MouvementStock::RETOUR, 'manuelle', $quantite, null, $jour, $auteur, [
                'chantier_id' => $chantier->getKey(), 'motif' => $this->note($motif),
            ]);
        });
    }

    /**
     * Correction d'inventaire : on donne la quantité comptée, l'écart est
     * calculé. Motif obligatoire. Valorisée au coût moyen du moment ; si le
     * stock était à zéro, le prix est à donner.
     *
     * @param Fourniture $fourniture
     * @param float $quantiteComptee
     * @param string|null $motif
     * @param float|null $coutUnitaire Obligatoire si le stock était à zéro.
     * @param string|null $date
     * @param User|null $auteur
     * @return MouvementStock
     *
     * @throws ValidationException
     */
    public function corriger(Fourniture $fourniture, float $quantiteComptee, ?string $motif, ?float $coutUnitaire, ?string $date, ?User $auteur): MouvementStock
    {
        $jour = $this->jour($date);
        $motif = $this->note($motif);
        if ($motif === null) {
            throw ValidationException::withMessages(['motif' => 'Un motif est obligatoire pour corriger l\'inventaire.']);
        }

        return DB::transaction(function () use ($fourniture, $quantiteComptee, $motif, $coutUnitaire, $jour, $auteur): MouvementStock {
            $stock = $this->verrouiller($fourniture);
            $avant = round((float) $stock->quantite, 4);
            $ecart = round($quantiteComptee - $avant, 4);
            if ($ecart == 0.0) {
                throw ValidationException::withMessages(['quantite_comptee' => 'La quantité comptée est celle du stock : il n\'y a rien à corriger.']);
            }
            $cout = null;
            if ($avant <= 0) {
                if ($coutUnitaire === null) {
                    throw ValidationException::withMessages(['cout_unitaire_ht' => 'Le stock était à zéro : indiquez le prix unitaire de ce qui a été compté.']);
                }
                $cout = $coutUnitaire;
            }

            return $this->ecrire($fourniture, MouvementStock::CORRECTION, 'manuelle', $ecart, $cout, $jour, $auteur, ['motif' => $motif]);
        });
    }

    /**
     * Ce qu'un chantier a pris d'une fourniture : ses sorties, moins ses retours.
     *
     * @param Fourniture $fourniture
     * @param Chantier $chantier
     * @return float
     */
    public static function prisParChantier(Fourniture $fourniture, Chantier $chantier): float
    {
        $somme = (float) MouvementStock::query()
            ->where('fourniture_id', $fourniture->getKey())
            ->where('chantier_id', $chantier->getKey())
            ->whereIn('type', [MouvementStock::SORTIE, MouvementStock::RETOUR])
            ->sum('quantite');

        return max(round(-$somme, 4), 0.0);
    }

    /**
     * Écrit un mouvement : met à jour l'état du stock, enregistre le
     * mouvement, l'écrit au journal.
     *
     * @param Fourniture $fourniture
     * @param string $type
     * @param string $origine manuelle | reception | annulation_reception
     * @param float $quantite Signée : positive si le stock augmente.
     * @param float|null $cout Prix unitaire ; par défaut, le coût moyen du moment.
     * @param string $jour
     * @param User|null $auteur
     * @param array<string, mixed> $plus chantier_id, reception_commande_ligne_id, motif.
     * @return MouvementStock
     *
     * @throws ValidationException Si le stock passerait sous zéro.
     */
    private function ecrire(Fourniture $fourniture, string $type, string $origine, float $quantite, ?float $cout, string $jour, ?User $auteur, array $plus): MouvementStock
    {
        return DB::transaction(function () use ($fourniture, $type, $origine, $quantite, $cout, $jour, $auteur, $plus): MouvementStock {
            $stock = $this->verrouiller($fourniture);
            $quantite = round($quantite, 4);
            $avant = round((float) $stock->quantite, 4);
            $moyenAvant = (float) $stock->cout_moyen_ht;
            $apres = round($avant + $quantite, 4);

            if ($apres < 0) {
                throw ValidationException::withMessages([
                    'quantite' => sprintf('Stock insuffisant : il reste %s %s de « %s ».', self::lisible($avant), $fourniture->unite, $fourniture->designation),
                ]);
            }

            $cout = round($cout ?? $moyenAvant, 6);
            $moyenApres = $moyenAvant;
            if ($type === MouvementStock::ENTREE || ($type === MouvementStock::CORRECTION && $avant <= 0)) {
                // Entrée (ou son annulation, de quantité négative) : le coût moyen est recalculé sur la valeur.
                $valeur = max($avant * $moyenAvant + $quantite * $cout, 0.0);
                $moyenApres = $apres > 0 ? round($valeur / $apres, 6) : $moyenAvant;
            }

            $stock->forceFill(['quantite' => $apres, 'cout_moyen_ht' => $moyenApres])->save();

            $mouvement = new MouvementStock();
            $mouvement->forceFill([
                'fourniture_id' => $fourniture->getKey(),
                'type' => $type,
                'origine' => $origine,
                'quantite' => $quantite,
                'cout_unitaire_ht' => $cout,
                'montant_ht' => round($quantite * $cout, 2),
                'date_mouvement' => $jour,
                'chantier_id' => $plus['chantier_id'] ?? null,
                'reception_commande_ligne_id' => $plus['reception_commande_ligne_id'] ?? null,
                'motif' => $plus['motif'] ?? null,
                'quantite_apres' => $apres,
                'cout_moyen_apres' => $moyenApres,
                'cree_par' => $auteur?->getKey(),
            ])->save();

            activity()
                ->performedOn($stock)
                ->causedBy($auteur)
                ->event('stock_' . $type)
                ->withProperties([
                    'mouvement_id' => $mouvement->getKey(),
                    'fourniture_id' => $fourniture->getKey(),
                    'origine' => $origine,
                    'quantite' => $quantite,
                    'cout_unitaire_ht' => $cout,
                    'montant_ht' => round($quantite * $cout, 2),
                    'chantier_id' => $plus['chantier_id'] ?? null,
                    'motif' => $plus['motif'] ?? null,
                    'quantite_avant' => $avant,
                    'quantite_apres' => $apres,
                ])
                ->log(sprintf('Stock, « %s » : %s de %s %s.', $fourniture->designation, mb_strtolower(MouvementStock::LIBELLES[$type]), self::lisible(abs($quantite)), $fourniture->unite));

            return $mouvement;
        });
    }

    /**
     * La ligne de stock de la fourniture, créée si besoin, verrouillée
     * jusqu'à la fin de la transaction.
     *
     * @param Fourniture $fourniture
     * @return Stock
     */
    private function verrouiller(Fourniture $fourniture): Stock
    {
        $stock = Stock::query()->where('fourniture_id', $fourniture->getKey())->lockForUpdate()->first();
        if ($stock === null) {
            $stock = new Stock();
            $stock->forceFill(['fourniture_id' => $fourniture->getKey(), 'quantite' => 0, 'cout_moyen_ht' => 0])->save();
            $stock = Stock::query()->whereKey($stock->getKey())->lockForUpdate()->firstOrFail();
        }

        return $stock;
    }

    /**
     * @param Fourniture $fourniture
     * @return void
     *
     * @throws ValidationException Si la fourniture est archivée.
     */
    private function exigerNonArchivee(Fourniture $fourniture): void
    {
        if ($fourniture->trashed()) {
            throw ValidationException::withMessages(['fourniture_id' => 'Cette fourniture est archivée : elle peut sortir du stock, mais ne peut plus y entrer.']);
        }
    }

    /**
     * @param string|null $date
     * @return string Le jour du mouvement : aujourd'hui par défaut, jamais dans le futur.
     *
     * @throws ValidationException
     */
    private function jour(?string $date): string
    {
        $aujourdhui = AutomatisationsDevis::aujourdhui()->toDateString();
        $jour = $date === null || trim($date) === '' ? $aujourdhui : Carbon::parse($date)->toDateString();
        if ($jour > $aujourdhui) {
            throw ValidationException::withMessages(['date' => 'Un mouvement de stock ne peut pas être daté dans le futur.']);
        }

        return $jour;
    }

    /**
     * @param string|null $texte
     * @return string|null Le texte sans espaces autour, ou rien s'il est vide.
     */
    private function note(?string $texte): ?string
    {
        $texte = trim((string) $texte);

        return $texte === '' ? null : $texte;
    }

    /**
     * @param float $nombre
     * @return string Nombre à la française, sans zéros inutiles.
     */
    private static function lisible(float $nombre): string
    {
        $texte = number_format($nombre, 4, ',', '');

        return str_contains($texte, ',') ? rtrim(rtrim($texte, '0'), ',') : $texte;
    }
}
