<?php

namespace Cotiga\Lr10ToCsMigration\Console\Commands;

use Cotiga\CotiCmsCore\Models\Homepage;
use Cotiga\CotiCmsCore\Models\Page;
use Cotiga\CotiCmsCore\Services\ImageService;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Régénère les images d'un ancien site dans le format CS, depuis les fichiers
 * originaux importés.
 *
 * Pour chaque champ image (simple ou galerie), prend le fichier original legacy
 * (le base name stocké est son chemin relatif sur le disque public, ex.
 * `accueils/September2025/LOT 45 AVRIL 25.JPG`), le repasse dans l'ImageService
 * du socle (slug propre + 6 tailles WebP + original), met à jour la DB et
 * supprime les anciens dérivés mal nommés.
 *
 * --watermarked-source : les images sources portent DÉJÀ un filigrane → on ne
 *   réapplique pas le filigrane CS (sinon double filigrane). Sinon, filigrane CS
 *   posé normalement selon la charte graphique.
 *
 * Idempotent : saute les base names déjà propres (slug sans `/`, espace, majuscule).
 * --dry-run pour prévisualiser.
 */
class ReprocessImagesCommand extends Command
{
    protected $signature = 'migration:reprocess-images
        {--watermarked-source : Les images sources ont déjà un filigrane (ne pas en réappliquer)}
        {--dry-run : Affiche ce qui serait régénéré sans rien modifier}';

    protected $description = 'Migration : régénère les images legacy au format CS (slug + tailles WebP), filigrane optionnel';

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

        // Filigrane : le flag court-circuite la question ; sinon on demande à l'exécution.
        $watermarkedSource = $this->option('watermarked-source')
            ?: $this->confirm('Les images sources portent-elles DÉJÀ un filigrane ? (Oui = ne PAS réappliquer le filigrane CS)', false);
        $applyWatermark = ! $watermarkedSource;

        $public = Storage::disk('public');
        $images = app(ImageService::class);

        $this->warn($dry ? '— DRY RUN : aucune modification —' : '');
        $this->line($applyWatermark
            ? 'Filigrane CS : APPLIQUÉ (sources sans filigrane).'
            : 'Filigrane CS : IGNORÉ (--watermarked-source : sources déjà filigranées).');
        $this->newLine();

        $total = 0;
        $missing = 0;

        foreach ($this->map() as $modelClass => $fields) {
            $table = (new $modelClass)->getTable();
            $folder = strtolower(class_basename($modelClass));

            foreach (DB::table($table)->get() as $record) {
                $updates = [];

                foreach ($fields['single'] as $field) {
                    $old = $record->$field ?? null;
                    if (! $this->needsReprocess($old)) {
                        continue;
                    }
                    [$new, $ok] = $this->reprocess($images, $public, $folder, $old, $applyWatermark, $dry);
                    if (! $ok) {
                        $missing++;
                        $this->warn("  ! original introuvable : {$folder}.{$field} = {$old}");

                        continue;
                    }
                    $updates[$field] = $new;
                    $total++;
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
                        if (! $this->needsReprocess($old)) {
                            $newArr[] = $old;

                            continue;
                        }
                        [$new, $ok] = $this->reprocess($images, $public, $folder, $old, $applyWatermark, $dry);
                        if (! $ok) {
                            $missing++;
                            $newArr[] = $old;
                            $this->warn("  ! original introuvable : {$folder}.{$field}[] = {$old}");

                            continue;
                        }
                        $newArr[] = $new;
                        $changed = true;
                        $total++;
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
            ? "{$total} image(s) à régénérer (dry run). {$missing} original(aux) introuvable(s)."
            : "{$total} image(s) régénérée(s). {$missing} original(aux) introuvable(s).");

        return self::SUCCESS;
    }

    /**
     * Régénère une image depuis son original legacy.
     *
     * @return array{0: ?string, 1: bool} [nouveau base name, succès]
     */
    private function reprocess(ImageService $images, $public, string $folder, string $old, bool $applyWatermark, bool $dry): array
    {
        // Le base name legacy est le chemin relatif de l'original sur le disque public.
        if (! $public->exists($old)) {
            return [null, false];
        }

        if ($dry) {
            return ['(régénéré)', true];
        }

        $srcPath = $public->path($old);
        $file = new UploadedFile($srcPath, basename($old), null, null, true);

        $new = $images->process($file, $folder, $applyWatermark);

        if (! $new) {
            return [null, false];
        }

        // Nettoyage des anciens dérivés mal nommés.
        $images->delete($old, $folder);

        return [$new, true];
    }

    /** À régénérer si le base name n'est pas déjà un slug propre. */
    private function needsReprocess(?string $base): bool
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
}
