// /order/api client. Every request carries Telegram's signed initData;
// the server answers {ok:true, ...} or {ok:false, error:"<code>"}.

'use strict';

import { tg } from './tg.js';

export class ApiError extends Error {
    constructor(code, status, message = '') {
        super(message || code);
        this.code = code;
        this.status = status;
        /** Plain text for the user when the server worded it (staff screens). */
        this.text = message;
    }
}

const BASE = '/order/api';

async function request(method, path, body) {
    let res;
    try {
        res = await fetch(BASE + path, {
            method,
            headers: {
                'Accept': 'application/json',
                'X-Telegram-Init-Data': tg.initData,
                ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
            },
            body: body !== undefined ? JSON.stringify(body) : undefined,
            credentials: 'same-origin',
            cache: 'no-store',
        });
    } catch (_) {
        throw new ApiError('network', 0);
    }
    let data = null;
    try { data = await res.json(); } catch (_) { /* non-JSON error page */ }
    if (!res.ok || !data || data.ok !== true) {
        throw new ApiError((data && data.error) || (res.status >= 500 ? 'internal' : 'bad_request'), res.status, (data && data.message) || '');
    }
    return data;
}

export const api = {
    session:  ()         => request('GET',  '/session'),
    contact:  (contact)  => request('POST', '/contact', { contact }),
    menu:     ()         => request('GET',  '/menu'),
    quote:    (payload)  => request('POST', '/quote', payload),
    locate:   (payload)  => request('POST', '/locate', payload),
    orders:   ()         => request('GET',  '/orders'),
    order:    (id)       => request('GET',  '/orders/' + Number(id)),
    checkPayment: (id)   => request('POST', '/orders/' + Number(id) + '/check-payment', {}),
    cancelOrder: (id)    => request('POST', '/orders/' + Number(id) + '/cancel', {}),
    place:    (payload)  => request('POST', '/orders', payload),
    profile:  (fields)   => request('POST', '/profile', fields),
    removeAddress: (id)  => request('DELETE', '/addresses/' + Number(id)),
    stops:    ()         => request('GET',  '/stops'),
    stopsHistory: (before) => request('GET', '/stops/history' + (before ? '?before=' + Number(before) : '')),
    addStop:  (payload)  => request('POST', '/stops', payload),
    changeStopDate: (id, payload) => request('POST', '/stops/' + Number(id) + '/date', payload),
    endStop:  (id)       => request('POST', '/stops/' + Number(id) + '/end', {}),
};
