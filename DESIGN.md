# Design: Wallet

The visual system behind Hisabi. Strategy and tone live in `PRODUCT.md`; the tokens live in `resources/css/app.css`.

## Visual theme

White rounded cards on an off-white canvas, ink for text and primary actions, and color only where it means something: a category's tile, a budget ring, a status. Calm by default, precise with numbers, warm in the wording. It should feel like a native Apple app (Wallet, Fitness) more than a dashboard.

- The canvas is always white or off-white. Never tint the page or panel backgrounds.
- The app is light only. Dark (neutral greys, no tint) is used by the kiosk at night.
- Easy first, deeper on demand: the home answers "what needs me, how is the month going, where is it going"; detail opens in a panel or a pushed screen.

## Color

| Token | Value | Use |
|---|---|---|
| `--background` | `oklch(0.972 0.002 286)` | The canvas |
| `--card` | `oklch(1 0 0)` | Cards, sidebar, panels, dialogs |
| `--foreground` / `--primary` | `oklch(0.2 0.004 286)` | Text, primary buttons |
| `--muted-foreground` | `oklch(0.52 0.006 286)` | Secondary text |
| `--muted` / `--secondary` | `oklch(0.958 0.003 286)` | Pills, active nav item, soft buttons |
| `--border` | `oklch(0.93 0.003 286)` | Row dividers inside cards |
| `--track` | `oklch(0.93 0.004 286)` | Empty part of rings and bars |
| `--destructive` | `oklch(0.58 0.21 25)` | Over budget, errors |
| `--warning` / `--warning-bar` | `oklch(0.6 0.15 55)` / `oklch(0.74 0.16 60)` | Ahead of pace (text / bars) |
| `--success` | `oklch(0.6 0.15 150)` | Done, saved |
| `--info` | `oklch(0.6 0.18 255)` | Links that ask for an action ("Choose a category"), focus |

Category colors come from the `color` stored on each category: `--cat-red`, `--cat-blue`, `--cat-green`, `--cat-orange`, `--cat-purple`, `--cat-pink`, `--cat-indigo`, `--cat-gray`. A quieter ninth, `--cat-teal` (lower chroma than the rest), is the Other assets group's in the net worth bars only, never a category's. Use them for tiles, rings and category bars only, never for text. Status is always written out ("Over by 310", "Ahead of pace"), never shown by color alone.

## Logo

The logo is the original Hisabi wordmark with three green bars: `public/images/logo.svg`, used as an image by `components/Wallet/Logo.tsx` (sidebar) and the login page. The favicons are the three bars on their own (`public/favicon.svg`, `favicon.ico` and the PNGs). The logo's green belongs to the logo only; don't use it in the interface, where green already means "done" or "under".

## Typography

- UI: the system font (`-apple-system, BlinkMacSystemFont, "SF Pro Text", "Segoe UI", Roboto, …`).
- Amounts: `font-rounded` (`ui-rounded`, SF Pro Rounded on Apple devices) with tabular figures (`tabular`).
- Page title 28 to 30px bold, tracking -0.028em, with a 13px muted eyebrow above it. Card titles 16px bold. Body 13 to 15px.
- Big amounts: 34 to 40px bold rounded, currency as a small muted prefix ("AED 9,486").

## Shape and depth

- Cards: `rounded-2xl` (22px), `bg-card`, `shadow-card` (a 1px soft shadow). No borders on cards.
- Rows inside a card are split by 1px `border` lines, not separate cards.
- Floating chrome (sidebar, dock, menus, panels) uses `shadow-float` / `shadow-panel`.
- Buttons are pills: primary is ink, secondary is a soft grey pill.
- Add (paste a bank SMS, add by hand, and a transfer once two accounts are open) is always at hand: a round ink + floating at the bottom right of every page on laptops (52px, inset 12px like the sidebar, `shadow-float`, turning to × while its menu is open; `components/Shell/FloatingAdd.tsx`), the + in the middle of the dock on phones. On an account's page both start on that account: Add by hand on it, Transfer from it, or into it for a card or a loan. The content column ends 96px above the window's bottom on laptops, so the + never covers the last row.
- The sidebar holds navigation. Accounts is one item there, after the main ones, with the bank icon, the net worth at its end (whole units in rounded tabular figures, a − below zero) and the info dot when an account needs a look. Hovering it (after a moment, so passing the mouse doesn't flicker) or clicking it opens a panel beside the sidebar, level with the item (`components/Shell/AccountsItem.tsx`): a white card with `shadow-float` that scrolls inside when long, listing every open account by the Accounts page's groups under small labels, each with its kind's icon, its name (cut short before its amount ever is), the dot, and its balance as the list adds up (below), then "All accounts". A row opens its account; clicking the item while the panel is open goes to the Accounts page. Escape, a click outside or a choice close it; from the keyboard Enter, Space or → open it into the rows, ↑ ↓ move, ← or Escape come back. It reads as current on the Accounts page and on each account's. With no accounts yet it's a plain link to the Accounts page, the way to add the first one, with no figure and no panel. Phones reach Accounts from the dock's More sheet.
- Category tiles: 36px rounded squares (10px radius) with a white icon.
- Account tiles: the same sizes, ink (`bg-primary`) with the kind's white icon (`components/Accounts/KindTile.tsx`). Never a category color: color stays with categories and status. Adding an account starts by picking its kind from the eight, two to a row, each its tile, label and a one-line hint (`components/Accounts/kinds.ts`); an Other asset (hand with coins) reads "Paid ahead, deposits, money lent" and, like investments and property, asks for its value rather than a balance.
- Transaction rows: the category tile, the brand, and under it "Groceries · Everyday · 3 Dec" (the account's name only, left out when there's none). Money that came in reads "+1,200.00", whatever the brand's category.
- Transfer rows: one row for both sides, on a grey tile (`bg-secondary`) with ink arrows (`components/Transfers/TransferTile.tsx`), "Everyday → Travel card" over "Card payment · 1 Dec", and the amount muted with no sign (money moved, nothing spent). On an account's page each leg reads from its side ("To Rainy day", "Payment from Everyday"), signed like the page's other rows.
- Choosing one of a few (Expense / Income / Transfer in Add by hand, a chart's period) is a segmented pill with the choice in ink (`components/Domain/Segmented.tsx`, `Accounts/RangeControl.tsx`).
- Account pickers list each open account as its ink tile and name, with "No account" on a quiet tile (`components/Accounts/AccountPicker.tsx`).
- Savings and investments are accounts once there's one. A brand in a Savings or Investment category says "Move to an account" as an info link after its category on the Brands page (`components/Accounts/MoveBrandSheet.tsx`): pick the account (savings and investments first, or New account), then the other side on quiet-tile radio rows (From an account, with a picker; An account I don't track, "Recommended for history"; Find it later, "Each one waits in Needs you"), one line saying what moves ("Moves 97 transactions: 7,480.03 in, 1,200.00 out.", and "12 are on other accounts, which become the other side."), and the button saying how many. The category form leaves Savings and Investment out then (a category already of one keeps its own), with "Savings and investments are accounts now." under the types.
- A goal adds up categories or accounts: "Track" is a segmented pill (Categories | Accounts, on accounts for a new goal once there are some), the accounts listed as ink tiles with checkboxes. A goal over accounts names them wherever one over categories names those, and keeps the grey wallet look of a goal without a category's.
- The Accounts page writes net worth out under its headline: "You have" and "You owe" as two bars on one scale (the longer fills the width), each split by account group with a legend naming the group and its amount, then "Net worth" under a line; group colors come from the category palette, the same on either side: cash and bank `--cat-blue`, cards `--cat-purple`, investments `--cat-green`, property `--cat-indigo`, other assets `--cat-teal`, loans `--cat-gray`. Tapping a part scrolls to the group's panel and rings it in `ring` for a moment (300ms in, held 1.6s, 700ms out).
- Balance checks sit in an account's activity as quiet rows on an outlined check tile: "Balance checked · 12,410.00" over "3 Dec · From an SMS · Matches". One the app disagrees with reads "Off by 23.40" in warning text and offers two info links, Add the difference and It's right; one said right reads "Marked right". Under the account's balance the same in a line: "Matches the bank on 3 Dec", or "Off by 23.40 since 3 Dec" with Review, which scrolls to that check and highlights it. A card due within 5 days says "2,960.00 due 5 Jan" in place of its statement line. On the Accounts page the line under an account's name leads with the same: "Off by 23.40" in warning text (the row opens at that check), else "2,960.00 due 5 Jan".
- Accounts in another currency than the app's (picked under More in the account's sheet, the app's by default, fixed once it has transactions): their own balance carries its code as the small muted prefix ("USD 18,400.00"), with what it comes to in the app's currency muted under it on the Accounts page row and the account's page ("AED 67,574.00"), or "No rate yet" when the currency has none. The sidebar's accounts panel shows every account in the app's currency (whole units), so the amounts compare at a glance; one with no rate shows its own amount after its code, and one in another currency its own amount on hover. Its activity says "In USD" once, at the end of the panel's title row, and its balance checks name it ("Balance checked · USD 18,400.00"). Totals, budgets, charts and net worth are always in the app's currency. Add by hand's Transfer asks "Received (AED)" only when From and To are in different currencies, starting at today's rate ("At today's rate. Change it to what arrived.") until it's typed. A currency the app can't look up gets its rate typed in Settings → Exchange rates (each currency's code and name, its rate after the app's code, Save), a panel that's there only once a rate is needed or was typed; Needs you asks "No rate for KWD".

## Layout

- Laptop: a floating sidebar card (inset 12px from the window edges) and a single content column (max ~1100px) of cards, in one or two columns.
- Phone: the sidebar becomes a bottom dock with Add in the middle; content is one column.
- Budgets are rings. Charts are thin lines (2 to 2.5px) in ink, with last period dashed grey.

## Components (`resources/js/components/Wallet`)

- `PageHeader`: eyebrow, title and actions.
- `Panel`: a white card with a title row, an optional count pill, a figure at the end (`aside`, such as a group's total) and a "See all" link.
- `Tile`: a category's icon on its color, or a quiet "?" tile without a category.
- `Ring`: a budget ring that draws in.
- `CountUp`: numbers that count up on arrival and roll to new values.
- `EmptyState`: what a list shows before it has anything in it.
- `format.ts`: `money()`, `amount()`, `toAmount()`, `rise()`.

## Motion

One easing curve everywhere: `--ease-out-quint` (`cubic-bezier(0.22, 1, 0.36, 1)`). Every animation explains a change.

| Moment | Class / tool | Timing |
|---|---|---|
| Arriving on a page | `.rise` with `--i` for the stagger | 440ms, 55ms apart |
| Numbers | `CountUp` | 700ms, ease-out-expo |
| Rings, bars, lines | `.ring-draw`, `.grow-x`, `.grow-y`, `.line-draw` | 700 to 1000ms |
| Finishing a task | button turns into a check, row slides out, the list closes the gap | 300ms + 280ms |
| Detail panel | `Sheet` sliding in from the right | 300ms in, 200ms out |
| Pointing at a row (Review) | scrolled into view, its background `bg-secondary` and back | 300ms in, held 1.6s, 700ms out |
| Loading | `.shimmer` placeholders (`Skeleton`), no spinners | 1.4s loop |

Nothing loops or bounces apart from loading. With `prefers-reduced-motion`, every animation becomes a 150ms fade.
