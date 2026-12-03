import { index as transactionsIndex } from '@/actions/App/Http/Controllers/Api/TransactionController';
import { TransactionDescription } from '@/components/transactions/transaction-description';
import { AmountDisplay } from '@/components/ui/amount-display';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { EmptyState, EmptyStateDescription } from '@/components/ui/empty-state';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useLocale } from '@/hooks/use-locale';
import { type ParsedTransaction } from '@/types/import';
import { type Transaction } from '@/types/transaction';
import { formatDateMedium } from '@/utils/date';
import { __ } from '@/utils/i18n';
import axios from 'axios';
import { ChevronDown } from 'lucide-react';
import { useEffect, useMemo, useState, type ReactNode } from 'react';

interface ImportStepPreviewProps {
    transactions: ParsedTransaction[];
    currencyCode: string;
    accountId: string;
    onConfirm: () => void;
    onBack: () => void;
    onSelectionChange: (index: number, selected: boolean) => void;
    onSelectAll: (selected: boolean) => void;
    isImporting: boolean;
    /** Shown above the rows, e.g. where a broker's accounts will stand. */
    summary?: ReactNode;
}

export interface CompactRow {
    key: string;
    date: string;
    description: ReactNode;
    amountInCents: number;
    currencyCode: string;
}

/**
 * Date, description, amount: the shape of the account's latest transactions
 * here, and of a broker file's operations shown for reference.
 */
export function CompactTransactionTable({
    rows,
    locale,
}: {
    rows: CompactRow[];
    locale: string;
}) {
    return (
        <Table>
            <TableHeader>
                <TableRow>
                    <TableHead>{__('Date')}</TableHead>
                    <TableHead>{__('Description')}</TableHead>
                    <TableHead className="text-right">{__('Amount')}</TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                {rows.map((row) => (
                    <TableRow key={row.key}>
                        <TableCell className="whitespace-nowrap">
                            {formatDateMedium(row.date, locale)}
                        </TableCell>
                        <TableCell className="max-w-[200px] truncate">
                            {row.description}
                        </TableCell>
                        <TableCell className="text-right font-mono">
                            <AmountDisplay
                                amountInCents={row.amountInCents}
                                currencyCode={row.currencyCode}
                            />
                        </TableCell>
                    </TableRow>
                ))}
            </TableBody>
        </Table>
    );
}

export function ImportStepPreview({
    transactions,
    currencyCode,
    accountId,
    onConfirm,
    onBack,
    onSelectionChange,
    onSelectAll,
    isImporting,
    summary,
}: ImportStepPreviewProps) {
    const locale = useLocale();
    const [existingTransactions, setExistingTransactions] = useState<
        Transaction[]
    >([]);
    const [isExistingOpen, setIsExistingOpen] = useState(false);

    useEffect(() => {
        if (!accountId) {
            return;
        }

        axios
            .get(
                transactionsIndex.url({
                    query: { account_id: accountId, per_page: 10 },
                }),
            )
            .then((response) => {
                setExistingTransactions(response.data.data ?? []);
            })
            .catch((error) => {
                console.error('Failed to load existing transactions:', error);
                setExistingTransactions([]);
            });
    }, [accountId]);

    const stats = useMemo(() => {
        // A row a partial import already created cannot be picked again, the
        // same way a duplicate cannot.
        const selectableTransactions = transactions.filter(
            (t) => !t.isDuplicate && !t.imported,
        );
        const selectedCount = selectableTransactions.filter(
            (t) => t.selected,
        ).length;
        const duplicateCount = transactions.filter((t) => t.isDuplicate).length;
        const allSelected =
            selectableTransactions.length > 0 &&
            selectedCount === selectableTransactions.length;
        const someSelected = selectedCount > 0 && !allSelected;

        return {
            selectedCount,
            duplicateCount,
            total: transactions.length,
            selectableCount: selectableTransactions.length,
            allSelected,
            someSelected,
        };
    }, [transactions]);

    const handleHeaderCheckboxChange = (checked: boolean) => {
        onSelectAll(checked);
    };

    const hasBalances = useMemo(
        () =>
            transactions.some(
                (t) => t.balance !== null && t.balance !== undefined,
            ),
        [transactions],
    );

    return (
        <div className="flex flex-col gap-6">
            {summary}

            <div className="flex gap-4 rounded-lg border bg-muted/50 p-4">
                <div className="flex-1">
                    <p className="text-sm text-muted-foreground">
                        {__('Total')}
                    </p>
                    <p className="text-2xl font-bold">{stats.total}</p>
                </div>
                <div className="flex-1">
                    <p className="text-sm text-muted-foreground">
                        {__('Selected')}
                    </p>
                    <p className="text-2xl font-bold text-success">
                        {stats.selectedCount}
                    </p>
                </div>
                <div className="flex-1">
                    <p className="text-sm text-muted-foreground">
                        {__('Duplicates')}
                    </p>
                    <p className="text-2xl font-bold text-warning">
                        {stats.duplicateCount}
                    </p>
                </div>
            </div>

            {stats.selectableCount === 0 && stats.duplicateCount > 0 && (
                <div className="rounded-lg border border-warning/20 bg-warning/10 p-4">
                    <p className="text-sm text-warning">
                        {__(
                            'All transactions appear to be duplicates. No new transactions will be imported.',
                        )}
                    </p>
                </div>
            )}

            <div className="max-h-[400px] overflow-auto rounded-lg border">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead className="w-[50px]">
                                <Checkbox
                                    checked={
                                        stats.someSelected
                                            ? 'indeterminate'
                                            : stats.allSelected
                                    }
                                    onCheckedChange={handleHeaderCheckboxChange}
                                    disabled={stats.selectableCount === 0}
                                    aria-label={__('Select all transactions')}
                                />
                            </TableHead>
                            <TableHead className="text-center">
                                {__('Status')}
                            </TableHead>
                            <TableHead>{__('Date')}</TableHead>
                            <TableHead>{__('Description')}</TableHead>
                            <TableHead className="text-right">
                                {__('Amount')}
                            </TableHead>
                            {hasBalances && (
                                <TableHead className="text-right">
                                    {__('Balance')}
                                </TableHead>
                            )}
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {transactions.length === 0 ? (
                            <TableRow>
                                <TableCell
                                    colSpan={hasBalances ? 6 : 5}
                                    className="p-0 whitespace-normal"
                                >
                                    <EmptyState size="inline">
                                        <EmptyStateDescription>
                                            No valid transactions found
                                        </EmptyStateDescription>
                                    </EmptyState>
                                </TableCell>
                            </TableRow>
                        ) : (
                            transactions.map((transaction, index) => (
                                <TableRow
                                    key={index}
                                    className={
                                        transaction.isDuplicate
                                            ? 'opacity-60'
                                            : ''
                                    }
                                >
                                    <TableCell>
                                        <Checkbox
                                            checked={
                                                transaction.selected ?? false
                                            }
                                            onCheckedChange={(checked) =>
                                                onSelectionChange(
                                                    index,
                                                    checked === true,
                                                )
                                            }
                                            disabled={
                                                transaction.isDuplicate ||
                                                transaction.imported
                                            }
                                            aria-label={`Select transaction: ${transaction.description}`}
                                        />
                                    </TableCell>
                                    <TableCell className="text-center">
                                        {transaction.imported ? (
                                            <Badge variant="outline">
                                                {__('Imported')}
                                            </Badge>
                                        ) : transaction.isDuplicate ? (
                                            <Badge variant="secondary">
                                                {__('Duplicate (import)')}
                                            </Badge>
                                        ) : (
                                            <Badge
                                                variant="secondary"
                                                className="bg-success/10 text-success"
                                            >
                                                {__('New')}
                                            </Badge>
                                        )}
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap">
                                        {formatDateMedium(
                                            transaction.transaction_date,
                                            locale,
                                        )}
                                    </TableCell>
                                    <TableCell className="max-w-[200px] truncate">
                                        {transaction.description}
                                    </TableCell>
                                    <TableCell className="text-right font-mono">
                                        <AmountDisplay
                                            amountInCents={transaction.amount}
                                            currencyCode={
                                                transaction.currency_code ??
                                                currencyCode
                                            }
                                        />
                                    </TableCell>
                                    {hasBalances && (
                                        <TableCell className="text-right font-mono">
                                            {transaction.balance !== null &&
                                            transaction.balance !==
                                                undefined ? (
                                                <AmountDisplay
                                                    amountInCents={
                                                        transaction.balance
                                                    }
                                                    currencyCode={
                                                        transaction.currency_code ??
                                                        currencyCode
                                                    }
                                                />
                                            ) : (
                                                <span className="text-muted-foreground">
                                                    —
                                                </span>
                                            )}
                                        </TableCell>
                                    )}
                                </TableRow>
                            ))
                        )}
                    </TableBody>
                </Table>
            </div>

            {existingTransactions.length > 0 && (
                <Collapsible
                    open={isExistingOpen}
                    onOpenChange={setIsExistingOpen}
                    className="rounded-lg border border-sidebar-border bg-sidebar p-1"
                >
                    <CollapsibleTrigger asChild>
                        <Button
                            variant="ghost"
                            className="flex w-full cursor-pointer items-center justify-between hover:bg-transparent"
                        >
                            <span className="text-sm text-muted-foreground">
                                {__('Latest transactions in this account')}
                            </span>
                            <ChevronDown
                                className={`h-4 w-4 text-muted-foreground transition-transform duration-200 ${
                                    isExistingOpen ? 'rotate-180' : ''
                                }`}
                            />
                        </Button>
                    </CollapsibleTrigger>
                    <CollapsibleContent>
                        <div className="mt-3 max-h-[250px] overflow-auto rounded-lg border">
                            <CompactTransactionTable
                                rows={existingTransactions.map((tx) => ({
                                    key: tx.id,
                                    date: tx.transaction_date,
                                    description: (
                                        <TransactionDescription
                                            text={tx.description}
                                        />
                                    ),
                                    amountInCents: tx.amount,
                                    currencyCode: tx.currency_code,
                                }))}
                                locale={locale}
                            />
                        </div>
                    </CollapsibleContent>
                </Collapsible>
            )}

            <div className="flex justify-between">
                <Button
                    variant="outline"
                    onClick={onBack}
                    disabled={isImporting}
                >
                    {__('Back')}
                </Button>
                <Button
                    onClick={onConfirm}
                    disabled={isImporting || stats.selectedCount === 0}
                >
                    {isImporting
                        ? 'Importing...'
                        : `Import ${stats.selectedCount} Transaction${stats.selectedCount !== 1 ? 's' : ''}`}
                </Button>
            </div>
        </div>
    );
}
