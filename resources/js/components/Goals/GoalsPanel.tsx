import { Button } from '@/components/ui/button';
import type { Goal } from '@/Utils/goals';
import Goals from './Goals';

interface GoalsPanelProps {
    goals: Goal[];
    // A failed load or refresh; the goals above are whatever was last loaded, not necessarily current
    error: boolean;
    onRetry: () => void;
    onEdit: (goal: Goal) => void;
    onChange: () => void;
}

// The goals list under the budgets, plus the one line a failed load or refresh leaves behind
export default function GoalsPanel({ goals, error, onRetry, onEdit, onChange }: GoalsPanelProps) {
    return (
        <>
            {error && (
                <div className="flex items-center gap-2 px-1 text-sm text-muted-foreground">
                    <span>Couldn't load your goals.</span>
                    <Button type="button" variant="outline" size="sm" onClick={onRetry}>
                        Try again
                    </Button>
                </div>
            )}
            <Goals goals={goals} onEdit={onEdit} onChange={onChange} />
        </>
    );
}
