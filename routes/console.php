<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Tâche 3.7, lot A : automatisations des devis, chaque nuit à 3 h (fuseau métier).
// En production, le planificateur doit tourner : `php artisan schedule:run` chaque minute.
Schedule::command('devis:automatisations')
    ->dailyAt('03:00')
    ->timezone((string) config('app.fuseau_metier', 'Europe/Paris'))
    ->withoutOverlapping();

// Tâche 3.14, lot B : rappels de règlement des factures, chaque nuit à 3 h 15 (fuseau métier).
Schedule::command('factures:rappels')
    ->dailyAt('03:15')
    ->timezone((string) config('app.fuseau_metier', 'Europe/Paris'))
    ->withoutOverlapping();

// Tâche 3.15, lot B : alertes des garanties légales, chaque nuit à 3 h 30 (fuseau métier).
Schedule::command('chantiers:garanties')
    ->dailyAt('03:30')
    ->timezone((string) config('app.fuseau_metier', 'Europe/Paris'))
    ->withoutOverlapping();

// Tâche 3.14, lot D2 : rattrapage des originaux de factures, toutes les heures.
// Une facture émise mais jamais imprimée est figée ici.
Schedule::command('factures:figer')
    ->hourly()
    ->withoutOverlapping();
