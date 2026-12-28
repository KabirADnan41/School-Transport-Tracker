<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

/** SRS F12 (planned absence requests): placeholder, not implemented. */
class AbsenceRequestController extends Controller
{
    public function index(): View
    {
        return view('guardian.absences');
    }
}
