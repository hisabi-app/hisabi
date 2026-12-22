import { useEffect, useState } from 'react';

import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Button } from '@/components/ui/button';
import { createCategory } from '../../Api';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { getCategoryIcon } from '@/Utils/categoryIcons';
import { IconColorSelector } from '@/components/ui/icon-color-selector';
import { PencilSimple } from '@phosphor-icons/react';
import CategoryTypeField from './CategoryType';

interface CreateProps {
    showCreate: boolean;
    onClose: () => void;
    onCreate: (category: any) => void;
    // An open account exists: savings and investments are accounts then, not new categories
    hasAccounts?: boolean;
}

export default function Create({ showCreate, onClose, onCreate, hasAccounts = false }: CreateProps) {
    const [name, setName] = useState('');
    const [type, setType] = useState('EXPENSES');
    const [color, setColor] = useState('gray');
    const [icon, setIcon] = useState('wallet');
    const [isReady, setIsReady] = useState(false);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [showIconColorSelector, setShowIconColorSelector] = useState(false);

    useEffect(() => {
        setIsReady(name !== '');
    }, [name]);

    const handleCreate = () => {
        if (loading || !isReady) return;

        setLoading(true);
        setError(null);

        createCategory({
            name,
            type,
            color,
            icon,
        })
            .then(({ data }) => {
                onCreate(data.createCategory);
                // Reset form
                setName('');
                setType('EXPENSES');
                setColor('gray');
                setIcon('wallet');
                setLoading(false);
                onClose();
            })
            .catch((reason: { reason?: string | null }) => {
                setError(reason?.reason ?? "Couldn't create the category. Try again.");
                setLoading(false);
            });
    };

    return (
        <>
            <Dialog open={showCreate} onOpenChange={(open) => !open && onClose()}>
                <DialogContent aria-describedby={undefined}>
                    <DialogHeader>
                        <DialogTitle>New category</DialogTitle>
                    </DialogHeader>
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

                        <CategoryTypeField value={type} onChange={setType} hasAccounts={hasAccounts} />

                        {error && <p className="text-sm text-destructive">{error}</p>}

                        <div className="flex items-center justify-end pt-2">
                            <Button disabled={!isReady || loading} onClick={handleCreate}>
                                Create
                            </Button>
                        </div>
                    </div>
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
