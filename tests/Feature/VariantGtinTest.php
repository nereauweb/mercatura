<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ImportLog;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\Connectors\ConnectorCommand;
use Database\Seeders\CoreSeeder;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Support\CustomizationFixture;
use Tests\TestCase;

/** From the normalized layer to the page: products_variants.gtin and the `gtin` of the structured data. */
final class VariantGtinTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_structured_data_carry_a_valid_code_and_omit_a_wrong_or_missing_one(): void
    {
        $this->seed(CoreSeeder::class);
        $f = CustomizationFixture::create();
        $url = '/prodotti/'.$f->product->slug.'/'.$f->a->sku;

        $f->a->forceFill(['gtin' => '4006381333931'])->save();
        $this->assertSame('4006381333931', $this->productData($url)['gtin']);

        foreach (['4006381333932', '', null] as $code) {
            $f->a->forceFill(['gtin' => $code])->save();
            $data = $this->productData($url);
            $this->assertArrayNotHasKey('gtin', $data);
            $this->assertArrayNotHasKey('identifier_exists', $data, 'a feed attribute, not schema.org');
            $this->assertSame($f->product->sku, $data['sku']);
        }
    }

    public function test_the_import_writes_the_code_on_new_and_known_variants(): void
    {
        Http::fake(['*' => Http::response('', 404)]);
        DB::table('normalized_products')->delete();
        $product = DB::table('normalized_products')->insertGetId(['source' => 'acme', 'source_id' => 'GT-1', 'last_seen_active' => now()]);
        $variant = DB::table('normalized_products_variants')->insertGetId(['product_id' => $product, 'source_id' => 'GT-1-A', 'gtin' => '4006381333931', 'name' => 'Penna', 'size' => 'M', 'last_seen_active' => now()]);

        Artisan::call('app:ProcessNormalizedProductData');
        $this->assertSame('4006381333931', ProductVariant::query()->where('source_sku', 'GT-1-A')->value('gtin'), 'new variant');

        // The nightly import updates a known product only in part: the code must follow all the same.
        ProductVariant::query()->where('source_sku', 'GT-1-A')->update(['active' => 1]);
        Product::query()->where('source_sku', 'GT-1')->update(['full_update' => 0]);
        DB::table('normalized_products_variants')->where('id', $variant)->update(['gtin' => '036000291452']);
        Artisan::call('app:ProcessNormalizedProductData');
        $this->assertSame('036000291452', ProductVariant::query()->where('source_sku', 'GT-1-A')->value('gtin'), 'known variant');
    }

    public function test_a_connector_does_not_store_wrong_codes_and_counts_them(): void
    {
        $command = new class extends ConnectorCommand
        {
            protected $signature = 'test:gtin';

            protected $context = 'test_gtin';

            /** @var list<string|null> */
            public array $stored = [];

            public function handle(): void
            {
                $this->import_id = 993;
                $this->stored = array_map(fn (?string $code): ?string => $this->gtin($code), ['4006381333931  ', '4006381333932', '805830203564', '', null]);
                $this->logInvalidGtins();
            }
        };
        $command->setLaravel($this->app);
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput));
        $command->handle();

        $this->assertSame(['4006381333931', null, null, null, null], $command->stored);
        $log = ImportLog::query()->where('import_id', '993')->sole();
        $this->assertSame(['gtin', 'warn', __('admin.imports.invalid_gtins', ['count' => 2])], [$log->event, $log->type, $log->message], 'a missing code is not a wrong one');
    }

    /** @return array<string, mixed> */
    private function productData(string $url): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', (string) $this->get($url)->assertOk()->getContent(), $blocks);
        $data = collect($blocks[1])->map(fn (string $json) => json_decode($json, true))->firstWhere('@type', 'Product');
        $this->assertIsArray($data);

        return $data;
    }
}
