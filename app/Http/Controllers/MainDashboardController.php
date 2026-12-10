<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;

class MainDashboardController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if ($user->isRefineryEmployee()) {
            return redirect()->route('refinery.dashboard');
        }

        return view('main-dashboard', [
            'user' => $user,
            'branch' => $user->branch ?? $user->employee?->branch,
        ]);
    }
}
