import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { getAiChanges } from '@/Api/ai';
import AiChanges from '../AiChanges';

// AiChanges and Panel are built for Vite's automatic JSX runtime (no `import React` of their own);
// Jest's babel preset here uses the classic runtime, so give their JSX a global React to call into
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api/ai');
// AiChanges and Panel import router and Link from it; the real package doesn't parse under jsdom/babel here
jest.mock('@inertiajs/react', () => ({
    router: { reload: jest.fn() },
    Link: ({ children, ...props }: { children?: React.ReactNode }) => <a {...props}>{children}</a>,
}));

const mockedGetAiChanges = getAiChanges as jest.Mock<typeof getAiChanges>;

afterEach(cleanup);

it('shows the panel with an explanation when the first load fails', async () => {
    mockedGetAiChanges.mockRejectedValue(new Error('network error'));

    render(<AiChanges index={0} />);

    await waitFor(() => expect(screen.getByText('Changes made by AI apps')).toBeVisible());
    expect(screen.getByText('Couldn’t load the changes made by AI apps. Reload the page to try again.')).toBeVisible();
});

it('renders nothing once a load succeeds with no changes', async () => {
    mockedGetAiChanges.mockResolvedValue([]);

    const { container } = render(<AiChanges index={0} />);

    await waitFor(() => expect(mockedGetAiChanges).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
});
