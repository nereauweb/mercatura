<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Customizations\Customization;
use App\Models\Customizations\CustomizationArea;
use App\Models\Customizations\CustomizationOption;
use App\Models\Customizations\CustomizationTier;
use App\Support\Connectors\CustomizationPipeline;
use App\Support\Connectors\ImportOutcome;
use App\Support\ImportConnectors;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * After a customizations import: switch off the customizations of live
 * pipelines the supplier stopped listing, drop those not listed for `--days`
 * (default from config, 90; the foreign keys cascade to areas, options and
 * tiers), then any orphaned child rows. Runs in chunks.
 *
 * Both periods are counted, supplier by supplier, back from its last
 * customizations import made on fresh files (ImportOutcome), not from today:
 * a row is missing only if an import that should have listed it did not. A
 * supplier left out of the run, refused at download or never recorded has
 * nothing switched off and nothing deleted.
 */
final class CleanupCustomizations extends Command
{
    protected $signature = 'cleanup:customizations {--days= : Retention in days before the supplier\'s last import (default: mercatura.customizations.cleanup_days)} {--dry-run : Report without deleting}';

    protected $description = 'Delete customizations no import has touched for the retention period, and orphaned child rows';

    public function handle(): int
    {
        $days = $this->option('days') !== null ? (int) $this->option('days') : (int) config('mercatura.customizations.cleanup_days', 90);
        $dryRun = (bool) $this->option('dry-run');
        $this->info(sprintf('Customizations cleanup: retention %d days, %s', $days, $dryRun ? 'dry run' : 'live'));

        $imports = $this->lastImports();
        $this->reconcile($imports, $dryRun);

        // Only what an import may delete: unlocked rows of connector sources, live pipelines,
        // not listed by the source for the retention period (0 = never delete).
        $stale = $this->notListedSince($this->importable(), $imports, $days);
        $count = $days > 0 ? (clone $stale)->count() : 0;
        $this->line("Stale customizations: {$count}");
        if ($count > 0 && ! $dryRun) {
            $deleted = 0;
            (clone $stale)->select(['id', 'source', 'source_product_sku'])->chunkById(500, function ($rows) use (&$deleted): void {
                $deleted += Customization::query()->whereIn('id', $rows->pluck('id'))->delete();
            });
            $this->line("Deleted: {$deleted}");
        }

        $orphans = [
            'areas' => CustomizationArea::query()->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('customizations')->whereColumn('customizations.id', 'customization_areas.parent_id')),
            'options' => CustomizationOption::query()->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('customization_areas')->whereColumn('customization_areas.id', 'customization_options.parent_id')),
            'tiers' => CustomizationTier::query()->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('customization_options')->whereColumn('customization_options.id', 'customization_tiers.parent_id')),
        ];
        foreach ($orphans as $name => $query) {
            $orphanCount = (clone $query)->count();
            $this->line("Orphaned {$name}: {$orphanCount}");
            if ($orphanCount > 0 && ! $dryRun) {
                $query->delete();
            }
        }

        return self::SUCCESS;
    }

    /**
     * The last import of fresh customizations of each registered supplier.
     *
     * @return list<array{sources: list<string>, at: Carbon}>
     */
    private function lastImports(): array
    {
        $imports = [];
        foreach (app(ImportConnectors::class)->all() as $connector) {
            $at = ImportOutcome::lastCustomizationsImport($connector->key());
            $this->line($connector->label().': '.($at !== null ? 'last customizations import on fresh files '.$at->format('Y-m-d H:i:s') : 'no customizations import on fresh files recorded, left as it is'));
            if ($at !== null) {
                $imports[] = ['sources' => $connector->sourceValues(), 'at' => $at];
            }
        }

        return $imports;
    }

    /** @return Builder<Customization> */
    private function importable(): Builder
    {
        return CustomizationPipeline::apply(Customization::query()->importable(), false);
    }

    /**
     * Rows last listed more than $days before their own supplier's last import.
     *
     * @param  Builder<Customization>  $query
     * @param  list<array{sources: list<string>, at: Carbon}>  $imports
     * @return Builder<Customization>
     */
    private function notListedSince(Builder $query, array $imports, int $days): Builder
    {
        return $query->where(function (Builder $any) use ($imports, $days): void {
            $any->whereRaw('0 = 1');
            foreach ($imports as ['sources' => $sources, 'at' => $at]) {
                $cutoff = $at->copy()->subDays($days);
                $any->orWhere(fn (Builder $q) => $q->whereIn('source', $sources)
                    ->where(fn (Builder $seen) => $seen->where('last_seen_at', '<', $cutoff)->orWhere(fn (Builder $never) => $never->whereNull('last_seen_at')->where('updated_at', '<', $cutoff))));
            }
        });
    }

    /**
     * Lifecycle (docs/03_CUSTOMIZATIONS.md §7): a live-pipeline row the source
     * stopped listing for missing_days is switched off; one listed again is
     * switched back on. Manual and locked rows are never touched.
     *
     * @param  list<array{sources: list<string>, at: Carbon}>  $imports
     */
    private function reconcile(array $imports, bool $dryRun): void
    {
        $missingDays = (int) config('mercatura.customizations.missing_days', 3);

        $toDeactivate = $this->notListedSince($this->importable()->where('active', true), $imports, $missingDays);
        $toReactivate = $this->importable()->where('active', false)->where(function (Builder $any) use ($imports, $missingDays): void {
            $any->whereRaw('0 = 1');
            foreach ($imports as ['sources' => $sources, 'at' => $at]) {
                $any->orWhere(fn (Builder $q) => $q->whereIn('source', $sources)->where('last_seen_at', '>=', $at->copy()->subDays($missingDays)));
            }
        });

        $deactivate = (clone $toDeactivate)->count();
        $reactivate = (clone $toReactivate)->count();
        $this->line("Not listed by the source for {$missingDays} days, to deactivate: {$deactivate}");
        $this->line("Listed again, to reactivate: {$reactivate}");
        if (! $dryRun) {
            // updated_at keeps meaning "last data change": the switch is not one.
            if ($deactivate > 0) {
                $toDeactivate->update(['active' => false, 'updated_at' => DB::raw('`updated_at`')]);
            }
            if ($reactivate > 0) {
                $toReactivate->update(['active' => true, 'updated_at' => DB::raw('`updated_at`')]);
            }
        }
    }
}
