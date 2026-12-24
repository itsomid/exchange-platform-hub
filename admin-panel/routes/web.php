<?php

use App\Models\ReferralCode;
use Illuminate\Support\Facades\Route;

// Add this line if not already present
use Illuminate\Support\Str;

// Add this line if not already present for S3 test
use Illuminate\Support\Facades\Storage;


Route::get('/', function () {
    return redirect()->route('admin.dashboard');
});
