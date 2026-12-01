const DATE_ONLY = /^(\d{4})-(\d{2})-(\d{2})(?:$|T)/;

export const weekdayLabels = [
    { id: 0, label: 'Minggu' },
    { id: 1, label: 'Senin' },
    { id: 2, label: 'Selasa' },
    { id: 3, label: 'Rabu' },
    { id: 4, label: 'Kamis' },
    { id: 5, label: 'Jumat' },
    { id: 6, label: 'Sabtu' },
];

export function frequencyLabel(value) {
    if (!value) return 'Belum dijadwalkan';

    return { daily: 'Harian', weekly: 'Mingguan', monthly: 'Bulanan' }[value] ?? String(value);
}

/** Tanggal kalender lokal; tanggal yang tidak valid seperti 31 Februari ditolak. */
export function localDateFromInput(value) {
    if (value instanceof Date) {
        return Number.isNaN(value.getTime()) ? null : value;
    }
    if (typeof value !== 'string') return null;

    const match = DATE_ONLY.exec(value);
    if (!match) return null;

    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);
    const date = new Date(year, month - 1, day);

    return date.getFullYear() === year && date.getMonth() === month - 1 && date.getDate() === day
        ? date
        : null;
}

/** VDateInput dapat mengirim Date; payload tetap memakai tanggal kalender YYYY-MM-DD. */
export function dateOnlyFromInput(value) {
    const date = localDateFromInput(value);
    if (!date) return '';

    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${date.getFullYear()}-${month}-${day}`;
}

export function formatDateOnly(value) {
    const date = localDateFromInput(value);

    return date
        ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric' }).format(date)
        : '—';
}

function joinIndonesian(values) {
    if (values.length < 2) return values[0] ?? '';
    if (values.length === 2) return `${values[0]} dan ${values[1]}`;

    return `${values.slice(0, -1).join(', ')}, dan ${values.at(-1)}`;
}

export function formatSchedulePattern(schedule = {}) {
    const frequency = String(schedule.frequency_type ?? '');

    if (frequency === 'daily') return 'PM setiap hari.';

    if (frequency === 'weekly') {
        const selected = [...new Set((schedule.weekly_days ?? []).map(Number))]
            .filter((day) => Number.isInteger(day) && day >= 0 && day <= 6)
            .sort((left, right) => left - right)
            .map((day) => weekdayLabels.find((item) => item.id === day)?.label)
            .filter(Boolean);

        return selected.length ? `PM setiap ${joinIndonesian(selected)}.` : 'Pilih hari pemeriksaan mingguan.';
    }

    if (frequency === 'monthly') {
        const day = Number(schedule.monthly_day);

        return Number.isInteger(day) && day >= 1 && day <= 31
            ? `PM setiap tanggal ${day} setiap bulan.`
            : 'Pilih tanggal pemeriksaan bulanan.';
    }

    return 'Jadwal belum diatur.';
}
