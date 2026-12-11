import './echo';
import '@fortawesome/fontawesome-free/css/fontawesome.min.css';
import '@fortawesome/fontawesome-free/css/solid.min.css';
import '@fortawesome/fontawesome-free/css/regular.min.css';
import * as bootstrap from 'bootstrap';
import Swal from 'sweetalert2';
import QRCode from 'qrcode';

window.bootstrap = bootstrap;
window.Swal = Swal;
window.QRCode = QRCode;

const toast = Swal.mixin({
    toast: true,
    position: 'top-end',
    showConfirmButton: false,
    timer: 3500,
    timerProgressBar: true,
});

document.addEventListener('livewire:init', () => {
    Livewire.on('toast', ({ variant, message }) => {
        toast.fire({
            icon: variant === 'success' ? 'success' : 'error',
            // titleText, not title: messages contain names typed by users and must never be parsed as HTML.
            titleText: message,
        });
    });

    const connectionWarning = (visible) => {
        const warning = document.querySelector('[data-connection-warning]');

        if (warning) {
            warning.hidden = !visible;
        }
    };

    // Polling survives short outages; say so instead of Livewire's blocking dialogs.
    Livewire.interceptRequest(({ onSuccess, onError, onFailure, onCancel }) => {
        // A request that hangs (e.g. the database is unreachable) leaves stale data too.
        const slow = setTimeout(() => connectionWarning(true), 8000);

        onSuccess(() => {
            clearTimeout(slow);
            connectionWarning(false);
        });
        onCancel(() => clearTimeout(slow));
        onFailure(() => {
            clearTimeout(slow);
            connectionWarning(true);
        });
        onError(({ response, preventDefault }) => {
            clearTimeout(slow);

            // A call the page does not offer, e.g. crafted in the browser's console.
            const refused = { 403: 'K této akci nemáte oprávnění.', 404: 'Položka už neexistuje.' }[response.status];

            if (response.status === 404 && window.location.pathname.startsWith('/q/')) {
                // The queue behind an open visitor page is gone (e.g. the demo was
                // reset): load the public link again.
                preventDefault();
                window.location.reload();
            } else if (refused) {
                preventDefault();
                toast.fire({ icon: 'error', titleText: refused });
            } else if (response.status === 419 || response.status === 401) {
                preventDefault();
                window.location.reload();
            } else if (response.status >= 500) {
                preventDefault();
                connectionWarning(true);
            }
        });
    });
});

/*
 * Per-second countdowns without any request or write per second. The server
 * sends the seconds left (derived from the stored call time, so a reload or a
 * wrong client clock changes nothing) and the browser only counts down. Each
 * Livewire poll resynchronizes the value.
 */
const countdowns = new WeakMap();

setInterval(() => {
    document.querySelectorAll('[data-countdown]').forEach((element) => {
        const seconds = Number(element.dataset.countdown);
        let state = countdowns.get(element);

        if (!state || state.seconds !== seconds) {
            state = { seconds, deadline: performance.now() + seconds * 1000, done: false };
            countdowns.set(element, state);
        }

        const left = Math.max(0, Math.ceil((state.deadline - performance.now()) / 1000));
        const text = `${String(Math.floor(left / 60)).padStart(2, '0')}:${String(left % 60).padStart(2, '0')}`;

        if (element.textContent !== text) {
            element.textContent = text;
        }

        // Ask the server once for the new state instead of waiting for the next poll.
        if (left === 0 && !state.done) {
            state.done = true;
            const component = element.closest('[wire\\:id]');

            if (component) {
                window.Livewire?.find(component.getAttribute('wire:id'))?.$refresh();
            }
        }
    });
}, 250);

/*
 * Confirmation that cannot be passed without a reason: pick one, or choose
 * "Jiný důvod" and write it. All texts are set as text, never as HTML.
 */
const OTHER_REASON = '__other__';

window.confirmWithReason = ({ title, text, confirm, reasons }) => {
    const element = (tag, properties) => Object.assign(document.createElement(tag), properties);
    const form = element('div', { className: 'reason-form' });
    const select = element('select', { className: 'form-select', ariaLabel: 'Důvod' });
    const custom = element('textarea', {
        className: 'form-control',
        rows: 3,
        maxLength: 500,
        placeholder: 'Vlastní důvod',
        ariaLabel: 'Vlastní důvod',
        hidden: true,
    });

    select.append(element('option', { value: '', textContent: 'Vyberte důvod', disabled: true, selected: true }));
    reasons.forEach((reason) => select.append(element('option', { value: reason, textContent: reason })));
    select.append(element('option', { value: OTHER_REASON, textContent: 'Jiný důvod' }));

    select.addEventListener('change', () => {
        custom.hidden = select.value !== OTHER_REASON;
        Swal.resetValidationMessage();

        if (!custom.hidden) {
            custom.focus();
        }
    });

    if (text) {
        form.append(element('p', { textContent: text }));
    }

    form.append(select, custom);

    return Swal.fire({
        titleText: title,
        html: form,
        showCancelButton: true,
        confirmButtonText: confirm,
        cancelButtonText: 'Zpět',
        confirmButtonColor: '#dc3545',
        preConfirm: () => {
            const reason = select.value === OTHER_REASON ? custom.value.trim() : select.value;

            if (!reason) {
                Swal.showValidationMessage(select.value === OTHER_REASON ? 'Napište důvod.' : 'Vyberte důvod.');

                return false;
            }

            return reason;
        },
    }).then((result) => (result.isConfirmed ? result.value : null));
};
