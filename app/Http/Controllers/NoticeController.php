<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

/** SRS F20 (notices): placeholder, not implemented. */
class NoticeController extends Controller
{
    public function index(): View
    {
        return view('notices.index');
    }

    public function create(): View
    {
        return view('notices.create');
    }
}
