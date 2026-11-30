import api from './api';

export async function fetchRates() {
    const { data } = await api.get('/api/employee/rates');

    return data;
}

/** Membuat versi tarif baru. Mengembalikan kartu tarif jenis kendaraan tersebut. */
export async function updateRate(vehicleType, payload) {
    const { data } = await api.put(`/api/employee/rates/${encodeURIComponent(vehicleType)}`, payload);

    return data.rate;
}

export async function cancelPendingRate(vehicleType) {
    const { data } = await api.delete(`/api/employee/rates/${encodeURIComponent(vehicleType)}/pending`);

    return data.rate;
}

export async function fetchRateHistory({ vehicleType = '', page = 1 } = {}) {
    const params = { page };

    if (vehicleType) {
        params.vehicle_type = vehicleType;
    }

    const { data } = await api.get('/api/employee/rates/history', { params });

    return data;
}
