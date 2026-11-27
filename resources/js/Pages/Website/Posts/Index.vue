<script setup>
import { useI18n, dateLocale } from '../../../i18n';
const { t } = useI18n();
import { Head, Link, router } from '@inertiajs/vue3';
import AppBadge from '../../../Components/AppBadge.vue';
import AppButton from '../../../Components/AppButton.vue';
import AppCard from '../../../Components/AppCard.vue';
import SmartDataTable from '../../../Components/SmartDataTable.vue';
import AuthenticatedLayout from '../../../Layouts/TenantAdminLayout.vue';
import { useCan } from '../../../composables/useCan';
import { useConfirm } from '../../../composables/useConfirm';

const props = defineProps({
    posts: { type: Object, required: true },
    search: { type: String, default: '' },
    perPage: { type: Number, default: 15 },
    sort: { type: String, default: 'published_at' },
    direction: { type: String, default: 'desc' },
});

const { can } = useCan();
const { confirm: confirmAction } = useConfirm();

const columns = [
    { key: 'title', label: t('Judul'), sortable: true },
    { key: 'status', label: t('Status'), sortable: true },
    { key: 'published_at', label: t('Tanggal Terbit'), sortable: true },
];

function formatDateTime(value) {
    if (!value) return '—';
    return new Date(value).toLocaleString(dateLocale(), { dateStyle: 'long', timeStyle: 'short' });
}

async function destroy(post) {
    if (!await confirmAction({
        title: t('Hapus Berita'),
        message: `Pindahkan berita "${post.title}" ke sampah?`,
    })) return;
    router.delete(`/website/posts/${post.row_id}`, { preserveScroll: true });
}

async function restore(post) {
    if (!await confirmAction({
        title: t('Pulihkan Berita'),
        message: `Pulihkan berita "${post.title}"?`,
        confirmLabel: t('Pulihkan'),
        variant: 'primary',
    })) return;
    router.post(`/website/posts/${post.row_id}/restore`, {}, { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('Berita Website')" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-4 sm:space-y-6">
            <header class="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                <div>
                    <h1 class="text-2xl font-bold text-primary">{{ t('Berita Website') }}</h1>
                    <p class="mt-1 text-on-surface-variant">{{ t('Kelola berita yang tampil di situs publik organisasi.') }}</p>
                </div>
                <div v-if="can('website.manage')">
                    <Link href="/website/posts/create"><AppButton icon="add">{{ t('Tulis Berita') }}</AppButton></Link>
                </div>
            </header>
            <AppCard :padded="false">
                <SmartDataTable
                    :rows="posts.data"
                    :columns="columns"
                    :pagination="posts"
                    url="/website/posts"
                    :search="search"
                    :per-page="perPage"
                    :sort="sort"
                    :direction="direction"
                    search-label="Cari berita"
                    :search-placeholder="t('Cari berita...')"
                    empty-title="Belum ada berita"
                    empty-description="Tulis berita pertama untuk ditampilkan di situs publik."
                >
                    <template #cell-title="{ row }">
                        <Link v-if="!row.deleted_at" :href="`/website/posts/${row.row_id}/edit`" class="font-semibold text-primary hover:underline">
                            {{ row.title }}
                        </Link>
                        <span v-else class="font-semibold text-on-surface-variant">{{ row.title }}</span>
                        <span class="block text-xs text-on-surface-variant">/{{ row.slug }}</span>
                    </template>
                    <template #cell-status="{ row }">
                        <AppBadge :tone="row.status === 'published' ? 'success' : 'neutral'">
                            {{ row.status === 'published' ? 'Terbit' : 'Draf' }}
                        </AppBadge>
                        <span v-if="row.deleted_at" class="ml-1 inline-flex"><AppBadge tone="error">{{ t('Terhapus') }}</AppBadge></span>
                    </template>
                    <template #cell-published_at="{ row }">
                        {{ formatDateTime(row.published_at) }}
                    </template>
                    <template #actions="{ row }">
                        <div class="flex justify-end gap-1">
                            <template v-if="row.deleted_at">
                                <AppButton v-if="can('website.manage')" variant="ghost" size="compact" icon="restore" :aria-label="t('Pulihkan berita')" @click="restore(row)">{{ t('Pulihkan') }}</AppButton>
                            </template>
                            <template v-else>
                                <Link v-if="can('website.manage')" :href="`/website/posts/${row.row_id}/edit`">
                                    <AppButton variant="ghost" size="compact" icon="edit" :aria-label="t('Edit berita')">{{ t('Edit') }}</AppButton>
                                </Link>
                                <AppButton v-if="can('website.manage')" variant="ghost" size="compact" icon="delete" :aria-label="t('Hapus berita')" @click="destroy(row)">{{ t('Hapus') }}</AppButton>
                            </template>
                        </div>
                    </template>
                </SmartDataTable>
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
