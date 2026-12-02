import { createApp } from 'vue';
import '@fontsource-variable/inter';
import App from './App.vue';
import router from './router';
import { useAuth } from './composables/useAuth';
import './styles/main.css';
import './styles/auth.css';
import './styles/shell.css';
import './styles/dashboard.css';
import './styles/employee.css';
import './styles/ticket.css';
import './styles/entry.css';
import './styles/rates.css';
import './styles/checkout.css';
import './styles/history.css';
import './styles/users.css';
import './styles/website.css';
import './styles/reports.css';

const auth = useAuth();

// Dipicu oleh interceptor API saat session berakhir atau akun dinonaktifkan.
window.addEventListener('auth:expired', () => {
    auth.clear();

    if (router.currentRoute.value.meta.requiresAuth) {
        router.replace({ name: 'login', query: { expired: '1' } });
    }
});

createApp(App).use(router).mount('#app');
