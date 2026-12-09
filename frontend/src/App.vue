<script setup lang="ts">
import { onBeforeUnmount, onMounted } from 'vue';
import { RouterView } from 'vue-router';
import { useSyncStore } from './stores/sync';
import ToastContainer from './components/ui/ToastContainer.vue';

const sync = useSyncStore();

onMounted(() => {
  sync.init();
});

onBeforeUnmount(() => {
  sync.dispose();
});
</script>

<template>
  <RouterView />
  <ToastContainer />
</template>
