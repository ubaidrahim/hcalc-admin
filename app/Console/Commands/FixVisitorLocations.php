<?php

namespace App\Console\Commands;

use App\Models\Visitor;
use Illuminate\Console\Command;

class FixVisitorLocations extends Command
{
    protected $signature = 'visitors:fix-locations
                            {--dry-run : Show what would change without saving}';

    protected $description = 'Re-resolve city/country for visitors saved with the GeoIP default location (New Haven, United States)';

    public function handle(): int
    {
        $dryRun = $this->option('dry-run');

        $query = Visitor::where('city', 'New Haven')
            ->where('country', 'United States')
            ->whereNotNull('ip');

        $total = $query->count();

        if ($total === 0) {
            $this->info('No visitors with the default location found.');
            return self::SUCCESS;
        }

        $this->info(($dryRun ? '[DRY RUN] ' : '') . "Found {$total} visitor(s) to re-check.");

        $updated = 0;
        $cleared = 0;
        $bar = $this->output->createProgressBar($total);

        $query->chunkById(200, function ($visitors) use ($dryRun, &$updated, &$cleared, $bar) {
            foreach ($visitors as $visitor) {
                try {
                    $location = geoip($visitor->ip);
                    $isDefault = (bool) $location->default;
                } catch (\Throwable $e) {
                    $isDefault = true;
                }

                if ($isDefault) {
                    // Still unresolvable (private IP, etc.) - don't keep the fake value.
                    $city = null;
                    $country = null;
                    $cleared++;
                } else {
                    $city = $location->city ?: null;
                    $country = $location->country ?: null;
                    $updated++;
                }

                if ($dryRun) {
                    $this->newLine();
                    $this->line("  #{$visitor->id} {$visitor->ip} -> " . ($city ?? 'NULL') . ', ' . ($country ?? 'NULL'));
                } else {
                    $visitor->forceFill(['city' => $city, 'country' => $country])->saveQuietly();
                }

                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine(2);

        $this->info(($dryRun ? '[DRY RUN] Would update' : 'Updated') . " {$updated} visitor(s) with a resolved location.");
        $this->info(($dryRun ? '[DRY RUN] Would clear' : 'Cleared') . " {$cleared} visitor(s) that still could not be resolved.");

        return self::SUCCESS;
    }
}
