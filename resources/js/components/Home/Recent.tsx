import type { TransferLeg } from '@/components/Transfers/types';
import Panel from '@/components/Wallet/Panel';
import TransactionRow from './TransactionRow';
import type { Transaction } from './types';

interface RecentProps {
    transactions: Transaction[];
    index: number;
    onChooseCategory: () => void;
    // A transfer's row opens it
    onOpenTransfer?: (leg: TransferLeg) => void;
}

export default function Recent({ transactions, index, onChooseCategory, onOpenTransfer }: RecentProps) {
    return (
        <Panel title="Recent" more={{ label: 'All', href: '/transactions' }} index={index}>
            <div className="divide-y">
                {transactions.map((transaction) => (
                    <TransactionRow
                        key={transaction.id}
                        transaction={transaction}
                        onChooseCategory={onChooseCategory}
                        onOpenTransfer={onOpenTransfer}
                    />
                ))}
            </div>
        </Panel>
    );
}
