{{-- Pages with live numbers say how old they are. No automatic refresh: it would keep an idle session alive (FR-11). --}}
<p class="updated">Updated {{ now()->setTimezone(config('app.timezone'))->format('H:i') }} MYT · <a href="{{ request()->fullUrl() }}" data-refresh>Refresh</a></p>
