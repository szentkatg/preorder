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
use App\Models\ItemMainGroup;
use App\Models\OrderSheetType;
use App\Models\Product;
use App\Models\Season;
use App\Models\SizeRange;
use App\Models\User;
use App\Services\Catalogs\CatalogImageUrlChecker;
use App\Services\Catalogs\CatalogProcessor;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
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

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Storage::fake('local');
        $this->publicRoot = storage_path('framework/testing/catalog-public-'.bin2hex(random_bytes(5)));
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
        File::deleteDirectory($this->publicRoot);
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
        $this->assertSame('applied', $run->fresh()->status);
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

    public function test_scope_checks_reject_product_from_other_season_when_editing_a_photo(): void
    {
        $run = $this->ready('photos');
        $item = $this->proposal($run, ['kind' => 'photos']);
        $outside = $this->product->replicate();
        $outside->season_id = Season::create(['code' => 'W28', 'name' => 'Next', 'active' => true])->id;
        $outside->save();
        $this->expectException(ModelNotFoundException::class);
        $this->processor->editItem($this->admin, $item, ['product_id' => $outside->id, 'color_id' => $this->color->id, 'ordinal' => 0]);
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
        $this->assertDatabaseHas('color_images', ['product_id' => $this->product->id, 'color_id' => $this->color->id, 'sort_order' => 10]);
        $this->processor->rollback($this->admin, $urlRun->fresh());
        $this->assertDatabaseCount('color_images', 0);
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
            ->call('editItem', $item->id)->set('edit.catalog_page', 8)->call('saveItem')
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

    public function test_a_digital_pdf_runs_through_the_actual_python_subprocess_when_configured(): void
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
            [UploadedFile::fake()->image('B10024W27_BLACK.png', 80, 80)], null);
        foreach (['metadata', 'pages'] as $operation) {
            $run = $this->processor->start($this->admin, $batch, $operation, 150);
            $this->processor->execute($run);
            $this->assertSame('ready', $run->fresh()->status, $run->fresh()->error ?? '');
            $this->assertSame(1, $run->fresh()->summary['page_count']);
            $item = $run->items()->firstOrFail();
            if ($operation === 'metadata') {
                $this->assertSame(1, $item->proposal['catalog_page']);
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
}
