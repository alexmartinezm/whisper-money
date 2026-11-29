import type { Category } from '@/types/category';
import type { Transaction } from '@/types/transaction';
import { describe, expect, it } from 'vitest';
import {
    createTransactionCategoryTypeFilter,
    matchesTransactionCategoryFilter,
} from './transaction-category-filter';

function category(id: string, parent_id: string | null = null): Category {
    return {
        id,
        name: id,
        icon: 'Receipt',
        color: 'gray',
        type: 'expense',
        cashflow_direction: 'hidden',
        parent_id,
    } as Category;
}

function transaction(
    category_id: string | null,
): Pick<Transaction, 'category_id'> {
    return { category_id };
}

describe('matchesTransactionCategoryFilter', () => {
    it('matches every transaction when no categories are selected', () => {
        expect(
            matchesTransactionCategoryFilter(transaction(null), [], []),
        ).toBe(true);
    });

    it('matches a row in a subcategory when its parent is selected', () => {
        const food = category('food');
        const groceries = category('groceries', food.id);

        expect(
            matchesTransactionCategoryFilter(
                transaction(groceries.id),
                [food.id],
                [food, groceries],
            ),
        ).toBe(true);
    });

    it('matches an ordinary uncategorized transaction', () => {
        expect(
            matchesTransactionCategoryFilter(
                transaction(null),
                ['uncategorized'],
                [],
            ),
        ).toBe(true);
    });
});

describe('the category type filter', () => {
    const food = { ...category('food'), type: 'expense' } as Category;
    const groceries = {
        ...category('groceries', 'food'),
        type: 'expense',
    } as Category;
    const piggyBank = {
        ...category('piggy-bank'),
        type: 'savings',
    } as Category;
    const categories = [food, groceries, piggyBank];

    it('matches a row by its category', () => {
        const matches = createTransactionCategoryTypeFilter(
            ['savings'],
            categories,
        );

        expect(matches(transaction('piggy-bank'))).toBe(true);
        expect(matches(transaction('food'))).toBe(false);
    });

    it('never matches a row with no category, and lets all through with no type', () => {
        expect(
            createTransactionCategoryTypeFilter(
                ['expense'],
                categories,
            )(transaction(null)),
        ).toBe(false);
        expect(
            createTransactionCategoryTypeFilter(
                [],
                categories,
            )(transaction(null)),
        ).toBe(true);
    });
});
