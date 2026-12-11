import '@mdi/font/css/materialdesignicons.css';
import 'vuetify/styles';
import { aliases, mdi } from 'vuetify/iconsets/mdi';
import { createVuetify } from 'vuetify';

export default createVuetify({
    theme: {
        defaultTheme: 'primeLight',
        themes: {
            primeLight: {
                dark: false,
                colors: {
                    // Palet inti Grafana; menjadi sumber warna runtime halaman Inertia.
                    primary: '#1b55f5',
                    background: '#f4f4f6',
                    surface: '#ffffff',
                    'on-primary': '#ffffff',
                    'on-background': '#000000',
                    'on-surface': '#000000',

                    // Token pendukung, dipakai lewat kelas warna atau rgb(var(--v-theme-...)).
                    divider: '#e6e6ea',
                    'input-border': '#d8d8df',
                    'secondary-text': '#454554',
                    'navigation-text': '#67677e',
                    'selected-surface': '#eaf0ff',
                    'charcoal-panel': '#2b2d32',
                    'peach-paper': '#f4e5d9',
                    'lilac-wash': '#f9e8ff',
                    'apricot-fill': '#fad8ac',
                    'orchid-edge': '#eeaafd',
                    'sky-edge': '#8ec0ff',
                    'tangerine-edge': '#ffae70',

                    // Warna status operasional dipertahankan agar makna status tidak berubah.
                    error: '#d53445',
                    success: '#167c49',
                    warning: '#a05a00',
                    'on-error': '#ffffff',
                    'on-success': '#ffffff',
                    'on-warning': '#ffffff',
                },
                variables: {
                    // Vuetify merangkai border sebagai rgba(var(--v-border-color),
                    // var(--v-border-opacity)), jadi kanal RGB harus dipakai
                    // (bukan hex) agar Ash divider benar-benar berlaku.
                    'border-color': '230, 230, 234',
                    'border-opacity': 1,
                },
            },
        },
    },
    defaults: {
        // Radius tombol 8px sesuai token control Grafana.
        VBtn: { rounded: 'lg' },

        // Field operasional memakai White Surface, outline dan radius 8px.
        VTextField: { variant: 'outlined', density: 'comfortable', bgColor: 'surface', rounded: 'lg' },
        VTextarea: { variant: 'outlined', density: 'comfortable', bgColor: 'surface', rounded: 'lg' },
        VSelect: { variant: 'outlined', density: 'comfortable', bgColor: 'surface', rounded: 'lg' },
        VAutocomplete: { variant: 'outlined', density: 'comfortable', bgColor: 'surface', rounded: 'lg' },

        VTabs: { bgColor: 'surface', color: 'primary' },
        VTab: { rounded: '4px' },

        // Foreground kartu mengikuti tema (on-surface); warna surface hanya untuk background.
        VCard: { rounded: 'xl' },

        // Pagination bersama memakai varian text agar tombol non-aktif, disabled dan
        // ellipsis berlatar transparan. Varian flat memberi latar surface pada semua
        // tombol dan overlay bawaannya menutupi latar primary halaman aktif.
        VPagination: { variant: 'text', rounded: 'lg', activeColor: 'primary', color: 'on-surface' },
    },
    icons: {
        defaultSet: 'mdi',
        aliases,
        sets: { mdi },
    },
});
