<?php

use App\Http\Controllers\Notices\NoticeController;
use Illuminate\Support\Facades\Route;

// Notices to send (screen `notices`, spec §5.10, S7 §5). Required inside the auth group of routes/web.php.
Route::get('notices', [NoticeController::class, 'index'])->middleware('can:notices.view')->name('notices.index');
Route::post('notices/{notice}/sent', [NoticeController::class, 'markSent'])->whereNumber('notice')->middleware('can:notices.edit')->name('notices.sent');
Route::post('notices/{notice}/cancel', [NoticeController::class, 'cancel'])->whereNumber('notice')->middleware('can:notices.edit')->name('notices.cancel');
