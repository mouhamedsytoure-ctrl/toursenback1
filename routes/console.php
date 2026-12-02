<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// relance quotidienne des signatures en attente (contrats et avenants)
\Illuminate\Support\Facades\Schedule::command('signatures:relancer')->dailyAt('09:00')->timezone('Africa/Dakar')->withoutOverlapping();
