<?php

namespace Cotiga\Lr10ToCsMigration;

use Cotiga\Lr10ToCsMigration\Console\Commands\ImportViewsCommand;
use Cotiga\Lr10ToCsMigration\Console\Commands\NormalizeImagesCommand;
use Cotiga\Lr10ToCsMigration\Console\Commands\ReprocessImagesCommand;
use Illuminate\Support\ServiceProvider;

/**
 * Package autonome de migration LR10 / ancien CotiCMS → CS.
 *
 * Ne contient QUE des commandes Artisan de reprise (préfixe `migration:`). Il lit
 * les modèles du socle (Homepage / Page / ImmoAnnonce, ImageService) sans jamais
 * les modifier. À installer en `require-dev` le temps de la migration puis à
 * retirer — le core et le starter restent vierges de tout code de reprise.
 */
class Lr10ToCsMigrationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                ImportViewsCommand::class,
                NormalizeImagesCommand::class,
                ReprocessImagesCommand::class,
            ]);
        }
    }
}
