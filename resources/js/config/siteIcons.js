import { Car, Clock, MapPin, QrCode, Receipt, ShieldCheck, Ticket, TrendingUp, Users, Wallet, Zap } from 'lucide-vue-next';

/** Kunci ikon (sama dengan daftar di server) dan komponennya. */
export const SITE_ICONS = {
    car: Car,
    ticket: Ticket,
    qr: QrCode,
    clock: Clock,
    wallet: Wallet,
    receipt: Receipt,
    shield: ShieldCheck,
    users: Users,
    zap: Zap,
    trend: TrendingUp,
    map: MapPin,
};

const ORDER = Object.keys(SITE_ICONS);

/** Ikon sesuai kunci, atau ikon bergilir berdasarkan urutan jika kunci kosong. */
export function iconFor(key, index = 0) {
    return SITE_ICONS[key] ?? SITE_ICONS[ORDER[index % ORDER.length]];
}
