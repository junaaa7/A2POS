<script setup lang="ts">
import { Search, ChevronLeft, ChevronRight, Inbox, X } from 'lucide-vue-next';

withDefaults(
  defineProps<{
    search?: string;
    searchPlaceholder?: string;
    hideSearch?: boolean;
    loading?: boolean;
    empty?: boolean;
    emptyTitle?: string;
    emptyDescription?: string;
    page?: number;
    lastPage?: number;
    total?: number;
    skeletonRows?: number;
  }>(),
  {
    search: '',
    searchPlaceholder: 'Cari data...',
    hideSearch: false,
    loading: false,
    empty: false,
    emptyTitle: 'Belum ada data',
    emptyDescription: 'Data yang sesuai filter atau pencarian belum ditemukan.',
    page: 1,
    lastPage: 1,
    total: 0,
    skeletonRows: 5,
  }
);

const emit = defineEmits<{
  (e: 'update:search', value: string): void;
  (e: 'search'): void;
  (e: 'page-change', page: number): void;
}>();
</script>

<template>
  <div class="card-surface overflow-hidden">
    <!-- Toolbar -->
    <div
      v-if="!hideSearch || $slots.filters || $slots.actions"
      class="p-4 border-b border-slate-100 flex flex-col lg:flex-row lg:items-center justify-between gap-3"
    >
      <div class="flex flex-wrap items-center gap-2.5 flex-1">
        <div v-if="!hideSearch" class="relative flex-1 min-w-[200px] max-w-sm">
          <Search class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
          <input
            :value="search"
            @input="emit('update:search', ($event.target as HTMLInputElement).value)"
            @keyup.enter="emit('search')"
            type="text"
            :placeholder="searchPlaceholder"
            class="field-input pl-11 pr-10 h-10"
          />
          <button
            v-if="search"
            type="button"
            @click="emit('update:search', ''); emit('search')"
            class="absolute right-3 top-1/2 -translate-y-1/2 z-10 text-slate-400 hover:text-slate-600 cursor-pointer"
          >
            <X class="w-3.5 h-3.5" />
          </button>
        </div>
        <slot name="filters" />
      </div>

      <div v-if="$slots.actions" class="flex items-center gap-2 shrink-0 flex-wrap">
        <slot name="actions" />
      </div>
    </div>

    <!-- Skeleton Loading -->
    <div v-if="loading" class="p-5 space-y-3 animate-pulse">
      <div v-for="n in skeletonRows" :key="n" class="flex items-center gap-4 py-1">
        <div class="w-9 h-9 rounded-xl bg-slate-100 shrink-0" />
        <div class="flex-1 space-y-2">
          <div class="h-3.5 bg-slate-100 rounded-md w-1/3" />
          <div class="h-2.5 bg-slate-100 rounded-md w-1/5" />
        </div>
        <div class="h-4 bg-slate-100 rounded-md w-20" />
        <div class="h-6 bg-slate-100 rounded-full w-16" />
      </div>
    </div>

    <!-- Empty State -->
    <div v-else-if="empty" class="py-12 px-6 text-center space-y-2">
      <div class="w-12 h-12 rounded-2xl bg-slate-100 text-slate-400 flex items-center justify-center mx-auto">
        <Inbox class="w-6 h-6" />
      </div>
      <p class="text-sm font-semibold text-slate-800">{{ emptyTitle }}</p>
      <p class="text-xs text-slate-500 max-w-sm mx-auto">{{ emptyDescription }}</p>
      <div v-if="$slots.emptyAction" class="pt-2">
        <slot name="emptyAction" />
      </div>
    </div>

    <!-- Table / Content -->
    <div v-else class="overflow-x-auto">
      <slot />
    </div>

    <!-- Pagination Footer -->
    <div
      v-if="!loading && lastPage > 1"
      class="px-4 py-3 border-t border-slate-100 bg-slate-50/60 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500"
    >
      <span class="pos-num">
        Halaman <strong class="text-slate-700">{{ page }}</strong> dari <strong class="text-slate-700">{{ lastPage }}</strong>
        <template v-if="total > 0"> • {{ total }} data</template>
      </span>
      <div class="flex items-center gap-1.5">
        <button
          type="button"
          :disabled="page <= 1"
          @click="emit('page-change', page - 1)"
          class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 disabled:opacity-40 text-slate-700 font-medium inline-flex items-center gap-1 cursor-pointer disabled:cursor-not-allowed"
        >
          <ChevronLeft class="w-3.5 h-3.5" /> Prev
        </button>
        <button
          type="button"
          :disabled="page >= lastPage"
          @click="emit('page-change', page + 1)"
          class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 disabled:opacity-40 text-slate-700 font-medium inline-flex items-center gap-1 cursor-pointer disabled:cursor-not-allowed"
        >
          Next <ChevronRight class="w-3.5 h-3.5" />
        </button>
      </div>
    </div>
  </div>
</template>
