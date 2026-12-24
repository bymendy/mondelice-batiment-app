<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Chantiers\GarantiesChantier;
use App\Services\Devis\AutomatisationsDevis;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Envoie les alertes des garanties légales, pour chaque entreprise
 * (tâche 3.15, lot B). Voir App\Services\Chantiers\GarantiesChantier.
 *
 * Planifiée chaque nuit dans routes/console.php. À la main :
 *   php artisan chantiers:garanties
 *   php artisan chantiers:garanties --date=2027-01-15
 *
 * Une entreprise en échec ne bloque pas les autres.
 */
class GarantiesChantierCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'chantiers:garanties {--date= : Jour à traiter, au format AAAA-MM-JJ (aujourd\'hui par défaut)}';

    /**
     * @var string
     */
    protected $description = 'Chantiers : alertes des garanties légales, pour chaque entreprise';

    /**
     * @param GarantiesChantier $garanties
     * @return int
     */
    public function handle(GarantiesChantier $garanties): int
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
        $echecs = 0;

        foreach (Tenant::query()->get() as $entreprise) {
            try {
                tenancy()->initialize($entreprise);
                $total += $garanties->executer($jour);
            } catch (Throwable $erreur) {
                $echecs++;
                report($erreur);
                $this->error(sprintf('Entreprise %s : %s', $entreprise->getTenantKey(), $erreur->getMessage()));
            } finally {
                tenancy()->end();
            }
        }

        $this->info(sprintf('Jour traité : %s. Chantiers alertés : %d.', $jour->format('d/m/Y'), $total));

        return $echecs === 0 ? self::SUCCESS : self::FAILURE;
    }
}
