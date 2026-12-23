<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ImportConnector;
use App\Contracts\MessageForwarder;
use App\Filament\Widgets\ImportRunsWidget;
use App\Jobs\ImportProductsJob;
use App\Models\ImportLog;
use App\Models\User;
use App\Support\Connectors\BaseConnector;
use App\Support\Connectors\ConnectorCommand;
use App\Support\Connectors\ImportOutcome;
use App\Support\ImportConnectors;
use App\Support\Reports\ForwardedReport;
use Database\Seeders\CoreSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** A run that fell back on old supplier files closes as a warning and is reported once, on the installation's own channel. */
final class ImportOutcomeTest extends TestCase
{
    use DatabaseTransactions;

    /** @var list<ForwardedReport> */
    public static array $sent = [];

    public static bool $failing = true;

    protected function setUp(): void
    {
        parent::setUp();
        self::$sent = [];
        self::$failing = true;
        $this->app->make(Kernel::class)->registerCommand(new class extends ConnectorCommand
        {
            protected $signature = 'acme:download {import_id?}';

            protected ?string $connector = 'acme';

            protected $context = 'raw_acme';

            public function handle(): void
            {
                $this->import_id = $this->argument('import_id');
                if (ImportOutcomeTest::$failing) {
                    $this->downloadFailed('acme_products.json', strtotime('2026-12-22 03:01:00'), 'HTTP 401');
                    $this->downloadFailed('acme_prices.json', null, 'ConnectionException');
                }
                $this->logEnd('Scaricamento finito');
            }
        });
        $connectors = $this->app->make(ImportConnectors::class);
        foreach ($connectors->all() as $connector) {
            config(['mercatura.features.connectors.'.$connector->key() => false]);
        }
        $connectors->register(new class extends BaseConnector
        {
            public function key(): string
            {
                return 'acme';
            }

            public function label(): string
            {
                return 'Acme';
            }

            public function commands(string $stage): array
            {
                return $stage === ImportConnector::STAGE_DOWNLOAD ? ['acme:download'] : [];
            }
        });
        config(['mercatura.features.connectors.acme' => true]);
    }

    public function test_a_run_with_failed_downloads_closes_as_a_warning_and_is_reported_once(): void
    {
        $this->forwarder();
        (new ImportProductsJob(['process_product_data' => false]))->handle();

        $command = ImportLog::query()->where('context', 'raw_acme')->where('event', 'end')->latest('id')->firstOrFail();
        $this->assertSame('warn', $command->type);

        $end = ImportLog::query()->where('context', 'job_import_products')->where('event', 'end')->latest('id')->firstOrFail();
        $this->assertSame('warn', $end->type, 'never "success" on old data');
        $this->assertStringContainsString('acme_products.json (HTTP 401, dati del 22/12/2026 03:01)', $end->message);
        $this->assertStringContainsString('acme_prices.json (ConnectionException, nessun dato precedente)', $end->message);

        $this->assertCount(1, self::$sent, 'one report per run, not one per file');
        $this->assertStringContainsString('2 file', self::$sent[0]->title);
        $this->assertStringContainsString('acme_products.json (HTTP 401, dati del 22/12/2026 03:01)', self::$sent[0]->description);
        $this->assertSame(config('emails.technical'), self::$sent[0]->reporter['email'], 'the installation reports, not a person');
    }

    public function test_a_clean_run_is_a_success_and_reports_nothing(): void
    {
        self::$failing = false;
        $this->forwarder();
        Artisan::call('app:import', ['--process-product-data' => 'false']);

        $this->assertSame('success', ImportLog::query()->where('context', 'full_import')->where('event', 'end')->latest('id')->firstOrFail()->type);
        $this->assertSame([], self::$sent);
    }

    public function test_the_command_closes_as_a_warning_with_no_channel_or_a_broken_one(): void
    {
        config(['mercatura.providers.message_forwarder' => 'null']);
        Artisan::call('app:import', ['--process-product-data' => 'false']);
        $end = ImportLog::query()->where('context', 'full_import')->where('event', 'end')->latest('id')->firstOrFail();
        $this->assertSame('warn', $end->type);
        $this->assertSame(__('admin.imports.outcome.not_reported'), ImportLog::query()->where('import_id', $end->import_id)->where('event', 'report')->value('message'));

        $this->forwarder(broken: true);
        $this->assertSame(__('admin.imports.outcome.report_failed'), ImportOutcome::of($end->import_id)->report($this->app->make(MessageForwarder::class)));
    }

    public function test_the_import_page_shows_the_outcome_of_each_run(): void
    {
        $this->seed(CoreSeeder::class);
        $admin = User::query()->create(['name' => 'Admin', 'email' => 'outcome-admin@example.com', 'password' => Hash::make('password')]);
        $admin->assignRole('admin');
        $this->actingAs($admin);
        Artisan::call('app:import', ['--process-product-data' => 'false']);

        Livewire::test(ImportRunsWidget::class)->assertSee(__('admin.imports.outcome.warn'));
    }

    private function forwarder(bool $broken = false): void
    {
        $this->app->instance(MessageForwarder::class, new class($broken) implements MessageForwarder
        {
            public function __construct(private readonly bool $broken) {}

            public function isAvailable(): bool
            {
                return true;
            }

            public function label(): string
            {
                return 'Helpdesk';
            }

            public function forward(ForwardedReport $report): string
            {
                if ($this->broken) {
                    throw new RuntimeException('down');
                }
                ImportOutcomeTest::$sent[] = $report;

                return 'T-1';
            }
        });
    }
}
