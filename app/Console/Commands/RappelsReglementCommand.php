<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Devis\AutomatisationsDevis;
use App\Services\Factures\AlertesRetenue;
use App\Services\Factures\RappelsReglement;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Envoie les rappels de règlement des factures, pour chaque entreprise
 * (tâche 3.14, lot B). Voir App\Services\Factures\RappelsReglement.
 *
 * Planifiée chaque nuit dans routes/console.php. À la main :
 *   php artisan factures:rappels
 *   php artisan factures:rappels --date=2027-01-15
 *
 * Une entreprise en échec ne bloque pas les autres.
 */
class RappelsReglementCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'factures:rappels {--date= : Jour à traiter, au format AAAA-MM-JJ (aujourd\'hui par défaut)}';

    /**
     * @var string
     */
    protected $description = 'Factures : rappels de règlement, pour chaque entreprise';

    /**
     * @param RappelsReglement $rappels
     * @param AlertesRetenue $retenues Tâche 3.15, lot A : les alertes de la retenue de garantie.
     * @return int
     */
    public function handle(RappelsReglement $rappels, AlertesRetenue $retenues): int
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

        $total = 0;
        $alertes = 0;
        $echecs = 0;

        foreach (Tenant::query()->get() as $entreprise) {
            try {
                tenancy()->initialize($entreprise);
                $total += $rappels->executer($jour);
                $alertes += $retenues->executer($jour);
            } catch (Throwable $erreur) {
                $echecs++;
                report($erreur);
                $this->error(sprintf('Entreprise %s : %s', $entreprise->getTenantKey(), $erreur->getMessage()));
            } finally {
                tenancy()->end();
            }
        }

        $this->info(sprintf('Jour traité : %s. Factures rappelées : %d. Alertes de retenue de garantie : %d.', $jour->format('d/m/Y'), $total, $alertes));

        return $echecs === 0 ? self::SUCCESS : self::FAILURE;
    }
}
