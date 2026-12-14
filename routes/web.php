<?php

use App\Http\Controllers\CatalogProcessingController;
use App\Http\Controllers\PartnerHelpController;
use App\Http\Controllers\PartnerProductImagesController;
use App\Livewire\Partner\AddressShow;
use App\Livewire\Partner\Auth\ForgotPassword;
use App\Livewire\Partner\Auth\Login;
use App\Livewire\Partner\Auth\ResetPassword;
use App\Livewire\Partner\BrandShow;
use App\Livewire\Partner\CatalogGroupOrder;
use App\Livewire\Partner\Dashboard;
use App\Livewire\Partner\OrderOverview;
use App\Livewire\Partner\OrderSelector;
use App\Livewire\Partner\OrderSummary;
use App\Livewire\Partner\PartnerOrderCoverage;
use App\Livewire\Partner\ProductList;
use App\Livewire\Partner\SeasonSelector;
use App\Livewire\Partner\SeasonShow;
use App\Livewire\Partner\SharedCatalogGroupOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:web')->prefix('admin/catalog-processing-files')->name('admin.catalog-processing.')->group(function () {
    Route::post('/upload', [CatalogProcessingController::class, 'store'])->name('upload');
    Route::get('/batch/{batch}/pdf', [CatalogProcessingController::class, 'pdf'])->name('pdf');
    Route::get('/item/{item}/image', [CatalogProcessingController::class, 'image'])->name('image');
    Route::get('/run/{run}/photos', [CatalogProcessingController::class, 'photos'])->name('photos');
    Route::get('/run/{run}/product/{product}/page', [CatalogProcessingController::class, 'productPage'])->name('product-page');
});

Route::get('/', function () {
    return view('welcome');
});

// Public, anonymised help remains accessible before login and during maintenance.
Route::get('/partner/help/{locale}', [PartnerHelpController::class, 'show'])
    ->name('partner.help')->where('locale', 'hu|en');
Route::get('/partner/help/{locale}/pdf', [PartnerHelpController::class, 'download'])
    ->name('partner.help.pdf')->where('locale', 'hu|en');

Route::post('/partner/logout', function (Request $request) {
    $locale = $request->session()->get('partner.locale');
    $languageId = $request->session()->get('partner.language_id');

    Auth::guard('partner')->logout();

    $request->session()->invalidate();
    $request->session()->regenerateToken();

    if (is_string($locale) && is_numeric($languageId)) {
        $request->session()->put([
            'partner.locale' => $locale,
            'partner.language_id' => (int) $languageId,
        ]);
    }

    return redirect()->route('partner.login');
})->name('partner.logout');

Route::get('/login', function () {
    return redirect()->route('partner.login');
})->name('login');

Route::get('/reset-password/{token}', function (string $token) {
    return redirect()->route('partner.password.reset', [
        'token' => $token,
        'email' => request('email'),
    ]);
})->name('password.reset');

Route::prefix('partner')
    ->name('partner.')
    ->middleware(['partner.locale', 'partner.available'])
    ->group(function () {
        Route::get('/login', Login::class)
            ->name('login');

        Route::get('/forgot-password', ForgotPassword::class)
            ->name('password.request');

        Route::get('/reset-password/{token}', ResetPassword::class)
            ->name('password.reset');

        Route::get(
            '/shared-orders/{shareLink:token}/catalog-groups/{catalogGroupName}',
            SharedCatalogGroupOrder::class
        )->name('shared-catalog-group-order');

        Route::get('/shared-orders/{shareLink:token}/products/{product}/images', [PartnerProductImagesController::class, 'shared'])
            ->whereNumber('product')->name('shared-product-images');

        Route::get('/select-season', SeasonSelector::class)
            ->middleware('auth:partner')
            ->name('seasons.select');

        Route::middleware(['auth:partner', 'partner.season'])
            ->group(function () {
                Route::get('/orders/select', OrderSelector::class)
                    ->name('orders.select');

                Route::get('/orders/{order}/overview', OrderOverview::class)
                    ->name('orders.overview');

                Route::get('/orders/{order}/products/{product}/images', [PartnerProductImagesController::class, 'show'])
                    ->whereNumber(['order', 'product'])->name('orders.product-images');

                Route::get('/order-coverage', PartnerOrderCoverage::class)
                    ->name('order-coverage');

                Route::get('/orders/summary/{season}/{brand}/{orderSheetType}', OrderSummary::class)
                    ->name('orders.summary');

                Route::get('/dashboard', Dashboard::class)
                    ->name('dashboard');

                Route::get(
                    '/seasons/{season}/addresses/{address}/brands/{brand}/types/{type}',
                    ProductList::class
                )->name('products.index');

                Route::get(
                    '/orders/{order}/catalog-groups/{catalogGroupName}',
                    CatalogGroupOrder::class
                )->name('catalog-group-order');

                Route::get('/seasons/{season}', SeasonShow::class)
                    ->name('seasons.show');

                Route::get('/seasons/{season}/addresses/{address}', AddressShow::class)
                    ->name('addresses.show');

                Route::get(
                    '/seasons/{season}/addresses/{address}/brands/{brand}',
                    BrandShow::class
                )->name('brands.show');
            });
    });
