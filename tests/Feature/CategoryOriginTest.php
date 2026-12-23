<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Catalog\SyncProductCategories;
use App\Enums\CategoryOrigin;
use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Filament\Resources\Categories\RelationManagers\ProductsRelationManager;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Category;
use App\Models\CategoryImportAlias;
use App\Models\Product;
use App\Models\User;
use App\Support\Connectors\ImportFlags;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** category_product.origin: "Aggiorna categorie" moves what the import assigned and never what a person chose. */
final class CategoryOriginTest extends TestCase
{
    use DatabaseTransactions;

    private Category $root;

    private Category $old;

    private Category $new;

    private Category $byHand;

    private CategoryImportAlias $alias;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = Category::query()->create(['name' => 'Radice', 'slug' => 'origine-radice', 'active' => 1]);
        [$this->old, $this->new, $this->byHand] = array_map(
            fn (string $name): Category => Category::query()->create(['parent_id' => $this->root->id, 'name' => $name, 'slug' => 'origine-'.$name, 'active' => 1]),
            ['Vecchia', 'Nuova', 'Amano'],
        );
        DB::table('normalized_products')->delete();
        $this->alias = CategoryImportAlias::query()->create(['source' => 'acme', 'parent_category_ref' => 'Office', 'category_ref' => 'Pens', 'category_id' => $this->new->id]);
    }

    public function test_the_flag_moves_imported_rows_and_leaves_a_product_with_a_manual_row_alone(): void
    {
        $imported = $this->product('ORG-1', [$this->old->id => 'import', $this->root->id => 'import']);
        $manual = $this->product('ORG-2', [$this->byHand->id => 'manual', $this->root->id => 'manual']);
        $mixed = $this->product('ORG-3', [$this->old->id => 'import', $this->root->id => 'import', $this->byHand->id => 'manual']);
        DB::table('category_product')->where('product_id', $imported->id)->where('category_id', $this->root->id)->update(['position' => 7]);

        $this->import(updateCategories: true);

        $this->assertSame([$this->root->id => 'import', $this->new->id => 'import'], $this->rows($imported));
        $this->assertSame(7, (int) DB::table('category_product')->where('product_id', $imported->id)->where('category_id', $this->root->id)->value('position'), 'a row that is still right keeps its position');
        $this->assertSame([$this->root->id => 'manual', $this->byHand->id => 'manual'], $this->rows($manual));
        $this->assertSame([$this->root->id => 'import', $this->old->id => 'import', $this->byHand->id => 'manual'], $this->rows($mixed), 'nothing added, nothing lost');
    }

    public function test_the_flag_keeps_the_current_category_when_the_alias_is_not_mapped_or_missing(): void
    {
        $product = $this->product('ORG-4', [$this->old->id => 'import', $this->root->id => 'import']);
        $before = $this->rows($product);

        $this->alias->update(['category_id' => null]);
        $this->import(updateCategories: true);
        $this->assertSame($before, $this->rows($product), 'alias not mapped');

        $this->alias->delete();
        $this->import(updateCategories: true);
        $this->assertSame($before, $this->rows($product), 'alias not there yet');

        DB::table('normalized_products')->update(['category' => null]);
        $this->import(updateCategories: true);
        $this->assertSame($before, $this->rows($product), 'no category from the supplier');
    }

    public function test_a_new_product_gets_the_alias_category_as_imported(): void
    {
        $this->normalized('ORG-5');
        $this->import(updateCategories: false);

        $product = Product::query()->where('source', 'acme')->where('source_sku', 'ORG-5')->firstOrFail();
        $this->assertSame([$this->root->id => 'import', $this->new->id => 'import'], $this->rows($product));
    }

    public function test_without_the_flag_nothing_moves(): void
    {
        $product = $this->product('ORG-6', [$this->old->id => 'import', $this->root->id => 'import']);
        $this->import(updateCategories: false);
        $this->assertSame([$this->root->id => 'import', $this->old->id => 'import'], $this->rows($product));
    }

    public function test_a_choice_in_the_admin_is_manual_and_an_unchanged_save_is_not_a_choice(): void
    {
        $product = $this->product('ORG-7', [$this->old->id => 'import', $this->root->id => 'import']);
        $action = app(SyncProductCategories::class);

        $action->handle($product, [$this->old->id]);
        $this->assertSame([$this->root->id => 'import', $this->old->id => 'import'], $this->rows($product), 'same categories: same origins');

        $action->handle($product, [$this->byHand->id], replace: false);
        $this->assertSame(CategoryOrigin::Manual->value, $this->rows($product)[$this->byHand->id], 'bulk assignment');

        $action->handle($product, [$this->old->id]);
        $this->assertSame([$this->root->id => 'manual', $this->old->id => 'manual'], $this->rows($product), 'the whole list is now a person\'s');
    }

    public function test_a_category_moved_under_another_parent_does_not_turn_the_product_manual(): void
    {
        $product = $this->product('ORG-12', [$this->old->id => 'import', $this->root->id => 'import']);
        $elsewhere = Category::query()->create(['name' => 'Altra radice', 'slug' => 'origine-altra', 'active' => 1]);
        $this->old->update(['parent_id' => $elsewhere->id]);

        app(SyncProductCategories::class)->handle($product, [$this->old->id, $this->root->id]);
        $this->assertSame([$this->root->id => 'import', $this->old->id => 'import'], $this->rows($product), 'only the name was edited');

        app(SyncProductCategories::class)->handle($product, [$this->root->id]);
        $this->assertSame([$this->root->id => 'manual'], $this->rows($product), 'the category was unticked');
    }

    public function test_the_origin_is_visible_from_both_sides_of_the_relation(): void
    {
        $this->seed(CoreSeeder::class);
        $admin = User::query()->create(['name' => 'Admin', 'email' => 'origin-admin@example.com', 'password' => Hash::make('password')]);
        $admin->assignRole('admin');
        $this->actingAs($admin);
        $product = $this->product('ORG-8', [$this->old->id => 'import', $this->byHand->id => 'manual']);

        Livewire::test(ProductsRelationManager::class, ['ownerRecord' => $this->old, 'pageClass' => EditCategory::class])
            ->assertCanSeeTableRecords([$product])->assertTableColumnStateSet('origin', CategoryOrigin::Import, $product);
        Livewire::test(ProductsRelationManager::class, ['ownerRecord' => $this->byHand, 'pageClass' => EditCategory::class])
            ->assertTableColumnStateSet('origin', CategoryOrigin::Manual, $product);
        Livewire::test(EditProduct::class, ['record' => $product->id])->assertSee('Vecchia (import)')->assertSee('Amano (manuale)');
    }

    /** The migration on rows written before the column existed. */
    public function test_existing_rows_are_classified_by_the_current_alias(): void
    {
        $asAlias = $this->product('ORG-9', [$this->new->id => 'manual', $this->root->id => 'manual']);
        $moved = $this->product('ORG-10', [$this->byHand->id => 'manual', $this->root->id => 'manual']);
        $noFeed = Product::query()->create(['sku' => 'ORG-11', 'source' => 'own', 'source_sku' => 'ORG-11', 'name' => 'Proprio', 'slug' => 'org-11', 'active' => 1]);
        $noFeed->categories()->attach($this->new->id);

        $sql = (string) file_get_contents(database_path('migrations/2026_12_23_000001_mercatura_category_origin.php'));
        $this->assertSame(1, preg_match("/<<<'SQL'\n(.*?)\n\s*SQL\)/s", $sql, $m));
        DB::statement($m[1]);

        $this->assertSame([$this->root->id => 'import', $this->new->id => 'import'], $this->rows($asAlias));
        $this->assertSame([$this->root->id => 'import', $this->byHand->id => 'manual'], $this->rows($moved), 'row by row: the parent is the alias\'s too');
        $this->assertSame([$this->new->id => 'manual'], $this->rows($noFeed));
    }

    /** @param  array<int, string>  $categories */
    private function product(string $sku, array $categories): Product
    {
        $this->normalized($sku);
        $product = Product::query()->create(['sku' => $sku, 'source' => 'acme', 'source_sku' => $sku, 'name' => $sku, 'slug' => strtolower($sku), 'active' => 1]);
        foreach ($categories as $id => $origin) {
            $product->categories()->attach($id, ['origin' => $origin]);
        }

        return $product;
    }

    private function normalized(string $sku): void
    {
        DB::table('normalized_products')->insert(['source' => 'acme', 'source_id' => $sku, 'parent_category' => 'Office', 'category' => 'Pens', 'last_seen_active' => now()]);
    }

    private function import(bool $updateCategories): void
    {
        ImportFlags::forget();
        $command = new class extends \App\Console\Commands\ProcessNormalizedProductData
        {
            protected $signature = 'test:process {import_id?}';

            public static bool $flag = false;

            protected function initialize(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): void
            {
                parent::initialize($input, $output);
                $this->update_categories = self::$flag;
            }
        };
        $command::$flag = $updateCategories;
        $command->setLaravel($this->app);
        $command->run(new \Symfony\Component\Console\Input\ArrayInput([]), new \Symfony\Component\Console\Output\NullOutput);
    }

    /** @return array<int, string> category id => origin, in id order */
    private function rows(Product $product): array
    {
        return DB::table('category_product')->where('product_id', $product->id)->orderBy('category_id')->pluck('origin', 'category_id')->all();
    }
}
