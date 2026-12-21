import { afterEach, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom/jest-globals';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';

import { getAllCategories } from '@/Api';
import GoalForm from '../GoalForm';

// The components are built for Vite's automatic JSX runtime; Jest's babel preset here uses the classic one
(globalThis as unknown as { React: typeof React }).React = React;

jest.mock('@/Api');
jest.mock('@/Api/goals');

const mockedGetAllCategories = getAllCategories as jest.Mock<typeof getAllCategories>;

afterEach(cleanup);

it("says the categories failed to load, not that there are none", async () => {
    mockedGetAllCategories.mockRejectedValue(new Error('network blip'));

    render(<GoalForm open goal={null} onClose={jest.fn()} onSaved={jest.fn()} />);

    await waitFor(() => expect(screen.getByText("Couldn't load your categories.")).toBeVisible());
    expect(screen.queryByText('Add a category first.')).not.toBeInTheDocument();
});

it('retries the load instead of staying stuck on the error', async () => {
    mockedGetAllCategories
        .mockRejectedValueOnce(new Error('network blip'))
        .mockResolvedValueOnce({ data: { allCategories: [{ id: 1, name: 'Groceries', type: 'EXPENSES', color: 'blue', icon: null }] } });

    render(<GoalForm open goal={null} onClose={jest.fn()} onSaved={jest.fn()} />);

    await waitFor(() => expect(screen.getByText("Couldn't load your categories.")).toBeVisible());
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));

    await waitFor(() => expect(screen.getByText('Groceries')).toBeVisible());
    expect(screen.queryByText("Couldn't load your categories.")).not.toBeInTheDocument();
    expect(screen.queryByText('Add a category first.')).not.toBeInTheDocument();
});
