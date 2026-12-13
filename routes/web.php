<?php

use App\Http\Controllers\Admin\BikeController;
use App\Http\Controllers\Admin\RentalApplicationController as AdminRentalApplicationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RentalApplicationController;
use App\Models\RentalApplication;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/documents/vop', [DocumentController::class, 'vop'])->name('documents.vop');
Route::get('/documents/gdpr', [DocumentController::class, 'gdpr'])->name('documents.gdpr');

Route::middleware(['auth', 'active', 'verified'])->group(function (): void {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::post('/rental-applications', [RentalApplicationController::class, 'store'])
        ->middleware('can:create,'.RentalApplication::class)
        ->name('rental-applications.store');
    Route::view('/admin/dashboard', 'admin-dashboard')
        ->middleware('can:access-admin-dashboard')
        ->name('admin.dashboard');
    Route::get('/admin/bikes', [BikeController::class, 'index'])
        ->middleware('can:access-admin-dashboard')
        ->name('admin.bikes.index');
    Route::post('/admin/bikes', [BikeController::class, 'store'])
        ->middleware('can:access-admin-dashboard')
        ->name('admin.bikes.store');
    Route::patch('/admin/bikes/{bike}', [BikeController::class, 'update'])
        ->whereNumber('bike')
        ->middleware('can:access-admin-dashboard')
        ->name('admin.bikes.update');
    Route::delete('/admin/bikes/{bike}', [BikeController::class, 'destroy'])
        ->whereNumber('bike')
        ->middleware('can:access-admin-dashboard')
        ->name('admin.bikes.destroy');
    Route::view('/admin/rental-applications', 'admin.rental-applications.index')
        ->middleware('can:access-admin-dashboard')
        ->name('admin.rental-applications.index');
    Route::get('/documents/rental-contract', [DocumentController::class, 'rentalContractIndex'])->name('documents.rental');
    Route::get('/documents/rental-contract/{rental}', [DocumentController::class, 'rentalContract'])
        ->whereNumber('rental')
        ->name('documents.rental.show');
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::prefix('api/v1')->name('api.v1.')
    ->middleware(['auth', 'active', 'can:viewAny,'.RentalApplication::class])
    ->group(function (): void {
        Route::middleware('can:access-customer-dashboard')->group(function (): void {
            Route::get('/rental-applications', [RentalApplicationController::class, 'index'])
                ->name('rental-applications.index');
            Route::get('/rental-applications/{rentalApplication}', [RentalApplicationController::class, 'show'])
                ->whereNumber('rentalApplication')
                ->name('rental-applications.show');
            Route::patch('/rental-applications/{rentalApplication}/cancel', [RentalApplicationController::class, 'cancel'])
                ->whereNumber('rentalApplication')
                ->name('rental-applications.cancel');
        });

        Route::prefix('admin')->name('admin.')->middleware('can:access-admin-dashboard')->group(function (): void {
            Route::get('/rental-applications', [AdminRentalApplicationController::class, 'index'])
                ->name('rental-applications.index');
            Route::get('/rental-applications/{rentalApplication}', [AdminRentalApplicationController::class, 'show'])
                ->whereNumber('rentalApplication')
                ->name('rental-applications.show');
            Route::patch('/rental-applications/{rentalApplication}/approve', [AdminRentalApplicationController::class, 'approve'])
                ->whereNumber('rentalApplication')
                ->name('rental-applications.approve');
            Route::patch('/rental-applications/{rentalApplication}/reject', [AdminRentalApplicationController::class, 'reject'])
                ->whereNumber('rentalApplication')
                ->name('rental-applications.reject');
        });
    });

require __DIR__.'/auth.php';
