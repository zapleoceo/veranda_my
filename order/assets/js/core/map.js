// Map pieces of the Mini App.
//
// pickPoint(): an interactive map (Leaflet + OpenStreetMap tiles, no key)
// with a fixed pin in the centre. The guest moves the map under the pin or
// taps a spot, then confirms. GPS and Google Maps links only re-centre the
// map; the confirmed centre is the one point everything else uses.
//
// openOnMap(): the same point opened elsewhere — HTTPS links to Google /
// Apple Maps (work from any Telegram client), the Android system chooser
// (geo:) only where the client can hand it over, and «copy coordinates»
// as the fallback that never dead-ends.

'use strict';

import { esc } from './format.js';
import { openSheet, closeSheet } from './ui.js';
import { t } from './i18n.js';
import { tg } from './tg.js';
import { copyText, selectText } from './clipboard.js';

const LEAFLET = 'https://unpkg.com/leaflet@1.9.4/dist/';
let leafletReady = null;

/** Loads Leaflet once, on first use (the menu never pays for it). */
export function loadLeaflet() {
    if (window.L) return Promise.resolve(window.L);
    if (leafletReady) return leafletReady;
    leafletReady = new Promise((resolve, reject) => {
        const css = document.createElement('link');
        css.rel = 'stylesheet';
        css.href = LEAFLET + 'leaflet.css';
        document.head.appendChild(css);
        const js = document.createElement('script');
        js.src = LEAFLET + 'leaflet.js';
        js.onload = () => resolve(window.L);
        js.onerror = () => { leafletReady = null; reject(new Error('map_unavailable')); };
        document.head.appendChild(js);
    });
    return leafletReady;
}

/** Six decimals, the same string the server and the courier get. */
export const fmt6 = (v) => Number(v).toFixed(6);

/**
 * Mounts the picker into `el`. Returns {center(), setView(lat,lng,zoom), onMove(fn), destroy()}.
 * The map is exposed on el.__map for end-to-end tests.
 */
export async function mountPicker(el, { lat, lng, zoom = 16 }) {
    const L = await loadLeaflet();
    const map = L.map(el, { zoomControl: false, attributionControl: true, tap: true }).setView([lat, lng], zoom);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '© OpenStreetMap',
    }).addTo(map);
    // A tap puts the pin there (the pin is the map centre).
    map.on('click', (e) => map.panTo(e.latlng));
    el.__map = map;
    const moves = [];
    map.on('movestart', () => moves.forEach((fn) => fn('start')));
    map.on('moveend', () => moves.forEach((fn) => fn('end')));
    // Sheets animate in: let Leaflet re-measure once it is visible.
    setTimeout(() => map.invalidateSize(), 250);
    return {
        center: () => { const c = map.getCenter(); return { lat: +fmt6(c.lat), lng: +fmt6(c.lng) }; },
        setView: (la, ln, z) => map.setView([la, ln], z || Math.max(map.getZoom(), 17)),
        onMove: (fn) => moves.push(fn),
        destroy: () => { try { map.remove(); } catch (_) { /* gone */ } },
    };
}

/**
 * «Open on map» for one point: p = {lat, lng, text, google, apple, geo}
 * as the server builds it (MapLinks), so guest and courier get the same pair.
 */
export function openOnMap(p, { title = '' } = {}) {
    if (!p) return;
    const android = tg.platform === 'android';
    const sheet = openSheet(`<div class="grab"></div><h2>${esc(title || t('openOnMap'))}</h2>
        <p class="muted small num">${esc(p.text)}</p>
        <div class="group">
            <button class="rowbtn" type="button" data-open="google"><span class="v"><b>Google Maps</b></span></button>
            <button class="rowbtn" type="button" data-open="apple"><span class="v"><b>Apple Maps</b></span></button>
            ${android ? `<button class="rowbtn" type="button" data-open="geo"><span class="v"><b>${esc(t('otherMapApp'))}</b><span>${esc(t('otherMapAppHint'))}</span></span></button>` : ''}
            <button class="rowbtn" type="button" data-open="copy"><span class="v"><b>${esc(t('copyCoords'))}</b><span class="num">${esc(p.text)}</span></span></button>
        </div>
        <div class="manual-copy" id="mcBox" hidden><p class="muted small">${esc(t('copyByHand'))}</p>
            <div class="copy-text num" id="mcText">${esc(p.text)}</div></div>`, { label: t('openOnMap') });
    sheet.addEventListener('click', async (e) => {
        const b = e.target.closest('[data-open]');
        if (!b) return;
        const how = b.dataset.open;
        if (how === 'copy') {
            // Close and buzz only when the clipboard really took it; otherwise
            // keep the sheet and show the numbers ready to copy by hand.
            if (await copyText(p.text)) { tg.haptic('success'); closeSheet(); return; }
            const box = sheet.querySelector('#mcBox');
            box.hidden = false;
            selectText(sheet.querySelector('#mcText'));
            tg.haptic('warning');
            return;
        }
        // HTTPS opens in the browser / maps app from any client; geo: is an
        // Android-only extra the client may pass to the system chooser.
        if (how === 'geo') { try { window.location.href = p.geo; } catch (_) { tg.openLink(p.google); } return; }
        tg.openLink(how === 'apple' ? p.apple : p.google);
    });
}
