import { CheckIcon, CopyIcon } from '@phosphor-icons/react';
import { useEffect, useState } from 'react';

import { getAiApps, revokeAiApp } from '@/Api/ai';
import { Button } from '@/components/ui/button';
import Panel from '@/components/Wallet/Panel';
import { cn } from '@/lib/utils';
import { appDetail, type AiApp } from '@/Utils/aiApps';
import { Feedback, useMessage } from './Feedback';

const LEAVE_MS = 300;

// The clipboard API needs HTTPS (or localhost); a home server on plain http gets the older way
const copyText = async (text: string) => {
    if (navigator.clipboard && window.isSecureContext) {
        return navigator.clipboard.writeText(text);
    }

    const field = document.createElement('textarea');
    field.value = text;
    field.setAttribute('readonly', '');
    field.style.position = 'fixed';
    field.style.opacity = '0';
    document.body.appendChild(field);
    field.select();
    const copied = document.execCommand('copy');
    field.remove();

    if (!copied) throw new Error('Copy failed');
};

// Settings → AI apps: the address to connect with, and the apps connected now, each with Revoke
export default function AiApps({ mcpUrl, index }: { mcpUrl: string; index: number }) {
    const [apps, setApps] = useState<AiApp[] | null>(null);
    const [failed, setFailed] = useState(false);
    const [copied, setCopied] = useState(false);
    const [revoking, setRevoking] = useState<string[]>([]);
    // Revoked, folding away before they leave the list
    const [leaving, setLeaving] = useState<string[]>([]);
    const [message, setMessage] = useMessage();

    useEffect(() => {
        getAiApps()
            .then(setApps)
            .catch(() => setFailed(true));
    }, []);

    useEffect(() => {
        if (!copied) return;

        const timer = window.setTimeout(() => setCopied(false), 2000);

        return () => window.clearTimeout(timer);
    }, [copied]);

    const copy = () => {
        copyText(mcpUrl)
            .then(() => setCopied(true))
            .catch(() => setMessage({ kind: 'error', text: 'Couldn’t copy. Select the address and copy it.' }));
    };

    const remove = (app: AiApp, text: string) => {
        setLeaving((current) => [...current, app.id]);
        setMessage({ kind: 'ok', text });
        window.setTimeout(() => {
            setApps((current) => current && current.filter((candidate) => candidate.id !== app.id));
            setLeaving((current) => current.filter((id) => id !== app.id));
        }, LEAVE_MS);
    };

    // At once, with no confirmation: an app can always connect again
    const revoke = (app: AiApp) => {
        setRevoking((current) => [...current, app.id]);
        revokeAiApp(app.id)
            .then(() => remove(app, `Revoked ${app.name}`))
            .catch((error) =>
                error.status === 404
                    ? remove(app, `${app.name} isn’t connected any more`)
                    : setMessage({ kind: 'error', text: `Couldn’t revoke ${app.name}. Try again.` }),
            )
            .finally(() => setRevoking((current) => current.filter((id) => id !== app.id)));
    };

    return (
        <Panel title="AI apps" index={index}>
            <p className="max-w-md text-muted-foreground">
                Ask about your money and make changes from Claude, ChatGPT or any app that connects over MCP.
            </p>

            <div className="mt-3 flex items-center gap-2 rounded-xl bg-muted py-1.5 pr-1.5 pl-3.5">
                <span className="min-w-0 flex-1 font-medium break-all select-all">{mcpUrl}</span>
                <Button type="button" variant="outline" size="sm" onClick={copy} className="shadow-none">
                    {copied ? <CheckIcon weight="bold" aria-hidden="true" /> : <CopyIcon aria-hidden="true" />}
                    {copied ? 'Copied' : 'Copy'}
                </Button>
            </div>
            <span className="sr-only" role="status">
                {copied ? 'Copied the address' : ''}
            </span>
            <p className="mt-2 text-[12.5px] text-muted-foreground">In the app, add a custom connector with this address, then approve.</p>

            {failed && <p className="mt-3 text-[13px] text-muted-foreground">Couldn’t load the connected apps. Reload the page to try again.</p>}

            {apps && apps.length > 0 && (
                <div className="mt-3" style={{ animation: 'fade-in 300ms var(--ease-out-quint)' }}>
                    {apps.map((app) => {
                        const gone = leaving.includes(app.id);
                        const busy = revoking.includes(app.id);

                        return (
                            <div
                                key={app.id}
                                className={cn(
                                    'grid transition-[grid-template-rows,opacity] duration-300 ease-out-quint',
                                    gone ? 'grid-rows-[0fr] opacity-0' : 'grid-rows-[1fr]',
                                )}
                            >
                                <div className="min-h-0 overflow-hidden">
                                    <div className="flex items-center gap-3 border-t py-2.5">
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate font-semibold">{app.name}</p>
                                            <p className="truncate text-[12.5px] text-muted-foreground">{appDetail(app)}</p>
                                        </div>
                                        <Button type="button" variant="secondary" size="sm" disabled={busy || gone} onClick={() => revoke(app)}>
                                            {busy ? 'Revoking…' : 'Revoke'}
                                        </Button>
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}

            {message && (
                <div className="mt-2">
                    <Feedback message={message} />
                </div>
            )}
        </Panel>
    );
}
