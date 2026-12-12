<?php

use Illuminate\Support\Facades\Artisan;

Artisan::command('taxsaathi:about', function () {
    $this->info('TaxSaathi AI backend — MVP (individual ITR-1/2/3/4).');
})->purpose('Show TaxSaathi info');
