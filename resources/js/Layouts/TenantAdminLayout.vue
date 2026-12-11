<script setup>
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppIcon from '../Components/AppIcon.vue';
import AppIconButton from '../Components/AppIconButton.vue';
import AppConfirmDialog from '../Components/AppConfirmDialog.vue';
import AppToast from '../Components/AppToast.vue';
import AppModal from '../Components/AppModal.vue';
import AppButton from '../Components/AppButton.vue';
import ThemeMenu from '../Components/ThemeMenu.vue';
import NotificationDropdown from '../Components/NotificationDropdown.vue';
import AppLanguageSwitcher from '../Components/AppLanguageSwitcher.vue';
import ImageUploadDialog from '../Components/ImageUploadDialog.vue';
import { useI18n } from '../i18n';

const { t, locale } = useI18n();
const props = defineProps({ unitName: { type: String, default: null } });

const page = usePage();
const user = computed(() => page.props.auth?.user);
const permissions = computed(() => page.props.auth?.permissions ?? []);
const navMap = computed(() => page.props.auth?.nav_map ?? {});
const menuAccess = computed(() => page.props.auth?.menu_access ?? null);
const menuMap = computed(() => page.props.auth?.menu_map ?? {});
const appName = computed(() => page.props.appName || t('siupk Next'));
const logoPath = computed(() => page.props.logoPath ?? null);
const currentPath = computed(() => page.url.split('?')[0]);
const mobileMenuOpen = ref(false);
const sidebarCollapsed = ref(false);
const logoutForm = useForm({});
const logoutOpen = ref(false);
const themeOpen = ref(false);
const avatarError = ref(false);
const profilePhotoOpen = ref(false);
const logoEditorOpen = ref(false);
const canManageLogo = computed(() => can('settings.manage') || can('sop.manage'));
const logoUploadUrl = computed(() => (can('settings.manage') ? '/settings/logo' : '/settings/sop/logo'));

const SIDEBAR_KEY = 'siupk-tenant-admin-sidebar';
onMounted(() => {
    try {
        const v = localStorage.getItem(SIDEBAR_KEY);
        if (v !== null) sidebarCollapsed.value = v === '1';
    } catch (e) { /* ignore */ }
});
watch(sidebarCollapsed, (v) => {
    try { localStorage.setItem(SIDEBAR_KEY, v ? '1' : '0'); } catch (e) { /* ignore */ }
});

function navLabel(label) {
    if (label === 'Beranda') return locale.value === 'en' ? 'Dashboard' : t('Beranda');
    return t(label);
}

function can(permission) {
    if (!permission) return true;
    const perms = permissions.value;
    if (!Array.isArray(perms) || perms.length === 0) return true; // legacy unrestricted / not loaded
    if (perms.includes('*')) return true;
    return perms.includes(permission);
}

function permissionForHref(href) {
    if (!href) return null;
    const map = navMap.value || {};
    const keys = Object.keys(map).sort((a, b) => b.length - a.length);
    if (map[href] !== undefined) return map[href];
    for (const prefix of keys) {
        if (href.length > prefix.length && href.startsWith(prefix)) {
            const next = href.charAt(prefix.length);
            if (next === '/' || next === '?' || next === '#') return map[prefix];
        }
    }
    return null;
}

function menuKeyForHref(href) {
    if (!href) return null;
    const map = menuMap.value || {};
    const path = href.split('?')[0];
    if (map[path] !== undefined) return map[path];
    const keys = Object.keys(map).sort((a, b) => b.length - a.length);
    for (const prefix of keys) {
        if (path.length > prefix.length && path.startsWith(prefix)) {
            if (path.charAt(prefix.length) === '/') return map[prefix];
        }
    }
    return null;
}

function menuAllowed(href) {
    const access = menuAccess.value;
    if (!Array.isArray(access)) return true;
    const key = menuKeyForHref(href);
    if (!key) return true;
    return access.includes(key);
}

function filterNavItems(items) {
    if (!Array.isArray(items)) return [];
    return items
        .map((item) => {
            if (item.children) {
                const children = filterNavItems(item.children);
                if (!children.length) return null;
                return { ...item, children };
            }
            if (item.href) {
                const need = permissionForHref(item.href);
                if (need && !can(need)) return null;
                if (!menuAllowed(item.href)) return null;
            }
            return item;
        })
        .filter(Boolean);
}

const sections = [
    {
        label: t('Beranda'),
        items: [{ label: t('Beranda'), icon: 'dashboard', href: '/dashboard', exact: true }],
    },
    {
        label: t('Pengaturan'),
        items: [
            { label: t('Pengaturan'), icon: 'settings', href: '/settings', exact: true },
            { label: t('Gerbang WhatsApp'), icon: 'chat', href: '/settings/whatsapp' },
        ],
    },
    {
        label: t('Pengguna'),
        items: [
            { label: t('Manajemen User'), icon: 'manage_accounts', href: '/access/users' },
            { label: t('Manajemen Role'), icon: 'admin_panel_settings', href: '/access/roles' },
        ],
    },
    {
        label: t('Website'),
        items: [
            { label: t('Berita'), icon: 'article', href: '/website/posts' },
            { label: t('Halaman'), icon: 'description', href: '/website/pages' },
            { label: t('Pengaturan Situs'), icon: 'tune', href: '/website/settings' },
            { label: t('Pesan Masuk'), icon: 'inbox', href: '/website/messages' },
        ],
    },
    {
        label: t('Notifikasi'),
        items: [
            { label: t('Billing Notice'), icon: 'campaign', href: '/notifications/billing' },
        ],
    },
];

const visibleSections = computed(() =>
    sections
        .map((section) => {
            const items = filterNavItems(section.items);
            if (!items.length) return null;
            return { ...section, items };
        })
        .filter(Boolean),
);

function isActive(item) {
    if (!item.href) return false;
    return item.exact ? currentPath.value === item.href : currentPath.value.startsWith(item.href);
}

function toggleSidebar() {
    if (typeof window !== 'undefined' && window.matchMedia('(max-width: 1023px)').matches) {
        mobileMenuOpen.value = !mobileMenuOpen.value;
    } else {
        sidebarCollapsed.value = !sidebarCollapsed.value;
    }
}

function closeMobileMenu() {
    mobileMenuOpen.value = false;
}

const isDesktop = ref(false);
function updateIsDesktop() {
    isDesktop.value = typeof window !== 'undefined' && window.matchMedia('(min-width: 1024px)').matches;
}
onMounted(() => {
    updateIsDesktop();
    window.addEventListener('resize', updateIsDesktop);
});
onBeforeUnmount(() => {
    window.removeEventListener('resize', updateIsDesktop);
});

const sidebarToggleIcon = computed(() => {
    if (mobileMenuOpen.value) return 'close';
    if (isDesktop.value) return sidebarCollapsed.value ? 'chevron_right' : 'chevron_left';
    return 'menu';
});

const sidebarToggleLabel = computed(() => {
    if (mobileMenuOpen.value) return t('Tutup navigasi');
    if (isDesktop.value) return sidebarCollapsed.value ? t('Buka sidebar') : t('Tutup sidebar');
    return t('Buka navigasi');
});

function askLogout() {
    logoutOpen.value = true;
}

function logout() {
    logoutForm.post('/logout', {
        onFinish: () => {
            logoutOpen.value = false;
        },
    });
}
</script>

<template>
    <div class="min-h-screen bg-surface">
        <Transition
            enter-active-class="transition-opacity duration-300 ease-out"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition-opacity duration-200 ease-in"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <button
                v-if="mobileMenuOpen"
                type="button"
                class="fixed inset-0 z-40 bg-zinc-900/60 backdrop-blur-xs lg:hidden"
                :aria-label="t('Tutup navigasi')"
                @click="closeMobileMenu"
            />
        </Transition>

        <aside
            class="fixed inset-y-0 left-0 z-50 flex w-64 flex-col bg-zinc-900 text-zinc-100 shadow-xl transition-all duration-300 ease-in-out lg:translate-x-0"
            :class="[
                mobileMenuOpen ? 'translate-x-0' : '-translate-x-full',
                sidebarCollapsed ? 'lg:w-16' : 'lg:w-64',
            ]"
        >
            <button
                type="button"
                class="absolute top-5 -right-3 z-10 grid size-8 place-items-center rounded-full chip-shadow bg-surface text-on-surface ring-1 ring-outline-variant transition hover:bg-surface-container hover:scale-110 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-container lg:top-7"
                :aria-label="sidebarToggleLabel"
                :title="sidebarToggleLabel"
                @click="toggleSidebar"
            >
                <AppIcon :name="sidebarToggleIcon" class="text-xl leading-none" />
            </button>

            <div class="flex items-center gap-3 px-4 py-6 lg:px-6" :class="sidebarCollapsed && 'lg:justify-center lg:px-2'">
                <button
                    type="button"
                    class="group relative grid size-10 shrink-0 place-items-center overflow-hidden rounded-lg bg-zinc-800 text-zinc-100 ring-1 ring-white/10 transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-container"
                    :class="canManageLogo ? 'cursor-pointer hover:ring-primary-container/80' : 'cursor-default'"
                    :disabled="!canManageLogo"
                    :title="canManageLogo ? t('Sesuaikan logo') : t('Logo lembaga')"
                    :aria-label="canManageLogo ? t('Sesuaikan logo') : t('Logo lembaga')"
                    @click="logoEditorOpen = true"
                >
                    <img v-if="logoPath" :src="logoPath" :alt="t('Logo lembaga')" class="size-full object-contain" />
                    <AppIcon v-else name="admin_panel_settings" />
                    <span
                        v-if="canManageLogo"
                        class="pointer-events-none absolute inset-0 grid place-items-center rounded-lg bg-black/50 text-white opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100"
                    >
                        <AppIcon name="tune" class="text-base" />
                    </span>
                </button>
                <div class="min-w-0 transition-opacity duration-200 lg:opacity-100" :class="sidebarCollapsed && 'lg:hidden'">
                    <p class="truncate font-bold leading-none text-white">{{ t('Admin Tenant') }}</p>
                    <p class="mt-1 truncate text-[10px] font-semibold uppercase tracking-widest text-zinc-400">{{ appName }}</p>
                </div>
            </div>

            <nav class="scrollbar-hidden flex-1 space-y-5 overflow-y-auto px-2" :aria-label="t('Navigasi admin tenant')">
                <section v-for="section in visibleSections" :key="section.label">
                    <h2 class="mb-1 px-4 text-[10px] font-bold uppercase tracking-[0.18em] text-zinc-500 transition-opacity duration-200 lg:opacity-100" :class="sidebarCollapsed && 'lg:hidden'">
                        {{ navLabel(section.label) }}
                    </h2>
                    <div class="space-y-1">
                        <Link
                            v-for="item in section.items"
                            :key="item.label"
                            :href="item.href"
                            class="group flex items-center gap-3 rounded-lg px-4 py-2.5 transition-all duration-200"
                            :class="[
                                isActive(item)
                                    ? 'bg-primary text-on-primary shadow-md shadow-primary/30 ring-1 ring-primary/40'
                                    : 'text-zinc-400 hover:bg-white/5 hover:text-white',
                                sidebarCollapsed && 'lg:justify-center lg:px-2',
                            ]"
                            :title="sidebarCollapsed ? navLabel(item.label) : undefined"
                            @click="closeMobileMenu"
                        >
                            <AppIcon :name="item.icon" :filled="isActive(item)" class="shrink-0 text-xl leading-none transition-colors" :class="isActive(item) ? 'text-on-primary' : 'text-zinc-400 group-hover:text-white'" />
                            <span class="truncate transition-opacity duration-200 lg:opacity-100" :class="sidebarCollapsed && 'lg:hidden'">{{ navLabel(item.label) }}</span>
                        </Link>
                    </div>
                </section>
            </nav>
        </aside>

        <header
            class="sticky top-0 z-30 flex h-16 items-center header-shadow bg-surface px-4 transition-all duration-300 lg:px-6"
            :class="sidebarCollapsed ? 'lg:ml-16' : 'lg:ml-64'"
        >
            <AppIconButton
                name="menu"
                tone="primary"
                size="sm"
                rounded="lg"
                :aria-label="t('Buka navigasi')"
                class="mr-3 lg:hidden"
                @click="toggleSidebar"
            />
            <p class="font-bold text-primary">{{ unitName ? unitName : t('Admin Tenant') }}</p>
            <p class="ml-3 hidden items-center gap-1 text-xs text-on-surface-variant md:flex">
                <AppIcon name="admin_panel_settings" class="text-base text-primary" />
                {{ appName }}
            </p>

            <div class="ml-auto flex items-center gap-1 pl-3">
                <AppIconButton
                    name="palette"
                    tone="neutral"
                    rounded="full"
                    data-theme-trigger
                    class="shrink-0 text-on-surface-variant transition-colors hover:bg-surface-container hover:text-primary"
                    :class="themeOpen && 'bg-surface-container text-primary'"
                    :aria-label="t('Pilih tema tampilan')"
                    aria-haspopup="menu"
                    :aria-expanded="themeOpen"
                    @click="themeOpen = !themeOpen"
                />
                <Link
                    href="/changelog"
                    class="hidden size-10 shrink-0 place-items-center rounded-full text-on-surface-variant transition-colors hover:bg-surface-container hover:text-primary sm:grid"
                    :class="currentPath === '/changelog' && 'bg-surface-container text-primary'"
                    :title="t('Catatan Rilis & Changelog')"
                    :aria-label="t('Catatan Rilis & Changelog')"
                >
                    <AppIcon name="history_edu" class="text-2xl leading-none" />
                </Link>
                <NotificationDropdown />

                <div class="ml-1 flex shrink-0 items-center gap-2 rounded-full chip-shadow bg-surface-container-lowest py-1 pl-1 pr-3 ring-1 ring-outline-variant transition hover:bg-surface-container-low hover:ring-primary/40">
                    <button
                        type="button"
                        class="group relative grid size-8 shrink-0 place-items-center overflow-hidden rounded-full bg-primary-fixed text-xs font-bold text-primary transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                        :aria-label="t('Edit foto profil')"
                        :title="t('Edit foto profil')"
                        @click="profilePhotoOpen = true"
                    >
                        <img v-if="user?.photo_url && !avatarError" :src="user.photo_url" :alt="user?.name || t('Admin')" class="size-full object-cover" @error="avatarError = true" />
                        <span v-else>{{ user?.name?.charAt(0).toUpperCase() || 'A' }}</span>
                        <span class="pointer-events-none absolute inset-0 grid place-items-center rounded-full bg-black/40 text-white opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100">
                            <AppIcon name="photo_camera" class="text-sm" />
                        </span>
                    </button>
                    <Link href="/profile" class="hidden min-w-0 flex-col leading-tight sm:flex" :aria-label="t('Buka Profil')">
                        <span class="truncate text-xs font-bold text-primary">{{ user?.name || t('Admin') }}</span>
                        <span class="truncate text-[10px] font-medium text-on-surface-variant">{{ t('Admin Tenant') }}</span>
                    </Link>
                </div>

                <AppLanguageSwitcher />
                <AppIconButton name="logout" tone="danger" size="md" rounded="full" :aria-label="t('Keluar')" class="shrink-0" @click="askLogout" />
            </div>
        </header>

        <main
            class="p-4 sm:p-6 transition-all duration-300 lg:p-8"
            :class="sidebarCollapsed ? 'lg:ml-16' : 'lg:ml-64'"
        >
            <Transition name="page" mode="out-in" appear>
                <div :key="currentPath" class="min-w-0 flex-1">
                    <slot />
                </div>
            </Transition>
        </main>

        <AppConfirmDialog />
        <AppToast />
        <ThemeMenu v-model="themeOpen" />

        <AppModal v-model="logoutOpen" :title="t('Keluar dari Admin Tenant?')" size="sm">
            <p class="text-sm text-on-surface-variant">
                {{ t('Sesi') }} <span class="font-semibold text-primary">{{ user?.name || t('Admin') }}</span> {{ t('akan diakhiri. Lanjutkan?') }}
            </p>
            <template #footer>
                <AppButton variant="secondary" :disabled="logoutForm.processing" @click="logoutOpen = false">{{ t('Batal') }}</AppButton>
                <AppButton variant="danger" icon="logout" :loading="logoutForm.processing" @click="logout">{{ t('Keluar') }}</AppButton>
            </template>
        </AppModal>

        <ImageUploadDialog
            v-model="profilePhotoOpen"
            :image-url="user?.photo_url"
            :title="t('Foto Profil')"
            :subtitle="t('Pilih foto, lalu geser dan atur ukurannya agar pas di lingkaran.')"
            upload-url="/profile/photo"
            delete-url="/profile/photo"
            field="photo"
            shape="circle"
            :aspect="1"
            :output-size="640"
            output-type="image/jpeg"
            output-name="photo.jpg"
            empty-icon="account_circle"
            :empty-label="t('Belum ada foto')"
            :hint="t('PNG / JPG / WebP · Maks 2 MB')"
            :adjust-label="t('Sesuaikan foto')"
            :adjust-title="t('Sesuaikan Foto Profil')"
            :adjust-subtitle="t('Geser foto untuk mengatur posisi, lalu perbesar atau perkecil agar wajah pas di lingkaran.')"
            :adjust-confirm-label="t('Gunakan Foto')"
            :upload-label="t('Unggah Foto')"
            :delete-label="t('Hapus Foto')"
            :delete-message="t('Hapus foto profil?')"
            :save-label="t('Simpan Foto')"
            manage-url="/profile"
            :manage-label="t('Buka halaman profil')"
        />

        <ImageUploadDialog
            v-if="canManageLogo"
            v-model="logoEditorOpen"
            :image-url="logoPath"
            :title="t('Logo Lembaga')"
            :subtitle="t('Logo tampil di sidebar, kop dokumen, dan seluruh pelaporan PDF.')"
            :upload-url="logoUploadUrl"
            :delete-url="logoUploadUrl"
            field="logo"
            shape="square"
            :aspect="1"
            fit="contain"
            :output-size="512"
            output-type="image/png"
            output-name="logo.png"
            checkerboard
            empty-icon="image"
            :empty-label="t('Belum ada logo')"
            :preview-label="t('Pratinjau logo')"
            :hint="t('PNG, JPG, WebP · Maks 2 MB · posisi & ukuran bisa diatur')"
            :adjust-label="t('Sesuaikan logo')"
            :adjust-title="t('Sesuaikan Logo Lembaga')"
            :adjust-subtitle="t('Geser logo di dalam kotak untuk mengatur posisi, lalu perbesar atau perkecil agar pas.')"
            :adjust-confirm-label="t('Gunakan Logo')"
            :upload-label="t('Unggah Logo')"
            :delete-label="t('Hapus Logo')"
            :delete-message="t('Hapus logo organisasi?')"
            :save-label="t('Simpan Logo')"
        />
    </div>
</template>

<style scoped>
.page-enter-active,
.page-leave-active {
    transition: opacity 200ms ease, transform 200ms ease;
}
.page-enter-from {
    opacity: 0;
    transform: translateY(8px);
}
.page-leave-to {
    opacity: 0;
    transform: translateY(-4px);
}

@media (prefers-reduced-motion: reduce) {
    .page-enter-active,
    .page-leave-active {
        transition: none;
    }
}
</style>
