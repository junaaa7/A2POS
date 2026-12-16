import { CakeSlice, CupSoda, Package, Smartphone } from 'lucide-vue-next';
import { describe, expect, it } from 'vitest';
import {
  getAllCategoryIcons,
  getCategoryIconsForBusiness,
  getCategoryPlaceholderForBusiness,
  resolveCategoryIcon,
} from '../utils/categoryIcons';

describe('categoryIcons adaptive registry', () => {
  it('memprioritaskan ikon relevan sesuai jenis usaha tanpa ikon lintas industri', () => {
    const cafeKeys = getCategoryIconsForBusiness('cafe_restaurant').map((i) => i.name);
    expect(cafeKeys).toEqual(['utensils', 'cup-soda', 'coffee', 'cookie', 'cake', 'flame', 'tag', 'package']);
    expect(cafeKeys).not.toContain('smartphone');
    expect(cafeKeys).not.toContain('shirt');

    const fashionKeys = getCategoryIconsForBusiness('fashion').map((i) => i.name);
    const retailKeys = getCategoryIconsForBusiness('retail').map((i) => i.name);
    expect(fashionKeys).toEqual(retailKeys);
    expect(fashionKeys).toContain('footprints');
    expect(fashionKeys).not.toContain('cup-soda');

    const groceryKeys = getCategoryIconsForBusiness('grocery').map((i) => i.name);
    expect(groceryKeys).toContain('shopping-basket');
    expect(groceryKeys).toContain('apple');

    const serviceKeys = getCategoryIconsForBusiness('service').map((i) => i.name);
    expect(serviceKeys).toContain('wrench');
    expect(serviceKeys).toContain('clock');

    expect(getCategoryIconsForBusiness('general').length).toBe(getAllCategoryIcons().length);
  });

  it('mempertahankan kompatibilitas key ikon lama dan meresolve ikon baru dengan fallback aman', () => {
    expect(resolveCategoryIcon('cake')).toBe(CakeSlice);
    expect(resolveCategoryIcon('cup-soda')).toBe(CupSoda);
    expect(resolveCategoryIcon('smartphone')).toBe(Smartphone);
    expect(resolveCategoryIcon('unknown-key')).toBe(Package);
    expect(resolveCategoryIcon(null)).toBe(Package);
  });

  it('mengembalikan placeholder nama kategori yang sesuai jenis usaha', () => {
    expect(getCategoryPlaceholderForBusiness('cafe_restaurant')).toContain('Kopi Susu');
    expect(getCategoryPlaceholderForBusiness('fashion')).toContain('Kemeja Pria');
    expect(getCategoryPlaceholderForBusiness('grocery')).toContain('Sembako');
    expect(getCategoryPlaceholderForBusiness('service')).toContain('Cuci AC');
    expect(getCategoryPlaceholderForBusiness('general')).toContain('Produk Utama');
  });
});
