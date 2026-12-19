export interface BulkSelectionTitles {
    all: () => string;
    one: () => string;
    many: (count: number) => string;
}

/** Each kind is a function, so the strings stay literal `__()` calls at the caller. */
export function bulkSelectionTitle(
    count: number,
    isSelectingAll: boolean,
    titles: BulkSelectionTitles,
): string {
    if (isSelectingAll) {
        return titles.all();
    }

    return count === 1 ? titles.one() : titles.many(count);
}
