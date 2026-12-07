<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * "Stay signed in" on the idle warning (FR-11). Any request restarts the idle timer, so this one only has
 * to exist. The page calls it when the user presses the button, never on a timer: an unattended screen
 * must still sign out after 15 minutes.
 */
class ExtendSessionController extends Controller
{
    public function __invoke(): Response
    {
        return response()->noContent();
    }
}
