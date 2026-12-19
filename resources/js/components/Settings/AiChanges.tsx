import { router } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';

import { getAiChanges, undoAiChange } from '@/Api/ai';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import Panel from '@/components/Wallet/Panel';
import { notifyDataChanged } from '@/hooks/useDataChanged';
import { cn } from '@/lib/utils';
import { changeDetail, withChange, type AiChange } from '@/Utils/aiApps';

// The panel shows the latest few; the sheet goes back as far as the API lets it
const PANEL = 5;
const SHEET = 100;

interface RowProps {
    change: AiChange;
    first: boolean;
    busy: boolean;
    // Why it couldn't be undone, in the server's words
    refused?: string;
    onUndo: () => void;
}

function ChangeRow({ change, first, busy, refused, onUndo }: RowProps) {
    return (
        <div className={cn('py-2.5', !first && 'border-t')}>
            <div className="flex items-center gap-3">
                <div className="min-w-0 flex-1">
                    <p className="font-semibold break-words">{change.summary}</p>
                    <p className="truncate text-[12.5px] text-muted-foreground">{changeDetail(change)}</p>
                </div>
                {change.undone_at ? (
                    <span
                        className="shrink-0 px-1 text-[12.5px] font-semibold text-muted-foreground"
                        style={{ animation: 'fade-in 300ms var(--ease-out-quint)' }}
                    >
                        Undone
                    </span>
                ) : (
                    <Button type="button" variant="secondary" size="sm" disabled={busy} onClick={onUndo}>
                        {busy ? 'Undoing…' : 'Undo'}
                    </Button>
                )}
            </div>
            {refused && (
                <p className="mt-1 text-[12.5px] text-destructive" role="alert">
                    {refused}
                </p>
            )}
        </div>
    );
}

// Settings → Changes made by AI apps: shown once an app has changed something, each change with Undo
export default function AiChanges({ index }: { index: number }) {
    // One more than the panel shows, to know whether there's more to see
    const [latest, setLatest] = useState<AiChange[] | null>(null);
    // A failed first load, so the panel can say so instead of looking like nothing was ever changed
    const [failed, setFailed] = useState(false);
    const [all, setAll] = useState<AiChange[] | null>(null);
    const [allFailed, setAllFailed] = useState(false);
    const [open, setOpen] = useState(false);
    const [undoing, setUndoing] = useState<string[]>([]);
    const [refused, setRefused] = useState<Record<string, string>>({});

    const load = useCallback(() => {
        getAiChanges({ limit: PANEL + 1 })
            .then((result) => {
                setLatest(result);
                setFailed(false);
            })
            // A failed reload after an undo leaves the current list alone; a failed first load leaves latest null
            .catch(() => setFailed(true));
    }, []);

    useEffect(load, [load]);

    useEffect(() => {
        if (!open) return;

        setAll(null);
        setAllFailed(false);
        getAiChanges({ limit: SHEET })
            .then(setAll)
            .catch(() => setAllFailed(true));
    }, [open]);

    const undo = (change: AiChange) => {
        setUndoing((current) => [...current, change.group]);
        setRefused(({ [change.group]: _previous, ...rest }) => rest);

        undoAiChange(change.group)
            .then((undone: AiChange) => {
                setLatest((current) => withChange(current, undone));
                setAll((current) => withChange(current, undone));
                load();
                // An undo changes money data: open pages refetch, and the sidebar counts come with the next props
                notifyDataChanged();
                router.reload({ only: ['nav'] });
            })
            .catch((error) =>
                setRefused((current) => ({ ...current, [change.group]: error.status === 422 ? error.message : 'Couldn’t undo it. Try again.' })),
            )
            .finally(() => setUndoing((current) => current.filter((group) => group !== change.group)));
    };

    // A failed first load: keep the panel up with an explanation instead of looking like nothing was ever changed
    if (latest === null) {
        return failed ? (
            <Panel title="Changes made by AI apps" index={index}>
                <p className="text-muted-foreground">Couldn’t load the changes made by AI apps. Reload the page to try again.</p>
            </Panel>
        ) : null;
    }

    // Nothing changed by an AI app yet: no section at all
    if (latest.length === 0) {
        return null;
    }

    const row = (change: AiChange, i: number) => (
        <ChangeRow
            key={change.group}
            change={change}
            first={i === 0}
            busy={undoing.includes(change.group)}
            refused={refused[change.group]}
            onUndo={() => undo(change)}
        />
    );

    return (
        <>
            <Panel
                title="Changes made by AI apps"
                index={index}
                more={latest.length > PANEL ? { label: 'See all changes', onClick: () => setOpen(true) } : undefined}
            >
                {latest.slice(0, PANEL).map(row)}
            </Panel>

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent side="right" aria-describedby={undefined} className="gap-0 overflow-y-auto p-0 sm:max-w-[400px]">
                    <div className="grid gap-3 p-5 pt-[18px]">
                        <SheetTitle className="pr-10 text-xl font-bold tracking-[-0.02em]">Changes made by AI apps</SheetTitle>

                        {allFailed && <p className="text-muted-foreground">Couldn’t load the changes. Close this and try again.</p>}

                        {!allFailed && all === null && (
                            <div className="grid gap-3" aria-busy="true">
                                <Skeleton className="h-11 w-full" />
                                <Skeleton className="h-11 w-full" />
                                <Skeleton className="h-11 w-full" />
                            </div>
                        )}

                        {all && <div className="rise">{all.map(row)}</div>}
                    </div>
                </SheetContent>
            </Sheet>
        </>
    );
}
