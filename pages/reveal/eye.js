/* The eye button inside a password field shows or hides what was typed. */
'use strict';

for (const button of document.querySelectorAll('.reveal')) {
    const input = button.parentElement.querySelector('input');
    const show = visible => {
        input.type = visible ? 'text' : 'password';
        button.setAttribute('aria-pressed', String(visible));
        button.title = visible ? 'Hide password' : 'Show password';
    };
    button.hidden = false;
    button.addEventListener('click', () => show(input.type === 'password'));
    // Submit as a password field so the browser can still offer to save it.
    input.form.addEventListener('submit', () => show(false));
}
