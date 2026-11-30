<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $u = $request->user();

        return Inertia::render('Home', [
            'stats' => [
                'businesses' => $u->hasPermission('businesses.view', 'crm.view') ? Business::count() : null,
                'active' => $u->hasPermission('businesses.view', 'crm.view') ? Business::where('active', true)->count() : null,
                'contacted' => $u->hasPermission('crm.view') ? Business::whereNotNull('last_activity')->count() : null,
                'users' => $u->hasPermission('users.manage') ? User::count() : null,
            ],
        ]);
    }
}
