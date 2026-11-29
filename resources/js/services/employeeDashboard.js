import api from './api';

export async function fetchEmployeeDashboard() {
    const { data } = await api.get('/api/employee/dashboard');

    return data;
}
