<script setup lang="ts">
import { computed, useId } from 'vue';
import fullLogoUrl from '../../assets/a2pos-logo-full.png';

const props = withDefaults(
  defineProps<{
    variant?: 'full' | 'horizontal' | 'icon';
    size?: 'sm' | 'md' | 'lg';
    showSubtitle?: boolean;
    subtitle?: string;
    surface?: 'transparent' | 'pill';
  }>(),
  {
    variant: 'horizontal',
    size: 'md',
    showSubtitle: true,
    subtitle: 'Point of Sale',
    surface: 'transparent',
  }
);

const uid = useId();
const blueGradId = `a2-blue-${uid}`;
const depthGradId = `a2-depth-${uid}`;
const navyGradId = `a2-navy-${uid}`;

const iconSizeClass = computed(() => {
  switch (props.size) {
    case 'sm':
      return 'w-7 h-7';
    case 'lg':
      return 'w-11 h-11';
    default:
      return 'w-9 h-9';
  }
});

const fullHeightClass = computed(() => {
  switch (props.size) {
    case 'sm':
      return 'h-14';
    case 'lg':
      return 'h-24';
    default:
      return 'h-20';
  }
});

const wordmarkClass = computed(() => {
  switch (props.size) {
    case 'sm':
      return 'text-base';
    case 'lg':
      return 'text-2xl';
    default:
      return 'text-[17px]';
  }
});

const subtitleClass = computed(() => {
  switch (props.size) {
    case 'sm':
      return 'text-[10px]';
    case 'lg':
      return 'text-xs';
    default:
      return 'text-[11px]';
  }
});

const surfaceClass = computed(() => {
  if (props.surface !== 'pill') return '';
  if (props.variant === 'icon') {
    return 'bg-white rounded-xl p-1.5 shadow-sm border border-slate-200/60';
  }
  if (props.variant === 'full') {
    return 'bg-white rounded-2xl px-5 py-3.5 shadow-sm border border-slate-200/60';
  }
  return 'bg-white rounded-2xl px-4 py-2.5 shadow-sm border border-slate-200/60';
});
</script>

<template>
  <div
    class="inline-flex items-center shrink-0 select-none"
    :class="[
      variant === 'horizontal' ? 'gap-2.5 min-w-0' : 'justify-center',
      surfaceClass,
    ]"
  >
    <!-- FULL STACKED LOGO (Official High-Res Transparent PNG) -->
    <img
      v-if="variant === 'full'"
      :src="fullLogoUrl"
      alt="A2POS — Point of Sale"
      class="w-auto object-contain block"
      :class="fullHeightClass"
      draggable="false"
    />

    <!-- ICON ONLY OR HORIZONTAL (Crisp Vector Mark + Geometric Wordmark) -->
    <template v-else>
      <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 256 256"
        fill="none"
        role="img"
        aria-label="A2POS Logo"
        class="shrink-0 block"
        :class="iconSizeClass"
      >
        <defs>
          <linearGradient :id="blueGradId" x1="72" y1="150" x2="206" y2="95" gradientUnits="userSpaceOnUse">
            <stop offset="0%" stop-color="#0272B8" />
            <stop offset="48%" stop-color="#049BE0" />
            <stop offset="100%" stop-color="#05D0FA" />
          </linearGradient>
          <linearGradient :id="depthGradId" x1="112" y1="2" x2="178" y2="80" gradientUnits="userSpaceOnUse">
            <stop offset="0%" stop-color="#0274BA" stop-opacity="0.7" />
            <stop offset="65%" stop-color="#049EE3" stop-opacity="0.15" />
            <stop offset="100%" stop-color="#05D0FA" stop-opacity="0" />
          </linearGradient>
          <linearGradient :id="navyGradId" x1="0" y1="195" x2="135" y2="0" gradientUnits="userSpaceOnUse">
            <stop offset="0%" stop-color="#0A142F" />
            <stop offset="100%" stop-color="#17233E" />
          </linearGradient>
        </defs>
        <g transform="translate(21.5, 30)">
          <path
            d="M 114 2
               C 162 2, 192 26, 192 60
               C 192 84, 178 103, 152 123
               C 134 137, 114 149, 100 163
               L 191 163
               L 205 195
               L 62 195
               C 61 172, 66 152, 81 134
               C 96 116, 121 102, 141 87
               C 152 78, 158 69, 158 58
               C 158 38, 142 26, 116 26
               Z"
            :fill="`url(#${blueGradId})`"
          />
          <path
            d="M 114 2
               C 145 2, 169 16, 178 39
               C 166 24, 146 19, 116 26
               Z"
            :fill="`url(#${depthGradId})`"
          />
          <path
            d="M 0 195
               L 89 2
               L 116 2
               L 145 66
               L 121 89
               L 102 49
               L 37 195
               Z"
            :fill="`url(#${navyGradId})`"
          />
          <path
            d="M 155 133
               L 163 125
               L 173 135
               L 203 106
               L 211 114
               L 173 152
               Z"
            fill="#16B480"
          />
        </g>
      </svg>

      <div v-if="variant === 'horizontal'" class="min-w-0 leading-none">
        <p class="font-extrabold tracking-tight truncate" :class="wordmarkClass">
          <span class="text-[#0A142F]">A</span><span class="text-[#0284C7]">2</span><span class="text-[#0A142F]">POS</span>
        </p>
        <p
          v-if="showSubtitle && subtitle"
          class="text-slate-500 font-medium truncate mt-0.5"
          :class="subtitleClass"
        >
          {{ subtitle }}
        </p>
      </div>
    </template>
  </div>
</template>
