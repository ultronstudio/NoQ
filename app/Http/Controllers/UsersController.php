<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\View\View;

class UsersController extends Controller
{
    public function index(): View
    {
        return view('pages.users-index');
    }

    public function edit(User $user): View
    {
        return view('pages.users-edit', ['user' => $user]);
    }
}
