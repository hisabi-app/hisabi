import { CheckIcon } from '@phosphor-icons/react';
import { useEffect, useState } from 'react';

export type Message = { kind: 'ok' | 'error'; text: string } | null;

// A short confirmation or error that clears itself after a few seconds
export function useMessage(): [Message, (message: Message) => void] {
    const [message, setMessage] = useState<Message>(null);

    useEffect(() => {
        if (!message) return;

        const timer = window.setTimeout(() => setMessage(null), 5000);

        return () => window.clearTimeout(timer);
    }, [message]);

    return [message, setMessage];
}

export function Feedback({ message }: { message: Message }) {
    if (!message) return null;

    return message.kind === 'ok' ? (
        <p
            className="flex items-center gap-1.5 text-[13px] font-semibold text-success"
            role="status"
            style={{ animation: 'fade-in 300ms var(--ease-out-quint)' }}
        >
            <CheckIcon size={14} weight="bold" aria-hidden="true" />
            {message.text}
        </p>
    ) : (
        <p className="text-[13px] text-destructive" role="alert">
            {message.text}
        </p>
    );
}
