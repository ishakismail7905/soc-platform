// Idle sign-out warning (FR-11). The server ends a session after 15 minutes without a request; typing a long
// note sends none. Two minutes before the end this asks, and only a press of the button restarts the timer,
// so an unattended screen still signs out. Tabs share the time of the last request through localStorage.
const KEY = 'soc.last-request';
const WARN_SECONDS = 120;

const dialog = document.getElementById('idle-warning');
const ended = document.getElementById('idle-ended');

if (dialog && ended) {
    const limit = Number(dialog.dataset.idleSeconds);
    const left = dialog.querySelector('[data-idle-left]');
    const stay = dialog.querySelector('[data-idle-stay]');
    let own = Date.now();

    const lastRequest = () => {
        let shared = 0;
        try { shared = Number(localStorage.getItem(KEY)) || 0; } catch { /* storage switched off: this tab only */ }
        return Math.min(Date.now(), Math.max(own, shared));
    };
    const touch = () => {
        own = Date.now();
        try { localStorage.setItem(KEY, String(own)); } catch { /* as above */ }
    };
    // Not a dialog: the page stays usable, so unsaved text can still be copied.
    const end = () => { dialog.close(); ended.hidden = false; };

    const tick = () => {
        const seconds = Math.ceil(limit - (Date.now() - lastRequest()) / 1000);
        if (seconds <= 0) {
            if (ended.hidden) end();
            return;
        }
        ended.hidden = true; // signed in again in another tab
        if (seconds > Math.min(WARN_SECONDS, limit / 2)) {
            if (dialog.open) dialog.close();
            return;
        }
        left.textContent = seconds > 60 ? 'less than 2 minutes' : `${seconds} ${seconds === 1 ? 'second' : 'seconds'}`;
        if (!dialog.open) dialog.showModal();
    };

    const extend = async () => {
        stay.disabled = true;
        try {
            const response = await fetch(dialog.dataset.extendUrl, {
                method: 'POST',
                redirect: 'manual',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('input[name="_token"]').value },
            });
            if (response.status === 204) {
                touch();
                dialog.close();
            } else {
                own = 0;
                try { localStorage.removeItem(KEY); } catch { /* as above */ }
                end();
            }
        } catch {
            left.textContent = 'a moment: the server did not answer, try again';
        } finally {
            stay.disabled = false;
        }
    };

    touch();
    stay.addEventListener('click', extend);
    dialog.addEventListener('cancel', (event) => { event.preventDefault(); extend(); }); // Escape: someone is there
    setInterval(tick, 1000);
}
