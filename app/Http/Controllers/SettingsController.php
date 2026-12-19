<?php

namespace App\Http\Controllers;

use Inertia\Inertia;

class SettingsController extends Controller
{
    public function index()
    {
        return Inertia::render('Settings/Index', [
            // What to paste into an AI app as a custom connector (Settings → AI apps)
            'mcpUrl' => url('/mcp'),
        ]);
    }
}
