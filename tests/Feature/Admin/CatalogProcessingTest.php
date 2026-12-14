<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\CatalogProcessing;
use App\Jobs\ProcessCatalog;
use App\Models\Brand;
use App\Models\Catalog;
use App\Models\CatalogProcessingBatch;
use App\Models\CatalogProcessingItem;
use App\Models\CatalogProcessingRun;
use App\Models\Color;
use App\Models\ColorImage;
use App\Models\ItemMainGroup;
use App\Models\OrderSheetType;
use App\Models\Product;
use App\Models\Season;
use App\Models\SizeRange;
use App\Models\User;
use App\Services\Catalogs\CatalogCleanup;
use App\Services\Catalogs\CatalogImageUrlChecker;
use App\Services\Catalogs\CatalogProcessor;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CatalogProcessingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Catalog $catalog;

    private CatalogProcessingBatch $batch;

    private Product $product;

    private Color $color;

    private CatalogProcessor $processor;

    private string $publicRoot;

    private string $temporaryRoot;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        // OneDrive gives workspace directories read-only attributes on Windows.
        // Real deletion tests need independent, disposable private/public roots.
        $this->temporaryRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'preorder-catalog-tests-'.bin2hex(random_bytes(8));
        Storage::set('local', Storage::build(['driver' => 'local', 'root' => $this->temporaryRoot.'/private', 'throw' => true]));
        $this->publicRoot = $this->temporaryRoot.'/public';
        File::makeDirectory($this->publicRoot, 0755, true);
        app()->usePublicPath($this->publicRoot);
        Queue::fake();
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($this->admin);
        $season = Season::create(['code' => 'W27', 'name' => 'Tél', 'active' => true]);
        $brand = Brand::create(['code' => 'HT', 'name' => 'Heavy Tools', 'active' => true]);
        $sheet = OrderSheetType::create(['code' => 'B', 'name' => 'Táska', 'active' => true]);
        $group = ItemMainGroup::create(['code' => 'B10', 'name' => 'Táska', 'active' => true]);
        $size = SizeRange::create(['code' => 'ONE', 'name_hu' => 'One size', 'active' => true]);
        $this->catalog = Catalog::create(['season_id' => $season->id, 'brand_id' => $brand->id,
            'order_sheet_type_id' => $sheet->id, 'name' => 'Téli katalógus', 'image_folder' => 'old-folder', 'page_offset' => 0]);
        $this->product = Product::create(['season_id' => $season->id, 'brand_id' => $brand->id,
            'order_sheet_type_id' => $sheet->id, 'item_main_group_id' => $group->id, 'size_range_id' => $size->id,
            'model_code' => 'B10-024W27', 'name_hu' => 'EMIRO', 'catalog_page' => 2, 'catalog_sort' => 10,
            'active' => true, 'visible_to_partners' => false]);
        $this->color = Color::create(['product_id' => $this->product->id, 'code' => '01', 'name_hu' => 'BLACK', 'active' => true]);
        $this->processor = app(CatalogProcessor::class);
        $this->batch = $this->processor->createBatch($this->admin, $this->catalog, $this->pdf(), [], null);
    }

    protected function tearDown(): void
    {
        // A simulated filesystem failure must not intercept test-fixture cleanup.
        File::swap(new Filesystem);
        File::deleteDirectory($this->temporaryRoot);
        parent::tearDown();
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('source.pdf', "%PDF-1.4\n%%EOF\n");
    }

    private function ready(string $operation = 'metadata'): CatalogProcessingRun
    {
        return $this->batch->runs()->create(['created_by' => $this->admin->id, 'operation' => $operation,
            'status' => 'ready', 'settings' => ['dpi' => 150]]);
    }

    private function proposal(CatalogProcessingRun $run, array $overrides = []): CatalogProcessingItem
    {
        return $run->items()->create(array_replace(['kind' => 'metadata', 'product_id' => $this->product->id,
            'label' => 'EMIRO', 'state' => 'proposed', 'before' => ['catalog_page' => 2, 'catalog_sort' => 10],
            'proposal' => ['catalog_page' => 4, 'catalog_sort' => 20], 'evidence' => ['hits' => [], 'note' => '']], $overrides));
    }

    private function apply(CatalogProcessingRun $run, array $ids): void
    {
        $this->processor->requestApply($this->admin, $run, $ids);
        $this->processor->apply($run->fresh());
    }

    private function uncertainPhoto(CatalogProcessingRun $run, int $ordinal = 0, array $overrides = []): CatalogProcessingItem
    {
        $name = 'photo-'.$ordinal.'.jpg';
        $file = $this->processor->artifact($run, $name);
        $upload = UploadedFile::fake()->image($name, 20, 20);
        File::copy($upload->getRealPath(), $file);

        return $this->proposal($run, array_replace(['kind' => 'photos', 'state' => 'missing',
            'label' => 'Uncertain photo '.$ordinal, 'color_id' => $this->color->id, 'before' => [],
            'proposal' => ['product_id' => $this->product->id, 'color_id' => $this->color->id,
                'ordinal' => $ordinal, 'filename' => 'B10024W27_BLACK'.($ordinal ? '_'.$ordinal : '').'.jpg'],
            'evidence' => ['source' => ['name' => $name], 'method' => 'visual_review', 'score' => 42,
                'publish_file' => $name, 'publish_sha256' => hash_file('sha256', $file),
                'preview_file' => $name, 'candidates' => [], 'note' => 'Weak suggestion']], $overrides));
    }

    private function publishedPhotoScenario(bool $withUrl = true): array
    {
        $run = $this->ready('photos');
        $photo = $this->uncertainPhoto($run, 0, ['state' => 'proposed']);
        $this->apply($run, [$photo->id]);
        $urlRun = null;
        if ($withUrl) {
            $urlRun = $this->processor->start($this->admin, $this->batch, 'urls');
            $this->processor->execute($urlRun);
            $this->apply($urlRun->fresh(), $urlRun->items()->where('state', 'proposed')->pluck('id')->all());
        }
        $other = $this->product->replicate();
        $other->model_code = 'B99999W27';
        $other->name_hu = 'ZZZ MODEL';
        $other->save();
        $color = Color::create(['product_id' => $other->id, 'code' => '02', 'name_hu' => 'NAVY', 'active' => true]);

        return [$run->fresh(), $photo->fresh(), $other, $color, $urlRun?->fresh()];
    }

    private function reassignmentValues(Product $product, Color $color): array
    {
        return ['product_id' => $product->id, 'color_id' => $color->id, 'ordinal' => 0, 'confirm_reassignment' => true];
    }

    public function test_applied_photo_can_be_reassigned_with_master_urls_and_history_without_deleting_other_images(): void
    {
        [$run, $photo, $other, $color, $oldUrls] = $this->publishedPhotoScenario();
        $oldPath = public_path($photo->applied['image_url']);
        $oldHash = hash_file('sha256', $oldPath);
        $extra = ColorImage::create(['product_id' => $this->product->id, 'color_id' => $this->color->id, 'sort_order' => 4,
            'image_url' => 'color-images/untouched.jpg', 'active' => true]);
        $replacement = $this->processor->reassignPhoto($this->admin, $photo, $this->reassignmentValues($other, $color),
            $this->processor->photoReassignmentVersion($photo));
        $this->assertSame('superseded', $photo->fresh()->state);
        $this->assertSame('applied', $replacement->state);
        $this->assertSame($other->id, $replacement->product_id);
        $this->assertSame($replacement->id, $photo->fresh()->evidence['reassigned_to_photo']);
        $this->assertDatabaseMissing('color_images', ['product_id' => $this->product->id, 'image_url' => $photo->applied['image_url']]);
        $this->assertDatabaseHas('color_images', ['product_id' => $other->id, 'color_id' => $color->id, 'sort_order' => 1, 'image_url' => $replacement->applied['image_url']]);
        $this->assertSame('color-images/untouched.jpg', $extra->fresh()->image_url);
        $this->assertSame($oldHash, hash_file('sha256', $oldPath));
        $this->assertSame($oldHash, hash_file('sha256', public_path($replacement->applied['image_url'])));
        $this->assertSame('superseded', $oldUrls->items()->first()->state);
        $this->assertFalse($photo->fresh()->isUnassignedPhoto());
        $this->assertSame(0, $run->items()->unassignedPhotos()->count());
        $scan = $this->processor->start($this->admin, $this->batch, 'urls');
        $this->processor->execute($scan);
        $this->assertSame(0, $scan->items()->where('product_id', $this->product->id)->where('state', 'proposed')->count());
        $this->assertSame('unchanged', $scan->items()->where('product_id', $other->id)->first()->state);
    }

    public function test_photo_reassignment_restores_the_original_legacy_slot_if_the_old_link_replaced_one(): void
    {
        $legacy = ColorImage::create(['product_id' => $this->product->id, 'color_id' => $this->color->id,
            'image_url' => 'color-images/legacy.jpg', 'sort_order' => 1, 'active' => true]);
        [$run, $photo, $other, $color] = $this->publishedPhotoScenario();
        $this->assertSame($photo->applied['image_url'], $legacy->fresh()->image_url);
        $this->processor->reassignPhoto($this->admin, $photo, $this->reassignmentValues($other, $color), $this->processor->photoReassignmentVersion($photo));
        $this->assertSame('color-images/legacy.jpg', $legacy->fresh()->image_url);
        $this->assertDatabaseCount('color_images', 2);
    }

    public function test_reassignment_of_a_photo_only_package_still_requires_the_separate_url_step_and_survives_private_cleanup(): void
    {
        [$run, $photo, $other, $color] = $this->publishedPhotoScenario(false);
        app(CatalogCleanup::class)->clean($this->admin, $run);
        $replacement = $this->processor->reassignPhoto($this->admin, $photo, $this->reassignmentValues($other, $color), $this->processor->photoReassignmentVersion($photo));
        $this->assertDatabaseCount('color_images', 0);
        $this->assertFileExists(public_path($replacement->applied['image_url']));
        $this->assertSame('superseded', $photo->fresh()->state);
    }

    public function test_reassignment_is_confirmed_in_the_editor_and_rejects_stale_master_data(): void
    {
        [$run, $photo, $other, $color] = $this->publishedPhotoScenario();
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->call('editItem', $photo->id)->assertSet('editingAppliedPhoto', true)->assertSee('Áthelyezés alkalmazása')
            ->set('edit.product_id', $other->id)->set('edit.color_id', $color->id);
        $page->call('saveItem')->assertHasErrors(['edit.confirm_reassignment']);
        $this->assertSame('applied', $photo->fresh()->state);
        ColorImage::where('image_url', $photo->applied['image_url'])->update(['active' => false]);
        $page->set('edit.confirm_reassignment', true)->call('saveItem')->assertHasErrors(['catalog']);
        $this->assertSame('applied', $photo->fresh()->state);
        $page->call('closeEditor')->call('editItem', $photo->id)->set('edit.product_id', $other->id)->set('edit.color_id', $color->id)
            ->set('edit.confirm_reassignment', true)->call('saveItem')->assertHasErrors(['catalog']);
        // A later manual change must not be overwritten even after reopening the editor.
        $this->assertDatabaseHas('color_images', ['image_url' => $photo->applied['image_url'], 'active' => false]);
    }

    public function test_applied_photo_editor_can_complete_an_explicit_reassignment(): void
    {
        [$run, $photo, $other, $color] = $this->publishedPhotoScenario();
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)->call('editItem', $photo->id)
            ->set('edit.product_id', $other->id)->set('edit.color_id', $color->id)->set('edit.confirm_reassignment', true)
            ->call('saveItem')->assertHasNoErrors()->assertSet('isEditing', false)->assertSet('editingAppliedPhoto', false);
        $this->assertSame('superseded', $photo->fresh()->state);
        $this->assertDatabaseHas('color_images', ['product_id' => $other->id, 'color_id' => $color->id]);
    }

    public function test_reassignment_editor_suggests_the_first_free_target_image_slot(): void
    {
        [$run, $photo, $other, $color] = $this->publishedPhotoScenario();
        ColorImage::create(['product_id' => $other->id, 'color_id' => $color->id, 'sort_order' => 1,
            'image_url' => 'color-images/occupied.jpg', 'active' => true]);
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)->call('editItem', $photo->id)
            ->set('edit.product_id', $other->id)->set('edit.color_id', $color->id)->assertSet('edit.ordinal', 1)
            ->set('edit.confirm_reassignment', true)->call('saveItem')->assertHasNoErrors();
        $this->assertDatabaseHas('color_images', ['product_id' => $other->id, 'sort_order' => 1, 'image_url' => 'color-images/occupied.jpg']);
        $this->assertDatabaseHas('color_images', ['product_id' => $other->id, 'sort_order' => 2]);
    }

    public function test_failed_reassignment_rolls_back_old_links_and_photo_history_atomically(): void
    {
        [$run, $photo, $other, $color] = $this->publishedPhotoScenario();
        $version = $this->processor->photoReassignmentVersion($photo);
        $count = CatalogProcessingItem::count();
        $events = ColorImage::getEventDispatcher();
        ColorImage::setEventDispatcher(clone $events);
        try {
            ColorImage::creating(function () {
                throw new \RuntimeException('Simulated image write failure');
            });
            $this->processor->reassignPhoto($this->admin, $photo, $this->reassignmentValues($other, $color), $version);
            $this->fail('The simulated write must fail');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated image write failure', $e->getMessage());
        } finally {
            ColorImage::setEventDispatcher($events);
        }
        $this->assertSame('applied', $photo->fresh()->state);
        $this->assertSame($count, CatalogProcessingItem::count());
        $this->assertDatabaseHas('color_images', ['product_id' => $this->product->id, 'image_url' => $photo->applied['image_url']]);
        $this->assertDatabaseMissing('color_images', ['product_id' => $other->id]);
    }

    public function test_reassignment_refuses_an_occupied_target_and_does_not_replace_an_unrelated_photo(): void
    {
        [$run, $photo, $other, $color] = $this->publishedPhotoScenario();
        $occupied = ColorImage::create(['product_id' => $other->id, 'color_id' => $color->id, 'sort_order' => 1,
            'image_url' => 'color-images/occupied.jpg', 'active' => true]);
        try {
            $this->processor->reassignPhoto($this->admin, $photo, $this->reassignmentValues($other, $color), $this->processor->photoReassignmentVersion($photo));
            $this->fail('Occupied image slot must be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('edit.ordinal', $e->errors());
        }
        $this->assertSame('color-images/occupied.jpg', $occupied->fresh()->image_url);
        $this->assertSame('applied', $photo->fresh()->state);
        $this->assertDatabaseCount('color_images', 2);
    }

    public function test_reassignment_rechecks_apply_permission_and_rejects_a_modified_published_photo(): void
    {
        [$run, $photo, $other, $color] = $this->publishedPhotoScenario();
        $reviewer = User::factory()->create();
        $role = Role::findOrCreate('photo-reassignment-reviewer', 'web');
        $role->givePermissionTo('Process:Catalog');
        $reviewer->assignRole($role);
        try {
            $this->processor->reassignPhoto($reviewer, $photo, $this->reassignmentValues($other, $color), $this->processor->photoReassignmentVersion($photo));
            $this->fail('Review permission must not allow reassignment');
        } catch (AuthorizationException $e) {
            $this->assertNotNull($e);
        }
        File::put(public_path($photo->applied['image_url']), 'changed');
        try {
            $this->processor->reassignPhoto($this->admin, $photo, $this->reassignmentValues($other, $color), $this->processor->photoReassignmentVersion($photo));
            $this->fail('A modified published image must not be copied');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('catalog', $e->errors());
        }
        $this->assertSame('applied', $photo->fresh()->state);
    }

    public function test_photo_list_search_enter_binding_filters_color_and_target_filename_and_sorts_all_results(): void
    {
        $run = $this->ready('photos');
        $z = $this->uncertainPhoto($run, 0, ['label' => 'Zulu.jpg']);
        $a = $this->uncertainPhoto($run, 1, ['label' => 'Alpha.jpg']);
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->assertSeeHtml('wire:keydown.enter.prevent="applyFilters"')->call('sortItems', 'label')
            ->assertViewHas('items', fn ($items) => $items->pluck('id')->all() === [$a->id, $z->id])
            ->call('sortItems', 'label')->assertViewHas('items', fn ($items) => $items->pluck('id')->all() === [$z->id, $a->id])
            ->set('search', 'black')->call('applyFilters')->assertViewHas('items', fn ($items) => $items->total() === 2)
            ->set('search', 'black_1')->call('applyFilters')->assertViewHas('items', fn ($items) => $items->pluck('id')->all() === [$a->id])
            ->set('search', '%')->call('applyFilters')->assertViewHas('items', fn ($items) => $items->total() === 0);
        $page->set('search', '')->set('stateFilter', 'applied')->assertViewHas('items', fn ($items) => $items->total() === 0);
    }

    public function test_reassignment_checks_catalog_scope_color_ownership_and_busy_runs(): void
    {
        [$run, $photo, $other, $color] = $this->publishedPhotoScenario();
        $version = $this->processor->photoReassignmentVersion($photo);
        $invalid = $this->reassignmentValues($other, $this->color);
        try {
            $this->processor->reassignPhoto($this->admin, $photo, $invalid, $version);
            $this->fail('A color from a different product must not be accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('edit.color_id', $e->errors());
        }
        $other->update(['season_id' => Season::create(['code' => 'S28', 'name' => 'Other'])->id]);
        try {
            $this->processor->reassignPhoto($this->admin, $photo, $this->reassignmentValues($other, $color), $version);
            $this->fail('An out-of-scope model must not be accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('edit.product_id', $e->errors());
        }
        $run->update(['status' => 'applying']);
        try {
            $this->processor->reassignPhoto($this->admin, $photo, $this->reassignmentValues($other, $color), $version);
            $this->fail('A running operation must block reassignment');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('catalog', $e->errors());
        }
        $this->assertSame('applied', $photo->fresh()->state);
        $this->assertDatabaseCount('color_images', 1);
    }

    public function test_photo_list_sorting_uses_model_and_color_values_not_the_photo_ids_and_rejects_unknown_sort_keys(): void
    {
        [$run, $photo, $other, $color] = $this->publishedPhotoScenario(false);
        $second = $this->uncertainPhoto($run, 1, ['product_id' => $other->id, 'color_id' => $color->id]);
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->set('sortBy', 'model_code')->set('sortDirection', 'desc')
            ->assertViewHas('items', fn ($items) => $items->pluck('id')->all() === [$second->id, $photo->id])
            ->set('sortBy', 'model_name')->set('sortDirection', 'asc')
            ->assertViewHas('items', fn ($items) => $items->pluck('id')->all() === [$photo->id, $second->id])
            ->set('sortBy', 'color_name')->set('sortDirection', 'desc')
            ->assertViewHas('items', fn ($items) => $items->pluck('id')->all() === [$second->id, $photo->id]);
        $page->set('sortBy', 'untrusted SQL')->assertSet('sortBy', 'id')->set('sortDirection', 'invalid')->assertSet('sortDirection', 'asc');
    }

    public function test_photo_list_search_pagination_and_selection_use_the_same_fragment_filter(): void
    {
        $run = $this->ready('photos');
        for ($i = 0; $i < 28; $i++) {
            $this->uncertainPhoto($run, $i, ['label' => 'Needle_'.$i.'.jpg']);
        }
        $other = $this->uncertainPhoto($run, 29, ['label' => 'Other.jpg']);
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->set('perPage', 25)->set('search', 'Needle_')->assertViewHas('items', fn ($items) => $items->total() === 28 && $items->perPage() === 25)
            ->call('selectAll')->assertSet('selected', fn ($ids) => count($ids) === 28 && ! in_array((string) $other->id, $ids, true));
        $page->set('search', 'EMIRO')->assertSet('selected', [])
            ->assertViewHas('items', fn ($items) => $items->total() === 29);
        $page->set('perPage', 100000)->assertSet('perPage', 50);
        $page->set('search', '%')->assertViewHas('items', fn ($items) => $items->total() === 0);
    }

    public function test_missing_models_can_choose_a_free_photo_with_the_relevant_catalog_page(): void
    {
        $run = $this->ready('photos');
        $free = $this->uncertainPhoto($run, 0, ['product_id' => null, 'color_id' => null,
            'proposal' => ['product_id' => null, 'color_id' => null, 'ordinal' => 0, 'filename' => null]]);
        $file = $this->processor->artifact($run, 'context-page-002.jpg');
        $pageUpload = UploadedFile::fake()->image('page.jpg', 50, 80);
        File::copy($pageUpload->getRealPath(), $file);
        $run->update(['summary' => ['product_pages' => [['product_id' => $this->product->id, 'page' => 2]],
            'context_pages' => [['page' => 2, 'file' => basename($file), 'sha256' => hash_file('sha256', $file)]]]]);
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->assertSee('Kép nélküli termékek')->assertViewHas('missingProducts', fn ($products) => $products->total() === 1)
            ->call('findPhoto', $this->product->id)->assertSet('photoColorId', $this->color->id)
            ->assertViewHas('photoContext', fn ($context) => $context['page'] === 2)
            ->assertViewHas('freePhotos', fn ($photos) => $photos->pluck('id')->all() === [$free->id]);
        $this->get(route('admin.catalog-processing.product-page', [$run, $this->product]))->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
        $page->call('choosePhoto', $free->id)->assertHasNoErrors()->assertSet('photoProductId', null)
            ->assertViewHas('missingProducts', fn ($products) => $products->total() === 0);
        $this->assertSame('proposed', $free->fresh()->state);
        $this->assertSame($this->product->id, $free->fresh()->product_id);
        $this->assertSame($this->color->id, $free->fresh()->color_id);
        $this->assertSame('B10024W27_BLACK.jpg', $free->fresh()->proposal['filename']);
        $this->assertSame($this->admin->id, $free->fresh()->evidence['edits'][0]['user_id']);
        $this->assertDatabaseCount('color_images', 0);
        $this->assertFalse($this->product->fresh()->visible_to_partners);
        $this->assertSame(0, $run->items()->unassignedPhotos()->count());
    }

    public function test_header_selection_toggles_only_visible_page_including_every_photo_state(): void
    {
        $run = $this->ready('photos');
        $states = ['proposed', 'review', 'missing', 'blocked', 'applied', 'rolled_back', 'superseded', 'unchanged', 'diagnostic'];
        $ids = [];
        for ($i = 0; $i < 29; $i++) {
            $ids[] = (string) $this->uncertainPhoto($run, $i, ['label' => 'Visible '.$i, 'state' => $states[$i % count($states)]])->id;
        }
        $foreign = $this->uncertainPhoto($this->ready('photos'));
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->set('perPage', 25)->assertSeeHtml('aria-label="Az oldalon megjelenített sorok kijelölése"');
        foreach (array_slice($states, 0, 9) as $i => $state) {
            $page->assertSeeHtml('aria-label="Visible '.$i.' kijelölése"');
        }
        $page->call('togglePageSelection', true)->assertSet('selected', array_slice($ids, 0, 25))
            ->call('gotoPage', 2)->call('togglePageSelection', true)->assertSet('selected', $ids)
            ->call('togglePageSelection', false)->assertSet('selected', array_slice($ids, 0, 25))
            ->call('gotoPage', 1)->call('togglePageSelection', false)->assertSet('selected', [])
            ->set('sortBy', 'id')->set('sortDirection', 'desc')->call('togglePageSelection', true)
            ->assertSet('selected', array_slice(array_reverse($ids), 0, 25))
            ->set('stateFilter', 'blocked')->call('togglePageSelection', true)
            ->assertSet('selected', array_reverse([$ids[3], $ids[12], $ids[21]]));
        $this->assertNotContains((string) $foreign->id, $page->get('selected'));
    }

    public function test_mixed_status_selection_only_applies_eligible_rows_and_explains_skipped_rows(): void
    {
        $run = $this->ready('photos');
        $photo = $this->uncertainPhoto($run);
        $applied = $this->uncertainPhoto($run, 1, ['state' => 'applied']);
        $blocked = $this->uncertainPhoto($run, 2, ['state' => 'blocked']);
        $missingTarget = $this->uncertainPhoto($run, 3, ['product_id' => null, 'color_id' => null]);
        $foreign = $this->uncertainPhoto($this->ready('photos'));
        $skipped = array_map('strval', [$applied->id, $blocked->id, $missingTarget->id, $foreign->id]);
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->set('selected', [(string) $photo->id, ...$skipped])->mountAction('apply')->assertActionMounted('apply');
        $description = (string) $page->instance()->getMountedAction()->getModalDescription();
        $this->assertStringContainsString('1 alkalmazható javaslat', $description);
        $this->assertStringContainsString('4 kijelölt sor nem alkalmazható', $description);
        $this->assertStringContainsString('1 kijelölt fotónál nincs biztos találat', $description);
        $page->callMountedAction()->assertHasNoErrors()->assertSet('selected', $skipped);
        $this->assertSame([$photo->id], $run->fresh()->settings['selected_ids']);
        $this->assertSame('applied', $applied->fresh()->state);
        $this->assertSame('blocked', $blocked->fresh()->state);
    }

    public function test_uncertain_photo_row_application_confirms_only_that_row_without_replacing_bulk_selection(): void
    {
        $run = $this->ready('photos');
        $photo = $this->uncertainPhoto($run);
        $other = $this->uncertainPhoto($run, 1);
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->assertSeeHtml('wire:click="applyItem('.$photo->id.')"')
            ->set('selected', [(string) $other->id])->call('applyItem', $photo->id)->assertActionMounted('apply');
        $this->assertStringContainsString('1 kijelölt fotónál nincs biztos találat', (string) $page->instance()->getMountedAction()->getModalDescription());
        $page->callMountedAction()->assertHasNoErrors()->assertSet('selected', [(string) $other->id]);
        $this->assertSame([$photo->id], $run->fresh()->settings['selected_ids']);
        $this->assertSame([$photo->id], $run->fresh()->settings['accepted_uncertain_photo_ids']);
    }

    public function test_missing_photo_list_is_per_model_color_and_includes_only_missing_pairs(): void
    {
        $run = $this->ready('photos');
        $navy = Color::create(['product_id' => $this->product->id, 'code' => '02', 'name_hu' => 'NAVY', 'sort_order' => 2]);
        $white = Color::create(['product_id' => $this->product->id, 'code' => '03', 'name_hu' => 'WHITE', 'sort_order' => 3]);
        $this->uncertainPhoto($run); // BLACK only: must not hide NAVY and WHITE.
        $this->uncertainPhoto($run, 1, ['color_id' => null]);
        $this->uncertainPhoto($run, 2, ['color_id' => $navy->id, 'state' => 'rolled_back']);
        $this->uncertainPhoto($run, 3, ['color_id' => $navy->id, 'state' => 'superseded']);
        $this->uncertainPhoto($this->ready('photos'), 0, ['color_id' => $navy->id]);
        ColorImage::create(['product_id' => $this->product->id, 'color_id' => $navy->id, 'image_url' => 'old.jpg', 'active' => false]);
        ColorImage::create(['product_id' => $this->product->id, 'color_id' => $white->id, 'image_url' => '', 'active' => true]);
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->assertViewHas('missingProducts', fn ($colors) => $colors->pluck('id')->all() === [$navy->id, $white->id])
            ->assertSeeHtml('wire:click="findPhoto('.$this->product->id.', '.$navy->id.')"')
            ->call('findPhoto', $this->product->id, $navy->id)->assertSet('photoColorId', $navy->id)
            ->assertSeeHtml('class="catalog-photo-reference bg-white dark:bg-gray-900"')
            ->assertSeeHtml('aria-label="Szabad képek görgethető listája"');
        $page->set('search', 'nav')->assertViewHas('missingProducts', fn ($colors) => $colors->pluck('id')->all() === [$navy->id]);
        $page->set('search', '03')->assertViewHas('missingProducts', fn ($colors) => $colors->pluck('id')->all() === [$white->id]);
        $page->set('search', '%')->assertViewHas('missingProducts', fn ($colors) => $colors->total() === 0);
        ColorImage::where('color_id', $navy->id)->update(['active' => true]);
        $page->set('search', '')->assertViewHas('missingProducts', fn ($colors) => $colors->pluck('id')->all() === [$white->id]);
    }

    public function test_photo_picker_cannot_preselect_a_color_belonging_to_another_model(): void
    {
        $run = $this->ready('photos');
        $foreign = $this->product->replicate();
        $foreign->model_code = 'OTHERW27';
        $foreign->save();
        $color = Color::create(['product_id' => $foreign->id, 'code' => 'OTHER', 'name_hu' => 'OTHER']);
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->call('findPhoto', $this->product->id, $color->id)->assertStatus(422);
    }

    public function test_confirmed_photos_cannot_be_chosen_twice_and_free_gallery_respects_search(): void
    {
        $run = $this->ready('photos');
        $weak = $this->uncertainPhoto($run, 0, ['label' => 'DSC-findme.jpg']);
        $fixed = $this->uncertainPhoto($run, 1, ['label' => 'Fixed.jpg']);
        $fixed->update(['evidence' => array_replace($fixed->evidence, ['method' => 'filename'])]);
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->call('findPhoto', $this->product->id)->set('photoSearch', 'findme')
            ->assertViewHas('freePhotos', fn ($photos) => $photos->pluck('id')->all() === [$weak->id]);
        $page->call('choosePhoto', $fixed->id)->assertHasErrors('photoChoice');
        $page->call('choosePhoto', $weak->id)->assertSet('photoProductId', null);
        $page->call('findPhoto', $this->product->id)->call('choosePhoto', $weak->id)->assertHasErrors('photoChoice');
        $this->assertSame(0, $run->items()->unassignedPhotos()->count());
    }

    public function test_picker_requires_a_valid_color_and_does_not_accept_cross_run_items(): void
    {
        $run = $this->ready('photos');
        $free = $this->uncertainPhoto($run);
        $otherColor = Color::create(['product_id' => $this->product->id, 'code' => '02', 'name_hu' => 'NAVY']);
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->call('findPhoto', $this->product->id)->assertSet('photoColorId', null)
            ->call('choosePhoto', $free->id)->assertHasErrors('photoColorId');
        $this->assertSame('missing', $free->fresh()->state);
        $page->set('photoColorId', 999999)->call('choosePhoto', $free->id)->assertHasErrors('photoColorId');
        $foreign = $this->uncertainPhoto($this->ready('photos'));
        $page->set('photoColorId', $otherColor->id)->call('choosePhoto', $foreign->id)->assertHasErrors('photoChoice');
        $this->assertSame('missing', $foreign->fresh()->state);
    }

    public function test_picker_uses_next_free_ordinal_and_refuses_a_stale_assignment(): void
    {
        $run = $this->ready('photos');
        $fixed = $this->uncertainPhoto($run, 0, ['state' => 'proposed']);
        $free = $this->uncertainPhoto($run, 0, ['product_id' => null, 'color_id' => null]);
        $this->processor->assignPhoto($this->admin, $run, $free->id, $this->product->id, $this->color->id);
        $this->assertSame(1, $free->fresh()->proposal['ordinal']);
        $this->assertSame('B10024W27_BLACK_1.jpg', $free->fresh()->proposal['filename']);
        $this->assertSame('proposed', $fixed->fresh()->state);
        $this->expectException(ValidationException::class);
        $this->processor->assignPhoto($this->admin, $run, $free->id, $this->product->id, $this->color->id);
    }

    public function test_context_page_is_private_scope_checked_and_unavailable_after_cleanup(): void
    {
        $run = $this->ready('photos');
        $run->update(['summary' => ['cleanup' => ['complete' => true]]]);
        $url = route('admin.catalog-processing.product-page', [$run, $this->product]);
        $this->get($url)->assertNotFound();
        $unauthorized = User::factory()->create();
        $this->actingAs($unauthorized)->get($url)->assertForbidden();
    }

    public function test_filename_identification_badges_show_partial_model_independently_of_color(): void
    {
        $run = $this->ready('photos');
        $item = $this->uncertainPhoto($run, 0, ['color_id' => null]);
        $item->update(['evidence' => array_replace($item->evidence, ['method' => 'filename_model',
            'identity' => ['model_identified' => true, 'color_identified' => false, 'product_id' => $this->product->id]])]);
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->assertSee('Modell azonosított')->assertDontSee('Szín azonosított');
    }

    public function test_uncertain_photo_targets_can_be_selected_across_pages_but_missing_targets_and_other_kinds_cannot(): void
    {
        $run = $this->ready('photos');
        $ids = [];
        for ($i = 0; $i < 51; $i++) {
            $ids[] = (string) $this->uncertainPhoto($run, $i)->id;
        }
        $noTarget = $this->uncertainPhoto($run, 51, ['product_id' => null, 'color_id' => null,
            'proposal' => ['product_id' => null, 'color_id' => null, 'ordinal' => 0, 'filename' => null]]);
        $metadata = $this->proposal($run, ['state' => 'missing']);
        $blocked = $this->uncertainPhoto($run, 52, ['state' => 'blocked']);
        $alreadyApplied = $this->uncertainPhoto($run, 53, ['state' => 'applied']);
        $noFilename = $this->uncertainPhoto($run, 54, ['proposal' => ['ordinal' => 0, 'filename' => null]]);
        $invalidOrdinal = $this->uncertainPhoto($run, 55, ['proposal' => ['ordinal' => 1.5, 'filename' => 'invalid.jpg']]);
        $this->assertSame($ids, $run->items()->pendingCandidates()->get()->filter(fn ($item) => $item->isApplicable())->pluck('id')->map(fn ($id) => (string) $id)->all());
        $this->assertFalse($noTarget->isApplicable());
        $this->assertFalse($metadata->isApplicable());
        $this->assertFalse($blocked->isApplicable());
        $this->assertFalse($alreadyApplied->isApplicable());
        $this->assertFalse($noFilename->isApplicable());
        $this->assertFalse($invalidOrdinal->isApplicable());
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->assertSeeHtml('aria-label="Uncertain photo 0 kijelölése"')
            ->set('stateFilter', 'missing')->call('selectAll')->assertSet('selected', $ids);
    }

    public function test_uncertain_photo_requires_explicit_acknowledgement_before_enqueueing(): void
    {
        $run = $this->ready('photos');
        $photo = $this->uncertainPhoto($run);
        $this->expectException(ValidationException::class);
        try {
            $this->processor->requestApply($this->admin, $run, [$photo->id]);
        } finally {
            $this->assertSame('ready', $run->fresh()->status);
            $this->assertSame('missing', $photo->fresh()->state);
            Queue::assertNothingPushed();
        }
    }

    public function test_uncertain_photo_confirmation_shows_the_count_and_records_the_accepted_selection(): void
    {
        $run = $this->ready('photos');
        $photo = $this->uncertainPhoto($run);
        $component = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->set('selected', [(string) $photo->id])->mountAction('apply')->assertActionMounted('apply');
        $description = (string) $component->instance()->getMountedAction()->getModalDescription();
        $this->assertStringContainsString('1 kijelölt fotónál nincs biztos találat', $description);
        $component->callMountedAction()->assertHasNoErrors();
        $this->assertSame('applying', $run->fresh()->status);
        $this->assertSame([$photo->id], $run->fresh()->settings['accepted_uncertain_photo_ids']);
        Queue::assertPushed(ProcessCatalog::class, fn ($job) => $job->apply && $job->runId === $run->id);
    }

    public function test_partial_uncertain_photo_acceptance_remains_open_and_audits_each_acceptance(): void
    {
        $run = $this->ready('photos');
        $one = $this->uncertainPhoto($run);
        $two = $this->uncertainPhoto($run, 1);
        $this->processor->requestApply($this->admin, $run, [$one->id], acceptUncertainPhotos: true);
        $this->processor->apply($run->fresh());
        $this->assertSame('ready', $run->fresh()->status, $run->fresh()->error ?? '');
        $this->assertSame(1, $run->fresh()->summary['last_application']['remaining']);
        $this->assertSame('missing', $two->fresh()->state);
        $this->assertSame($this->admin->id, $one->fresh()->evidence['uncertain_acceptance']['user_id']);
        $this->assertSame(42, $one->fresh()->evidence['uncertain_acceptance']['score']);
        $this->assertSame('missing', $one->fresh()->evidence['uncertain_acceptance']['original_state']);
        $this->assertNotEmpty($one->fresh()->evidence['uncertain_acceptance']['at']);
        $this->assertDatabaseCount('color_images', 0);
        $this->processor->requestApply($this->admin, $run->fresh(), [$two->id], acceptUncertainPhotos: true);
        $this->processor->apply($run->fresh());
        $this->assertSame('applied', $run->fresh()->status, $run->fresh()->error ?? '');
        $this->assertSame(0, $run->fresh()->summary['last_application']['remaining']);
        $this->assertFileExists(public_path('product-images/catalog-run-'.$run->id.'/B10024W27_BLACK_1.jpg'));
        $this->assertDatabaseCount('color_images', 0);
    }

    public function test_missing_photo_target_cannot_be_accepted_even_with_acknowledgement(): void
    {
        $run = $this->ready('photos');
        $photo = $this->uncertainPhoto($run, 0, ['color_id' => null]);
        $this->expectException(ValidationException::class);
        $this->processor->requestApply($this->admin, $run, [$photo->id], acceptUncertainPhotos: true);
    }

    public function test_worker_rechecks_uncertain_photo_acknowledgement_and_target_before_publishing(): void
    {
        $run = $this->ready('photos');
        $photo = $this->uncertainPhoto($run);
        $this->processor->requestApply($this->admin, $run, [$photo->id], acceptUncertainPhotos: true);
        $run->refresh()->update(['settings' => array_replace($run->settings, ['accepted_uncertain_photo_ids' => []])]);
        $this->processor->apply($run->fresh());
        $this->assertSame('ready', $run->fresh()->status);
        $this->assertStringContainsString('elfogadása', $run->fresh()->error);
        $this->assertSame('missing', $photo->fresh()->state);
        $this->assertNull($photo->fresh()->applied);
        $this->assertFileDoesNotExist(public_path('product-images/catalog-run-'.$run->id.'/B10024W27_BLACK.jpg'));
    }

    public function test_uncertain_photo_acceptance_still_checks_the_target_scope(): void
    {
        $run = $this->ready('photos');
        $photo = $this->uncertainPhoto($run);
        $outside = $this->product->replicate();
        $outside->model_code = 'OUTSIDE';
        $outside->season_id = Season::create(['code' => 'W28', 'name' => 'Next', 'active' => true])->id;
        $outside->save();
        $photo->update(['product_id' => $outside->id]);
        $this->processor->requestApply($this->admin, $run, [$photo->id], acceptUncertainPhotos: true);
        $this->processor->apply($run->fresh());
        $this->assertSame('ready', $run->fresh()->status);
        $this->assertNull($photo->fresh()->applied);
        $this->assertFileDoesNotExist(public_path('product-images/catalog-run-'.$run->id.'/B10024W27_BLACK.jpg'));
    }

    public function test_review_permission_does_not_allow_uncertain_photo_acceptance(): void
    {
        $run = $this->ready('photos');
        $photo = $this->uncertainPhoto($run);
        $reviewer = User::factory()->create();
        $role = Role::findOrCreate('uncertain-photo-reviewer', 'web');
        $role->givePermissionTo('Process:Catalog');
        $reviewer->assignRole($role);
        $this->expectException(AuthorizationException::class);
        try {
            $this->processor->requestApply($reviewer, $run, [$photo->id], acceptUncertainPhotos: true);
        } finally {
            $this->assertSame('ready', $run->fresh()->status);
            $this->assertSame('missing', $photo->fresh()->state);
        }
    }

    private function metadataItem(CatalogProcessingRun $run, array $metadata): CatalogProcessingItem
    {
        (new \ReflectionMethod(CatalogProcessor::class, 'metadataProposals'))->invoke($this->processor, $run,
            ['products' => [['product_id' => $this->product->id, 'page' => 4, 'sort' => 20,
                'hits' => [['page' => 4, 'box' => [10, 20, 100, 30]]], 'metadata' => $metadata]]],
            collect([$this->product->fresh()]));

        return $run->items()->latest('id')->firstOrFail();
    }

    public function test_new_metadata_snapshots_apply_and_rollback_all_five_fields(): void
    {
        $this->product->update(['catalog_group_name_hu' => 'OLD', 'catalog_group_sort' => 5, 'exclusivity' => 'Egyedi']);
        $run = $this->ready();
        $item = $this->metadataItem($run, ['catalog_page' => 4, 'page_source' => 'footer', 'issues' => [],
            'group' => ['name' => "MEN'S SHOES", 'sort' => 40, 'toc_pdf_page' => 1, 'start' => 4],
            'exclusivity' => ['status' => 'recognized', 'value' => 'Normál AH']]);
        $this->assertCount(5, $item->before);
        $this->assertSame('proposed', $item->state);
        $this->assertSame('OLD', $this->product->fresh()->catalog_group_name_hu);
        $this->apply($run, [$item->id]);
        $this->assertSame('applied', $run->fresh()->status, $run->fresh()->error ?? '');
        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'catalog_page' => 4,
            'catalog_sort' => 20, 'catalog_group_name_hu' => "MEN'S SHOES", 'catalog_group_sort' => 40,
            'exclusivity' => 'Normál AH', 'visible_to_partners' => false]);
        $this->assertCount(5, $item->fresh()->applied);
        $this->processor->rollback($this->admin, $run->fresh());
        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'catalog_page' => 2,
            'catalog_sort' => 10, 'catalog_group_name_hu' => 'OLD', 'catalog_group_sort' => 5, 'exclusivity' => 'Egyedi']);
    }

    public function test_no_badge_clears_exclusivity_but_ambiguous_metadata_preserves_existing_values(): void
    {
        $this->product->update(['catalog_group_name_hu' => 'OLD', 'catalog_group_sort' => 5, 'exclusivity' => 'Normál TC']);
        $run = $this->ready();
        $item = $this->metadataItem($run, ['group' => null, 'exclusivity' => ['status' => 'empty', 'value' => null],
            'issues' => ['Nincs csoport.']]);
        $this->assertNull($item->proposal['exclusivity']);
        $this->assertSame('OLD', $item->proposal['catalog_group_name_hu']);
        $this->assertSame(5, $item->proposal['catalog_group_sort']);
        $this->assertSame('review', $item->state);
        $this->apply($run, [$item->id]);
        $this->assertNull($this->product->fresh()->exclusivity);
        $this->processor->rollback($this->admin, $run->fresh());
        $other = $this->metadataItem($this->ready(), ['group' => null,
            'exclusivity' => ['status' => 'ambiguous', 'value' => null], 'issues' => ['Ütköző címkék.']]);
        $this->assertSame('Normál TC', $other->proposal['exclusivity']);
        $this->assertSame('OLD', $other->proposal['catalog_group_name_hu']);
    }

    public function test_new_metadata_stale_group_or_exclusivity_cannot_be_overwritten(): void
    {
        foreach (['catalog_group_name_hu' => 'Kézi csoport', 'catalog_group_sort' => 55, 'exclusivity' => 'Kézi jelölés'] as $field => $value) {
            $run = $this->ready();
            $item = $this->metadataItem($run, []);
            $this->product->refresh()->update([$field => $value]);
            $this->apply($run, [$item->id]);
            $this->assertStringContainsString('megváltoztak', $run->fresh()->error);
            $this->assertSame($value, $this->product->fresh()->getAttribute($field));
            $this->assertNull($item->fresh()->applied);
        }
    }

    public function test_extended_metadata_rollback_does_not_overwrite_a_later_exclusivity_change(): void
    {
        $run = $this->ready();
        $item = $this->metadataItem($run, ['exclusivity' => ['status' => 'recognized', 'value' => 'Normál TC']]);
        $this->apply($run, [$item->id]);
        $this->assertSame('applied', $run->fresh()->status);
        $this->product->refresh()->update(['exclusivity' => 'Later manual change']);
        $this->expectException(ValidationException::class);
        try {
            $this->processor->rollback($this->admin, $run->fresh());
        } finally {
            $this->assertSame('Later manual change', $this->product->fresh()->exclusivity);
            $this->assertSame('applied', $item->fresh()->state);
        }
    }

    public function test_metadata_editor_enforces_string_lengths_and_valid_pdf_page(): void
    {
        $run = $this->ready();
        $run->update(['summary' => ['page_count' => 10]]);
        $item = $this->metadataItem($run, []);
        foreach ([['catalog_group_name_hu' => str_repeat('x', 256)], ['exclusivity' => str_repeat('x', 101)],
            ['catalog_group_sort' => -1], ['catalog_page' => 11]] as $invalid) {
            try {
                $this->processor->editItem($this->admin, $item, array_replace($item->proposal, $invalid));
                $this->fail('Invalid metadata must not be accepted.');
            } catch (ValidationException) {
                $this->assertSame($item->proposal, $item->fresh()->proposal);
            }
        }
    }

    public function test_printed_footer_offset_conflict_blocks_apply_even_after_manual_edit(): void
    {
        $run = $this->ready();
        $item = $this->metadataItem($run, ['page_mapping_conflict' => true]);
        $this->processor->editItem($this->admin, $item, ['catalog_page' => 4, 'catalog_sort' => 20]);
        $this->apply($run, [$item->id]);
        $this->assertStringContainsString('oldaleltolással', $run->fresh()->error);
        $this->assertSame(2, $this->product->fresh()->catalog_page);
        $this->assertNull($item->fresh()->applied);
    }

    public function test_manual_metadata_editor_can_correct_group_and_badge_without_changing_the_master(): void
    {
        $run = $this->ready();
        $item = $this->metadataItem($run, []);
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->call('editItem', $item->id)->assertSeeHtml('id="proposal-group"')->assertSeeHtml('id="proposal-exclusivity"')
            ->set('edit.catalog_group_name_hu', "WOMEN'S DENIM")->set('edit.catalog_group_sort', 30)
            ->set('edit.exclusivity', 'Normál TC')->call('saveItem')->assertHasNoErrors();
        $this->assertSame("WOMEN'S DENIM", $item->fresh()->proposal['catalog_group_name_hu']);
        $this->assertSame(30, $item->fresh()->proposal['catalog_group_sort']);
        $this->assertSame('Normál TC', $item->fresh()->proposal['exclusivity']);
        $this->assertNull($this->product->fresh()->exclusivity);
        $this->assertTrue($item->fresh()->evidence['manual_metadata']);
        $this->assertCount(1, $item->fresh()->evidence['edits']);
    }

    public function test_extending_a_legacy_preview_keeps_its_original_stale_snapshot(): void
    {
        $run = $this->ready();
        $item = $this->proposal($run);
        $this->product->update(['catalog_page' => 99, 'exclusivity' => 'Existing']);
        $this->processor->editItem($this->admin, $item, ['catalog_page' => 4, 'catalog_sort' => 20,
            'catalog_group_name_hu' => 'NEW', 'catalog_group_sort' => 10, 'exclusivity' => 'Normál AH', 'active' => false]);
        $this->assertSame(2, $item->fresh()->before['catalog_page']);
        $this->assertSame('Existing', $item->fresh()->before['exclusivity']);
        $this->assertArrayNotHasKey('active', $item->fresh()->proposal);
        $this->apply($run, [$item->id]);
        $this->assertStringContainsString('megváltoztak', $run->fresh()->error);
        $this->assertSame(99, $this->product->fresh()->catalog_page);
    }

    public function test_zero_pdf_matches_is_not_reported_as_successful_duplicate_validation(): void
    {
        $run = $this->ready('validation');
        $run->update(['summary' => ['checked_models' => 10, 'matched_models' => 0, 'duplicates' => []]]);
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->assertSee('ez nem igazolja, hogy a katalógus hibátlan')
            ->assertDontSee('nem találtunk ismétlődést a PDF-ben');
    }

    public function test_upload_and_start_only_create_private_preview_work_and_use_a_non_sync_queue(): void
    {
        $run = $this->processor->start($this->admin, $this->batch, 'metadata');
        Queue::assertPushed(ProcessCatalog::class, fn ($job) => $job->connection === 'catalog_processing'
            && $job->queue === 'catalog-processing' && ! $job->apply && $job->runId === $run->id);
        $this->assertSame('queued', $run->status);
        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'catalog_page' => 2, 'catalog_sort' => 10, 'visible_to_partners' => false]);
        Storage::disk('local')->assertExists($this->batch->pdf_path);
        $this->assertSame([], File::files($this->publicRoot));
    }

    public function test_only_selected_metadata_is_applied_and_visibility_is_untouched(): void
    {
        $run = $this->ready();
        $yes = $this->proposal($run);
        $no = $this->proposal($run, ['label' => 'Not selected']);
        $this->apply($run, [$yes->id]);
        $this->assertSame('ready', $run->fresh()->status);
        $this->assertSame('proposed', $no->fresh()->state);
        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'catalog_page' => 4, 'catalog_sort' => 20, 'visible_to_partners' => false]);
        $this->assertSame($this->admin->id, $run->fresh()->applied_by);
        $this->assertSame(['catalog_page' => 4, 'catalog_sort' => 20], $yes->fresh()->applied);
        $this->processor->rollback($this->admin, $run->fresh());
        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'catalog_page' => 2, 'catalog_sort' => 10]);
        $this->assertSame('rolled_back', $run->fresh()->status);
    }

    public function test_stale_preview_does_not_overwrite_manual_changes_and_can_be_retried(): void
    {
        $run = $this->ready();
        $item = $this->proposal($run);
        $this->product->update(['catalog_page' => 99]);
        $this->apply($run, [$item->id]);
        $this->assertSame('ready', $run->fresh()->status);
        $this->assertStringContainsString('megváltoztak', $run->fresh()->error);
        $this->assertSame(99, $this->product->fresh()->catalog_page);
        $this->assertNull($item->fresh()->applied);
    }

    public function test_apply_is_atomic_if_a_later_selected_item_is_stale(): void
    {
        $run = $this->ready();
        $one = $this->proposal($run);
        $two = $this->proposal($run, ['before' => ['catalog_page' => 999, 'catalog_sort' => 10]]);
        $this->apply($run, [$one->id, $two->id]);
        $this->assertSame(2, $this->product->fresh()->catalog_page);
        $this->assertNull($one->fresh()->applied);
    }

    public function test_rollback_will_not_overwrite_a_later_manual_change(): void
    {
        $run = $this->ready();
        $item = $this->proposal($run);
        $this->apply($run, [$item->id]);
        $this->product->refresh()->update(['catalog_sort' => 500]);
        $this->expectException(ValidationException::class);
        try {
            $this->processor->rollback($this->admin, $run->fresh());
        } finally {
            $this->assertSame(500, $this->product->fresh()->catalog_sort);
        }
    }

    public function test_wrong_run_selection_and_missing_rows_cannot_be_applied(): void
    {
        $run = $this->ready();
        $other = $this->proposal($this->ready());
        $this->expectException(ValidationException::class);
        $this->processor->requestApply($this->admin, $run, [$other->id]);
    }

    public function test_context_changes_require_a_new_batch(): void
    {
        $this->catalog->update(['page_offset' => 2]);
        $this->expectException(ValidationException::class);
        $this->processor->start($this->admin, $this->batch, 'metadata');
    }

    public function test_background_diagnostics_are_audited_separately_and_never_selectable_or_applicable(): void
    {
        $run = $this->ready('validation');
        $hit = ['product_id' => $this->product->id, 'page' => 3, 'box' => [10, 20, 100, 30],
            'background' => ['status' => 'excluded', 'reason' => 'Fotóra írt felirat, kihagyva.']];
        (new \ReflectionMethod(CatalogProcessor::class, 'backgroundDiagnostics'))->invoke($this->processor, $run,
            ['excluded_hits' => [$hit, array_replace($hit, ['product_id' => 999999])],
                'background_review_hits' => [array_replace($hit, ['page' => 4,
                    'background' => ['status' => 'review', 'reason' => 'Bizonytalan háttér, megtartva.']])]], collect([$this->product]));
        $this->assertCount(2, $run->items()->get());
        foreach ($run->items()->get() as $item) {
            $this->assertSame('model_background', $item->kind);
            $this->assertSame('diagnostic', $item->state);
            $this->assertFalse($item->isApplicable());
        }
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->assertSee('Képre írt és bizonytalan modellfeliratok (2)')
            ->assertSee('Fotóra írt felirat, kihagyva.')->assertSee('Bizonytalan háttér, megtartva.')
            ->assertSeeHtml('#page=3')->call('selectAll')->assertSet('selected', []);
        $this->expectException(ValidationException::class);
        $this->processor->requestApply($this->admin, $run, $run->items()->pluck('id')->all());
    }

    public function test_background_diagnostic_list_has_independent_pagination(): void
    {
        $run = $this->ready();
        $proposal = $this->proposal($run);
        for ($i = 1; $i <= 51; $i++) {
            $run->items()->create(['kind' => 'model_background', 'product_id' => $this->product->id,
                'label' => 'Háttér '.$i, 'state' => 'diagnostic', 'before' => [], 'proposal' => [],
                'evidence' => ['page' => $i, 'background_status' => 'excluded', 'background' => ['reason' => 'Fotóháttér']]]);
        }
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->assertSee('Háttér 50')->assertDontSee('Háttér 51')->assertSee($proposal->label)
            ->call('selectAll')->assertSet('selected', [(string) $proposal->id]);
        $page->call('setPage', 2, 'backgroundPage')->assertSee('Háttér 51')->assertDontSee('Háttér 50')
            ->assertSee($proposal->label)->assertSet('selected', [(string) $proposal->id]);
        $page->set('runId', $this->ready()->id)->assertSet('paginators.backgroundPage', 1);
    }

    public function test_uncertain_model_background_keeps_the_metadata_proposal_reviewable(): void
    {
        $run = $this->ready();
        $item = $this->metadataItem($run, ['catalog_page' => 4, 'page_source' => 'footer',
            'issues' => ['A felirat háttere bizonytalan; a találatot megtartottuk.']]);
        $this->assertSame('review', $item->state);
        $this->assertTrue($item->isApplicable());
        $this->assertSame(4, $item->proposal['catalog_page']);
    }

    public function test_offset_recalculation_copies_only_the_pdf_and_preserves_old_previews_and_photos(): void
    {
        $oldRun = $this->ready('photos');
        $oldItem = $this->uncertainPhoto($oldRun);
        $oldBatch = $this->batch->fresh()->getAttributes();
        $oldItemData = $oldItem->fresh()->getAttributes();
        $productBefore = $this->product->fresh()->getAttributes();
        $this->catalog->update(['page_offset' => 2]);

        $run = $this->processor->recalculateMetadata($this->admin, $this->batch, 150);
        $newBatch = $run->batch;
        $this->assertNotSame($this->batch->id, $newBatch->id);
        $this->assertSame(2, $newBatch->context['page_offset']);
        $this->assertSame('metadata', $run->operation);
        $this->assertSame('queued', $run->status);
        $this->assertSame(['dpi' => 150, 'source_batch_id' => $this->batch->id, 'source_page_offset' => 0], $run->settings);
        $this->assertSame([], $newBatch->images);
        $this->assertNotSame($this->batch->pdf_path, $newBatch->pdf_path);
        $this->assertSame($this->batch->pdf_sha256, $newBatch->pdf_sha256);
        Storage::disk('local')->assertExists([$this->batch->pdf_path, $newBatch->pdf_path]);
        $this->assertSame($oldBatch, $this->batch->fresh()->getAttributes());
        $this->assertSame($oldItemData, $oldItem->fresh()->getAttributes());
        $this->assertSame($productBefore, $this->product->fresh()->getAttributes());
        Queue::assertPushed(ProcessCatalog::class, fn ($job) => $job->runId === $run->id && ! $job->apply && $job->afterCommit);
    }

    public function test_offset_button_requires_confirmation_then_opens_the_new_preview(): void
    {
        $oldRun = $this->ready();
        $this->catalog->update(['page_offset' => 2]);
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $oldRun->id)
            ->assertSee('Újraszámítás a jelenlegi oldaleltolással')
            ->mountAction('recalculateMetadata')->assertActionMounted('recalculateMetadata');
        $this->assertStringContainsString('Oldaleltolás: 0 → 2', $page->instance()->getMountedAction()->getModalDescription());
        $this->assertDatabaseCount('catalog_processing_batches', 1);
        $page->callMountedAction()->assertHasNoErrors();
        $newRun = CatalogProcessingRun::latest('id')->firstOrFail();
        $page->assertSet('batchId', $newRun->batch_id)->assertSet('runId', $newRun->id)->assertSet('selected', [])
            ->assertSee('Feldolgozásra vár');
        $this->assertNotSame($this->batch->id, $newRun->batch_id);
    }

    public function test_offset_recalculation_proposals_apply_using_the_new_context(): void
    {
        $this->product->update(['catalog_page' => 1]);
        $this->catalog->update(['page_offset' => 2]);
        $run = $this->processor->recalculateMetadata($this->admin, $this->batch);
        $run->update(['status' => 'ready', 'summary' => ['page_count' => 10]]);
        $item = $this->metadataItem($run, ['catalog_page' => 2, 'page_source' => 'footer',
            'page_mapping_conflict' => false, 'issues' => []]);
        $this->assertSame(1, $this->product->fresh()->catalog_page);
        $this->apply($run, [$item->id]);
        $this->assertSame('applied', $run->fresh()->status);
        $this->assertSame(2, $this->product->fresh()->catalog_page);
        $this->assertSame(20, $this->product->fresh()->catalog_sort);
        $this->assertSame(0, $this->batch->fresh()->context['page_offset']);
    }

    public function test_offset_recalculation_blocks_duplicate_pending_work(): void
    {
        $this->catalog->update(['page_offset' => 2]);
        $this->processor->recalculateMetadata($this->admin, $this->batch);
        try {
            $this->processor->recalculateMetadata($this->admin, $this->batch);
            $this->fail('A duplicate background operation must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('folyamatban', $exception->getMessage());
        }
        $this->assertDatabaseCount('catalog_processing_batches', 2);
        $this->assertDatabaseCount('catalog_processing_runs', 1);
    }

    public function test_offset_recalculation_rejects_a_changed_catalog_scope(): void
    {
        $this->catalog->update(['season_id' => Season::create(['code' => 'W28', 'name' => 'Next'])->id]);
        $this->expectException(ValidationException::class);
        $this->processor->recalculateMetadata($this->admin, $this->batch);
    }

    public function test_offset_recalculation_rejects_a_changed_source_pdf(): void
    {
        Storage::disk('local')->put($this->batch->pdf_path, '%PDF-changed');
        $this->expectException(ValidationException::class);
        $this->processor->recalculateMetadata($this->admin, $this->batch);
    }

    public function test_failed_offset_recalculation_removes_only_the_new_pdf_copy(): void
    {
        $this->catalog->update(['page_offset' => 2]);
        $before = Storage::disk('local')->allFiles('catalog-processing/sources');
        try {
            $this->processor->recalculateMetadata($this->admin, $this->batch, 999);
            $this->fail('Invalid DPI must not queue a job or leave a copy behind.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('catalog_processing_batches', 1);
            $this->assertDatabaseCount('catalog_processing_runs', 0);
            $this->assertSame($before, Storage::disk('local')->allFiles('catalog-processing/sources'));
            Queue::assertNothingPushed();
        }
    }

    public function test_cleaning_old_sources_does_not_remove_the_recalculation_pdf(): void
    {
        $oldRun = $this->ready();
        $this->catalog->update(['page_offset' => 2]);
        $newRun = $this->processor->recalculateMetadata($this->admin, $this->batch);
        app(CatalogCleanup::class)->clean($this->admin, $oldRun, true);
        Storage::disk('local')->assertMissing($this->batch->pdf_path);
        Storage::disk('local')->assertExists($newRun->batch->pdf_path);
        $this->assertSame('queued', $newRun->fresh()->status);
    }

    public function test_offset_recalculation_keeps_processing_and_apply_permissions_separate(): void
    {
        $user = User::factory()->create();
        try {
            $this->processor->recalculateMetadata($user, $this->batch);
            $this->fail('Preview must require catalog-processing access.');
        } catch (HttpException|AuthorizationException) {
            $this->assertDatabaseCount('catalog_processing_batches', 1);
        }
        $role = Role::findOrCreate('catalog_offset_reviewer', 'web');
        $role->givePermissionTo('Process:Catalog');
        $user->assignRole($role);
        $this->catalog->update(['page_offset' => 2]);
        $run = $this->processor->recalculateMetadata($user, $this->batch);
        $this->assertSame($user->id, $run->created_by);
        $run->update(['status' => 'ready']);
        $item = $this->proposal($run);
        $this->expectException(AuthorizationException::class);
        $this->processor->requestApply($user, $run, [$item->id]);
    }

    public function test_scope_checks_reject_product_from_other_season_when_editing_a_photo(): void
    {
        $run = $this->ready('photos');
        $item = $this->proposal($run, ['kind' => 'photos']);
        $outside = $this->product->replicate();
        $outside->season_id = Season::create(['code' => 'W28', 'name' => 'Next', 'active' => true])->id;
        $outside->save();
        try {
            $this->processor->editItem($this->admin, $item, ['product_id' => $outside->id, 'color_id' => $this->color->id, 'ordinal' => 0]);
            $this->fail('A model outside the catalogue must not be selectable.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('edit.product_id', $exception->errors());
        }
        $this->assertSame($this->product->id, $item->fresh()->product_id);
    }

    private function photoEditorScenario(): array
    {
        $run = $this->ready('photos');
        $item = $this->proposal($run, ['kind' => 'photos', 'color_id' => $this->color->id, 'before' => [],
            'proposal' => ['product_id' => $this->product->id, 'color_id' => $this->color->id, 'ordinal' => 0, 'filename' => 'B10024W27_BLACK.jpg']]);
        $other = $this->product->replicate();
        $other->model_code = 'B99999W27';
        $other->save();
        // Same colour code/name, but its ID belongs to the new model only.
        $otherColor = Color::create(['product_id' => $other->id, 'code' => '01', 'name_hu' => 'BLACK', 'active' => true]);
        $page = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)->call('editItem', $item->id);

        return [$page, $item, $other, $otherColor];
    }

    public function test_photo_model_change_requires_reselecting_a_color_and_then_saves_the_new_target(): void
    {
        [$page, $item, $other, $otherColor] = $this->photoEditorScenario();
        $original = $item->only(['product_id', 'color_id', 'proposal', 'state']);
        $page->set('edit.product_id', $other->id)->assertSuccessful()->assertSet('edit.color_id', '')
            ->assertSeeHtml('wire:key="catalog-proposal-color-'.$item->id.'-'.$other->id.'"')
            ->call('saveItem')->assertHasErrors(['edit.color_id' => 'required'])
            ->assertSet('isEditing', true)->assertSet('editingId', $item->id)
            ->assertSee('Válasszon színt a kijelölt modellhez.')->assertSeeHtml('id="proposal-color-error"');
        $this->assertSame($original, $item->fresh()->only(array_keys($original)));
        $page->set('edit.color_id', $otherColor->id)->call('saveItem')->assertHasNoErrors()->assertSet('isEditing', false);
        $this->assertSame($other->id, $item->fresh()->product_id);
        $this->assertSame($otherColor->id, $item->fresh()->color_id);
        $this->assertSame('B99999W27_BLACK.jpg', $item->fresh()->proposal['filename']);
        $this->assertDatabaseCount('color_images', 0);
    }

    public function test_photo_editor_rejects_an_old_models_color_even_if_the_reset_hook_is_bypassed(): void
    {
        [$page, $item, $other] = $this->photoEditorScenario();
        // A whole-array update must still be checked by the service, not just the UI.
        $page->set('edit', ['product_id' => $other->id, 'color_id' => $this->color->id, 'ordinal' => 0])
            ->call('saveItem')->assertHasErrors(['edit.color_id'])->assertSet('isEditing', true)
            ->assertSee('A kiválasztott szín nem tartozik a kijelölt modellhez');
        $this->assertSame($this->product->id, $item->fresh()->product_id);
        $this->assertSame($this->color->id, $item->fresh()->color_id);
    }

    public function test_photo_editor_missing_model_shows_a_model_field_error_instead_of_a_page_error(): void
    {
        [$page, $item] = $this->photoEditorScenario();
        $page->set('edit.product_id', '')->call('saveItem')->assertHasErrors(['edit.product_id' => 'required', 'edit.color_id' => 'required'])
            ->assertSet('isEditing', true)->assertSee('Válasszon modellt.')->assertSeeHtml('id="proposal-product-error"');
        $this->assertSame($this->product->id, $item->fresh()->product_id);
    }

    public function test_photo_editor_missing_or_removed_colors_show_a_field_error_without_saving(): void
    {
        [$page, $item] = $this->photoEditorScenario();
        $page->set('edit.color_id', 2147483647)->call('saveItem')->assertHasErrors(['edit.color_id'])
            ->assertSet('isEditing', true)->assertSee('vagy már nem elérhető');
        $this->assertSame($this->color->id, $item->fresh()->color_id);
    }

    public function test_photo_editor_clears_the_color_again_when_switching_back_to_the_original_model(): void
    {
        [$page, $item, $other, $otherColor] = $this->photoEditorScenario();
        $page->set('edit.product_id', $other->id)->set('edit.color_id', $otherColor->id)
            ->set('edit.product_id', $this->product->id)->assertSet('edit.color_id', '')
            ->call('saveItem')->assertHasErrors(['edit.color_id' => 'required']);
        $this->assertSame($this->product->id, $item->fresh()->product_id);
    }

    public function test_photo_editor_color_only_changes_still_work(): void
    {
        [$page, $item] = $this->photoEditorScenario();
        $color = Color::create(['product_id' => $this->product->id, 'code' => '02', 'name_hu' => 'NAVY', 'active' => true]);
        $page->set('edit.color_id', $color->id)->call('saveItem')->assertHasNoErrors()->assertSet('isEditing', false);
        $this->assertSame($this->product->id, $item->fresh()->product_id);
        $this->assertSame($color->id, $item->fresh()->color_id);
        $this->assertSame('B10024W27_NAVY.jpg', $item->fresh()->proposal['filename']);
    }

    public function test_photo_filename_and_manual_pairing_are_stored_without_touching_master(): void
    {
        $run = $this->ready('photos');
        $item = $this->proposal($run, ['kind' => 'photos']);
        $this->processor->editItem($this->admin, $item, ['product_id' => $this->product->id, 'color_id' => $this->color->id, 'ordinal' => 2]);
        $this->assertSame('B10024W27_BLACK_2.jpg', $item->fresh()->proposal['filename']);
        $this->assertDatabaseCount('color_images', 0);
    }

    public function test_photo_rename_does_not_publish_database_urls_until_the_separate_url_operation(): void
    {
        $run = $this->ready('photos');
        $file = $this->processor->artifact($run, 'photo-test.jpg');
        $image = imagecreatetruecolor(20, 20);
        imagejpeg($image, $file);
        imagedestroy($image);
        $item = $this->proposal($run, ['kind' => 'photos', 'color_id' => $this->color->id, 'before' => [],
            'proposal' => ['product_id' => $this->product->id, 'color_id' => $this->color->id, 'ordinal' => 0, 'filename' => 'B10024W27_BLACK.jpg'],
            'evidence' => ['publish_file' => 'photo-test.jpg', 'publish_sha256' => hash_file('sha256', $file)]]);
        $this->apply($run, [$item->id]);
        $this->assertSame('applied', $run->fresh()->status);
        $this->assertFileExists(public_path($item->fresh()->applied['image_url']));
        $this->assertDatabaseCount('color_images', 0);
        $urlRun = $this->processor->start($this->admin, $this->batch, 'urls');
        $this->processor->execute($urlRun);
        $this->assertSame('ready', $urlRun->fresh()->status);
        $this->apply($urlRun->fresh(), $urlRun->items()->pluck('id')->all());
        $this->assertSame('applied', $urlRun->fresh()->status);
        $this->assertDatabaseHas('color_images', ['product_id' => $this->product->id, 'color_id' => $this->color->id, 'sort_order' => 1]);
        $this->processor->rollback($this->admin, $urlRun->fresh());
        $this->assertDatabaseCount('color_images', 0);
    }

    public function test_photo_urls_use_unit_steps_replace_legacy_primary_and_preserve_other_slots(): void
    {
        $primary = ColorImage::create(['product_id' => $this->product->id, 'color_id' => $this->color->id,
            'sort_order' => 1, 'image_url' => 'color-images/old-primary.jpg', 'active' => true]);
        $untouched = ColorImage::create(['product_id' => $this->product->id, 'color_id' => $this->color->id,
            'sort_order' => 10, 'image_url' => 'color-images/existing-extra.jpg', 'active' => true]);
        $photos = $this->ready('photos');
        File::ensureDirectoryExists(public_path('product-images'));
        foreach ([0, 1, 2] as $ordinal) {
            $url = 'product-images/test-'.$ordinal.'.jpg';
            $upload = UploadedFile::fake()->image('image.jpg');
            File::put(public_path($url), file_get_contents($upload->getRealPath()));
            $this->proposal($photos, ['kind' => 'photos', 'color_id' => $this->color->id, 'state' => 'applied',
                'proposal' => ['ordinal' => $ordinal, 'filename' => 'test-'.$ordinal.'.jpg'],
                'applied' => ['image_url' => $url]]);
        }
        $run = $this->processor->start($this->admin, $this->batch, 'urls');
        $this->processor->execute($run);
        $items = $run->items()->where('state', 'proposed')->orderBy('id')->get();
        $orders = $items->pluck('proposal.sort_order')->sort()->values()->all();
        $this->assertSame([1, 2, 3], $orders);
        $first = $items->firstWhere('proposal.sort_order', 1);
        $this->assertSame($primary->id, $first->before['id']);
        $this->apply($run->fresh(), $items->pluck('id')->all());
        $this->assertSame('product-images/test-0.jpg', $primary->fresh()->image_url);
        $this->assertDatabaseCount('color_images', 4);
        $this->assertSame('color-images/existing-extra.jpg', $untouched->fresh()->image_url);
        $this->processor->rollback($this->admin, $run->fresh());
        $this->assertSame('color-images/old-primary.jpg', $primary->fresh()->image_url);
        $this->assertDatabaseCount('color_images', 2);
    }

    public function test_arbitrary_urls_and_internal_addresses_are_not_fetched(): void
    {
        Http::preventStrayRequests();
        $checker = app(CatalogImageUrlChecker::class);
        $this->assertStringContainsString('Külső URL', $checker->check('http://127.0.0.1/private.jpg'));
        $this->assertStringContainsString('Külső URL', $checker->check('https://untrusted.example/image.jpg'));
        $this->assertSame('Tiltott helyi útvonal', $checker->check('/../.env'));
        $this->assertSame('Tiltott helyi útvonal', $checker->check('/%2e%2e/.env'));
    }

    public function test_zip_traversal_is_rejected_without_writing_outside_the_private_batch(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'catzip');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('../escape.jpg', 'not an image');
        $zip->close();
        $upload = new UploadedFile($path, 'photos.zip', 'application/zip', null, true);
        $this->expectException(ValidationException::class);
        try {
            $this->processor->createBatch($this->admin, $this->catalog, $this->pdf(), [], $upload);
        } finally {
            unlink($path);
            $this->assertDatabaseCount('catalog_processing_batches', 1);
        }
    }

    public function test_non_admin_and_partner_cannot_view_private_assets_or_upload(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('admin.catalog-processing.pdf', $this->batch))->assertForbidden();
        $this->post(route('admin.catalog-processing.upload'), [])->assertForbidden();
        $this->assertFalse(CatalogProcessing::canAccess());
    }

    public function test_process_permission_does_not_grant_apply_permission(): void
    {
        $user = User::factory()->create();
        $role = Role::findOrCreate('catalog-reviewer', 'web');
        $role->givePermissionTo('Process:Catalog');
        $user->assignRole($role);
        $run = $this->ready();
        $item = $this->proposal($run);
        $this->expectException(AuthorizationException::class);
        $this->processor->requestApply($user, $run, [$item->id]);
    }

    public function test_page_renders_and_retains_a_manual_proposal_without_master_writes(): void
    {
        $run = $this->ready();
        $item = $this->proposal($run);
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->assertSee('Termékfotók párosítása')->assertSee('JPG-k készítése')
            ->call('editItem', $item->id)->assertDispatched('open-modal', id: 'catalog-proposal-edit')
            ->set('edit.catalog_page', 8)->call('saveItem')->assertDispatched('close-modal', id: 'catalog-proposal-edit')
            ->assertHasNoErrors()->call('selectAll')->assertSet('selected', [(string) $item->id]);
        $this->assertSame(8, $item->fresh()->proposal['catalog_page']);
        $this->assertSame(2, $this->product->fresh()->catalog_page);
        app()->usePublicPath(base_path('public'));
        try {
            $response = $this->get(CatalogProcessing::getUrl(['batch' => $this->batch->id]));
        } finally {
            app()->usePublicPath($this->publicRoot);
        }
        $response->assertOk()->assertSee('Katalógus feldolgozása')->assertSee('Javaslat javítása')->assertDontSee('Futás visszavonása');
        if (getenv('CATALOG_CAPTURE') === '1') {
            File::ensureDirectoryExists(base_path('.tmp/catalog-qa/ui'));
            File::put(base_path('.tmp/catalog-qa/ui/workbench.html'), $response->getContent());
        }
    }

    public function test_rendered_pages_only_switch_catalog_after_confirmation_and_can_be_rolled_back(): void
    {
        $run = $this->ready('pages');
        $path = $this->processor->artifact($run, 'page-001.jpg');
        $image = imagecreatetruecolor(20, 20);
        imagejpeg($image, $path);
        imagedestroy($image);
        $before = $this->catalog->only(['pdf_file', 'image_folder', 'page_offset']);
        $item = $this->proposal($run, ['kind' => 'pages', 'before' => $before,
            'proposal' => ['page_count' => 1], 'evidence' => ['pages' => [['page' => 1, 'file' => 'page-001.jpg', 'sha256' => hash_file('sha256', $path)]]]]);
        $this->assertSame('old-folder', $this->catalog->fresh()->image_folder);
        $this->apply($run, [$item->id]);
        $this->assertSame('applied', $run->fresh()->status);
        $this->assertFileExists(public_path('catalog-pages/'.$this->catalog->fresh()->image_folder.'/page-001.jpg'));
        $this->processor->rollback($this->admin, $run->fresh());
        $this->assertSame($before, $this->catalog->fresh()->only(['pdf_file', 'image_folder', 'page_offset']));
    }

    public function test_reviewer_can_review_but_does_not_see_apply_or_rollback_buttons(): void
    {
        $user = User::factory()->create();
        $role = Role::findOrCreate('catalog-reviewer', 'web');
        $role->givePermissionTo('Process:Catalog');
        $user->assignRole($role);
        $this->actingAs($user);
        $run = $this->ready();
        $this->proposal($run);
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->assertSee('Javaslat javítása')->assertDontSee('Kijelölt változások alkalmazása')->assertDontSee('Futás visszavonása');
    }

    #[DataProvider('workerPhotoFileNames')]
    public function test_a_digital_pdf_runs_through_the_actual_python_subprocess_when_configured(string $filename, string $modelSource): void
    {
        $python = getenv('CATALOG_TEST_PYTHON');
        if (! $python) {
            $this->markTestSkipped('Set CATALOG_TEST_PYTHON for the local end-to-end worker test.');
        }
        config(['catalog-processing.python' => $python]);
        $text = 'BT /F1 12 Tf 50 700 Td (B10-024W27 EMIRO BLACK) Tj ET';
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>', '<< /Length '.strlen($text).">>\nstream\n".$text."\nendstream"];
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf('%010d 00000 n ', $offset)."\n";
        }
        $pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
        $batch = $this->processor->createBatch($this->admin, $this->catalog, UploadedFile::fake()->createWithContent('digital.pdf', $pdf),
            [UploadedFile::fake()->image($filename, 80, 80)], null);
        foreach (['validation', 'metadata', 'pages'] as $operation) {
            $run = $this->processor->start($this->admin, $batch, $operation, 150);
            $this->processor->execute($run);
            $this->assertSame('ready', $run->fresh()->status, $run->fresh()->error ?? '');
            $this->assertSame(1, $run->fresh()->summary['page_count']);
            if ($operation === 'validation') {
                $this->assertSame([], $run->fresh()->summary['duplicates']);
                $this->assertSame(1, $run->fresh()->summary['checked_models']);

                continue;
            }
            $item = $run->items()->firstOrFail();
            if ($operation === 'metadata') {
                $this->assertSame(1, $item->proposal['catalog_page']);
                $this->assertSame(10, $item->proposal['catalog_sort']);
            } else {
                $this->assertFileExists($this->processor->artifact($run, 'page-001.jpg'));
            }
        }
        $this->assertSame(2, $this->product->fresh()->catalog_page);
        $photoRun = $this->processor->start($this->admin, $batch, 'photos');
        $this->processor->execute($photoRun);
        $this->assertSame('ready', $photoRun->fresh()->status, $photoRun->fresh()->error ?? '');
        $photo = $photoRun->items()->firstOrFail();
        $this->assertSame('B10024W27_BLACK.jpg', $photo->proposal['filename']);
        $this->assertSame('filename', $photo->evidence['method']);
        $this->assertSame($modelSource, $photo->evidence['identity']['model_source']);
        $this->assertTrue($photo->evidence['identity']['model_identified']);
        $this->assertTrue($photo->evidence['identity']['color_identified']);
        $this->get(route('admin.catalog-processing.image', $photo))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->apply($photoRun->fresh(), [$photo->id]);
        $this->assertSame('applied', $photoRun->fresh()->status);
        $this->assertDatabaseCount('color_images', 0);
        $this->get(route('admin.catalog-processing.photos', $photoRun))->assertDownload('termekfotok-'.$photoRun->id.'.zip');
        $urls = $this->processor->start($this->admin, $batch, 'urls');
        $this->processor->execute($urls);
        $this->apply($urls->fresh(), $urls->items()->pluck('id')->all());
        $this->assertSame('applied', $urls->fresh()->status);
        $this->assertDatabaseCount('color_images', 1);
    }

    public static function workerPhotoFileNames(): array
    {
        return ['full code' => ['B10024W27_BLACK.png', 'code'],
            'seasonless code' => ['1_B10024_E_BLACK.png', 'code_without_season']];
    }

    public function test_upload_automatically_queues_duplicate_validation_without_writing_products(): void
    {
        $this->post(route('admin.catalog-processing.upload'), ['catalog_id' => $this->catalog->id,
            'pdf' => $this->pdf(), 'expected_photos' => 0])->assertRedirect();
        $run = CatalogProcessingRun::latest('id')->firstOrFail();
        $this->assertSame('validation', $run->operation);
        $this->assertSame('queued', $run->status);
        Queue::assertPushed(ProcessCatalog::class, fn ($job) => $job->runId === $run->id && ! $job->apply);
        $this->assertSame(2, $this->product->fresh()->catalog_page);
    }

    public function test_zip_windows_metadata_is_ignored_but_unsafe_files_are_not(): void
    {
        $photo = UploadedFile::fake()->image('test.jpg');
        $path = tempnam(sys_get_temp_dir(), 'catzip');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFile($photo->getRealPath(), 'pictures/test.jpg');
        $zip->addFromString('pictures/Thumbs.db', 'metadata');
        $zip->addFromString('pictures/thumb.db', 'metadata');
        $zip->addFromString('desktop.ini', 'metadata');
        $zip->close();
        try {
            $batch = $this->processor->createBatch($this->admin, $this->catalog, $this->pdf(), [],
                new UploadedFile($path, 'photos.zip', 'application/zip', null, true));
            $this->assertCount(1, $batch->images);
            $zip->open($path);
            $zip->addFromString('../Thumbs.db', 'unsafe');
            $zip->close();
            $this->expectException(ValidationException::class);
            $this->processor->createBatch($this->admin, $this->catalog, $this->pdf(), [],
                new UploadedFile($path, 'photos.zip', 'application/zip', null, true));
        } finally {
            unlink($path);
        }
    }

    public function test_remaining_proposals_can_be_applied_after_a_partial_or_legacy_completed_run(): void
    {
        $other = $this->product->replicate();
        $other->model_code = 'B99999W27';
        $other->save();
        $run = $this->ready();
        $one = $this->proposal($run);
        $two = $this->proposal($run, ['product_id' => $other->id]);
        $this->apply($run, [$one->id]);
        $this->assertSame('ready', $run->fresh()->status);
        $this->assertSame(1, $run->fresh()->summary['last_application']['remaining']);
        // Old releases prematurely closed partial runs. No database repair is needed.
        $run->update(['status' => 'applied']);
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->call('selectAll')->assertSet('selected', [(string) $two->id]);
        $this->apply($run->fresh(), [$two->id]);
        $this->assertSame('applied', $run->fresh()->status);
        $this->assertSame(0, $run->fresh()->summary['last_application']['remaining']);
        $this->assertCount(2, $run->fresh()->summary['applications']);
        $this->assertSame(4, $other->fresh()->catalog_page);
    }

    public function test_partial_photo_packages_remain_available_to_url_proposals(): void
    {
        $run = $this->ready('photos');
        $item = $this->proposal($run, ['kind' => 'photos', 'state' => 'applied', 'color_id' => $this->color->id,
            'proposal' => ['ordinal' => 0, 'filename' => 'test.jpg'], 'applied' => ['image_url' => 'missing.jpg']]);
        $urls = $this->processor->start($this->admin, $this->batch, 'urls');
        $this->processor->execute($urls);
        $this->assertSame(1, $urls->items()->count());
        $this->assertSame('missing.jpg', $urls->items()->firstOrFail()->proposal['image_url']);
    }

    public function test_pagination_uses_filament_and_completed_apply_is_visible(): void
    {
        $run = $this->ready();
        for ($i = 0; $i < 51; $i++) {
            $this->metadataItem($run, ['catalog_page' => 4, 'page_source' => 'footer', 'issues' => [],
                'group' => ['name' => "MEN'S SHOES", 'sort' => 20, 'toc_pdf_page' => 1, 'start' => 4],
                'exclusivity' => ['status' => 'recognized', 'value' => 'Normál AH']]);
        }
        $run->update(['summary' => ['last_application' => ['count' => 3, 'remaining' => 51]]]);
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->assertSeeHtml('fi-pagination')->assertSee('most már ellenőrizhetők')
            ->assertSee('51 alkalmazható javaslat')->assertDontSeeHtml('class="w-5 h-5"');
        if (getenv('CATALOG_CAPTURE') === '1') {
            app()->usePublicPath(base_path('public'));
            try {
                $response = $this->get(CatalogProcessing::getUrl(['batch' => $this->batch->id]));
                File::ensureDirectoryExists(base_path('.tmp/catalog-qa/ui'));
                File::put(base_path('.tmp/catalog-qa/ui/workbench.html'), $response->getContent());
                $editor = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
                    ->call('editItem', $run->items()->firstOrFail()->id);
                File::put(base_path('.tmp/catalog-qa/ui/editor.html'), $editor->html());
                File::put(base_path('.tmp/catalog-qa/ui/editor-response.json'), json_encode([
                    'snapshot' => $editor->snapshot, 'effects' => $editor->effects,
                ], JSON_THROW_ON_ERROR));
            } finally {
                app()->usePublicPath($this->publicRoot);
            }
        }
    }

    public function test_cleanup_only_removes_the_exact_private_run_directory_and_preserves_audit_and_public_files(): void
    {
        $run = $this->ready();
        $item = $this->proposal($run);
        $artifact = $this->processor->artifact($run, 'page-001.jpg');
        File::put($artifact, 'private work');
        File::ensureDirectoryExists(public_path('product-images/catalog-run-'.$run->id));
        $published = public_path('product-images/catalog-run-'.$run->id.'/saved.jpg');
        File::put($published, 'public image');
        $other = $this->ready();
        $otherArtifact = $this->processor->artifact($other, 'page-001.jpg');
        File::put($otherArtifact, 'other work');
        $cleanup = app(CatalogCleanup::class);
        $plan = $cleanup->preview($this->admin, $run);
        $this->assertSame(strlen('private work'), $plan['bytes']);
        $result = $cleanup->clean($this->admin, $run);
        $this->assertTrue($result['complete']);
        $this->assertFileDoesNotExist($artifact);
        $this->assertFileExists($published);
        $this->assertFileExists($otherArtifact);
        Storage::disk('local')->assertExists($this->batch->pdf_path);
        $this->assertNotNull($item->fresh());
        $this->assertSame($this->admin->id, $run->fresh()->summary['cleanup']['user_id']);
        $this->expectException(ValidationException::class);
        $this->processor->requestApply($this->admin, $run->fresh(), [$item->id]);
    }

    public function test_shared_sources_cannot_be_removed_until_other_runs_are_cleaned(): void
    {
        $one = $this->ready();
        $two = $this->ready();
        $cleanup = app(CatalogCleanup::class);
        try {
            $cleanup->clean($this->admin, $one, true);
            $this->fail('Shared sources were not protected');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('többi futás', $exception->getMessage());
        }
        $cleanup->clean($this->admin, $two);
        $cleanup->clean($this->admin, $one, true);
        Storage::disk('local')->assertMissing($this->batch->pdf_path);
        $this->get(route('admin.catalog-processing.pdf', $this->batch))->assertGone();
        $this->expectException(ValidationException::class);
        $this->processor->start($this->admin, $this->batch, 'metadata');
    }

    public function test_cleanup_rejects_active_batches_and_requires_apply_permission(): void
    {
        $run = $this->ready();
        $pending = $this->processor->start($this->admin, $this->batch, 'metadata');
        $cleanup = app(CatalogCleanup::class);
        try {
            $cleanup->clean($this->admin, $run);
            $this->fail('An active batch was cleaned');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('háttérfeladat', $exception->getMessage());
        }
        $pending->update(['status' => 'failed']);
        $reviewer = User::factory()->create();
        $role = Role::findOrCreate('cleanup-reviewer', 'web');
        $role->givePermissionTo('Process:Catalog');
        $reviewer->assignRole($role);
        $this->expectException(AuthorizationException::class);
        $cleanup->clean($reviewer, $run);
    }

    public function test_cleanup_rejects_a_tampered_source_path_without_deleting_anything(): void
    {
        $run = $this->ready();
        $artifact = $this->processor->artifact($run, 'keep.jpg');
        File::put($artifact, 'keep');
        $this->batch->update(['pdf_path' => 'catalog-processing/../../.env']);
        $this->expectException(ValidationException::class);
        try {
            app(CatalogCleanup::class)->clean($this->admin, $run, true);
        } finally {
            $this->assertFileExists($artifact);
        }
    }

    public function test_incomplete_cleanup_is_audited_and_cannot_leave_an_applicable_preview(): void
    {
        $run = $this->ready();
        $item = $this->proposal($run);
        $artifact = $this->processor->artifact($run, 'keep.jpg');
        File::put($artifact, 'keep');
        File::partialMock()->shouldReceive('deleteDirectory')->once()->with(dirname($artifact))->andReturnFalse();
        $result = app(CatalogCleanup::class)->clean($this->admin, $run);
        $this->assertFalse($result['complete']);
        $this->assertFalse($run->fresh()->summary['cleanup']['complete']);
        $this->expectException(ValidationException::class);
        $this->processor->requestApply($this->admin, $run->fresh(), [$item->id]);
    }

    public function test_cleanup_confirmation_shows_scope_and_does_not_delete_until_confirmed(): void
    {
        $run = $this->ready();
        $artifact = $this->processor->artifact($run, 'test.jpg');
        File::put($artifact, 'private file');
        $component = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->set('runId', $run->id)
            ->mountAction('cleanRun')->assertActionMounted('cleanRun');
        $action = $component->instance()->getMountedAction();
        $this->assertSame('Fájlok végleges törlése?', $action->getModalHeading());
        $this->assertStringContainsString('runs/'.$run->id, $action->getModalContent()->render());
        $this->assertStringContainsString('A törlés végleges', $action->getModalContent()->render());
        $this->assertFileExists($artifact);
        $component->callMountedAction()->assertHasNoErrors();
        $this->assertFileDoesNotExist($artifact);
        $this->assertTrue($run->fresh()->summary['cleanup']['complete']);
    }

    public function test_complete_batch_deletion_removes_all_private_files_and_run_records_but_preserves_applied_masters_and_public_files(): void
    {
        $photoRun = $this->ready('photos');
        $photo = $this->uncertainPhoto($photoRun, 0, ['state' => 'proposed']);
        $this->apply($photoRun, [$photo->id]);
        $urlRun = $this->processor->start($this->admin, $this->batch, 'urls');
        $this->processor->execute($urlRun);
        $urlItem = $urlRun->items()->where('kind', 'urls')->firstOrFail();
        $this->apply($urlRun->fresh(), [$urlItem->id]);
        $metadataRun = $this->ready();
        $metadata = $this->proposal($metadataRun);
        $this->apply($metadataRun, [$metadata->id]);
        $pageRun = $this->ready('pages');
        $pageFile = $this->processor->artifact($pageRun, 'page-001.jpg');
        File::put($pageFile, 'page pixels');
        $pageItem = $this->proposal($pageRun, ['kind' => 'pages', 'before' => $this->catalog->fresh()->only(['pdf_file', 'image_folder', 'page_offset']),
            'proposal' => ['page_count' => 1], 'evidence' => ['pages' => [['page' => 1, 'file' => 'page-001.jpg', 'sha256' => hash_file('sha256', $pageFile)]]]]);
        $this->apply($pageRun, [$pageItem->id]);
        $sourceFolder = dirname($this->batch->pdf_path);
        Storage::disk('local')->put($sourceFolder.'/original.jpg', 'original upload');
        $otherBatch = $this->processor->createBatch($this->admin, $this->catalog->fresh(), $this->pdf(), [], null);
        $otherRun = $otherBatch->runs()->create(['operation' => 'metadata', 'status' => 'ready', 'settings' => []]);
        $otherFile = $this->processor->artifact($otherRun, 'keep.jpg');
        File::put($otherFile, 'other batch');
        $productBefore = $this->product->fresh()->getAttributes();
        $catalogBefore = $this->catalog->fresh()->getAttributes();
        $image = ColorImage::sole();
        $imageBefore = $image->getAttributes();
        $published = public_path($image->image_url);
        $publicPdf = public_path($this->catalog->fresh()->pdf_file);
        $publicPage = public_path('catalog-pages/'.$this->catalog->fresh()->image_folder.'/page-001.jpg');
        $hashes = array_map(fn ($path) => hash_file('sha256', $path), [$published, $publicPdf, $publicPage]);
        $batchRunIds = $this->batch->runs()->pluck('id');
        $cleanup = app(CatalogCleanup::class);
        $plan = $cleanup->previewBatch($this->admin, $this->batch);
        $this->assertSame(4, $plan['runs']);
        $this->assertSame(4, $plan['items']);
        $this->assertGreaterThan(0, $plan['bytes']);
        Log::spy();
        $result = $cleanup->deleteBatch($this->admin, $this->batch);
        $this->assertTrue($result['complete']);
        $this->assertDatabaseMissing('catalog_processing_batches', ['id' => $this->batch->id]);
        $this->assertSame(0, CatalogProcessingRun::whereIn('id', $batchRunIds)->count());
        $this->assertSame(0, CatalogProcessingItem::whereIn('run_id', $batchRunIds)->count());
        foreach ($plan['targets'] as $target) {
            $this->assertDirectoryDoesNotExist($target['path']);
        }
        $this->assertSame($productBefore, $this->product->fresh()->getAttributes());
        $this->assertSame($catalogBefore, $this->catalog->fresh()->getAttributes());
        $this->assertSame($imageBefore, $image->fresh()->getAttributes());
        $this->assertSame($hashes, array_map(fn ($path) => hash_file('sha256', $path), [$published, $publicPdf, $publicPage]));
        $this->assertFileExists($otherFile);
        Storage::disk('local')->assertExists($otherBatch->pdf_path);
        $this->assertNotNull($otherRun->fresh());
        Log::shouldHaveReceived('notice')->once()->withArgs(fn ($message, $context) => $message === 'Katalógus munkamenet végleg törölve' && $context['batch_id'] === $this->batch->id && $context['user_id'] === $this->admin->id);
    }

    public function test_whole_batch_confirmation_works_without_a_selected_run_and_does_not_delete_until_confirmed(): void
    {
        $run = $this->ready();
        $this->proposal($run);
        $artifact = $this->processor->artifact($run, 'keep.jpg');
        File::put($artifact, 'working preview');
        $component = Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)
            ->assertSet('runId', null)->assertActionVisible('deleteBatch')
            ->mountAction('deleteBatch')->assertActionMounted('deleteBatch');
        $action = $component->instance()->getMountedAction();
        $this->assertStringContainsString('végleges törlése', $action->getModalHeading());
        $this->assertStringContainsString('A törlés végleges', $action->getModalContent()->render());
        $this->assertStringContainsString('megmaradnak', $action->getModalContent()->render());
        $this->assertFileExists($artifact);
        $this->assertNotNull($this->batch->fresh());
        $component->callMountedAction()->assertHasNoErrors()->assertRedirect(CatalogProcessing::getUrl())
            ->assertSet('batchId', null)->assertSet('runId', null);
        $this->assertFileDoesNotExist($artifact);
        $this->assertDatabaseMissing('catalog_processing_batches', ['id' => $this->batch->id]);
    }

    public function test_batch_with_no_runs_and_batch_with_already_cleaned_runs_can_both_be_deleted(): void
    {
        $cleanup = app(CatalogCleanup::class);
        $empty = $this->processor->createBatch($this->admin, $this->catalog, $this->pdf(), [], null);
        $this->assertSame(0, $cleanup->previewBatch($this->admin, $empty)['runs']);
        $this->assertTrue($cleanup->deleteBatch($this->admin, $empty)['complete']);
        Storage::disk('local')->assertMissing($empty->pdf_path);
        $run = $this->ready();
        $cleanup->clean($this->admin, $run, true);
        $plan = $cleanup->previewBatch($this->admin, $this->batch);
        $this->assertSame(0, $plan['files']);
        $this->assertTrue($cleanup->deleteBatch($this->admin, $this->batch)['complete']);
        $this->assertDatabaseCount('catalog_processing_batches', 0);
        $this->assertDatabaseCount('catalog_processing_runs', 0);
    }

    public function test_batch_deletion_does_not_follow_a_changed_selection_after_confirmation_opens(): void
    {
        $other = $this->processor->createBatch($this->admin, $this->catalog, $this->pdf(), [], null);
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)
            ->mountAction('deleteBatch')->assertSet('deletingBatchId', $this->batch->id)
            ->set('batchId', $other->id)->assertSet('deletingBatchId', null)
            ->callMountedAction()->assertHasErrors('catalog');
        $this->assertNotNull($this->batch->fresh());
        $this->assertNotNull($other->fresh());
        Storage::disk('local')->assertExists($this->batch->pdf_path);
        Storage::disk('local')->assertExists($other->pdf_path);
    }

    public function test_batch_deletion_rechecks_active_runs_and_requires_apply_permission_on_the_server(): void
    {
        $cleanup = app(CatalogCleanup::class);
        $run = $this->ready();
        foreach (['queued', 'running', 'applying'] as $status) {
            $run->update(['status' => $status]);
            try {
                $cleanup->deleteBatch($this->admin, $this->batch);
                $this->fail('Active batch was deleted');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('háttérfeladat', $exception->getMessage());
            }
            $this->assertNotNull($this->batch->fresh());
            Storage::disk('local')->assertExists($this->batch->pdf_path);
        }
        $run->update(['status' => 'ready']);
        $reviewer = User::factory()->create();
        $role = Role::findOrCreate('batch-cleanup-reviewer', 'web');
        $role->givePermissionTo('Process:Catalog');
        $reviewer->assignRole($role);
        $this->actingAs($reviewer);
        Livewire::test(CatalogProcessing::class)->set('batchId', $this->batch->id)->assertActionHidden('deleteBatch');
        $this->expectException(AuthorizationException::class);
        $cleanup->deleteBatch($reviewer, $this->batch);
    }

    public function test_whole_batch_preflight_rejects_shared_or_tampered_sources_before_any_files_are_deleted(): void
    {
        $run = $this->ready();
        $file = $this->processor->artifact($run, 'keep.jpg');
        File::put($file, 'keep');
        $shared = $this->processor->createBatch($this->admin, $this->catalog, $this->pdf(), [], null);
        $shared->update(['pdf_path' => $this->batch->pdf_path]);
        $cleanup = app(CatalogCleanup::class);
        try {
            $cleanup->deleteBatch($this->admin, $this->batch);
            $this->fail('Shared sources were deleted');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Másik munkamenet', $exception->getMessage());
        }
        $this->assertFileExists($file);
        $this->assertArrayNotHasKey('cleanup', $run->fresh()->summary ?? []);
        $this->batch->update(['pdf_path' => 'catalog-processing/../../.env']);
        try {
            $cleanup->deleteBatch($this->admin, $this->batch);
            $this->fail('Unsafe path was accepted');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('forráskönyvtár', $exception->getMessage());
        }
        $this->assertFileExists($file);
        $this->assertArrayNotHasKey('cleanup', $run->fresh()->summary ?? []);
    }

    public function test_partial_batch_filesystem_failure_retains_all_records_blocks_apply_and_can_be_retried(): void
    {
        $one = $this->ready();
        $item = $this->proposal($one);
        $two = $this->ready();
        $artifact = $this->processor->artifact($one, 'preview.jpg');
        File::put($artifact, 'private preview');
        File::partialMock()->shouldReceive('deleteDirectory')->once()->with(dirname($artifact))->andReturnFalse();
        $cleanup = app(CatalogCleanup::class);
        $this->assertFalse($cleanup->deleteBatch($this->admin, $this->batch)['complete']);
        $this->assertNotNull($this->batch->fresh());
        $this->assertFalse($one->fresh()->summary['cleanup']['complete']);
        $this->assertFalse($two->fresh()->summary['cleanup']['complete']);
        try {
            $this->processor->requestApply($this->admin, $one->fresh(), [$item->id]);
            $this->fail('Partially deleted preview remained applicable');
        } catch (ValidationException) {
            $this->assertNotNull($item->fresh());
        }
        File::swap(new Filesystem);
        $this->assertTrue($cleanup->deleteBatch($this->admin, $this->batch)['complete']);
        $this->assertDatabaseMissing('catalog_processing_batches', ['id' => $this->batch->id]);
    }

    public function test_batch_database_failure_after_file_removal_retains_retry_state_and_run_records(): void
    {
        $run = $this->ready();
        $item = $this->proposal($run);
        $fail = true;
        CatalogProcessingBatch::deleting(function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('simulated batch delete failure');
            }
        });
        $cleanup = app(CatalogCleanup::class);
        $this->assertFalse($cleanup->deleteBatch($this->admin, $this->batch)['complete']);
        $this->assertNotNull($item->fresh());
        $this->assertNotNull($run->fresh());
        $this->assertTrue($run->fresh()->summary['cleanup']['batch_deletion']);
        Storage::disk('local')->assertMissing($this->batch->pdf_path);
        $fail = false;
        $this->assertTrue($cleanup->deleteBatch($this->admin, $this->batch)['complete']);
        $this->assertDatabaseMissing('catalog_processing_items', ['id' => $item->id]);
    }

    public function test_batch_deletion_checks_the_directory_is_actually_gone_even_if_the_filesystem_reports_success(): void
    {
        $run = $this->ready();
        $path = $this->processor->artifact($run, 'keep.jpg');
        File::put($path, 'not removed');
        File::partialMock()->shouldReceive('deleteDirectory')->once()->with(dirname($path))->andReturnTrue();
        $result = app(CatalogCleanup::class)->deleteBatch($this->admin, $this->batch);
        $this->assertFalse($result['complete']);
        $this->assertNotNull($this->batch->fresh());
        $this->assertFalse($run->fresh()->summary['cleanup']['complete']);
        $this->assertFileExists($path);
        File::swap(new Filesystem);
    }

    public function test_deleted_newer_photo_workspace_does_not_resurrect_an_older_package_on_later_url_scans(): void
    {
        $oldBatch = $this->processor->createBatch($this->admin, $this->catalog, $this->pdf(), [], null);
        $oldRun = $oldBatch->runs()->create(['operation' => 'photos', 'status' => 'applied', 'settings' => []]);
        $this->proposal($oldRun, ['kind' => 'photos', 'state' => 'applied', 'color_id' => $this->color->id,
            'proposal' => ['ordinal' => 0, 'filename' => 'old.jpg'], 'applied' => ['image_url' => 'old.jpg']]);
        $newRun = $this->ready('photos');
        $newUrl = 'product-images/catalog-run-'.$newRun->id.'/saved.jpg';
        $image = ColorImage::create(['product_id' => $this->product->id, 'color_id' => $this->color->id,
            'image_url' => $newUrl, 'sort_order' => 1, 'active' => true]);
        File::ensureDirectoryExists(dirname(public_path($newUrl)));
        File::put(public_path($newUrl), 'published photo');
        app(CatalogCleanup::class)->deleteBatch($this->admin, $this->batch);
        $urls = $this->processor->start($this->admin, $oldBatch, 'urls');
        $this->processor->execute($urls);
        $this->assertSame('ready', $urls->fresh()->status, $urls->fresh()->error ?? '');
        $this->assertSame(0, $urls->items()->where('state', 'proposed')->count());
        $this->assertSame('diagnostic', $urls->items()->sole()->state);
        $this->assertSame($newUrl, $image->fresh()->image_url);
        $this->assertFileExists(public_path($newUrl));
    }
}
