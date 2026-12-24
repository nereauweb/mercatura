<?php

declare(strict_types=1);

namespace Tests\Feature\Customizations;

use App\Contracts\ImportConnector;
use App\Jobs\ImportCustomizationsJob;
use App\Models\Customizations\Customization;
use App\Models\ImportLog;
use App\Support\Connectors\BaseConnector;
use App\Support\Connectors\ConnectorCommand;
use App\Support\Connectors\ImportOutcome;
use App\Support\ImportConnectors;
use Database\Seeders\CoreSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\CustomizationFixture;
use Tests\TestCase;

/**
 * The cleanup after a customizations import counts its days supplier by
 * supplier, back from that supplier's last import on fresh files. On
 * 23/12/2026 an import limited to one supplier would have switched off the
 * 259.048 customizations of the other, last listed three days before.
 */
final class CleanupPerSupplierTest extends TestCase
{
    use DatabaseTransactions;

    public static bool $downloadFails = false;

    public static int $exitCode = 0;

    private CustomizationFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreSeeder::class);
        self::$downloadFails = false;
        self::$exitCode = 0;
        config(['mercatura.customizations.missing_days' => 3, 'mercatura.customizations.cleanup_days' => 90]);

        $registry = new ImportConnectors;
        foreach (['alfa', 'beta'] as $key) {
            $registry->register($this->connector($key));
            config(['mercatura.features.connectors.'.$key => true]);
            $this->app->make(Kernel::class)->registerCommand($this->download($key));
            $this->app->make(Kernel::class)->registerCommand($this->customizations($key));
        }
        $this->app->instance(ImportConnectors::class, $registry);

        // alfa: one row its feed still lists, one it dropped. beta: one row, last listed ten days ago.
        $this->f = CustomizationFixture::create();
        Customization::query()->whereKey($this->f->screenA->id)->update(['source' => 'alfa', 'pipeline' => 'listed', 'last_seen_at' => now()->subDays(10)]);
        Customization::query()->whereKey($this->f->embroideryA->id)->update(['source' => 'alfa', 'pipeline' => 'dropped', 'last_seen_at' => now()->subDays(10)]);
        Customization::query()->whereKey($this->f->screenB->id)->update(['source' => 'beta', 'pipeline' => 'dropped', 'last_seen_at' => now()->subDays(10)]);
    }

    public function test_an_import_limited_to_one_supplier_leaves_the_other_alone(): void
    {
        $this->run_job('alfa');

        $this->assertSame([true, false, true], $this->active(), 'alfa: listed stays, dropped goes; beta untouched');
        $this->assertNotNull(ImportOutcome::lastCustomizationsImport('alfa'));
        $this->assertNull(ImportOutcome::lastCustomizationsImport('beta'));
    }

    public function test_the_other_supplier_is_measured_from_its_own_last_import(): void
    {
        // beta was imported ten days ago, when it listed the row: nothing says the row is gone.
        $this->imported('beta', now()->subDays(10));
        $this->run_job('alfa');
        $this->assertTrue($this->active()[2]);

        // Even past the retention: a supplier not imported for months loses nothing.
        ImportLog::query()->where('event', ImportOutcome::EVENT_CUSTOMIZATIONS_IMPORTED)->where('ref', 'beta')->update(['created_at' => now()->subDays(100)]);
        Customization::query()->whereKey($this->f->screenB->id)->update(['last_seen_at' => now()->subDays(100)]);
        $this->run_job('alfa');
        $this->assertTrue($this->active()[2]);
    }

    public function test_a_full_import_switches_off_what_each_supplier_dropped(): void
    {
        Artisan::call('app:import', ['--process-product-data' => 'false', '--process-customization-data' => 'true']);
        $this->assertSame([true, false, false], $this->active());
    }

    public function test_an_import_on_old_files_does_not_count(): void
    {
        self::$downloadFails = true;
        Artisan::call('app:import', ['--process-product-data' => 'false', '--process-customization-data' => 'true']);

        $this->assertSame('warn', ImportLog::query()->where('context', 'full_import')->where('event', 'end')->latest('id')->firstOrFail()->type);
        $this->assertSame([true, true, false], $this->active(), 'alfa worked on old files: its dropped row stays; beta was downloaded');
        $this->assertNull(ImportOutcome::lastCustomizationsImport('alfa'));
    }

    public function test_a_failed_command_or_a_run_without_download_does_not_count(): void
    {
        self::$exitCode = 1;
        $this->run_job('alfa');
        $this->assertSame([true, true, true], $this->active(), 'the command ended with an error');
        Artisan::call('app:import', ['--process-product-data' => 'false', '--process-customization-data' => 'true']);
        $this->assertSame([true, true, false], $this->active(), 'the same through app:import; beta did import');
        Customization::query()->whereKey($this->f->screenB->id)->update(['active' => true, 'last_seen_at' => now()]);

        self::$exitCode = 0;
        $this->run_job('alfa', download: false);
        $this->assertSame([true, true, true], $this->active(), 'nothing was downloaded');
    }

    private function run_job(string $source, bool $download = true): void
    {
        (new ImportCustomizationsJob(['process_source' => $source, 'download_data' => $download]))->handle();
    }

    /** @return list<bool> alfa listed, alfa dropped, beta dropped */
    private function active(): array
    {
        return array_map(fn (Customization $c): bool => (bool) Customization::query()->findOrFail($c->id)->active, [$this->f->screenA, $this->f->embroideryA, $this->f->screenB]);
    }

    private function imported(string $connector, \DateTimeInterface $at): void
    {
        $log = ImportLog::query()->create(['import_id' => 'x', 'context' => 'test', 'type' => 'success', 'event' => ImportOutcome::EVENT_CUSTOMIZATIONS_IMPORTED, 'message' => 'x', 'ref_type' => 'connector', 'ref' => $connector]);
        ImportLog::query()->whereKey($log->id)->update(['created_at' => $at]);
    }

    private function connector(string $key): BaseConnector
    {
        return new class($key) extends BaseConnector
        {
            public function __construct(private readonly string $name) {}

            public function key(): string
            {
                return $this->name;
            }

            public function label(): string
            {
                return ucfirst($this->name);
            }

            public function commands(string $stage): array
            {
                return match ($stage) {
                    ImportConnector::STAGE_DOWNLOAD => [$this->name.':download'],
                    ImportConnector::STAGE_CUSTOMIZATIONS => [$this->name.':customizations'],
                    default => [],
                };
            }
        };
    }

    private function download(string $key): ConnectorCommand
    {
        return new class($key) extends ConnectorCommand
        {
            public function __construct(string $key)
            {
                $this->signature = $key.':download {import_id?}';
                $this->connector = $key;
                $this->context = 'raw_'.$key;
                parent::__construct();
            }

            public function handle(): void
            {
                $this->import_id = $this->argument('import_id');
                if ($this->connector === 'alfa' && CleanupPerSupplierTest::$downloadFails) {
                    $this->downloadFailed('alfa.json', time(), 'HTTP 401');
                }
            }
        };
    }

    private function customizations(string $key): ConnectorCommand
    {
        return new class($key) extends ConnectorCommand
        {
            public function __construct(string $key)
            {
                $this->signature = $key.':customizations {import_id?}';
                $this->connector = $key;
                parent::__construct();
            }

            public function handle(): int
            {
                Customization::query()->where('source', $this->connector)->where('pipeline', 'listed')->update(['last_seen_at' => now(), 'active' => true]);

                return $this->connector === 'alfa' ? CleanupPerSupplierTest::$exitCode : self::SUCCESS;
            }
        };
    }
}
