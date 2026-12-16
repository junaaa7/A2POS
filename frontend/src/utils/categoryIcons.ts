import type { Component } from 'vue';
import {
  Apple,
  BookOpen,
  CakeSlice,
  Clock,
  Coffee,
  Cookie,
  CupSoda,
  Flame,
  Footprints,
  Heart,
  Home,
  Layers,
  Package,
  Shirt,
  ShoppingBag,
  ShoppingBasket,
  Smartphone,
  Sparkles,
  Tag,
  Utensils,
  Wrench,
} from 'lucide-vue-next';

export interface CategoryIconOption {
  name: string;
  label: string;
  component: Component;
}

/**
 * Daftar lengkap seluruh ikon kategori yang didukung (termasuk 12 key lama agar
 * kompatibilitas mundur dengan data kategori eksisting tetap terjaga 100%).
 */
const ALL_CATEGORY_ICONS: CategoryIconOption[] = [
  { name: 'package', label: 'Umum', component: Package },
  { name: 'utensils', label: 'Makanan', component: Utensils },
  { name: 'cup-soda', label: 'Minuman', component: CupSoda },
  { name: 'coffee', label: 'Kopi', component: Coffee },
  { name: 'cookie', label: 'Snack', component: Cookie },
  { name: 'cake', label: 'Dessert', component: CakeSlice },
  { name: 'flame', label: 'Minuman Hangat', component: Flame },
  { name: 'shirt', label: 'Fashion', component: Shirt },
  { name: 'layers', label: 'Koleksi / Paket', component: Layers },
  { name: 'footprints', label: 'Sepatu', component: Footprints },
  { name: 'shopping-bag', label: 'Belanja', component: ShoppingBag },
  { name: 'shopping-basket', label: 'Sembako', component: ShoppingBasket },
  { name: 'apple', label: 'Buah & Segar', component: Apple },
  { name: 'tag', label: 'Promo', component: Tag },
  { name: 'sparkles', label: 'Kecantikan', component: Sparkles },
  { name: 'wrench', label: 'Jasa / Servis', component: Wrench },
  { name: 'clock', label: 'Jadwal / Durasi', component: Clock },
  { name: 'smartphone', label: 'Elektronik', component: Smartphone },
  { name: 'heart', label: 'Kesehatan', component: Heart },
  { name: 'book-open', label: 'ATK / Buku', component: BookOpen },
  { name: 'home', label: 'Rumah Tangga', component: Home },
];

const ICON_COMPONENT_MAP: Record<string, Component> = Object.fromEntries([
  ...ALL_CATEGORY_ICONS.map((item) => [item.name, item.component] as const),
  ['cake-slice', CakeSlice] as const,
]);

const BUSINESS_ICON_SETS: Record<string, CategoryIconOption[]> = {
  cafe_restaurant: [
    { name: 'utensils', label: 'Makanan', component: Utensils },
    { name: 'cup-soda', label: 'Minuman', component: CupSoda },
    { name: 'coffee', label: 'Kopi', component: Coffee },
    { name: 'cookie', label: 'Snack', component: Cookie },
    { name: 'cake', label: 'Dessert', component: CakeSlice },
    { name: 'flame', label: 'Minuman Hangat', component: Flame },
    { name: 'tag', label: 'Paket / Promo', component: Tag },
    { name: 'package', label: 'Umum', component: Package },
  ],
  fashion: [
    { name: 'shirt', label: 'Atasan', component: Shirt },
    { name: 'layers', label: 'Bawahan / Koleksi', component: Layers },
    { name: 'footprints', label: 'Sepatu', component: Footprints },
    { name: 'shopping-bag', label: 'Tas & Belanja', component: ShoppingBag },
    { name: 'sparkles', label: 'Aksesoris', component: Sparkles },
    { name: 'tag', label: 'Promo', component: Tag },
    { name: 'smartphone', label: 'Elektronik', component: Smartphone },
    { name: 'package', label: 'Umum', component: Package },
  ],
  grocery: [
    { name: 'shopping-basket', label: 'Sembako', component: ShoppingBasket },
    { name: 'cup-soda', label: 'Minuman', component: CupSoda },
    { name: 'cookie', label: 'Snack', component: Cookie },
    { name: 'apple', label: 'Buah & Segar', component: Apple },
    { name: 'home', label: 'Rumah Tangga', component: Home },
    { name: 'heart', label: 'Kesehatan', component: Heart },
    { name: 'tag', label: 'Promo', component: Tag },
    { name: 'package', label: 'Umum', component: Package },
  ],
  service: [
    { name: 'wrench', label: 'Jasa / Servis', component: Wrench },
    { name: 'sparkles', label: 'Perawatan', component: Sparkles },
    { name: 'layers', label: 'Paket Layanan', component: Layers },
    { name: 'clock', label: 'Jadwal / Durasi', component: Clock },
    { name: 'book-open', label: 'ATK / Dokumen', component: BookOpen },
    { name: 'tag', label: 'Promo', component: Tag },
    { name: 'package', label: 'Umum', component: Package },
  ],
};

function normalizeBusinessType(businessType?: string | null): string {
  const key = (businessType || 'general').trim().toLowerCase();
  if (key === 'retail' || key === 'retail_fashion' || key === 'fashion') return 'fashion';
  if (key === 'grocery' || key === 'grocery_minimarket') return 'grocery';
  if (key === 'service' || key === 'service_business') return 'service';
  if (key === 'cafe_restaurant') return 'cafe_restaurant';
  return 'general';
}

export function getAllCategoryIcons(): CategoryIconOption[] {
  return ALL_CATEGORY_ICONS;
}

export function getCategoryIconsForBusiness(businessType?: string | null): CategoryIconOption[] {
  const normalized = normalizeBusinessType(businessType);
  return BUSINESS_ICON_SETS[normalized] ?? ALL_CATEGORY_ICONS;
}

export function resolveCategoryIcon(iconKey?: string | null): Component {
  const key = (iconKey || '').trim().toLowerCase();
  return (key && ICON_COMPONENT_MAP[key]) || Package;
}

export function getCategoryPlaceholderForBusiness(businessType?: string | null): string {
  switch (normalizeBusinessType(businessType)) {
    case 'cafe_restaurant':
      return 'Contoh: Kopi Susu, Makanan Ringan, Dessert';
    case 'fashion':
      return 'Contoh: Kemeja Pria, Jaket, Aksesoris';
    case 'grocery':
      return 'Contoh: Sembako, Minuman Botol, Kebersihan';
    case 'service':
      return 'Contoh: Cuci AC, Potong Rambut, Servis Rutin';
    default:
      return 'Contoh: Produk Utama, Promo';
  }
}
