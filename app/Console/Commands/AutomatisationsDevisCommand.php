<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Devis\AutomatisationsDevis;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Lance les automatisations des devis pour chaque entreprise (tâche 3.7, lot A) :
 * expiration des devis, expiration des dérogations, alertes de relance et
 * de fin de validité. Voir App\Services\Devis\AutomatisationsDevis.
 *
 * Planifiée chaque nuit dans routes/console.php. À la main :
 *   php artisan devis:automatisations
 *   php artisan devis:automatisations --date=2026-12-24
 *
 * Une entreprise en échec ne bloque pas les autres : l'erreur est signalée
 * et la commande continue.
 */
class AutomatisationsDevisCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'devis:automatisations {--date= : Jour à traiter, au format AAAA-MM-JJ (aujourd\'hui par défaut)}';

    /**
     * @var string
     */
    protected $description = 'Devis : expirations, alertes de relance et de fin de validité, pour chaque entreprise';

    /**
     * @param AutomatisationsDevis $automatisations
     * @return int
     */
    public function handle(AutomatisationsDevis $automatisations): int
    {
        $jour = AutomatisationsDevis::aujourdhui();

        if ($this->option('date') !== null) {
            $saisie = (string) $this->option('date');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $saisie) !== 1 || ! checkdate((int) substr($saisie, 5, 2), (int) substr($saisie, 8, 2), (int) substr($saisie, 0, 4))) {
                $this->error('Date invalide : utilisez le format AAAA-MM-JJ.');

                return self::FAILURE;
            }
            $jour = Carbon::parse($saisie, AutomatisationsDevis::fuseau())->startOfDay();
        }

        $totaux = ['devis_expires' => 0, 'derogations_expirees' => 0, 'alertes_relance' => 0, 'alertes_fin_validite' => 0];
        $echecs = 0;

        foreach (Tenant::query()->get() as $entreprise) {
            try {
                tenancy()->initialize($entreprise);
                foreach ($automatisations->executer($jour) as $cle => $nombre) {
                    $totaux[$cle] += $nombre;
                }
            } catch (Throwable $erreur) {
                $echecs++;
                report($erreur);
                $this->error(sprintf('Entreprise %s : %s', $entreprise->getTenantKey(), $erreur->getMessage()));
            } finally {
                tenancy()->end();
            }
        }

        $this->info(sprintf(
            'Jour traité : %s. Devis expirés : %d. Dérogations expirées : %d. Alertes de relance : %d. Alertes de fin de validité : %d.',
            $jour->format('d/m/Y'),
            $totaux['devis_expires'],
            $totaux['derogations_expirees'],
            $totaux['alertes_relance'],
            $totaux['alertes_fin_validite']
        ));

        return $echecs === 0 ? self::SUCCESS : self::FAILURE;
    }
}
