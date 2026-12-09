<?php

use App\Http\Controllers\Booking\BookingQrController;
use Illuminate\Support\Facades\Route;

Route::prefix('web/v1/booking/qr')->middleware('auth:sanctum')->group(function () {
    Route::post('options', [BookingQrController::class, 'options']);
    Route::post('start', [BookingQrController::class, 'start'])->middleware('throttle:10,1');
    Route::post('status', [BookingQrController::class, 'status'])->middleware('throttle:30,1');
});
Route::get('qr/display/{token}', [BookingQrController::class, 'display'])->name('booking-qr.display');
Route::get('qr/display/{token}/status', [BookingQrController::class, 'displayStatus'])->middleware('throttle:30,1');
Route::post('qr/alfalah/notification', [BookingQrController::class, 'notification'])->middleware('throttle:60,1');
