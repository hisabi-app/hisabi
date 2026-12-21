import { describe, it, expect } from '@jest/globals';
import { matchItems } from '../Combobox';

const brands = [
    { id: 9, name: 'Kestrel Skincare', category: 'Health' },
    { id: 8, name: 'Ember Cedar', category: 'Investments' },
    { id: 7, name: 'Garnet Cardio', category: 'Health' },
    { id: 6, name: 'Scarf Shop', category: 'Shopping' },
    { id: 5, name: 'Careem Lumen', category: 'Housekeeping' },
    { id: 4, name: 'Car Fund', category: 'Savings' },
    { id: 3, name: 'Careem', category: 'Transportation' },
];

const text = (brand: (typeof brands)[number]) => `${brand.name} (${brand.category})`;
const names = (search: string) => matchItems(brands, search, text).map((brand) => brand.name);

describe('matchItems', () => {
    it('keeps every item, in order, when nothing is typed', () => {
        expect(names('')).toEqual(brands.map((brand) => brand.name));
        expect(names('   ')).toEqual(brands.map((brand) => brand.name));
    });

    it('finds the brand typed, not loose fuzzy matches', () => {
        expect(names('Careem')).toEqual(['Careem Lumen', 'Careem']);
        expect(names('careem')).toEqual(['Careem Lumen', 'Careem']);
    });

    it('puts names that start with the search first, then words that do, then the rest', () => {
        expect(names('car')).toEqual(['Careem Lumen', 'Car Fund', 'Careem', 'Garnet Cardio', 'Kestrel Skincare', 'Scarf Shop']);
    });

    it('needs every word typed, in the name or the category', () => {
        expect(names('careem trans')).toEqual(['Careem']);
        expect(names('health')).toEqual(['Kestrel Skincare', 'Garnet Cardio']);
        expect(names('careem food')).toEqual([]);
    });
});
