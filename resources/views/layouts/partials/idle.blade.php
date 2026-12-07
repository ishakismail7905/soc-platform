{{-- Idle sign-out warning, run by resources/js/idle.js. --}}
<dialog id="idle-warning" class="idle-warning" aria-labelledby="idle-title" aria-describedby="idle-text"
        data-idle-seconds="{{ (int) config('session.lifetime') * 60 }}" data-extend-url="{{ route('session.extend') }}">
    <h2 id="idle-title" class="card-title">Are you still there?</h2>
    <p id="idle-text">You will be signed out in <strong class="num" data-idle-left>less than 2 minutes</strong>. Text you have not saved will be lost.</p>
    <button type="button" class="btn btn-dark" data-idle-stay>Stay signed in</button>
</dialog>
<div id="idle-ended" class="idle-ended" role="alert" hidden>
    <strong>You have been signed out.</strong> Copy any text you still need, then <a href="{{ route('login') }}">sign in again</a>.
</div>
