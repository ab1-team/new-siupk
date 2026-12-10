const MAX_LENGTH = 26;

const FALLBACKS = {
    input: 'Contoh: teks',
    currency: 'Contoh: 500.000',
    textarea: 'Contoh: catatan',
    select: 'Pilih opsi',
    date: 'Contoh: 31/12/2026',
};

/**
 * Placeholder default yang ringkas supaya teks di dalam input tidak panjang.
 * Label tetap tampil di atas field, jadi placeholder cukup jadi petunjuk singkat.
 */
export function defaultPlaceholder(kind, label) {
    const cleanLabel = String(label ?? '')
        .replace(/\s*\([^)]*\)\s*/g, ' ')
        .replace(/^(pilih|cari)\s+/i, '')
        .replace(/\s+/g, ' ')
        .trim();

    if (kind === 'currency') return FALLBACKS.currency;
    if (kind === 'date') return FALLBACKS.date;

    const candidate = `Contoh: ${cleanLabel.toLowerCase()}`;

    return candidate.length <= MAX_LENGTH ? candidate : (FALLBACKS[kind] ?? FALLBACKS.input);
}
