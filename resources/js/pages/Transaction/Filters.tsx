import { useState } from 'react';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { FunnelIcon } from '@phosphor-icons/react';
import { DatePickerWithRange } from '@/components/ui/date-picker-with-range';
import { DateRange } from 'react-day-picker';
import Combobox from '@/components/Global/Combobox';
import AccountPicker from '@/components/Accounts/AccountPicker';
import type { AccountSummary } from '@/components/Accounts/types';
import { Label } from '@/components/ui/label';
import { toLocalDate } from '@/Utils/dates';
import { parseISO } from 'date-fns';

interface FilterProps {
    brands: any[];
    categories: any[];
    // Open accounts; the Account filter shows once there's one (or one is filtered on)
    accounts?: AccountSummary[];
    onApply: (filters: any) => void;
    activeFilters: any;
}

// The filter's value as the URL and the API take it ("" for all, "none", or an id) and back
export const accountFilterValue = (choice: number | null | undefined): string =>
    choice === undefined ? '' : choice === null ? 'none' : String(choice);

export const accountFilterChoice = (value?: string | null): number | null | undefined =>
    !value ? undefined : value === 'none' ? null : Number(value);

// `new Date('yyyy-mm-dd')` parses the string as UTC midnight, which west of UTC reads back as the day
// before; parseISO reads it as a local calendar date, matching how toLocalDate() saved it.
export const getInitialDateRange = (dateFrom?: string, dateTo?: string): DateRange | undefined => {
    if (dateFrom && dateTo) {
        return {
            from: parseISO(dateFrom),
            to: parseISO(dateTo),
        };
    }
    return undefined;
};

export default function TransactionFilters({ brands, categories, accounts = [], onApply, activeFilters }: FilterProps) {
    const [isOpen, setIsOpen] = useState(false);

    const handleBrandChange = (brand: any) => {
        const updatedFilters = { ...activeFilters, brandId: brand ? brand.id : '' };
        onApply(updatedFilters);
    };

    const handleCategoryChange = (category: any) => {
        const updatedFilters = { ...activeFilters, categoryId: category ? category.id : '' };
        onApply(updatedFilters);
    };

    const getActiveFilterCount = () => {
        let count = 0;
        if (activeFilters.brandId) count++;
        if (activeFilters.categoryId) count++;
        if (activeFilters.dateFrom && activeFilters.dateTo) count++;
        if (activeFilters.accountId) count++;
        return count;
    };

    const filterCount = getActiveFilterCount();

    const handleDateChange = (dateRange: DateRange | undefined) => {
        if (dateRange?.from && dateRange?.to) {
            const updatedFilters = {
                ...activeFilters,
                dateFrom: toLocalDate(dateRange.from) ?? '',
                dateTo: toLocalDate(dateRange.to) ?? '',
            };
            onApply(updatedFilters);
        } else if (!dateRange) {
            const updatedFilters = {
                ...activeFilters,
                dateFrom: '',
                dateTo: '',
            };
            onApply(updatedFilters);
        }
    };

    const getSelectedBrand = () => {
        if (!activeFilters.brandId) return undefined;
        return brands.find((b: any) => b.id == activeFilters.brandId);
    };

    const getSelectedCategory = () => {
        if (!activeFilters.categoryId) return undefined;
        return categories.find((c: any) => c.id == activeFilters.categoryId);
    };

    return (
        <Popover open={isOpen} onOpenChange={setIsOpen}>
            <PopoverTrigger asChild>
                <Button variant="outline" className="gap-2 relative bg-white">
                    <FunnelIcon className="h-4 w-4" />
                    Filters
                    {filterCount > 0 && (
                        <Badge variant="default" className="ml-1 h-5 min-w-5 rounded-full px-1.5 text-xs">
                            {filterCount}
                        </Badge>
                    )}
                </Button>
            </PopoverTrigger>
            <PopoverContent className="w-80" align="end">
                <div className="grid gap-4">
                    {/* Brand Filter */}
                    <Combobox label="Brand" items={brands} initialSelectedItem={getSelectedBrand()} onChange={handleBrandChange} />

                    {/* Category Filter */}
                    <Combobox label="Category" items={categories} initialSelectedItem={getSelectedCategory()} onChange={handleCategoryChange} />

                    {(accounts.length > 0 || activeFilters.accountId) && (
                        <div>
                            <Label htmlFor="filter-account" className="text-sm text-foreground">
                                Account
                            </Label>
                            <AccountPicker
                                id="filter-account"
                                accounts={accounts}
                                value={accountFilterChoice(activeFilters.accountId)}
                                allLabel="All accounts"
                                onChange={(choice) => onApply({ ...activeFilters, accountId: accountFilterValue(choice) })}
                            />
                        </div>
                    )}

                    {/* Date Filter */}
                    <div className="grid gap-2">
                        <DatePickerWithRange
                            onDateChange={handleDateChange}
                            initialDate={getInitialDateRange(activeFilters.dateFrom, activeFilters.dateTo)}
                        />
                    </div>
                </div>
            </PopoverContent>
        </Popover>
    );
}
