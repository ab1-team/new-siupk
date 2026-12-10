<script setup>
import { useI18n, dateLocale } from '../i18n';
const { t } = useI18n();
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AppButton from '../Components/AppButton.vue';
import AppCard from '../Components/AppCard.vue';
import AppIcon from '../Components/AppIcon.vue';
import AppModal from '../Components/AppModal.vue';
import BillingSupportContact from '../Components/BillingSupportContact.vue';
import AuthenticatedLayout from '../Layouts/AuthenticatedLayout.vue';

const props = defineProps({
    unitName: { type: String, default: null },
    as_of: { type: String, required: true },
    cards: { type: Array, required: true },
    pipeline: { type: Array, required: true },
    trend: { type: Array, required: true },
    recent_journals: { type: Array, required: true },
    upcoming_due: { type: Array, required: true },
    overdue_summary: { type: Object, required: true },
    counts: { type: Object, required: true },
    pipeline_modal: { type: Object, default: null },
    pipeline_modal_key: { type: String, default: null },
    unpaid_invoice: { type: Object, default: null },
});

const money = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });
const numberFmt = new Intl.NumberFormat('id-ID');

function formatValue(card) {
    if (card.format === 'money') return money.format(Math.round(Number(card.value || 0)));
    return numberFmt.format(Number(card.value || 0));
}

function formatMoney(value) {
    return money.format(Math.round(Number(value || 0)));
}

function formatDate(value) {
    if (!value) return '—';
    const d = new Date(`${value}T00:00:00`);
    if (Number.isNaN(d.getTime())) return value;
    return d.toLocaleDateString(dateLocale(), { day: 'numeric', month: 'short', year: 'numeric' });
}

const kpiCards = computed(() => props.cards.slice(0, 4));

const invoiceReminderOpen = ref(false);

watch(() => props.unpaid_invoice, (invoice) => {
    if (!invoice) return;
    try {
        if (sessionStorage.getItem(`siupk-billing-reminder-${invoice.row_id}`) === '1') return;
    } catch (e) {
        // ignore storage errors
    }
    invoiceReminderOpen.value = true;
}, { immediate: true });

function dismissInvoiceReminder() {
    invoiceReminderOpen.value = false;
    if (!props.unpaid_invoice) return;
    try {
        sessionStorage.setItem(`siupk-billing-reminder-${props.unpaid_invoice.row_id}`, '1');
    } catch (e) {
        // ignore storage errors
    }
}

function openInvoiceReminder() {
    invoiceReminderOpen.value = false;
    if (props.unpaid_invoice?.target_url) router.visit(props.unpaid_invoice.target_url);
}

const pendingKey = ref(null);
const open = ref(false);
const borrowerFilter = ref('semua');

function hasPipelineQuery() {
    if (typeof window === 'undefined') return false;
    return new URL(window.location.href).searchParams.has('pipeline');
}

function syncOpenFromServer() {
    if (props.pipeline_modal_key !== null && props.pipeline_modal !== null && hasPipelineQuery()) {
        open.value = true;
        pendingKey.value = null;
        borrowerFilter.value = 'semua';
    }
}

const filteredPipelineRows = computed(() => {
    const rows = props.pipeline_modal?.rows ?? [];
    if (borrowerFilter.value === 'semua') return rows;
    return rows.filter((r) => r.borrower_type === borrowerFilter.value);
});

const pipelineBreakdown = computed(() => {
    const rows = props.pipeline_modal?.rows ?? [];
    return {
        kelompok: rows.filter((r) => r.borrower_type === 'kelompok').length,
        individu: rows.filter((r) => r.borrower_type === 'individu').length,
    };
});

watch(() => [props.pipeline_modal_key, props.pipeline_modal], () => {
    syncOpenFromServer();
}, { immediate: true });

function openPipeline(stage) {
    pendingKey.value = stage.key ?? stage.status;
    router.get('/dashboard', { pipeline: pendingKey.value }, {
        preserveState: true,
        preserveScroll: true,
        only: ['pipeline_modal', 'pipeline_modal_key'],
        onFinish: () => {
            if (props.pipeline_modal_key === null) pendingKey.value = null;
        },
    });
}

function closePipeline() {
    open.value = false;
    pendingKey.value = null;
    if (typeof document !== 'undefined') document.body.style.overflow = '';
    if (typeof window !== 'undefined') {
        const url = new URL(window.location.href);
        if (url.searchParams.has('pipeline')) {
            url.searchParams.delete('pipeline');
            window.history.replaceState({}, '', url.toString());
        }
    }
    router.get('/dashboard', {}, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['pipeline_modal', 'pipeline_modal_key'],
        onFinish: () => {
            if (props.pipeline_modal_key === null) pendingKey.value = null;
        },
    });
}

function cardHint(card) {
    if (card.key === 'overdue') {
        const match = String(card.hint || '').match(/^(\d+)\s+angsuran lewat jatuh tempo$/);
        if (match) return t(':count angsuran lewat jatuh tempo', { count: match[1] });
    }
    return t(card.hint || '');
}

function amountForRow(row) {
    if (row.allocated_amount !== null && row.allocated_amount !== undefined) return row.allocated_amount;
    if (row.verification_amount !== null && row.verification_amount !== undefined) return row.verification_amount;
    if (row.proposed_amount !== null && row.proposed_amount !== undefined) return row.proposed_amount;
    return row.principal_amount;
}

function dateForRow(row) {
    return row.disbursed_at ?? row.funded_at ?? row.verified_at ?? row.proposed_at ?? null;
}

const sourceLabel = {
    loan: t('Pinjaman'),
    installment: t('Angsuran'),
    manual: t('Manual'),
    general: t('Umum'),
};

const kpiTones = {
    saldo_kas: 'emerald',
    saldo_bank: 'emerald',
    cash_balance: 'emerald',
    cash: 'emerald',
    outstanding: 'cyan',
    outstanding_pokok: 'cyan',
    principal_outstanding: 'cyan',
    tunggakan: 'rose',
    overdue: 'rose',
    lewat_jatuh_tempo: 'rose',
    anggota: 'violet',
    members: 'violet',
    active_members: 'violet',
};
const kpiBox = {
    emerald: 'bg-emerald-600 text-white ring-1 ring-emerald-700/30',
    cyan: 'bg-cyan-700 text-white ring-1 ring-cyan-800/30',
    rose: 'bg-rose-600 text-white ring-1 ring-rose-700/30',
    violet: 'bg-violet-600 text-white ring-1 ring-violet-700/30',
    amber: 'bg-amber-500 text-amber-950 ring-1 ring-amber-600/30',
};
const kpiIconBadge = {
    emerald: 'bg-white/20 text-white',
    cyan: 'bg-white/20 text-white',
    rose: 'bg-white/20 text-white',
    violet: 'bg-white/20 text-white',
    amber: 'bg-black/10 text-amber-950',
};
const kpiText = {
    emerald: 'text-white',
    cyan: 'text-white',
    rose: 'text-white',
    violet: 'text-white',
    amber: 'text-amber-950',
};
const kpiTextFallback = 'text-on-surface';

function cardKpiTone(card) {
    if (card.tone === 'error') return 'rose';
    return kpiTones[card.key] || 'cyan';
}

function cardKpiBoxClass(card) {
    return kpiBox[cardKpiTone(card)] || kpiBox.cyan;
}

function cardKpiIconBadgeClass(card) {
    return kpiIconBadge[cardKpiTone(card)] || kpiIconBadge.cyan;
}

function cardKpiTextClass(card) {
    return kpiText[cardKpiTone(card)] || kpiTextFallback;
}
</script>

<template>
    <Head :title="t('Dashboard')" />
    <AuthenticatedLayout :unit-name="unitName">
        <div class="mx-auto w-full max-w-6xl space-y-4">
            <!-- 1) Header halaman standar (seperti halaman konten lain) -->
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div class="min-w-0">
                    <div class="flex items-center gap-2">
                        <AppIcon name="space_dashboard" class="text-2xl text-primary" />
                        <h1 class="truncate text-xl font-bold leading-tight text-primary sm:text-2xl">
                            {{ unitName || t('Dashboard') }}
                        </h1>
                    </div>
                    <p class="mt-1 text-xs text-on-surface-variant sm:text-sm">
                        {{ t('Ringkasan operasional · per') }} {{ formatDate(as_of) }}
                    </p>
                </div>
                <div class="flex items-center gap-2 text-xs text-on-surface-variant">
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-secondary-container px-2.5 py-1 font-semibold text-on-secondary-container">
                        <span class="size-1.5 rounded-full bg-secondary" />{{ counts.active_loans }} {{ t('pinjaman aktif') }}
                    </span>
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-primary-container px-2.5 py-1 font-semibold text-on-primary-container">
                        <span class="size-1.5 rounded-full bg-primary" />{{ counts.members }} {{ t('anggota') }}
                    </span>
                </div>
            </div>

            <!-- 2) KPI - 4 kolom ukuran standar (padding cukup, ikon besar) -->
            <section class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <article
                    v-for="card in kpiCards"
                    :key="card.key"
                    class="rounded-xl px-4 py-4 shadow-md transition hover:-translate-y-0.5 hover:shadow-lg"
                    :class="cardKpiBoxClass(card)"
                >
                    <div class="flex items-center gap-3">
                        <span
                            class="grid size-12 shrink-0 place-items-center rounded-xl"
                            :class="cardKpiIconBadgeClass(card)"
                        >
                            <AppIcon :name="card.icon" class="text-2xl" />
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium leading-none opacity-90" :class="cardKpiTextClass(card)">{{ t(card.label) }}</p>
                            <p class="mt-1.5 truncate text-2xl font-semibold leading-tight tabular-nums" :class="cardKpiTextClass(card)">{{ formatValue(card) }}</p>
                        </div>
                    </div>
                    <div v-if="card.breakdown" class="mt-3 flex items-center gap-1.5">
                        <span
                            v-for="(count, label) in card.breakdown"
                            :key="label"
                            class="inline-flex items-center gap-1 rounded-md bg-white/15 px-1.5 py-0.5 text-[10px] font-bold tabular-nums backdrop-blur-sm"
                            :class="cardKpiTextClass(card)"
                        >
                            <span class="opacity-75">{{ t(label) }}</span>
                            <span class="opacity-100">{{ count }}</span>
                        </span>
                    </div>
                    <p v-else-if="card.hint" class="mt-2 truncate text-[11px] leading-tight opacity-80" :class="cardKpiTextClass(card)">{{ cardHint(card) }}</p>
                </article>
            </section>

            <!-- 3) Pipeline & daftar terbaru -->
            <div class="grid grid-cols-1 items-stretch gap-4 lg:grid-cols-5">
                <!-- Pipeline -->
                <AppCard :padded="false" class="lg:col-span-2">
                    <template #header>
                        <div class="flex items-center gap-2">
                            <AppIcon name="timeline" tone="success" :container-size="10" container-shape="rounded" />
                            <h2 class="truncate text-base font-semibold text-primary">{{ t('Pipeline') }}</h2>
                        </div>
                        <Link href="/lending/loans" class="shrink-0 text-xs font-medium text-primary hover:underline">{{ t('Lihat →') }}</Link>
                    </template>
                    <div class="grid grid-cols-2 divide-x divide-outline-variant/40 sm:grid-cols-4 lg:grid-cols-2">
                        <button
                            v-for="(stage, idx) in pipeline"
                            :key="stage.status"
                            type="button"
                            class="group relative flex flex-col items-center gap-1.5 px-3 py-5 text-center transition-colors hover:bg-primary-container/30 focus:outline-none focus:bg-primary-container/40"
                            :class="[
                                (idx === 2) ? 'border-t border-outline-variant/40 sm:border-t-0 lg:border-t' : '',
                                (idx === 3) ? 'border-t border-outline-variant/40 sm:border-t-0 lg:border-t-0' : '',
                                idx < 2 ? 'border-t border-outline-variant/40 sm:border-t-0 lg:border-t-0' : '',
                            ]"
                            @click="openPipeline(stage)"
                        >
                            <span
                                class="absolute left-1/2 top-1.5 size-1.5 -translate-x-1/2 rounded-full transition-transform group-hover:scale-150"
                                :class="stage.count > 0 ? 'bg-secondary' : 'bg-outline-variant/50'"
                            />
                            <span class="mt-1 text-sm font-medium leading-tight text-on-surface-variant">{{ t(stage.label) }}</span>
                            <span class="text-2xl font-semibold leading-tight tabular-nums text-primary">{{ stage.count }}</span>
                            <span class="truncate text-xs font-medium tabular-nums leading-tight text-primary">{{ formatMoney(stage.amount) }}</span>
                        </button>
                    </div>
                    <div v-if="!pipeline.length" class="py-8 text-center text-sm text-on-surface-variant">
                        {{ t('Belum ada pinjaman') }}
                    </div>
                </AppCard>

                <!-- Jurnal -->
                <AppCard class="flex flex-col lg:col-span-3" :padded="false">
                    <template #header>
                        <div class="flex min-w-0 items-center gap-2">
                            <AppIcon name="receipt_long" tone="success" :container-size="10" container-shape="rounded" />
                            <h2 class="truncate text-base font-semibold text-primary">{{ t('Jurnal Terbaru') }}</h2>
                            <span class="text-xs text-on-surface-variant">({{ recent_journals.length }})</span>
                        </div>
                        <Link href="/accounting/journal-entries/create" class="shrink-0">
                            <AppButton variant="primary" icon="add">{{ t('Buat') }}</AppButton>
                        </Link>
                    </template>
                    <div v-if="recent_journals.length" class="divide-y divide-outline-variant/40">
                        <div
                            v-for="row in recent_journals"
                            :key="row.row_id"
                            class="flex items-start justify-between gap-3 px-4 py-3 transition hover:bg-surface-container-low/50"
                        >
                            <div class="min-w-0">
                                <p class="truncate text-sm font-semibold leading-tight text-primary">{{ row.description || row.journal_number || `#${row.row_id}` }}</p>
                                <p class="mt-0.5 truncate text-xs text-on-surface-variant">{{ formatDate(row.transaction_date) }} · {{ row.journal_number || sourceLabel[row.source_type] || '—' }}</p>
                            </div>
                            <p class="shrink-0 text-sm font-semibold tabular-nums text-primary">{{ formatMoney(row.amount) }}</p>
                        </div>
                    </div>
                    <div v-else class="flex items-center justify-center px-4 py-10 text-center">
                        <div>
                            <AppIcon name="receipt_long" tone="neutral" :container-size="12" container-shape="rounded" />
                            <p class="mt-2 text-sm font-semibold text-on-surface-variant">{{ t('Belum ada jurnal posted') }}</p>
                        </div>
                    </div>
                </AppCard>

            </div>
        </div>

        <!-- Modal pipeline -->
        <AppModal
            :model-value="open"
            :title="`${t('Pinjaman')} · ${t(pipeline_modal?.label ?? '')}`"
            size="fullscreen"
            @update:model-value="(value) => { if (!value) closePipeline(); }"
        >
            <div v-if="pipeline_modal" class="space-y-3">
                <p class="text-xs text-on-surface-variant">
                    {{ t('Menampilkan') }}
                    <span class="font-semibold text-primary">{{ filteredPipelineRows.length }}</span>
                    {{ t('dari') }}
                    <span class="font-semibold text-primary">{{ pipeline_modal.total }}</span>
                    {{ t('pinjaman pada tahap') }}
                    <span class="font-semibold text-primary">{{ t(pipeline_modal.label) }}</span>.
                </p>

                <div class="flex items-center gap-1 rounded-lg bg-surface-container-low p-1 chip-shadow ring-1 ring-outline-variant/40">
                    <button
                        v-for="opt in [
                            { value: 'semua', label: t('Semua'), icon: 'all_inclusive', count: pipeline_modal.rows.length },
                            { value: 'kelompok', label: t('Kelompok'), icon: 'groups', count: pipelineBreakdown.kelompok },
                            { value: 'individu', label: t('Individu'), icon: 'person', count: pipelineBreakdown.individu },
                        ]"
                        :key="opt.value"
                        type="button"
                        class="flex flex-1 items-center justify-center gap-1.5 rounded-md px-2.5 py-1.5 text-xs font-bold transition-all"
                        :class="borrowerFilter === opt.value ? 'bg-surface-container-lowest text-primary shadow-sm ring-1 ring-outline-variant/40' : 'text-on-surface-variant hover:bg-surface-container-lowest/60 hover:text-primary'"
                        @click="borrowerFilter = opt.value"
                    >
                        <AppIcon :name="opt.icon" class="text-base" />
                        <span>{{ opt.label }}</span>
                        <span class="rounded-full bg-primary/10 px-1.5 py-0.5 text-[10px] font-bold tabular-nums text-primary">{{ opt.count }}</span>
                    </button>
                </div>

                <div v-if="filteredPipelineRows.length" class="overflow-hidden rounded-lg border border-outline-variant">
                    <div class="divide-y divide-outline-variant/40">
                        <div
                            v-for="row in filteredPipelineRows"
                            :key="row.row_id"
                            class="flex items-start justify-between gap-3 px-3 py-2.5"
                        >
                            <div class="min-w-0">
                                <div class="flex min-w-0 items-center gap-2">
                                    <span
                                        class="inline-flex shrink-0 items-center gap-1 rounded-md px-1.5 py-0.5 text-[10px] font-medium"
                                        :class="row.borrower_type === 'kelompok' ? 'bg-tertiary-container/30 text-on-tertiary-container' : 'bg-secondary-container/40 text-on-secondary-container'"
                                    >
                                        <AppIcon :name="row.borrower_type === 'kelompok' ? 'groups' : 'person'" class="text-[10px]" />
                                        {{ row.borrower_type }}
                                    </span>
                                    <p class="truncate text-sm font-semibold leading-tight text-primary">
                                        {{ row.borrower_type === 'individu' ? (row.member_name || row.group_name) : row.group_name }}
                                    </p>
                                </div>
                                <p class="mt-0.5 truncate text-xs text-on-surface-variant">
                                    {{ formatDate(dateForRow(row)) }} · #{{ row.id }} · {{ row.product_code || '—' }}
                                </p>
                            </div>
                            <div class="shrink-0 text-right">
                                <p class="text-sm font-semibold tabular-nums text-primary">{{ formatMoney(amountForRow(row)) }}</p>
                                <p v-if="row.principal_remaining > 0" class="text-xs font-medium tabular-nums text-on-surface-variant">
                                    {{ formatMoney(row.principal_remaining) }}
                                </p>
                                <Link :href="`/lending/loans/${row.row_id}`" class="mt-1 inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-medium text-primary hover:bg-primary/10">{{ t('Detail →') }}</Link>
                            </div>
                        </div>
                    </div>
                </div>

                <div v-else class="rounded-lg border border-dashed border-outline-variant py-8 text-center">
                    <AppIcon name="inbox" tone="neutral" :container-size="14" container-shape="rounded" />
                    <p class="mt-2 text-sm font-semibold text-on-surface-variant">{{ t('Belum ada pinjaman') }}</p>
                    <p class="text-[11px] text-on-surface-variant">{{ t('Tidak ada pinjaman') }} {{ borrowerFilter === 'semua' ? '' : `(${borrowerFilter}) ` }}{{ t('pada tahap') }} {{ t(pipeline_modal.label) }}.</p>
                </div>

                <p v-if="pipeline_modal.total > pipeline_modal.limit" class="text-[11px] text-on-surface-variant">
                    {{ t('Preview terbatas') }} {{ pipeline_modal.limit }} {{ t('baris. Buka halaman penuh untuk melihat semua data.') }}
                </p>
            </div>

            <template #footer>
                <Link v-if="pipeline_modal_key" :href="`/lending/loans?tab=${pipeline_modal_key}`">
                    <AppButton variant="secondary" icon="open_in_new">{{ t('Lihat semua di Tahapan Perguliran') }}</AppButton>
                </Link>
                <AppButton variant="primary" @click="closePipeline">{{ t('Tutup') }}</AppButton>
            </template>
        </AppModal>

        <AppModal v-model="invoiceReminderOpen" :title="t('Tagihan Belum Dilunasi')" size="sm" centered>
            <div v-if="unpaid_invoice" class="space-y-4">
                <div class="flex items-start gap-3">
                    <span class="grid size-11 shrink-0 place-items-center rounded-full bg-warning/15 text-warning">
                        <AppIcon name="receipt_long" size="24" />
                    </span>
                    <div class="min-w-0 space-y-1">
                        <p class="text-sm leading-relaxed text-on-surface-variant">
                            {{ t('Lokasi Anda memiliki tagihan yang belum dilunasi. Mohon selesaikan pembayaran agar layanan tetap berjalan lancar.') }}
                        </p>
                    </div>
                </div>

                <div class="space-y-2 rounded-xl border border-warning/30 bg-warning/5 p-4 text-sm">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-on-surface-variant">{{ t('Nomor Tagihan') }}</span>
                        <span class="font-bold text-primary">{{ unpaid_invoice.number }}</span>
                    </div>
                    <div v-if="unpaid_invoice.description" class="flex items-start justify-between gap-3">
                        <span class="shrink-0 text-on-surface-variant">{{ t('Keterangan') }}</span>
                        <span class="text-right font-medium text-on-surface">{{ unpaid_invoice.description }}</span>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-on-surface-variant">{{ t('Sisa Tagihan') }}</span>
                        <span class="font-bold text-error tabular-nums">{{ formatMoney(unpaid_invoice.remaining) }}</span>
                    </div>
                    <div v-if="unpaid_invoice.due_at" class="flex items-center justify-between gap-3">
                        <span class="text-on-surface-variant">{{ t('Jatuh Tempo') }}</span>
                        <span class="font-semibold" :class="unpaid_invoice.is_overdue ? 'text-error' : 'text-on-surface'">{{ unpaid_invoice.due_at }}</span>
                    </div>
                </div>

                <p v-if="unpaid_invoice.is_blocking" class="rounded-lg bg-error/10 px-3 py-2 text-xs font-semibold text-error">
                    {{ t('Tagihan ini memblokir akses operasional sampai dilunasi.') }}
                </p>

                <BillingSupportContact />
            </div>

            <template #footer>
                <AppButton variant="secondary" @click="dismissInvoiceReminder">{{ t('Ingatkan Nanti') }}</AppButton>
                <AppButton variant="primary" icon="receipt_long" @click="openInvoiceReminder">{{ t('Bayar / Lihat Tagihan') }}</AppButton>
            </template>
        </AppModal>
    </AuthenticatedLayout>
</template>
