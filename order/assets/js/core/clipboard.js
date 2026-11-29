// Copying text, honestly: resolves true only when the clipboard really took
// it. Telegram webviews may lack the Clipboard API or refuse it (no user
// gesture, permissions); then the caller must show the text for copying by
// hand instead of pretending it worked.

'use strict';

/** @returns {Promise<boolean>} */
export async function copyText(text, nav = (typeof navigator !== 'undefined' ? navigator : undefined)) {
    const api = nav && nav.clipboard && typeof nav.clipboard.writeText === 'function' ? nav.clipboard : null;
    if (!api) return false;
    try {
        await api.writeText(String(text));
        return true;
    } catch (_) {
        return false;
    }
}

/** Selects the text of an element so the guest can copy it by hand (long-press / Ctrl+C). */
export function selectText(el) {
    try {
        const r = document.createRange();
        r.selectNodeContents(el);
        const s = window.getSelection();
        s.removeAllRanges();
        s.addRange(r);
    } catch (_) { /* old webview: the text is still visible */ }
}
