import { router } from '@inertiajs/react';

import { notifyDataChanged } from '@/hooks/useDataChanged';

// After an account or its balance changes: open pages reload their data, and the sidebar's balances come with the next props
export const accountsChanged = () => {
    notifyDataChanged();
    router.reload({ only: ['nav'] });
};
