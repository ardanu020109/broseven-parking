<script setup>
import { computed, onMounted, ref } from 'vue';
import { ArrowRight, Bike, Box, Car, ChevronDown, Mail, MapPin, Phone, RefreshCw, TriangleAlert, Truck } from 'lucide-vue-next';
import SiteLogo from '@/components/SiteLogo.vue';
import PublicLayout from '@/layouts/PublicLayout.vue';
import { iconFor } from '@/config/siteIcons';
import { fetchPublicHome } from '@/services/website';
import { useAuth } from '@/composables/useAuth';
import { useCurrency } from '@/composables/useCurrency';
import { useSite } from '@/composables/useSite';

const RATE_ICONS = { motor: Bike, mobil: Car, truk: Truck, lainnya: Box };

const auth = useAuth();
const { site, apply } = useSite();
const { formatRupiah } = useCurrency();

const home = ref(null);
const loading = ref(true);
const error = ref('');

const content = computed(() => home.value?.content ?? null);
const rates = computed(() => home.value?.rates ?? []);
const firstRate = computed(() => rates.value[0] ?? null);

const has = (list) => Array.isArray(list) && list.length > 0;
const dial = (phone) => String(phone ?? '').replace(/[^0-9+]/g, '');

const hasContact = computed(() => Boolean(content.value && (content.value.phone || content.value.email)));
const hasLocation = computed(
    () => Boolean(content.value && (has(content.value.hours) || content.value.address || content.value.location_name || content.value.maps_url))
);

/** Hanya bagian yang punya isi yang muncul di navigasi. */
const links = computed(() => {
    if (!content.value) return [];

    const c = content.value;
    const list = [];

    if (has(c.services)) list.push({ href: '#layanan', label: 'Layanan' });
    if (has(c.advantages)) list.push({ href: '#keunggulan', label: 'Keunggulan' });
    list.push({ href: '#tarif', label: 'Tarif' });
    if (has(c.steps)) list.push({ href: '#cara-kerja', label: 'Cara Kerja' });
    if (hasLocation.value) list.push({ href: '#lokasi', label: 'Lokasi' });
    if (has(c.faqs)) list.push({ href: '#faq', label: 'FAQ' });
    if (hasContact.value || c.contact_note) list.push({ href: '#kontak', label: 'Kontak' });

    return list;
});

const contact = computed(() => ({
    address: content.value?.address ?? null,
    phone: content.value?.phone ?? null,
    email: content.value?.email ?? null,
}));

function ratePoints(rate) {
    const points = [];

    if (rate.minimum_fee > 0) points.push(`Tarif minimum ${formatRupiah(rate.minimum_fee)}`);
    if (rate.grace_period_minutes > 0) points.push(`Gratis sampai ${rate.grace_period_minutes} menit`);

    points.push(rate.rounding_minutes === 60 ? 'Dibulatkan ke atas per jam' : `Dibulatkan ke atas per ${rate.rounding_minutes} menit`);

    return points;
}

async function load() {
    loading.value = true;
    error.value = '';

    try {
        home.value = await fetchPublicHome();

        // Merek dari server selalu yang terbaru.
        apply(home.value.site);
    } catch (err) {
        error.value = err.response
            ? 'Halaman gagal dimuat. Silakan coba lagi.'
            : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
    } finally {
        loading.value = false;
    }
}

onMounted(load);
</script>

<template>
    <PublicLayout :links="links" :footer-text="content?.footer_text ?? ''" :contact="contact">
        <!-- Memuat -->
        <section v-if="loading" class="hero hero--loading">
            <div class="pub-container">
                <span class="skeleton hero-skel hero-skel--badge"></span>
                <span class="skeleton hero-skel hero-skel--title"></span>
                <span class="skeleton hero-skel hero-skel--title short"></span>
                <span class="skeleton hero-skel hero-skel--text"></span>
            </div>
        </section>

        <!-- Gagal memuat -->
        <section v-else-if="error" class="section">
            <div class="pub-container">
                <div class="card">
                    <div class="empty-state">
                        <span class="empty-state-icon"><TriangleAlert :size="28" /></span>
                        <h2 class="empty-state-title">Halaman gagal dimuat</h2>
                        <p class="empty-state-text">{{ error }}</p>
                        <button type="button" class="btn btn-primary" @click="load"><RefreshCw :size="16" /> Coba Lagi</button>
                    </div>
                </div>
            </div>
        </section>

        <template v-else-if="content">
            <!-- Hero -->
            <section class="hero">
                <div class="pub-container hero-grid">
                    <div class="hero-copy">
                        <span v-if="content.hero_badge" class="hero-badge">{{ content.hero_badge }}</span>
                        <h1 class="hero-title">{{ content.hero_title }}</h1>
                        <p class="hero-desc">{{ content.hero_description }}</p>

                        <div class="hero-cta">
                            <template v-if="auth.isAuthenticated.value">
                                <RouterLink :to="auth.homePath()" class="btn btn-accent btn-lg">Ke Dashboard <ArrowRight :size="18" /></RouterLink>
                            </template>
                            <template v-else>
                                <RouterLink to="/login" class="btn btn-accent btn-lg">Login Karyawan <ArrowRight :size="18" /></RouterLink>
                                <RouterLink to="/register" class="btn btn-ghost-light btn-lg">Registrasi Karyawan</RouterLink>
                            </template>
                        </div>
                    </div>

                    <div class="hero-visual" aria-hidden="true">
                        <div class="mock-ticket">
                            <div class="mock-head">
                                <SiteLogo :size="34" />
                                <strong>{{ site.app_name }}</strong>
                            </div>
                            <div class="mock-plate">DD 1234 AB</div>
                            <div class="mock-qr">
                                <span v-for="n in 49" :key="n" :class="{ on: (n * 7 + (n >> 2)) % 3 === 0 || n % 8 === 0 }"></span>
                            </div>
                            <div class="mock-row"><span>Masuk</span><span>08:15:00</span></div>
                            <div class="mock-row"><span>Petugas</span><span>Karyawan</span></div>
                        </div>

                        <div v-if="firstRate" class="mock-rate">
                            <span>{{ firstRate.label }}</span>
                            <strong>{{ formatRupiah(firstRate.rate_per_hour) }}<small>/jam</small></strong>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Layanan -->
            <section v-if="has(content.services)" id="layanan" class="section">
                <div class="pub-container">
                    <div class="section-head">
                        <p class="section-kicker">Layanan</p>
                        <h2>Layanan Parkir Lengkap</h2>
                        <p>Dari kendaraan masuk sampai keluar, semuanya tercatat rapi dalam satu sistem.</p>
                    </div>

                    <div class="cards-grid">
                        <article v-for="(item, index) in content.services" :key="index" class="feature-card">
                            <span class="feature-icon"><component :is="iconFor(item.icon, index)" :size="24" /></span>
                            <h3>{{ item.title }}</h3>
                            <p class="pre-line">{{ item.description }}</p>
                        </article>
                    </div>
                </div>
            </section>

            <!-- Keunggulan -->
            <section v-if="has(content.advantages)" id="keunggulan" class="section section--navy">
                <div class="pub-container">
                    <div class="section-head section-head--light">
                        <p class="section-kicker">Keunggulan</p>
                        <h2>Mengapa Memilih {{ site.app_name }}</h2>
                    </div>

                    <div class="cards-grid cards-grid--4">
                        <article v-for="(item, index) in content.advantages" :key="index" class="feature-card feature-card--dark">
                            <span class="feature-icon feature-icon--yellow"><component :is="iconFor(item.icon, index + 3)" :size="24" /></span>
                            <h3>{{ item.title }}</h3>
                            <p class="pre-line">{{ item.description }}</p>
                        </article>
                    </div>
                </div>
            </section>

            <!-- Tarif -->
            <section id="tarif" class="section">
                <div class="pub-container">
                    <div class="section-head">
                        <p class="section-kicker">Tarif Parkir</p>
                        <h2>Tarif yang Berlaku Saat Ini</h2>
                        <p>Angka di bawah diambil langsung dari pengaturan tarif terbaru.</p>
                    </div>

                    <div v-if="rates.length" class="rates-public">
                        <article v-for="rate in rates" :key="rate.vehicle_type" class="rate-public-card">
                            <span class="feature-icon"><component :is="RATE_ICONS[rate.vehicle_type] ?? Box" :size="24" /></span>
                            <h3>{{ rate.label }}</h3>
                            <p class="rate-public-price">{{ formatRupiah(rate.rate_per_hour) }}<small>/jam</small></p>
                            <ul>
                                <li v-for="point in ratePoints(rate)" :key="point">{{ point }}</li>
                            </ul>
                        </article>
                    </div>

                    <p v-else class="pub-empty">Informasi tarif belum tersedia. Silakan hubungi petugas parkir.</p>

                    <p v-if="content.rates_note" class="rates-note">{{ content.rates_note }}</p>
                </div>
            </section>

            <!-- Cara kerja -->
            <section v-if="has(content.steps)" id="cara-kerja" class="section section--soft">
                <div class="pub-container">
                    <div class="section-head">
                        <p class="section-kicker">Cara Kerja</p>
                        <h2>Alur yang Sederhana</h2>
                    </div>

                    <ol class="steps">
                        <li v-for="(item, index) in content.steps" :key="index" class="step">
                            <span class="step-number">{{ index + 1 }}</span>
                            <h3>{{ item.title }}</h3>
                            <p class="pre-line">{{ item.description }}</p>
                        </li>
                    </ol>
                </div>
            </section>

            <!-- Jam operasional dan lokasi -->
            <section v-if="hasLocation" id="lokasi" class="section">
                <div class="pub-container">
                    <div class="section-head">
                        <p class="section-kicker">Lokasi</p>
                        <h2>Jam Operasional dan Lokasi</h2>
                    </div>

                    <div class="info-grid">
                        <article v-if="has(content.hours)" class="info-card">
                            <h3>Jam Operasional</h3>
                            <ul class="hours-list">
                                <li v-for="(item, index) in content.hours" :key="index">
                                    <span>{{ item.label }}</span>
                                    <strong>{{ item.hours }}</strong>
                                </li>
                            </ul>
                        </article>

                        <article v-if="content.address || content.location_name || content.maps_url" class="info-card">
                            <h3>{{ content.location_name || 'Lokasi Parkir' }}</h3>
                            <p v-if="content.address" class="info-address"><MapPin :size="18" /> <span>{{ content.address }}</span></p>
                            <p v-if="content.location_note" class="pre-line">{{ content.location_note }}</p>
                            <a
                                v-if="content.maps_url"
                                :href="content.maps_url"
                                class="btn btn-secondary btn-sm"
                                target="_blank"
                                rel="noopener noreferrer"
                            >
                                Buka di Peta
                            </a>
                        </article>
                    </div>
                </div>
            </section>

            <!-- FAQ -->
            <section v-if="has(content.faqs)" id="faq" class="section section--soft">
                <div class="pub-container pub-narrow">
                    <div class="section-head">
                        <p class="section-kicker">FAQ</p>
                        <h2>Pertanyaan yang Sering Diajukan</h2>
                    </div>

                    <div class="faq-list">
                        <details v-for="(item, index) in content.faqs" :key="index" class="faq-item">
                            <summary>
                                <span>{{ item.question }}</span>
                                <ChevronDown :size="20" />
                            </summary>
                            <p class="pre-line">{{ item.answer }}</p>
                        </details>
                    </div>
                </div>
            </section>

            <!-- Kontak -->
            <section v-if="hasContact || content.contact_note" id="kontak" class="section">
                <div class="pub-container">
                    <div class="cta-band">
                        <div>
                            <h2>Hubungi Kami</h2>
                            <p v-if="content.contact_note" class="pre-line">{{ content.contact_note }}</p>
                        </div>

                        <div class="cta-actions">
                            <a v-if="content.phone" :href="`tel:${dial(content.phone)}`" class="btn btn-accent btn-lg">
                                <Phone :size="18" /> {{ content.phone }}
                            </a>
                            <a v-if="content.email" :href="`mailto:${content.email}`" class="btn btn-ghost-light btn-lg">
                                <Mail :size="18" /> {{ content.email }}
                            </a>
                            <RouterLink v-if="!hasContact && !auth.isAuthenticated.value" to="/login" class="btn btn-accent btn-lg">Login Karyawan</RouterLink>
                        </div>
                    </div>
                </div>
            </section>
        </template>
    </PublicLayout>
</template>
