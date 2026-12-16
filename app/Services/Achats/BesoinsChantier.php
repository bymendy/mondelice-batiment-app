<?php

namespace App\Services\Achats;

use App\Models\Chantier;
use App\Models\CommandeFournisseur;
use App\Models\CommandeFournisseurLigne;
use App\Models\Devis;
use App\Models\Fourniture;
use App\Models\LigneDevis;
use App\Models\Stock;

/**
 * Besoins en fournitures d'un chantier (tâche 3.10, lot A3, règles du
 * 16 décembre 2026). C'est la « liste des fournitures » prévue par le module
 * Devis, calculée pour le chantier.
 *
 *  - Source : le devis accepté du chantier et ses avenants acceptés. Un
 *    avenant est un complément : ses quantités s'ajoutent (ou se retranchent,
 *    pour une moins-value). Un besoin ne descend jamais sous zéro.
 *  - Calcul : quantité de la ligne × quantité du sous-détail, qui est donnée
 *    pour une unité de la ligne.
 *  - Sont comptées les fournitures de la Base et les fournitures libres. La
 *    main-d'œuvre et les frais ne le sont pas. Le matériel est listé à part,
 *    pour information.
 *  - Une fourniture de la Base donne une seule ligne de besoin ; les
 *    fournitures libres se regroupent par désignation et unité identiques.
 *  - Une ligne de devis sans sous-détail ne peut pas être comptée : leur
 *    nombre est donné, pour dire que la liste est incomplète.
 *  - Le fournisseur et le prix d'achat sont ceux de la Base aujourd'hui, pas
 *    ceux du jour du devis.
 *  - Déjà commandé : les lignes des commandes du chantier pour la même
 *    fourniture, brouillons compris, commandes annulées et reliquats
 *    abandonnés exclus.
 *
 *  - En stock (lot A4) : la quantité en stock de la fourniture, pour
 *    information. Elle ne change pas le reste à commander.
 *
 * Rien n'est enregistré : les besoins sont recalculés à chaque lecture.
 */
final class BesoinsChantier
{
    private const FOURNITURES = ['fourniture_base', 'fourniture_libre'];

    /**
     * @param Chantier $chantier
     * @return array{devis: list<array<string, mixed>>, lignes_sans_sous_detail: int, besoins: list<array<string, mixed>>, materiel: list<array<string, mixed>>}
     */
    public static function pour(Chantier $chantier): array
    {
        $devis = self::devis($chantier);
        $lignes = $devis === []
            ? collect()
            : LigneDevis::query()->whereIn('devis_id', array_column($devis, 'id'))->with('composants')->orderBy('id')->get();

        $besoins = [];
        $materiel = [];
        $sansSousDetail = 0;
        foreach ($lignes as $ligne) {
            if ($ligne->composants->isEmpty()) {
                $sansSousDetail++;

                continue;
            }

            foreach ($ligne->composants as $composant) {
                $quantite = ((float) $ligne->quantite) * ((float) $composant->quantite);
                $type = (string) $composant->type;

                if ($type === 'materiel') {
                    $cle = self::cleLibre((string) $composant->designation, (string) $composant->unite);
                    $materiel[$cle] ??= ['designation' => trim((string) $composant->designation), 'unite' => trim((string) $composant->unite), 'quantite' => 0.0];
                    $materiel[$cle]['quantite'] += $quantite;
                }
                if (! in_array($type, self::FOURNITURES, true)) {
                    continue;
                }

                $base = $type === 'fourniture_base' && $composant->fourniture_id !== null;
                $cle = $base ? 'f' . (int) $composant->fourniture_id : self::cleLibre((string) $composant->designation, (string) $composant->unite);
                $besoins[$cle] ??= [
                    'cle' => $cle,
                    'origine' => $base ? 'base' : 'libre',
                    'fourniture_id' => $base ? (int) $composant->fourniture_id : null,
                    'designation' => trim((string) $composant->designation),
                    'reference' => null,
                    'unite' => trim((string) $composant->unite),
                    'quantite' => 0.0,
                    'prix_achat_ht' => null,
                ];
                $besoins[$cle]['quantite'] += $quantite;
                // Fourniture libre : le prix d'achat noté dans le devis sert de proposition.
                if (! $base && $composant->prix_achat_ht !== null) {
                    $besoins[$cle]['prix_achat_ht'] = (float) $composant->prix_achat_ht;
                }
            }
        }

        $fournitures = Fourniture::withTrashed()
            ->with('fournisseur')
            ->whereIn('id', array_values(array_filter(array_column($besoins, 'fourniture_id'))))
            ->get()
            ->keyBy(fn (Fourniture $f): int => (int) $f->getKey());
        $commande = self::dejaCommande($chantier);
        $enStock = Stock::query()->whereIn('fourniture_id', $fournitures->keys()->all())->pluck('quantite', 'fourniture_id');

        $liste = [];
        foreach ($besoins as $cle => $besoin) {
            $fiche = $besoin['fourniture_id'] === null ? null : $fournitures->get($besoin['fourniture_id']);
            $fournisseur = $fiche?->fournisseur;
            $necessaire = max(round($besoin['quantite'], 4), 0.0);
            $deja = round($commande[$cle] ?? 0.0, 4);
            // Une moins-value a pu ramener le besoin à zéro : la ligne ne reste que si quelque chose est déjà commandé.
            if ($necessaire <= 0 && $deja <= 0) {
                continue;
            }

            $archivee = $besoin['origine'] === 'base' && ($fiche === null || $fiche->trashed());
            $prix = $besoin['origine'] === 'base' ? ($fiche?->prix_achat_ht === null ? null : (float) $fiche->prix_achat_ht) : $besoin['prix_achat_ht'];
            $liste[] = [
                'cle' => $cle,
                'origine' => $besoin['origine'],
                'fourniture_id' => $besoin['fourniture_id'],
                'designation' => $fiche?->designation ?? $besoin['designation'],
                'reference' => $fiche?->reference,
                'unite' => $fiche?->unite ?? $besoin['unite'],
                'quantite_besoin' => self::nombre($necessaire),
                'quantite_commandee' => self::nombre($deja),
                'reste_a_commander' => self::nombre(max(round($necessaire - $deja, 4), 0.0)),
                // Lot A4, pour information : ce que l'entreprise a déjà en stock (rien pour une fourniture libre).
                'quantite_en_stock' => $besoin['fourniture_id'] === null ? null : self::nombre((float) ($enStock[$besoin['fourniture_id']] ?? 0)),
                'prix_achat_ht' => $prix === null ? null : self::nombre($prix),
                'fournisseur' => $fournisseur === null ? null : [
                    'id' => $fournisseur->getKey(),
                    'nom' => $fournisseur->nom,
                    'actif' => (bool) $fournisseur->actif && ! $fournisseur->trashed(),
                ],
                // Une fourniture archivée reste listée, mais ne se commande pas automatiquement.
                'archivee' => $archivee,
                'commandable' => ! $archivee,
            ];
        }
        usort($liste, fn (array $a, array $b): int => [$a['fournisseur']['nom'] ?? '~', $a['designation']] <=> [$b['fournisseur']['nom'] ?? '~', $b['designation']]);

        return [
            'devis' => $devis,
            'lignes_sans_sous_detail' => $sansSousDetail,
            'besoins' => $liste,
            'materiel' => array_values(array_map(
                fn (array $m): array => ['designation' => $m['designation'], 'unite' => $m['unite'], 'quantite' => self::nombre(max(round($m['quantite'], 4), 0.0))],
                array_filter($materiel, fn (array $m): bool => round($m['quantite'], 4) > 0)
            )),
        ];
    }

    /**
     * Le devis accepté du chantier et ses avenants acceptés.
     *
     * @param Chantier $chantier
     * @return list<array{id: int, numero: string|null, titre: string|null, avenant: bool}>
     */
    private static function devis(Chantier $chantier): array
    {
        if ($chantier->devis_id === null) {
            return [];
        }

        return Devis::query()
            ->where('statut', 'accepte')
            ->where(fn ($q) => $q->whereKey($chantier->devis_id)->orWhere('devis_parent_id', $chantier->devis_id))
            ->orderBy('id')
            ->get()
            ->map(fn (Devis $d): array => [
                'id' => (int) $d->getKey(),
                'numero' => $d->numero,
                'titre' => $d->titre,
                'avenant' => $d->devis_parent_id !== null,
            ])->all();
    }

    /**
     * Quantités déjà commandées pour le chantier, par clé de besoin.
     *
     * @param Chantier $chantier
     * @return array<string, float>
     */
    private static function dejaCommande(Chantier $chantier): array
    {
        $lignes = CommandeFournisseurLigne::query()
            ->whereIn('commande_fournisseur_id', CommandeFournisseur::query()
                ->where('chantier_id', $chantier->getKey())
                ->where('statut', '!=', 'annulee')
                ->select('id'))
            ->get(['fourniture_id', 'designation', 'unite', 'quantite', 'quantite_abandonnee']);

        $totaux = [];
        foreach ($lignes as $ligne) {
            $cle = $ligne->fourniture_id !== null ? 'f' . (int) $ligne->fourniture_id : self::cleLibre((string) $ligne->designation, (string) $ligne->unite);
            $totaux[$cle] = ($totaux[$cle] ?? 0.0) + ((float) $ligne->quantite) - ((float) $ligne->quantite_abandonnee);
        }

        return $totaux;
    }

    /**
     * Clé d'une fourniture libre : sa désignation et son unité, sans tenir
     * compte de la casse ni des espaces autour.
     *
     * @param string $designation
     * @param string $unite
     * @return string
     */
    private static function cleLibre(string $designation, string $unite): string
    {
        return 'l' . substr(sha1(mb_strtolower(trim($designation)) . '|' . mb_strtolower(trim($unite))), 0, 16);
    }

    /**
     * @param float $valeur
     * @return string Nombre à quatre décimales, comme les quantités de l'API.
     */
    private static function nombre(float $valeur): string
    {
        return number_format($valeur, 4, '.', '');
    }
}
