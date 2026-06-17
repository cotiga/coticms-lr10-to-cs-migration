<?php

namespace Cotiga\Lr10ToCsMigration\Console\Commands;

use Cotiga\CotiCmsCore\Models\Homepage;
use Cotiga\CotiCmsCore\Models\Page;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Importe les compteurs de visites d'un ancien site CotiCMS v1 (colonne view_cnt
 * des tables accueils / pages / annonces) vers la table view_logs du nouveau
 * site, sous forme de lignes pondérées (une ligne quantite = N par entité).
 *
 * Prérequis : la base legacy est sur le même serveur MySQL et l'utilisateur a le
 * droit SELECT dessus. Le mapping se fait par id (conservé lors de l'import des
 * contenus) ; seules les entités encore présentes dans le nouveau site sont
 * importées.
 *
 * Idempotent : à chaque exécution, les lignes legacy précédentes (quantite > 1)
 * des types concernés sont supprimées puis réinsérées. Les vues organiques
 * (quantite = 1) ne sont jamais touchées.
 */
class ImportViewsCommand extends Command
{
    protected $signature = 'migration:import-views
        {legacy_db : Nom de la base de l\'ancien site (ex: kala_db)}
        {--date= : Date attribuée aux vues importées (Y-m-d). Défaut : updated_at de chaque ligne source}';

    protected $description = 'Migration : importe les compteurs de visites legacy (view_cnt) vers view_logs';

    /**
     * table legacy => [modèle cible, classe à vérifier avant import].
     */
    private array $map = [
        'accueils' => [Homepage::class, Homepage::class],
        'pages'    => [Page::class, Page::class],
        'annonces' => [\Cotiga\ModuleImmo\Models\ImmoAnnonce::class, \Cotiga\ModuleImmo\Models\ImmoAnnonce::class],
    ];

    public function handle(): int
    {
        $legacyDb = $this->argument('legacy_db');

        if (! preg_match('/^[A-Za-z0-9_]+$/', $legacyDb)) {
            $this->error("Nom de base invalide : {$legacyDb}");

            return self::FAILURE;
        }

        if (! Schema::hasTable('view_logs')) {
            $this->error('Table view_logs absente — migrez d\'abord le socle.');

            return self::FAILURE;
        }

        $forcedDate = $this->option('date')
            ? Carbon::createFromFormat('Y-m-d', $this->option('date'))->toDateString()
            : null;

        $rows = [];

        foreach ($this->map as $legacyTable => [$modelClass, $guardClass]) {
            if (! class_exists($guardClass)) {
                $this->line("• {$legacyTable} : module/modèle absent, ignoré.");

                continue;
            }

            if (! $this->legacyTableExists($legacyDb, $legacyTable)) {
                $this->line("• {$legacyTable} : table absente dans {$legacyDb}, ignorée.");

                continue;
            }

            $targetTable = (new $modelClass)->getTable();
            $existingIds = DB::table($targetTable)->pluck('id')->all();

            if (empty($existingIds)) {
                $this->line("• {$legacyTable} : aucune entité cible, ignorée.");

                continue;
            }

            // Idempotence : on efface les imports legacy précédents de ce type.
            DB::table('view_logs')
                ->where('viewable_type', $modelClass)
                ->where('quantite', '>', 1)
                ->delete();

            $source = DB::table("{$legacyDb}.{$legacyTable}")
                ->select('id', 'view_cnt', 'updated_at')
                ->where('view_cnt', '>', 0)
                ->whereIn('id', $existingIds)
                ->get();

            $sum = 0;

            foreach ($source as $r) {
                $rows[] = [
                    'viewable_type' => $modelClass,
                    'viewable_id'   => $r->id,
                    'viewed_at'     => $forcedDate ?? Carbon::parse($r->updated_at)->toDateString(),
                    'quantite'      => (int) $r->view_cnt,
                ];
                $sum += (int) $r->view_cnt;
            }

            $this->info(sprintf('• %-9s : %d entité(s), %s vues importées.', $legacyTable, $source->count(), number_format($sum, 0, ',', ' ')));
        }

        if (empty($rows)) {
            $this->warn('Aucune vue à importer.');

            return self::SUCCESS;
        }

        DB::table('view_logs')->insert($rows);

        $this->newLine();
        $this->info(sprintf('%d ligne(s) view_logs legacy insérée(s) depuis %s.', count($rows), $legacyDb));

        return self::SUCCESS;
    }

    private function legacyTableExists(string $db, string $table): bool
    {
        return DB::table('information_schema.tables')
            ->where('table_schema', $db)
            ->where('table_name', $table)
            ->exists();
    }
}
