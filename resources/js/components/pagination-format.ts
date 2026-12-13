/**
 * Kontrak pagination bersama PRIME.
 *
 * Warna dan kerapatan tombol diatur lewat defaults Vuetify (`VPagination`),
 * sedangkan teks rentang data dan jumlah tombol nomor dihitung di sini agar
 * seluruh halaman Vue memakai satu aturan dan dapat diuji tanpa DOM.
 */

/** Lebar layar (px) mulai dari mana lima tombol nomor ditampilkan. */
export const WIDE_PAGINATION_BREAKPOINT = 960;

/** Jumlah tombol nomor pada layar sempit. */
export const NARROW_VISIBLE_PAGES = 3;

/** Jumlah tombol nomor pada layar lebar. */
export const WIDE_VISIBLE_PAGES = 5;

/** Jumlah tombol nomor mengikuti lebar layar; satu aturan untuk semua halaman. */
export function visiblePageCount(width: number): number {
    return width < WIDE_PAGINATION_BREAKPOINT ? NARROW_VISIBLE_PAGES : WIDE_VISIBLE_PAGES;
}

/**
 * Teks rentang baris mengikuti meta paginator server.
 * Daftar kosong menghasilkan "Tidak ada data." dan tidak pernah "1–0 dari 0".
 */
export function paginationRangeText(from: number | null | undefined, to: number | null | undefined, total: number, unit = 'data'): string {
    if (total <= 0) {
        return 'Tidak ada data.';
    }

    return `Menampilkan ${from ?? 0}–${to ?? 0} dari ${total} ${unit}`;
}
