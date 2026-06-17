<?php

namespace Cotiga\Lr10ToCsMigration\Console\Commands;

use Cotiga\CotiCmsCore\Models\Homepage;
use Cotiga\CotiCmsCore\Models\Page;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Slugifie les base names d'images hérités d'un ancien site.
 *
 * L'import des contenus a stocké des base names bruts (chemins legacy avec `/`,
 * espaces et extension d'origine, ex. `accueils/September2025/LOT 45 AVRIL 25.JPG`)
 * dans le storage ET en DB. Le front fonctionne (génération d'URL) mais l'aperçu
 * Filament FileUpload casse (`[object Object]` + spinner) à cause des `/`/espaces.
 *
 * Cette commande, pour chaque champ image (simple ou galerie) :
 *   1. calcule un slug propre (`lot-45-avril-25`),
 *   2. renomme les 6 dérivés WebP `{folder}/{size}/{ancien}.webp` → `{slug}.webp`
 *      (+ l'original sur le disque `originals`),
 *   3. met à jour la valeur en DB (sans déclencher les observers).
 *
 * Idempotente : saute les base names déjà propres. `--dry-run` pour prévisualiser.
 */
class NormalizeImagesCommand extends Command
{
    protected $signature = 'migration:normalize-images {--dry-run : Affiche les renommages sans rien modifier}';

    protected $description = 'Migration : slugifie les base names d\'images legacy (storage + DB)';

    private array $sizes = ['xs', 'sm', 'md', 'lg', 'xl', 'xxl'];

    /** modèle => [single => [...champs], gallery => [...champs]] */
    private function map(): array
    {
        $map = [
            Homepage::class => ['single' => ['hero_img', 'main_img'], 'gallery' => ['imggal', 'hero_slider']],
            Page::class     => ['single' => ['img'], 'gallery' => ['imggal']],
        ];

        if (class_exists(\Cotiga\ModuleImmo\Models\ImmoAnnonce::class)) {
            $map[\Cotiga\ModuleImmo\Models\ImmoAnnonce::class] = ['single' => ['img'], 'gallery' => ['imggal']];
        }

        return $map;
    }

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $public = Storage::disk('public');
        $originals = Storage::disk('originals');

        if ($dry) {
            $this->warn('— DRY RUN : aucune modification —');
        }

        $totalRenamed = 0;

        foreach ($this->map() as $modelClass => $fields) {
            $table = (new $modelClass)->getTable();
            $folder = strtolower(class_basename($modelClass));
            $used = [];   // slugs déjà attribués dans ce folder (anti-collision)

            foreach (DB::table($table)->get() as $record) {
                $updates = [];

                foreach ($fields['single'] as $field) {
                    $old = $record->$field ?? null;
                    if (! $this->needsSlug($old)) {
                        if (filled($old)) {
                            $used[$old] = true;
                        }

                        continue;
                    }
                    $new = $this->uniqueSlug($old, $folder, $used, $public);
                    $this->renameDerivatives($folder, $old, $new, $public, $originals, $dry);
                    $updates[$field] = $new;
                    $used[$new] = true;
                    $totalRenamed++;
                    $this->line("  {$folder}.{$field} : {$old}  →  {$new}");
                }

                foreach ($fields['gallery'] as $field) {
                    $arr = $this->decodeArray($record->$field ?? null);
                    if ($arr === null) {
                        continue;
                    }
                    $changed = false;
                    $newArr = [];
                    foreach ($arr as $old) {
                        if (! $this->needsSlug($old)) {
                            $newArr[] = $old;
                            $used[$old] = true;

                            continue;
                        }
                        $new = $this->uniqueSlug($old, $folder, $used, $public);
                        $this->renameDerivatives($folder, $old, $new, $public, $originals, $dry);
                        $newArr[] = $new;
                        $used[$new] = true;
                        $changed = true;
                        $totalRenamed++;
                        $this->line("  {$folder}.{$field}[] : {$old}  →  {$new}");
                    }
                    if ($changed) {
                        $updates[$field] = json_encode($newArr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    }
                }

                if ($updates && ! $dry) {
                    DB::table($table)->where('id', $record->id)->update($updates);
                }
            }
        }

        $this->newLine();
        $this->info($dry
            ? "{$totalRenamed} image(s) à slugifier (dry run)."
            : "{$totalRenamed} image(s) slugifiée(s) (storage + DB).");

        return self::SUCCESS;
    }

    /** Un base name a besoin d'être slugifié s'il contient autre chose que [a-z0-9-]. */
    private function needsSlug(?string $base): bool
    {
        return filled($base) && ! preg_match('/^[a-z0-9-]+$/', $base);
    }

    private function decodeArray(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        if (! is_string($value) || $value === '') {
            return null;
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** Slug propre dérivé du dernier segment, sans extension, unique dans le folder. */
    private function uniqueSlug(string $old, string $folder, array $used, $public): string
    {
        $name = pathinfo(basename($old), PATHINFO_FILENAME);
        $base = Str::slug($name) ?: 'image';
        $slug = $base;
        $i = 1;

        while (isset($used[$slug]) || $public->exists("{$folder}/xxl/{$slug}.webp")) {
            $i++;
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    /** Renomme les 6 dérivés WebP + l'original. */
    private function renameDerivatives(string $folder, string $old, string $new, $public, $originals, bool $dry): void
    {
        if ($dry) {
            return;
        }

        foreach ($this->sizes as $size) {
            $from = "{$folder}/{$size}/{$old}.webp";
            $to = "{$folder}/{$size}/{$new}.webp";
            if ($public->exists($from) && ! $public->exists($to)) {
                $public->move($from, $to);
            }
        }

        $fromOrig = "{$folder}/originals/{$old}.webp";
        $toOrig = "{$folder}/originals/{$new}.webp";
        if ($originals->exists($fromOrig) && ! $originals->exists($toOrig)) {
            $originals->move($fromOrig, $toOrig);
        }
    }
}
