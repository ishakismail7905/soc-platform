<?php

namespace App\Http\Controllers;

use App\Http\Requests\Rules\RemoveWhitelistRequest;
use App\Http\Requests\Rules\StoreWhitelistRequest;
use App\Models\Client;
use App\Models\WhitelistEntry;
use App\Services\WhitelistService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Whitelist / suppression tab of wireframe 08 (FR-4). rules.manage on the routes.
 * Entries are removed with a flag and a reason, never deleted.
 */
class WhitelistController extends Controller
{
    public function __construct(private WhitelistService $whitelist) {}

    public function index(): View
    {
        return view('rules.whitelist', [
            'entries' => WhitelistEntry::with(['client', 'createdBy'])->whereNull('removed_at')->orderByDesc('id')->get(),
            'clients' => Client::where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function store(StoreWhitelistRequest $request): RedirectResponse
    {
        // WhitelistService refuses invalid or too-broad ranges with a "cidr" form error.
        $entry = $this->whitelist->add($request->entry(), $request->user());

        return redirect()->route('rules.whitelist')
            ->with('status', "{$entry->cidr} added. Its alerts are now stored as Suppressed.");
    }

    public function remove(RemoveWhitelistRequest $request, string $id): RedirectResponse
    {
        // Same pattern as client records: a malformed or unknown id gets the same 403.
        abort_unless(ctype_digit($id), 403);
        $entry = WhitelistEntry::find($id) ?? abort(403);

        $this->whitelist->remove($entry, $request->validated()['reason'], $request->user());

        return redirect()->route('rules.whitelist')
            ->with('status', "{$entry->cidr} removed. Its alerts are no longer suppressed.");
    }
}
