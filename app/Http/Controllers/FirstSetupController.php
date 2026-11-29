<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

class FirstSetupController extends Controller
{
    public function show(): Response
    {
        return response()
            ->view('auth.first-setup')
            ->header('Cache-Control', 'no-store, private');
    }
}
