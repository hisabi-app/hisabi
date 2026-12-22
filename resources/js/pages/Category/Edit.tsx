import { useEffect, useState } from 'react';

import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Button } from '@/components/ui/button';
import { LongPressButton } from '@/components/ui/long-press-button';
import { updateCategory, deleteCategory } from '../../Api';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { getCategoryIcon } from '@/Utils/categoryIcons';
import { IconColorSelector } from '@/components/ui/icon-color-selector';
import { PencilSimple } from '@phosphor-icons/react';
import CategoryTypeField from './CategoryType';

interface EditProps {
    category: any;
    onUpdate: (category: any) => void;
    onDelete: (category: any) => void;
    onClose: () => void;
    // An open account exists: a Savings or Investment category keeps its type, or becomes Expenses or Income
    hasAccounts?: boolean;
}

export default function Edit({ category, onUpdate, onDelete, onClose, hasAccounts = false }: EditProps) {
    const [name, setName] = useState('');
    const [type, setType] = useState('');
    const [color, setColor] = useState('gray');
    const [icon, setIcon] = useState('wallet');
    const [error, setError] = useState<string | null>(null);
    const [showIconColorSelector, setShowIconColorSelector] = useState(false);

    useEffect(() => {
        if (!category) return;

        setError(null);
        setName(category.name);
        setType(category.type);
        setColor(category.color);
        setIcon(category.icon || 'wallet');
    }, [category]);

    const handleUpdate = () => {
        if (!category) return;

        const categoryId = category.id;
        setError(null);
        updateCategory({
            id: categoryId,
            name,
            type,
            color,
            icon,
        })
            .then(({ data }) => {
                onUpdate(data.updateCategory);
                onClose();
            })
            .catch((reason: { reason?: string | null }) => setError(reason?.reason ?? "Couldn't save the category. Try again."));
    };

    const brandCount = category?.brandsCount ?? 0;
    const deleteNote =
        brandCount === 1
            ? 'Deleting it leaves its brand without a category until you pick one.'
            : brandCount > 1
              ? `Deleting it leaves its ${brandCount} brands without a category until you pick one.`
              : null;

    const handleDelete = () => {
        if (!category) return;

        const categoryToDelete = category;
        deleteCategory(categoryToDelete.id)
            .then(() => {
                onDelete(categoryToDelete);
                onClose();
            })
            .catch(console.error);
    };

    return (
        <>
            <Dialog open={!!category} onOpenChange={(open) => !open && onClose()}>
                <DialogContent aria-describedby={undefined}>
                    <DialogHeader>
                        <DialogTitle>Edit category</DialogTitle>
                    </DialogHeader>
                    {category && (
                        <div className="space-y-4">
                            <div className="flex justify-center">
                                <div
                                    className={`relative group size-14 rounded-full flex items-center justify-center badge badge-${color} cursor-pointer transition-all hover:ring-2 hover:ring-primary/50`}
                                    onClick={() => setShowIconColorSelector(true)}
                                >
                                    {(() => {
                                        const IconComponent = getCategoryIcon(icon);
                                        return <IconComponent size={32} weight="regular" className="text-current" />;
                                    })()}
                                    <div className="absolute -top-1 -right-1 opacity-0 group-hover:opacity-100 transition-opacity bg-primary text-primary-foreground rounded-full p-1">
                                        <PencilSimple size={10} weight="bold" />
                                    </div>
                                </div>
                            </div>

                            <div>
                                <Label htmlFor="category-name">Name</Label>
                                <div className="relative mt-1">
                                    <Input
                                        id="category-name"
                                        type="text"
                                        name="name"
                                        value={name}
                                        placeholder="Category name"
                                        onChange={(e) => setName(e.target.value)}
                                    />
                                </div>
                            </div>

                            <CategoryTypeField value={type} onChange={setType} hasAccounts={hasAccounts} current={category.type} />

                            {error && <p className="text-sm text-destructive">{error}</p>}

                            {deleteNote && <p className="text-[12.5px] text-muted-foreground">{deleteNote}</p>}

                            <div className="flex items-center justify-end pt-2 gap-2">
                                <LongPressButton onLongPress={handleDelete}>Hold to Delete</LongPressButton>
                                <Button onClick={handleUpdate}>Update</Button>
                            </div>
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            <IconColorSelector
                open={showIconColorSelector}
                onOpenChange={setShowIconColorSelector}
                selectedIcon={icon}
                selectedColor={color}
                onIconChange={setIcon}
                onColorChange={setColor}
                onSave={() => {}}
            />
        </>
    );
}
