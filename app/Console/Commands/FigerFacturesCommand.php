<?php

namespace App\Console\Commands;

use App\Models\Facture;
use App\Models\Tenant;
use App\Services\Pdf\ArchiveFacture;
use App\Services\Pdf\MoteurPdfIndisponible;
use Illuminate\Console\Command;
use Throwable;

/**
 * Rattrapage des originaux de factures (tâche 3.14, lot D2).
 *
 * Une facture est figée à sa première impression. Celles qui ont été émises
 * mais jamais imprimées sont figées ici, pour qu'aucune facture émise ne
 * reste longtemps sans original. La commande est lancée toutes les heures.
 *
 *   php artisan factures:figer
 *
 * Si le moteur de PDF ne répond pas, la commande s'arrête : elle réessaiera
 * au passage suivant.
 */
class FigerFacturesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'factures:figer';

    /**
     * @var string
     */
    protected $description = 'Factures : fige l\'original des factures émises qui n\'en ont pas encore, pour chaque entreprise';

    /**
     * @param ArchiveFacture $archive
     * @return int
     */
    public function handle(ArchiveFacture $archive): int
    {
        $figees = 0;
        $echecs = 0;

        foreach (Tenant::query()->get() as $entreprise) {
            try {
                tenancy()->initialize($entreprise);
                $factures = Facture::query()
                    ->where('statut', '<>', Facture::BROUILLON)
                    ->whereDoesntHave('documentOriginal')
                    ->orderBy('id')
                    ->get();
                foreach ($factures as $facture) {
                    $archive->figer($facture, null);
                    $figees++;
                }
            } catch (MoteurPdfIndisponible $erreur) {
                report($erreur);
                $this->error('Le moteur de PDF ne répond pas : la commande s\'arrête et réessaiera au passage suivant.');
                $this->info(sprintf('Originaux figés : %d.', $figees));

                return self::FAILURE;
            } catch (Throwable $erreur) {
                $echecs++;
                report($erreur);
                $this->error(sprintf('Entreprise %s : %s', $entreprise->getTenantKey(), $erreur->getMessage()));
            } finally {
                tenancy()->end();
            }
        }

        $this->info(sprintf('Originaux figés : %d.', $figees));

        return $echecs === 0 ? self::SUCCESS : self::FAILURE;
    }
}
