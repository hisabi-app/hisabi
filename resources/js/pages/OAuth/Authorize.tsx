import { Head } from '@inertiajs/react';
import { useState } from 'react';

import { Button } from '@/components/ui/button';
import Guest from '@/Layouts/Guest';
import { cn } from '@/lib/utils';

type Access = 'change' | 'see';

interface AuthorizeProps {
    client: { name: string; host: string };
    // The scopes this app can be given: both, or mcp:read alone when it only asked to see
    offered: string[];
    authToken: string;
    csrfToken: string;
    approveUrl: string;
    denyUrl: string;
}

const CHOICES: { value: Access; title: string; detail: string; scopes: string[] }[] = [
    { value: 'change', title: 'See and change', detail: 'Ask, add, tidy, plan and import', scopes: ['mcp:read', 'mcp:write'] },
    { value: 'see', title: 'See only', detail: 'Ask questions, change nothing', scopes: ['mcp:read'] },
];

// Approving an AI app that connects over MCP. Allow and Cancel are plain form posts, not Inertia visits:
// both end in a redirect to the app's own address, which an Inertia visit can't follow.
export default function Authorize({ client, offered, authToken, csrfToken, approveUrl, denyUrl }: AuthorizeProps) {
    const canChange = offered.includes('mcp:write');
    const [access, setAccess] = useState<Access>(canChange ? 'change' : 'see');
    const scopes = CHOICES.find((choice) => choice.value === access)?.scopes ?? ['mcp:read'];

    return (
        <Guest>
            <Head title={`Allow ${client.name}`} />

            <section className="rise mx-4 rounded-2xl bg-card px-5 pt-6 pb-4 shadow-card sm:mx-0">
                <h1 className="text-[22px] leading-tight font-bold tracking-[-0.022em] text-balance break-words">
                    {client.name} wants to use your Hisabi
                </h1>
                {/* Any app can call itself anything; the address it returns to can't be faked */}
                <p className="mt-1.5 text-[13px] break-all text-muted-foreground">
                    Returns to <span className="font-medium">{client.host}</span>
                </p>

                <form method="POST" action={approveUrl} className="mt-5 grid gap-5">
                    <input type="hidden" name="_token" value={csrfToken} />
                    <input type="hidden" name="auth_token" value={authToken} />
                    {scopes.map((scope) => (
                        <input key={scope} type="hidden" name="scopes[]" value={scope} />
                    ))}

                    {canChange ? (
                        <fieldset className="grid gap-1">
                            <legend className="sr-only">What it can do</legend>
                            {CHOICES.map((choice) => {
                                const selected = access === choice.value;

                                return (
                                    <label
                                        key={choice.value}
                                        className={cn(
                                            'flex cursor-pointer items-center gap-3 rounded-xl px-3 py-2.5 transition-colors duration-150 ease-out-quint',
                                            selected ? 'bg-secondary' : 'hover:bg-secondary/60',
                                        )}
                                    >
                                        <input
                                            type="radio"
                                            name="access"
                                            value={choice.value}
                                            checked={selected}
                                            onChange={() => setAccess(choice.value)}
                                            className="peer sr-only"
                                        />
                                        {/* Chosen is a filled dot, not only a color */}
                                        <span
                                            aria-hidden="true"
                                            className={cn(
                                                'grid size-5 shrink-0 place-items-center rounded-full ring-[1.5px] peer-focus-visible:ring-[3px] peer-focus-visible:ring-ring/50',
                                                selected ? 'bg-primary ring-primary' : 'ring-input',
                                            )}
                                        >
                                            {selected && <span className="size-2 rounded-full bg-primary-foreground" />}
                                        </span>
                                        <span className="grid gap-0.5">
                                            <span className="text-[15px] font-semibold">{choice.title}</span>
                                            <span className="text-[13px] text-muted-foreground">{choice.detail}</span>
                                        </span>
                                    </label>
                                );
                            })}
                        </fieldset>
                    ) : (
                        <p className="text-[15px] text-muted-foreground">It can see your money, but can’t change anything.</p>
                    )}

                    <Button type="submit" size="lg" className="w-full">
                        Allow
                    </Button>
                </form>

                <form method="POST" action={denyUrl} className="mt-1.5">
                    <input type="hidden" name="_method" value="DELETE" />
                    <input type="hidden" name="_token" value={csrfToken} />
                    <input type="hidden" name="auth_token" value={authToken} />
                    <Button type="submit" variant="ghost" size="lg" className="w-full text-muted-foreground">
                        Cancel
                    </Button>
                </form>
            </section>
        </Guest>
    );
}
