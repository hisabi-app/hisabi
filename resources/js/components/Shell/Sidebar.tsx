import { Link, usePage } from '@inertiajs/react';
import { CaretRightIcon } from '@phosphor-icons/react';

import { sidebarFigure } from '@/components/Accounts/format';
import { isForeign, moneyIn } from '@/components/Wallet/format';
import { kindLook } from '@/components/Accounts/kinds';
import Logo from '@/components/Wallet/Logo';
import { cn } from '@/lib/utils';
import AccountMenu, { type ShellUser } from './AccountMenu';
import { hasSeen, isCurrent, isVisible, MAIN_ITEMS, MANAGE_ITEMS, type NavAccount, type Navigation, type NavItem } from './navigation';

interface SidebarProps {
    nav: Navigation;
    user?: ShellUser;
}

function SidebarLink({ item, nav }: { item: NavItem; nav: Navigation }) {
    const current = isCurrent(item);
    const count = item.count ? nav.counts[item.count] : 0;
    // Budgets is the one section that unlocks while the user watches
    const isNew = item.key === 'budgets' && nav.stage === 'early' && !current && !hasSeen(item.key);
    const Icon = item.icon;

    return (
        <Link
            href={item.href}
            aria-current={current ? 'page' : undefined}
            className={cn(
                'flex items-center gap-2.5 rounded-[11px] px-2.5 py-2 text-[13.5px] font-medium transition-colors duration-150',
                current ? 'bg-secondary font-semibold' : 'hover:bg-secondary/70',
            )}
        >
            <Icon
                size={18}
                weight={current ? 'fill' : 'regular'}
                className={current ? 'text-foreground' : 'text-muted-foreground'}
                aria-hidden="true"
            />
            <span>{item.label}</span>
            {isNew && <span className="size-1.5 rounded-full bg-info" title="New" />}
            {count > 0 && (
                <span
                    className={cn('ml-auto rounded-full px-1.5 text-[11.5px] font-bold tabular', current ? 'bg-card' : 'bg-secondary')}
                    aria-label={`${count} waiting`}
                >
                    {count}
                </span>
            )}
        </Link>
    );
}

function AccountLink({ account, current }: { account: NavAccount; current: boolean }) {
    const Icon = kindLook(account.kind).icon;
    // In the app's currency, so the list adds up; one in another currency says its own amount on hover
    const figure = sidebarFigure(account);
    const own = isForeign(account.currency) ? moneyIn(account.shown, account.currency, 2) : undefined;

    return (
        <Link
            href={`/accounts/${account.id}`}
            aria-current={current ? 'page' : undefined}
            className={cn(
                'flex items-center gap-2.5 rounded-[11px] px-2.5 py-[7px] text-[13px] font-medium transition-colors duration-150',
                current ? 'bg-secondary font-semibold' : 'hover:bg-secondary/70',
            )}
        >
            <Icon
                size={18}
                weight={current ? 'fill' : 'regular'}
                className={cn('shrink-0', current ? 'text-foreground' : 'text-muted-foreground')}
                aria-hidden="true"
            />
            <span className="min-w-0 truncate">{account.name}</span>
            {/* The words are on its page and in Needs you; here it's only a nudge */}
            {account.attention && <span className="size-1.5 shrink-0 rounded-full bg-info" role="img" aria-label="Needs a look" />}
            <span className="ml-auto shrink-0 pl-1 text-[12.5px] font-semibold font-rounded tabular" title={own}>
                {/* No rate yet: its own amount, with its code so it isn't read as the app's */}
                {figure.currency && <small className="mr-1 text-[10.5px] font-semibold text-muted-foreground">{figure.currency}</small>}
                {figure.text}
            </span>
        </Link>
    );
}

// Each open account with its balance. Long lists scroll here, so Manage and the account menu stay put.
// With no accounts yet it's just the label, the way to the Accounts page to add the first one.
function AccountsGroup({ accounts }: { accounts: NavAccount[] }) {
    const path = usePage().url.split('?')[0];
    const onPage = path === '/accounts';

    return (
        <>
            <div className="px-2.5 pt-5 pb-1.5">
                <Link
                    href="/accounts"
                    aria-current={onPage ? 'page' : undefined}
                    className={cn(
                        'inline-flex items-center gap-0.5 rounded text-[11.5px] font-semibold transition-colors duration-150 hover:text-foreground',
                        onPage ? 'text-foreground' : 'text-muted-foreground',
                    )}
                >
                    Accounts
                    <CaretRightIcon size={10} weight="bold" aria-hidden="true" />
                </Link>
            </div>
            {accounts.length > 0 && (
                <nav className="-mx-1 grid min-h-0 shrink content-start gap-0.5 overflow-y-auto px-1 [scrollbar-width:thin]" aria-label="Accounts">
                    {accounts.map((account) => (
                        <AccountLink key={account.id} account={account} current={path === `/accounts/${account.id}`} />
                    ))}
                </nav>
            )}
        </>
    );
}

// The floating sidebar: a white card inset from the window edges, laptop and up
export default function Sidebar({ nav, user }: SidebarProps) {
    // Missing only from an older server (or the fallback); an empty list still shows the label
    const accounts = nav.accounts;

    return (
        <aside
            className="fixed inset-y-3 left-3 z-30 hidden w-[224px] flex-col rounded-2xl bg-card px-2.5 pt-3.5 pb-2 shadow-float md:flex"
            aria-label="Main"
        >
            <Link href="/" className="mb-3 self-start rounded-lg px-1" aria-label="Home">
                <Logo className="-my-0.5 h-10" />
            </Link>

            <nav className="grid shrink-0 gap-0.5">
                {MAIN_ITEMS.filter((item) => isVisible(item, nav)).map((item) => (
                    <SidebarLink key={item.key} item={item} nav={nav} />
                ))}
            </nav>

            {accounts && <AccountsGroup accounts={accounts} />}

            <p className="shrink-0 px-2.5 pt-5 pb-1.5 text-[11.5px] font-semibold text-muted-foreground">Manage</p>
            <nav className="grid shrink-0 gap-0.5" aria-label="Manage">
                {MANAGE_ITEMS.map((item) => (
                    <SidebarLink key={item.key} item={item} nav={nav} />
                ))}
            </nav>

            {user && (
                <div className="mt-auto shrink-0 border-t pt-2">
                    <AccountMenu user={user} />
                </div>
            )}
        </aside>
    );
}
