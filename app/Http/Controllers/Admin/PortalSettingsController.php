<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Client comments on or off (D-3). On the Clients page until System Settings (wireframe 18) exists. */
class PortalSettingsController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $data = $request->validate(['comments_enabled' => ['required', 'in:0,1']]);
        $on = $data['comments_enabled'] === '1';
        $changed = Settings::set(Settings::PORTAL_COMMENTS, $on, $request->user());

        return redirect()->route('admin.clients.index')
            ->with('status', 'Client comments are '.($changed ? 'now ' : 'already ').($on ? 'on.' : 'off.'));
    }
}
