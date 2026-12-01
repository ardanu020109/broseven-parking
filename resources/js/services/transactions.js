import api from './api';

/** @param {'employee'|'admin'} scope */
function base(scope) {
    return scope === 'admin' ? '/api/admin/transactions' : '/api/employee/transactions';
}

/** Parameter kosong dibuang agar URL tetap bersih. */
function clean(params) {
    return Object.fromEntries(
        Object.entries(params).filter(([, value]) => value !== undefined && value !== null && value !== '')
    );
}

export async function fetchTransactions(scope, params = {}) {
    const { data } = await api.get(base(scope), { params: clean(params) });

    return data;
}

export async function fetchTransaction(scope, id) {
    const { data } = await api.get(`${base(scope)}/${encodeURIComponent(id)}`);

    return data.transaction;
}
