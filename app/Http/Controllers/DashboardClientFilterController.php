<?php

namespace App\Http\Controllers;

use App\Http\Requests\DashboardClientFilterRequest;
use App\Support\ClientFilter;
use Illuminate\Http\RedirectResponse;

/** Sets or clears the "Client: All" chip (D-6). POST with CSRF; the request checks role and client. */
class DashboardClientFilterController extends Controller
{
    public function __invoke(DashboardClientFilterRequest $request): RedirectResponse
    {
        $id = $request->validated()['client_id'] ?? null;

        if ($id === null) {
            $request->session()->forget(ClientFilter::SESSION_KEY);
        } else {
            $request->session()->put(ClientFilter::SESSION_KEY, (int) $id);
        }

        return redirect()->route('dashboard');
    }
}
