import { getDescendantIds } from '@/lib/category-tree';
import { type Category, type CategoryType } from '@/types/category';
import { type Transaction } from '@/types/transaction';
import { type UUID } from '@/types/uuid';

export const UNCATEGORIZED_CATEGORY_ID: UUID = 'uncategorized';

type CategorizedTransaction = Pick<Transaction, 'category_id'>;
type TransactionCategoryFilter = (
    transaction: CategorizedTransaction,
) => boolean;

/**
 * The categories a selection reaches, each picked one with its whole subtree.
 * The "uncategorized" pseudo id stands for no category, so it is not one.
 */
function expandCategorySelection(
    categoryIds: UUID[],
    categories: Category[],
): Set<UUID> {
    const selectedCategoryIds = new Set<UUID>();

    for (const categoryId of categoryIds) {
        if (categoryId === UNCATEGORIZED_CATEGORY_ID) {
            continue;
        }

        selectedCategoryIds.add(categoryId);
        for (const descendantId of getDescendantIds(categoryId, categories)) {
            selectedCategoryIds.add(descendantId);
        }
    }

    return selectedCategoryIds;
}

export function createTransactionCategoryFilter(
    categoryIds: UUID[],
    categories: Category[],
): TransactionCategoryFilter {
    if (categoryIds.length === 0) {
        return () => true;
    }

    const selectedCategoryIds = expandCategorySelection(
        categoryIds,
        categories,
    );
    const uncategorizedSelected = categoryIds.includes(
        UNCATEGORIZED_CATEGORY_ID,
    );

    return (transaction) => {
        if (transaction.category_id === null) {
            return uncategorizedSelected;
        }

        return selectedCategoryIds.has(transaction.category_id);
    };
}

/** The categories of these types. */
function categoriesOfTypes(
    categoryTypes: CategoryType[],
    categories: Category[],
): Set<UUID> {
    return new Set(
        categories
            .filter((category) => categoryTypes.includes(category.type))
            .map((category) => category.id),
    );
}

/**
 * A row whose category has one of the types. A row with no category has no
 * type, so it never matches.
 */
export function createTransactionCategoryTypeFilter(
    categoryTypes: CategoryType[],
    categories: Category[],
): TransactionCategoryFilter {
    if (categoryTypes.length === 0) {
        return () => true;
    }

    const ofType = categoriesOfTypes(categoryTypes, categories);

    return (transaction) =>
        transaction.category_id !== null && ofType.has(transaction.category_id);
}

export function matchesTransactionCategoryFilter(
    transaction: CategorizedTransaction,
    categoryIds: UUID[],
    categories: Category[],
): boolean {
    if (categoryIds.length === 0) {
        return true;
    }

    return createTransactionCategoryFilter(
        categoryIds,
        categories,
    )(transaction);
}
