import { getCsrfToken } from './common.js';
import type { Goal, GoalDetail } from '@/Utils/goals';

export class RequestError extends Error {
    constructor(
        message: string,
        public status: number,
        public errors: Record<string, string[]> = {},
    ) {
        super(message);
    }
}

// JSON in and out; a failure carries the server's message, so the form can say what was wrong
async function request<T>(url: string, method = 'GET', body?: object): Promise<T> {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            ...(body ? { 'Content-Type': 'application/json' } : {}),
            ...(method === 'GET' ? {} : { 'X-CSRF-TOKEN': getCsrfToken() ?? '', 'X-Requested-With': 'XMLHttpRequest' }),
        },
        body: body ? JSON.stringify(body) : undefined,
    });
    const result = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new RequestError(result.message ?? `HTTP error! status: ${response.status}`, response.status, result.errors);
    }

    return result as T;
}

export interface GoalInput {
    name: string;
    amount: number;
    dueOn: string;
    categoryIds: number[];
}

export const getGoals = async () => (await request<{ data: Goal[] }>('/api/v1/goals')).data;

export const getGoalDetail = async (id: number) => (await request<{ data: GoalDetail }>(`/api/v1/goals/${id}/detail`)).data;

// What the categories hold now, all time: where a goal over them starts
export const getGoalBalance = async (categoryIds: number[]) => {
    const params = new URLSearchParams();
    categoryIds.forEach((id) => params.append('category_ids[]', String(id)));

    return (await request<{ data: { total: number } }>(`/api/v1/goals/balance?${params}`)).data.total;
};

// startsOn is the owner's own today, which the server's clock may not agree with
export const createGoal = async ({ name, amount, dueOn, categoryIds }: GoalInput, startsOn: string) =>
    (await request<{ goal: Goal }>('/api/v1/goals', 'POST', { name, amount, starts_on: startsOn, due_on: dueOn, category_ids: categoryIds })).goal;

export const updateGoal = async (id: number, { name, amount, dueOn, categoryIds }: GoalInput) =>
    (await request<{ goal: Goal }>(`/api/v1/goals/${id}`, 'PUT', { name, amount, due_on: dueOn, category_ids: categoryIds })).goal;

export const deleteGoal = async (id: number) => (await request<{ goal: { id: number; name: string } }>(`/api/v1/goals/${id}`, 'DELETE')).goal;
