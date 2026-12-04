import { type AppColumnDef, appTableOptions } from '@/lib/table-features';
import { type ColumnVisibilityState, useTable } from '@tanstack/react-table';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { type ComponentProps, useState } from 'react';
import { describe, expect, it } from 'vitest';
import { DataTableViewOptions } from './data-table-view-options';

interface Item {
    id: string;
    date: string;
    notes: string;
}

const COLUMNS: AppColumnDef<Item>[] = [
    { id: 'select', cell: () => null, enableHiding: false },
    { accessorKey: 'date', header: 'Date' },
    { id: 'notes', header: () => null, meta: { label: 'Notes' } },
    { id: 'creditor_name', header: () => null },
];

/** The picker on a real table, its visibility held as the pages hold it. */
function PickerOnTable(
    props: Omit<ComponentProps<typeof DataTableViewOptions<Item>>, 'table'>,
) {
    const [columnVisibility, setColumnVisibility] =
        useState<ColumnVisibilityState>({ notes: false });
    const table = useTable({
        ...appTableOptions,
        data: [],
        columns: COLUMNS,
        state: { columnVisibility },
        onColumnVisibilityChange: setColumnVisibility,
    });

    return (
        <>
            <DataTableViewOptions table={table} {...props} />
            <output data-testid="visible-columns">
                {table
                    .getVisibleLeafColumns()
                    .map((column) => column.id)
                    .join(',')}
            </output>
        </>
    );
}

function visibleColumns(): string | null {
    return screen.getByTestId('visible-columns').textContent;
}

function openPicker() {
    fireEvent.pointerDown(screen.getByRole('button', { name: 'Columns' }), {
        button: 0,
        ctrlKey: false,
    });

    return screen.findByRole('menu');
}

describe('DataTableViewOptions', () => {
    /**
     * Below `sm` the bar above the transactions list drops to icons, so the
     * trigger squares around its icon there and keeps its name for screen
     * readers.
     */
    it('squares the trigger around its icon below sm and keeps its name', () => {
        render(<PickerOnTable />);

        const trigger = screen.getByRole('button', { name: 'Columns' });

        expect(trigger).toHaveClass('max-sm:size-9', 'max-sm:px-0');
        expect(within(trigger).getByText('Columns')).toHaveClass(
            'hidden',
            'sm:inline',
        );
    });

    it('keeps the label and the padding when told to show the text on mobile', () => {
        render(<PickerOnTable hideColumnTextOnMobile={false} />);

        const trigger = screen.getByRole('button', { name: 'Columns' });

        expect(trigger).not.toHaveClass('max-sm:size-9');
        expect(within(trigger).getByText('Columns')).not.toHaveClass('hidden');
    });

    it('lists the columns that can hide, by header, label or id, ticked as shown', async () => {
        render(<PickerOnTable />);

        const menu = await openPicker();
        const items = within(menu).getAllByRole('menuitemcheckbox');

        expect(items.map((item) => item.textContent)).toEqual([
            'Date',
            'Notes',
            'creditor name',
        ]);
        expect(items.map((item) => item.getAttribute('aria-checked'))).toEqual(
            ['true', 'false', 'true'],
        );
    });

    it('shows and hides a column through the table it is handed', async () => {
        render(<PickerOnTable />);

        expect(visibleColumns()).toBe('select,date,creditor_name');

        fireEvent.click(
            within(await openPicker()).getByRole('menuitemcheckbox', {
                name: 'Notes',
            }),
        );

        expect(visibleColumns()).toBe('select,date,notes,creditor_name');

        fireEvent.click(
            within(await openPicker()).getByRole('menuitemcheckbox', {
                name: 'Date',
            }),
        );

        expect(visibleColumns()).toBe('select,notes,creditor_name');
        expect(
            within(await openPicker())
                .getByRole('menuitemcheckbox', { name: 'Date' })
                .getAttribute('aria-checked'),
        ).toBe('false');
    });
});
