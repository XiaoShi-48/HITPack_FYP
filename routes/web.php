<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\Admin\ProductManagerController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\OrderManagerController;
use App\Http\Controllers\Admin\ForecastController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\AccountController;


Route::get('/', [HomeController::class, 'index'])->name('home');
Route::redirect('/homepage', '/')->name('homepage');

Route::get('/about', function () {
    return view('about');
})->name('about');

Route::get('/sustainability', function () {
    return view('sustainability');
})->name('sustainability');

Route::get('/shipping', function () {
    return view('shipping');
})->name('shipping');

Route::resource('product', ProductController::class)
    ->only(['index', 'show']);

Route::get('/forgot-password', [AuthController::class, 'showForgotPasswordForm'])->name('password.request');
Route::post('/forgot-password', [AuthController::class, 'sendResetLink'])->name('password.email');
Route::get('/reset-password/{token}', [AuthController::class, 'showResetPasswordForm'])->name('password.reset');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('password.update');

//Consumer routes
Route::get('/login', function () {
    return view('auth.login');
})->name('login');

Route::post('/login', [AuthController::class, 'login'])->name('login.submit');

Route::get('/register', function () {
    return view('auth.register');
})->name('register');

Route::post('/register', [AuthController::class, 'register'])->name('register.submit');

Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

//Admin routes
Route::prefix('admin')->name('admin.')->group(function () {

    Route::get('/login', function () {
        return view('admin.login');
    })->name('login');

    Route::post('/login', [AuthController::class, 'adminLogin'])->name('login.submit');

    Route::middleware(['auth:admin', 'admin'])->group(function () {

        Route::get('/dashboard', [DashboardController::class, 'index'])
            ->name('dashboard');

        // PRODUCTS
        Route::resource('products', ProductManagerController::class);

        // ORDERS
        Route::get('/orders', [OrderManagerController::class, 'index'])
            ->name('orders.index');
        Route::put('/orders/{order}/status', [OrderManagerController::class, 'updateStatus'])
            ->name('orders.updateStatus');

        // FORECAST
        Route::get('/forecast', [ForecastController::class, 'index'])
            ->name('forecast.index');

        // SETTINGS
        Route::get('/settings', [SettingController::class, 'edit'])
            ->name('settings.edit');

        Route::put('/settings', [SettingController::class, 'update'])
            ->name('settings.update');
    });
});

//cart routes
Route::middleware(['auth'])->group(function () {

    // Shopping Cart Routes
    Route::get('/cart', [CartController::class,'index'])
        ->name('cart.index');

    Route::post('/cart/add', [CartController::class,'add'])
        ->name('cart.add');

    Route::post('/cart/update', [CartController::class,'update'])
        ->name('cart.update');

    Route::delete('/cart/remove', [CartController::class,'remove'])
        ->name('cart.remove');

    Route::delete('/cart/clear', [CartController::class,'clear'])
        ->name('cart.clear');


    // Checkout Routes
    Route::get('/checkout/review', [CartController::class,'checkoutReview'])
        ->name('checkout.review');

    Route::post('/checkout/confirm', [CartController::class,'checkout'])
        ->name('checkout.process');

    // Order History Routes
    Route::get('/orders', [AccountController::class,'orderHistory'])
        ->name('orders.index');

    // Profile Routes
    // Display the form for editing the consumer's profile
    Route::get('/profile', [AccountController::class, 'edit'])
    ->name('profile.edit');

    // Process the form submission to update the consumer's profile
    Route::put('/profile', [AccountController::class, 'update'])
    ->name('profile.update');
});

// Lightweight endpoint for an external uptime-ping service to keep the Render free-tier instance
// from sleeping — returns instantly, no database query, so it's cheap to hit every few minutes.
Route::get('/ping', fn () => response('OK', 200));

//Chat routes
Route::get('/chat/history', [ChatController::class, 'history']);
Route::post('/chat', [ChatController::class, 'handle']);
Route::post('/chat/clear', [ChatController::class, 'clear']);

// Standalone chat widget page, embeddable in an iframe on another website (Tier 3 embed).
Route::get('/chat-widget-embed', fn () => view('chat-widget-embed'));