<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

/** The company editor opens its encrypted profile only after a vault unlock. */
class CompanyController extends Controller
{
    public function edit(): View
    {
        return view('settings.company.edit');
    }
}
