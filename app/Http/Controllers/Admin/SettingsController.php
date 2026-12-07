<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PortalRequest;
use App\Http\Requests\Settings\RetentionRequest;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * System Settings (wireframe 18). Account-security values are shown, not edited: they are fixed
 * in config and pinned by tests, so a stolen admin session cannot weaken the sign-in rules.
 */
class SettingsController extends Controller
{
    public function edit(): View
    {
        [$required, $optional] = collect(Role::cases())->partition(fn (Role $role) => $role->requiresTwoFactor());
        $names = fn ($roles) => $roles->map(fn (Role $role) => $role->label())->join(', ');

        return view('settings.edit', [
            'retention' => array_map(fn (string $key) => Settings::get($key), RetentionRequest::FIELDS),
            'limits' => array_map(fn (string $key) => Settings::LIMITS[$key], RetentionRequest::FIELDS),
            'commentsEnabled' => Settings::get(Settings::PORTAL_COMMENTS),
            'security' => [
                'Minimum password length' => config('soc.password.min_length').' characters',
                'Password reuse' => 'Block last '.config('soc.password.history').' passwords',
                'Lockout' => 'After '.config('soc.lockout.max_attempts').' failed attempts (raised as security alert)',
                'Idle logout' => config('session.lifetime').' minutes',
                'Two-factor required' => $names($required),
                'Two-factor optional' => $names($optional),
            ],
        ]);
    }

    public function retention(RetentionRequest $request): RedirectResponse
    {
        $changed = Settings::setMany($request->settings(), $request->user(), $request->validated('reason'));

        return redirect()->route('settings.edit')->with('status', $changed === 0
            ? 'Nothing changed.'
            : 'Retention saved. The next daily run uses it, and the change is in the activity log.');
    }

    public function portal(PortalRequest $request): RedirectResponse
    {
        $on = $request->validated('comments_enabled') === '1';
        $changed = Settings::set(Settings::PORTAL_COMMENTS, $on, $request->user(), $request->validated('reason'));

        return redirect()->route('settings.edit')
            ->with('status', 'Client comments are '.($changed ? 'now ' : 'already ').($on ? 'on.' : 'off.'));
    }
}
