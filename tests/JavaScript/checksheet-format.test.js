import assert from 'node:assert/strict';
import test from 'node:test';

import { dateOnlyFromInput, formatDateOnly, formatSchedulePattern, frequencyLabel, localDateFromInput } from '../../resources/js/pages/Master/Checksheet/checksheet-format.js';

test('date input round-trips a local calendar date and clears to an empty payload value', () => {
    const selected = localDateFromInput('2026-11-30');

    assert.ok(selected instanceof Date);
    assert.equal(dateOnlyFromInput(selected), '2026-11-30');
    assert.equal(dateOnlyFromInput(null), '');
    assert.equal(dateOnlyFromInput(''), '');
});

test('date input rejects invalid calendar dates without normalizing them', () => {
    assert.equal(localDateFromInput('2026-02-31'), null);
    assert.equal(dateOnlyFromInput('2026-02-31'), '');
    assert.equal(dateOnlyFromInput(new Date(Number.NaN)), '');
});

test('date display formats date-only values without converting through UTC', () => {
    assert.equal(formatDateOnly('2026-11-30'), '30 November 2026');
});

test('weekly schedule summary uses the existing Sunday-zero day mapping', () => {
    assert.equal(formatSchedulePattern({ frequency_type: 'weekly', weekly_days: [1, 3, 5] }), 'PM setiap Senin, Rabu, dan Jumat.');
    assert.equal(formatSchedulePattern({ frequency_type: 'weekly', weekly_days: [0] }), 'PM setiap Minggu.');
    assert.equal(formatSchedulePattern({ frequency_type: 'daily' }), 'PM setiap hari.');
    assert.equal(formatSchedulePattern({ frequency_type: 'monthly', monthly_day: 10 }), 'PM setiap tanggal 10 setiap bulan.');
});

test('date-only parsing keeps the calendar date from an ISO timestamp prefix', () => {
    assert.equal(dateOnlyFromInput('2026-11-30T23:00:00Z'), '2026-11-30');
    assert.equal(localDateFromInput('2026-13-01'), null);
});

test('frequency labels cover configured and empty schedule values', () => {
    assert.equal(frequencyLabel('daily'), 'Harian');
    assert.equal(frequencyLabel('weekly'), 'Mingguan');
    assert.equal(frequencyLabel('monthly'), 'Bulanan');
    assert.equal(frequencyLabel(''), 'Belum dijadwalkan');
});