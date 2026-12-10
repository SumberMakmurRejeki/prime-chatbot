import assert from 'node:assert/strict';
import test from 'node:test';

import { NARROW_VISIBLE_PAGES, WIDE_PAGINATION_BREAKPOINT, WIDE_VISIBLE_PAGES, paginationRangeText, visiblePageCount } from '../../resources/js/components/pagination-format.ts';

test('rentang pagination memakai en dash dan meta dari server', () => {
    assert.equal(paginationRangeText(1, 10, 109), 'Menampilkan 1–10 dari 109 data');
    assert.equal(paginationRangeText(11, 20, 109, 'checksheet'), 'Menampilkan 11–20 dari 109 checksheet');
    assert.equal(paginationRangeText(61, 67, 67, 'eksekusi'), 'Menampilkan 61–67 dari 67 eksekusi');
});

test('daftar kosong menampilkan "Tidak ada data." tanpa rentang 1–0 dari 0', () => {
    assert.equal(paginationRangeText(0, 0, 0), 'Tidak ada data.');
    assert.equal(paginationRangeText(null, null, 0, 'preset'), 'Tidak ada data.');
    assert.ok(! paginationRangeText(0, 0, 0).includes('1–0'));
});

test('meta rentang kosong tetap terbaca aman saat total tersedia', () => {
    assert.equal(paginationRangeText(null, undefined, 5), 'Menampilkan 0–0 dari 5 data');
});

test('jumlah tombol halaman mengikuti lebar layar dengan satu ambang yang sama', () => {
    assert.equal(visiblePageCount(WIDE_PAGINATION_BREAKPOINT - 1), NARROW_VISIBLE_PAGES);
    assert.equal(visiblePageCount(WIDE_PAGINATION_BREAKPOINT), WIDE_VISIBLE_PAGES);
    assert.equal(visiblePageCount(390), 3);
    assert.equal(visiblePageCount(1440), 5);
});
