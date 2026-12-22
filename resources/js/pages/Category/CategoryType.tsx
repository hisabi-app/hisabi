import { Label } from '@/components/ui/label';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { cn } from '@/lib/utils';

export type CategoryType = 'EXPENSES' | 'INCOME' | 'SAVINGS' | 'INVESTMENT';

const TYPES: { value: CategoryType; label: string }[] = [
    { value: 'EXPENSES', label: 'Expenses' },
    { value: 'INCOME', label: 'Income' },
    { value: 'SAVINGS', label: 'Savings' },
    { value: 'INVESTMENT', label: 'Investment' },
];

// Tailwind only sees whole class names
const COLUMNS: Record<number, string> = { 2: 'grid-cols-2', 3: 'grid-cols-3', 4: 'grid-cols-4' };

// Once there's an account, savings and investments are accounts: no new category of either type. One that's already
// Savings or Investment keeps its own type on the list, so it stays as it is unless changed to Expenses or Income.
export const categoryTypeOptions = (hasAccounts: boolean, current?: string | null) =>
    TYPES.filter((type) => !hasAccounts || type.value === 'EXPENSES' || type.value === 'INCOME' || type.value === current);

interface CategoryTypeFieldProps {
    value: string;
    onChange: (type: string) => void;
    // An open account exists
    hasAccounts: boolean;
    // The type the category has now, when editing one
    current?: string | null;
}

export default function CategoryTypeField({ value, onChange, hasAccounts, current }: CategoryTypeFieldProps) {
    const options = categoryTypeOptions(hasAccounts, current);

    return (
        <div>
            <Label id="category-type">Type</Label>
            <Tabs value={value} onValueChange={onChange} className="mt-1">
                <TabsList aria-labelledby="category-type" className={cn('grid w-full', COLUMNS[options.length])}>
                    {options.map((type) => (
                        <TabsTrigger key={type.value} value={type.value}>
                            {type.label}
                        </TabsTrigger>
                    ))}
                </TabsList>
            </Tabs>
            {hasAccounts && <p className="mt-2 text-[12.5px] text-muted-foreground">Savings and investments are accounts now.</p>}
        </div>
    );
}
