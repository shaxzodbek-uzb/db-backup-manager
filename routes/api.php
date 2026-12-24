<?php

use App\Http\Controllers\BiBackupPresenceController;
use Illuminate\Support\Facades\Route;

Route::get('internal/bi/backup-presence', BiBackupPresenceController::class);
