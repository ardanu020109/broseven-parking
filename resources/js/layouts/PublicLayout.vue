<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { Mail, MapPin, Menu, Phone, X } from 'lucide-vue-next';
import SiteLogo from '@/components/SiteLogo.vue';
import { useAuth } from '@/composables/useAuth';
import { useSite } from '@/composables/useSite';

defineProps({
    /** Tautan navigasi ke bagian halaman: [{ href: '#layanan', label: 'Layanan' }] */
    links: { type: Array, default: () => [] },
    footerText: { type: String, default: '' },
    /** { address, phone, email } (kosong = tidak ditampilkan) */
    contact: { type: Object, default: () => ({}) },
});

const auth = useAuth();
const { site } = useSite();

const open = ref(false);
const scrolled = ref(false);
const year = new Date().getFullYear();

const dial = (phone) => String(phone ?? '').replace(/[^0-9+]/g, '');

function onScroll() {
    scrolled.value = window.scrollY > 8;
}

onMounted(() => {
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
});

onBeforeUnmount(() => window.removeEventListener('scroll', onScroll));
</script>

<template>
    <div class="pub">
        <header class="pub-header" :class="{ 'is-scrolled': scrolled, 'is-open': open }">
            <div class="pub-container pub-header-inner">
                <RouterLink to="/" class="pub-brand" @click="open = false">
                    <SiteLogo />
                    <span class="pub-brand-name">{{ site.app_name }}</span>
                </RouterLink>

                <nav class="pub-nav" :class="{ 'is-open': open }" aria-label="Navigasi utama">
                    <a v-for="link in links" :key="link.href" :href="link.href" @click="open = false">{{ link.label }}</a>

                    <div class="pub-nav-actions">
                        <template v-if="auth.isAuthenticated.value">
                            <RouterLink :to="auth.homePath()" class="btn btn-accent btn-sm" @click="open = false">Ke Dashboard</RouterLink>
                        </template>
                        <template v-else>
                            <RouterLink to="/login" class="btn btn-secondary btn-sm" @click="open = false">Login</RouterLink>
                            <RouterLink to="/register" class="btn btn-accent btn-sm" @click="open = false">Daftar</RouterLink>
                        </template>
                    </div>
                </nav>

                <button type="button" class="pub-burger" :aria-label="open ? 'Tutup menu' : 'Buka menu'" :aria-expanded="open" @click="open = !open">
                    <component :is="open ? X : Menu" :size="22" />
                </button>
            </div>
        </header>

        <main>
            <slot />
        </main>

        <footer class="pub-footer">
            <div class="pub-container pub-footer-grid">
                <div>
                    <div class="pub-brand pub-brand--footer">
                        <SiteLogo />
                        <span class="pub-brand-name">{{ site.app_name }}</span>
                    </div>
                    <p v-if="footerText" class="pub-footer-text">{{ footerText }}</p>
                </div>

                <div v-if="links.length">
                    <h3 class="pub-footer-title">Menu</h3>
                    <ul class="pub-footer-list">
                        <li v-for="link in links" :key="link.href"><a :href="link.href">{{ link.label }}</a></li>
                    </ul>
                </div>

                <div v-if="contact.address || contact.phone || contact.email">
                    <h3 class="pub-footer-title">Kontak</h3>
                    <ul class="pub-footer-list pub-footer-contact">
                        <li v-if="contact.address"><MapPin :size="16" /> <span>{{ contact.address }}</span></li>
                        <li v-if="contact.phone"><Phone :size="16" /> <a :href="`tel:${dial(contact.phone)}`">{{ contact.phone }}</a></li>
                        <li v-if="contact.email"><Mail :size="16" /> <a :href="`mailto:${contact.email}`">{{ contact.email }}</a></li>
                    </ul>
                </div>
            </div>

            <div class="pub-container pub-copy">
                &copy; {{ year }} {{ site.company_name }}. Seluruh hak cipta dilindungi.
            </div>
        </footer>
    </div>
</template>
