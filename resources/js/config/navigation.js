import {
    Activity,
    Car,
    ClipboardList,
    DoorOpen,
    FileText,
    Globe,
    History,
    LayoutDashboard,
    Receipt,
    ScanLine,
    Settings,
    Ticket,
    Users,
    Wallet,
} from 'lucide-vue-next';

export const adminMenu = [
    {
        label: 'Utama',
        items: [
            { label: 'Dashboard', to: '/admin/dashboard', icon: LayoutDashboard },
            { label: 'Pengguna', to: '/admin/pengguna', icon: Users, badge: 'pending_users' },
            { label: 'Transaksi Parkir', to: '/admin/transaksi', icon: ClipboardList },
            { label: 'Laporan', to: '/admin/laporan', icon: FileText },
            { label: 'Aktivitas', to: '/admin/aktivitas', icon: Activity },
        ],
    },
    {
        label: 'Pengaturan',
        items: [
            { label: 'Pengaturan Website', to: '/admin/pengaturan-website', icon: Globe },
            { label: 'Akun Saya', to: '/admin/akun', icon: Settings },
        ],
    },
];

export const employeeMenu = [
    {
        label: 'Operasional',
        items: [
            { label: 'Dashboard', to: '/karyawan/dashboard', icon: LayoutDashboard },
            { label: 'Kendaraan Masuk', to: '/karyawan/kendaraan-masuk', icon: Car },
            { label: 'Karcis Aktif', to: '/karyawan/karcis', icon: Ticket, badge: 'active_tickets' },
            { label: 'Validasi QR Code', to: '/karyawan/validasi-qr', icon: ScanLine },
            { label: 'Kendaraan Keluar', to: '/karyawan/kendaraan-keluar', icon: DoorOpen },
            { label: 'Riwayat Parkir', to: '/karyawan/riwayat', icon: History },
        ],
    },
    {
        label: 'Pengaturan',
        items: [
            { label: 'Tarif Parkir', to: '/karyawan/tarif', icon: Wallet },
            { label: 'Format Karcis', to: '/karyawan/format-karcis', icon: Receipt },
            { label: 'Akun Saya', to: '/karyawan/akun', icon: Settings },
        ],
    },
];
