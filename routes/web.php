<?php

use App\Http\Controllers\MediaController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    // redirect to /admin
    return redirect('/admin');
});

Route::middleware('signed')->group(function () {
    Route::get('/media/attendances/{attendance}/{slot}', [MediaController::class, 'attendancePhoto'])
        ->whereNumber('attendance')
        ->whereIn('slot', ['in', 'out'])
        ->name('media.attendance-photo');

    Route::get('/media/leaves/{leave}/attachment', [MediaController::class, 'leaveAttachment'])
        ->whereNumber('leave')
        ->name('media.leave-attachment');
});
