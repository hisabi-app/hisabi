import { useEffect, useRef } from 'react';

const CHANGED = 'hisabi:data-changed';
const ADD = 'hisabi:add';

export type AddKind = 'sms' | 'manual';

// Where Add by hand starts: as a transfer rather than an expense, and on the page's own account
export interface AddOptions {
    mode?: 'transfer';
    accountId?: number | null;
}

export interface AddRequest extends AddOptions {
    kind: AddKind;
}

// Tell open pages that transactions changed (added from the sidebar, parsed from an SMS…)
export const notifyDataChanged = () => window.dispatchEvent(new CustomEvent(CHANGED));

// Ask the layout to open the SMS parser or the "add by hand" form, optionally as a transfer or on an account
export const requestAdd = (kind: AddKind, options: AddOptions = {}) =>
    window.dispatchEvent(new CustomEvent<AddRequest>(ADD, { detail: { kind, ...options } }));

function useWindowEvent<T>(name: string, callback: (detail: T) => void) {
    const latest = useRef(callback);
    latest.current = callback;

    useEffect(() => {
        const listener = (event: Event) => latest.current((event as CustomEvent<T>).detail);
        window.addEventListener(name, listener);

        return () => window.removeEventListener(name, listener);
    }, [name]);
}

// Run the callback whenever transactions change somewhere in the app
export function useDataChanged(callback: () => void) {
    useWindowEvent(CHANGED, callback);
}

export function useAddRequests(callback: (request: AddRequest) => void) {
    useWindowEvent(ADD, callback);
}
