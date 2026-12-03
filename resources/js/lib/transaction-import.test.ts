import { decrypt } from '@/lib/crypto';
import { loadImportConfig } from '@/lib/import-config-storage';
import { getStoredKey } from '@/lib/key-storage';
import { evaluateRulesForNewTransaction } from '@/lib/rule-engine';
import { transactionSyncService } from '@/services/transaction-sync';
import { type Account } from '@/types/account';
import { type AutomationRule } from '@/types/automation-rule';
import {
    DateFormat,
    type ColumnMapping,
    type ParsedTransaction,
} from '@/types/import';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    applyStoredImportConfig,
    applyTransactionSuggestion,
    importTransactions,
    isSupportedImportFile,
    parseImportFile,
    storeBalancesInBulk,
    unsupportedFileReason,
    type ParsedImportFile,
} from './transaction-import';

const axiosPost = vi.hoisted(() => vi.fn());

vi.mock('@/lib/import-config-storage', () => ({
    loadImportConfig: vi.fn(),
}));

vi.mock('@/services/transaction-sync', () => ({
    transactionSyncService: { create: vi.fn() },
}));

vi.mock('@/lib/key-storage', () => ({ getStoredKey: vi.fn() }));

vi.mock('@/lib/crypto', () => ({
    importKey: vi.fn(async () => ({}) as CryptoKey),
    decrypt: vi.fn(),
}));

vi.mock('@/lib/rule-engine', () => ({
    evaluateRulesForNewTransaction: vi.fn(),
}));

vi.mock('@/lib/csrf', () => ({ getCsrfToken: () => 'test-token' }));

vi.mock('axios', () => ({ default: { post: axiosPost } }));

function csvFile(lines: string[], name = 'movements.csv'): File {
    return new File([lines.join('\n')], name, { type: 'text/csv' });
}

describe('isSupportedImportFile', () => {
    it('accepts the formats the parser reads, whatever the case', () => {
        expect(isSupportedImportFile(new File([''], 'a.csv'))).toBe(true);
        expect(isSupportedImportFile(new File([''], 'a.XLSX'))).toBe(true);
        expect(isSupportedImportFile(new File([''], 'a.xls'))).toBe(true);
    });

    it('turns away anything else, and a file without an extension', () => {
        expect(isSupportedImportFile(new File([''], 'a.pdf'))).toBe(false);
        expect(isSupportedImportFile(new File([''], 'a.numbers'))).toBe(false);
        expect(isSupportedImportFile(new File([''], 'statement'))).toBe(false);
        expect(isSupportedImportFile(null)).toBe(false);
    });
});

describe('unsupportedFileReason', () => {
    it('names the format the file actually has', () => {
        expect(unsupportedFileReason('statement.pdf')).toBe(
            'PDF is not supported',
        );
    });

    it('says so when the file has no format at all', () => {
        expect(unsupportedFileReason('statement')).toBe(
            'That file has no format we recognise',
        );
    });
});

describe('parseImportFile', () => {
    it('reads the rows and guesses the mapping and date format', async () => {
        const parsed = await parseImportFile(
            csvFile([
                'Fecha,Concepto,Importe,Moneda',
                '2026-06-02,Internet,-10.50,EUR',
                '',
                '2026-06-03,Groceries,-25,USD',
            ]),
        );

        expect(parsed.headers).toEqual([
            'Fecha',
            'Concepto',
            'Importe',
            'Moneda',
        ]);
        expect(parsed.rows).toHaveLength(2);
        expect(parsed.rowNumbers).toEqual([2, 4]);
        expect(parsed.mapping).toMatchObject({
            transaction_date: 'Fecha',
            description: 'Concepto',
            amount: 'Importe',
            currency: 'Moneda',
        });
        expect(parsed.dateFormat).toBe(DateFormat.YearMonthDay);
        expect(parsed.dateFormatDetected).toBe(true);
        expect(parsed.dateFormatAmbiguous).toBe(false);
        expect(parsed.columnOptions.map((option) => option.value)).toEqual(
            parsed.headers,
        );
    });

    it('flags dates that read more than one way, preferring the locale', async () => {
        const parsed = await parseImportFile(
            csvFile(['Date,Description,Amount', '02/06/2026,Internet,-10']),
            'en-GB',
        );

        expect(parsed.dateFormat).toBe(DateFormat.DayMonthYear);
        expect(parsed.dateFormatAmbiguous).toBe(true);
        expect(parsed.dateFormatDetected).toBe(false);
    });

    it('maps a type column and pre-ticks the values that mean an expense', async () => {
        const parsed = await parseImportFile(
            csvFile([
                'Fecha,Concepto,Importe,Tipo',
                '2026-06-02,Internet,10.50,Gasto',
                '2026-06-03,Salary,1200,Ingreso',
            ]),
        );

        expect(parsed.mapping.transaction_type).toBe('Tipo');
        expect(parsed.mapping.expense_types).toEqual(['Gasto']);
    });

    it('says whether the file has a header row', async () => {
        const withHeaders = await parseImportFile(
            csvFile(['Fecha,Concepto,Importe', '01/12/2025,Internet,-10.50']),
        );
        const headerless = await parseImportFile(
            csvFile([
                '01/12/2025,MERCADONA VALENCIA,-45.20',
                '02/12/2025,NETFLIX.COM,-12.99',
            ]),
        );

        expect(withHeaders.hasHeaderRow).toBe(true);
        expect(headerless.headers).toContain('MERCADONA VALENCIA');
        expect(headerless.hasHeaderRow).toBe(false);
    });

    it('reads accented headers of a UTF-8 CSV without a byte order mark', async () => {
        const parsed = await parseImportFile(
            csvFile([
                'Fecha,Descripción,Cantidad,Tipo de transacción',
                '2026-06-02,Panadería,10.50,Gasto',
            ]),
        );

        expect(parsed.mapping).toMatchObject({
            description: 'Descripción',
            transaction_type: 'Tipo de transacción',
            expense_types: ['Gasto'],
        });
        expect(parsed.rows[0]['Descripción']).toBe('Panadería');
    });
});

const ACCOUNT_ID = '00000000-0000-0000-0000-000000000001';

function parsedFile(): ParsedImportFile {
    return {
        file: new File([''], 'money-pro.csv'),
        rows: [],
        rowNumbers: [],
        headers: ['Fecha', 'Descripción', 'Cantidad', 'Tipo'],
        hasHeaderRow: true,
        columnOptions: [],
        mapping: {
            transaction_date: 'Fecha',
            description: 'Descripción',
            amount: 'Cantidad',
            currency: null,
            balance: null,
            creditor_name: null,
            debtor_name: null,
            transaction_type: 'Tipo',
            expense_types: ['Gasto'],
        },
        dateFormat: DateFormat.DayMonthYear,
        dateFormatDetected: true,
        dateFormatAmbiguous: false,
    };
}

describe('applyStoredImportConfig with a type column', () => {
    beforeEach(() => {
        vi.mocked(loadImportConfig).mockReset();
    });

    it('applies the stored expense values, which are not columns of the file', async () => {
        vi.mocked(loadImportConfig).mockResolvedValue({
            columnMapping: {
                ...parsedFile().mapping,
                expense_types: ['Gasto', 'Ajuste de saldo'],
            },
            dateFormat: DateFormat.DayMonthYear,
        });

        const applied = await applyStoredImportConfig(parsedFile(), ACCOUNT_ID);

        expect(applied?.mapping.transaction_type).toBe('Tipo');
        expect(applied?.mapping.expense_types).toEqual([
            'Gasto',
            'Ajuste de saldo',
        ]);
    });

    it('keeps the detected type column under a layout saved before it existed', async () => {
        vi.mocked(loadImportConfig).mockResolvedValue({
            columnMapping: {
                transaction_date: 'Fecha',
                description: 'Descripción',
                amount: 'Cantidad',
                currency: null,
                balance: null,
                creditor_name: null,
                debtor_name: null,
            },
            dateFormat: DateFormat.DayMonthYear,
        });

        const applied = await applyStoredImportConfig(parsedFile(), ACCOUNT_ID);

        expect(applied?.mapping.transaction_type).toBe('Tipo');
        expect(applied?.mapping.expense_types).toEqual(['Gasto']);
    });

    it('ignores a stored layout whose type column this file lacks', async () => {
        vi.mocked(loadImportConfig).mockResolvedValue({
            columnMapping: {
                ...parsedFile().mapping,
                transaction_type: 'Movement type',
            },
            dateFormat: DateFormat.DayMonthYear,
        });

        expect(
            await applyStoredImportConfig(parsedFile(), ACCOUNT_ID),
        ).toBeNull();
    });

    it('applies a stored layout whose type column was set back to none', async () => {
        vi.mocked(loadImportConfig).mockResolvedValue({
            columnMapping: {
                ...parsedFile().mapping,
                creditor_name: '',
                transaction_type: '',
                expense_types: [],
            },
            dateFormat: DateFormat.DayMonthYear,
        });

        const applied = await applyStoredImportConfig(parsedFile(), ACCOUNT_ID);

        expect(applied?.mapping.transaction_type).toBe('');
        expect(applied?.mapping.expense_types).toEqual([]);
    });

    it('takes creditor and debtor from detection under a layout that has no such keys', async () => {
        const parsed: ParsedImportFile = {
            ...parsedFile(),
            headers: [...parsedFile().headers, 'Beneficiario', 'Ordenante'],
            mapping: {
                ...parsedFile().mapping,
                creditor_name: 'Beneficiario',
                debtor_name: 'Ordenante',
            },
        };
        // A layout saved without the counterparty keys at all.
        vi.mocked(loadImportConfig).mockResolvedValue({
            columnMapping: {
                transaction_date: 'Fecha',
                description: 'Descripción',
                amount: 'Cantidad',
                currency: null,
                balance: null,
                transaction_type: 'Tipo',
                expense_types: ['Gasto'],
            } as ColumnMapping,
            dateFormat: DateFormat.DayMonthYear,
        });

        const applied = await applyStoredImportConfig(parsed, ACCOUNT_ID);

        expect(applied?.mapping).toMatchObject({
            transaction_date: 'Fecha',
            amount: 'Cantidad',
            creditor_name: 'Beneficiario',
            debtor_name: 'Ordenante',
        });
    });

    it('keeps the format question open when the dates are ambiguous', async () => {
        vi.mocked(loadImportConfig).mockResolvedValue({
            columnMapping: parsedFile().mapping,
            dateFormat: DateFormat.MonthDayYear,
        });

        const applied = await applyStoredImportConfig(
            { ...parsedFile(), dateFormatAmbiguous: true },
            ACCOUNT_ID,
        );

        expect(applied?.dateFormat).toBe(DateFormat.MonthDayYear);
        expect(applied?.dateFormatDetected).toBe(false);
    });

    it('applies nothing when the account has no stored layout', async () => {
        vi.mocked(loadImportConfig).mockResolvedValue(null);

        expect(
            await applyStoredImportConfig(parsedFile(), ACCOUNT_ID),
        ).toBeNull();
    });
});

describe('applyStoredImportConfig with the AI flag', () => {
    it('says the stored layout was the AI suggestion, unchanged', async () => {
        vi.mocked(loadImportConfig).mockResolvedValue({
            columnMapping: parsedFile().mapping,
            dateFormat: DateFormat.DayMonthYear,
            aiSuggested: true,
        });

        expect(
            (await applyStoredImportConfig(parsedFile(), ACCOUNT_ID))
                ?.aiSuggested,
        ).toBe(true);
    });

    it('reads a layout saved before the flag existed as not suggested', async () => {
        vi.mocked(loadImportConfig).mockResolvedValue({
            columnMapping: parsedFile().mapping,
            dateFormat: DateFormat.DayMonthYear,
        });

        expect(
            (await applyStoredImportConfig(parsedFile(), ACCOUNT_ID))
                ?.aiSuggested,
        ).toBe(false);
    });
});

describe('applyTransactionSuggestion', () => {
    const rows = [
        {
            Fecha: '2025-03-01',
            Valor: '15/03/2025',
            Tipo: 'Gasto',
            Clase: 'Af',
        },
        {
            Fecha: '2025-03-02',
            Valor: '16/03/2025',
            Tipo: 'Ingreso',
            Clase: 'Bij',
        },
    ];

    it('reads a newly suggested date column with its own format', () => {
        const next = applyTransactionSuggestion(
            parsedFile(),
            rows,
            { transaction_date: 'Valor' },
            new Set(),
        );

        expect(next.mapping.transaction_date).toBe('Valor');
        expect(next.dateFormat).toBe(DateFormat.DayMonthYear);
        expect(next.dateFormatDetected).toBe(true);
    });

    it('starts the expense values over for a newly suggested type column', () => {
        const next = applyTransactionSuggestion(
            parsedFile(),
            rows,
            { transaction_type: 'Clase' },
            new Set(),
        );

        expect(next.mapping.transaction_type).toBe('Clase');
        expect(next.mapping.expense_types).toEqual(['Af']);
    });

    it('leaves the fields the user picked, and what follows from them, alone', () => {
        const next = applyTransactionSuggestion(
            parsedFile(),
            rows,
            {
                transaction_date: 'Valor',
                transaction_type: 'Clase',
                amount: 'Importe',
            },
            new Set(['transaction_date', 'transaction_type']),
        );

        expect(next.mapping).toMatchObject({
            transaction_date: 'Fecha',
            transaction_type: 'Tipo',
            expense_types: ['Gasto'],
            amount: 'Importe',
        });
        expect(next.dateFormat).toBe(DateFormat.DayMonthYear);
    });

    it('keeps a counterparty off the description the user picked by hand', () => {
        const draft = parsedFile();
        draft.mapping = {
            ...draft.mapping,
            description: ['Concepto', 'Beneficiario'],
            debtor_name: 'Ordenante',
        };

        const next = applyTransactionSuggestion(
            draft,
            rows,
            {
                description: 'Concepto',
                creditor_name: 'Beneficiario',
                debtor_name: 'Beneficiario',
            },
            new Set(['description']),
        );

        expect(next.mapping).toMatchObject({
            description: ['Concepto', 'Beneficiario'],
            creditor_name: null,
            debtor_name: 'Ordenante',
        });
    });
});

describe('importTransactions', () => {
    const create = vi.mocked(transactionSyncService.create);
    const evaluateRules = vi.mocked(evaluateRulesForNewTransaction);
    const fetchMock = vi.fn(async () => new Response('{}'));

    const checking = {
        id: 'account-1',
        name: 'Checking',
        type: 'checking',
        currency_code: 'EUR',
    } as Account;

    const creditCard = { ...checking, type: 'credit_card' } as Account;

    const rule = { id: 'rule-1' } as AutomationRule;

    function row(
        description: string,
        overrides: Partial<ParsedTransaction> = {},
    ): ParsedTransaction {
        return {
            transaction_date: '2026-03-01',
            description,
            amount: -450,
            ...overrides,
        };
    }

    function run(
        rows: ParsedTransaction[],
        overrides: Partial<Parameters<typeof importTransactions>[0]> = {},
    ) {
        return importTransactions({
            account: checking,
            rows,
            categories: [],
            accounts: [checking],
            banks: [],
            automationRules: [],
            ...overrides,
        });
    }

    /** What the sync service was asked to create, in order. */
    function sent(): Record<string, unknown>[] {
        return create.mock.calls.map(
            (call) => call[0] as unknown as Record<string, unknown>,
        );
    }

    beforeEach(() => {
        vi.clearAllMocks();
        create.mockImplementation(
            async (data) => data as Awaited<ReturnType<typeof create>>,
        );
        vi.mocked(getStoredKey).mockReturnValue(null);
        evaluateRules.mockResolvedValue(null);
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('creates every row as a plain imported row in the account currency', async () => {
        const outcome = await run([
            row('Coffee', { creditor_name: 'Bar' }),
            row('Salary', { amount: 250000, debtor_name: 'Employer' }),
        ]);

        expect(sent()).toEqual([
            expect.objectContaining({
                account_id: 'account-1',
                description: 'Coffee',
                description_iv: null,
                amount: -450,
                currency_code: 'EUR',
                category_id: null,
                notes: null,
                notes_iv: null,
                creditor_name: 'Bar',
                debtor_name: null,
                source: 'imported',
                label_ids: undefined,
            }),
            expect.objectContaining({
                description: 'Salary',
                amount: 250000,
                creditor_name: null,
                debtor_name: 'Employer',
            }),
        ]);
        expect(outcome).toEqual({
            imported: [true, true],
            errors: [],
            successCount: 2,
            uncategorizedCount: 2,
        });
    });

    it('keeps going past a failed row and says which rows made it', async () => {
        create.mockImplementation(async (data) =>
            data.description === 'Rent'
                ? Promise.reject(new Error('Server said no'))
                : (data as Awaited<ReturnType<typeof create>>),
        );
        vi.spyOn(console, 'error').mockImplementation(() => {});

        const outcome = await run([
            row('Coffee'),
            row('Rent', { amount: -90000, transaction_date: '2026-03-02' }),
            row('Salary'),
        ]);

        expect(outcome.imported).toEqual([true, false, true]);
        expect(outcome.successCount).toBe(2);
        expect(outcome.errors).toEqual([
            {
                rowNumber: 2,
                transaction: {
                    date: '2026-03-02',
                    description: 'Rent',
                    amount: '-90000',
                },
                error: 'Server said no',
            },
        ]);
    });

    it('numbers a failed row by its line in the file when it is given', async () => {
        create.mockRejectedValue('not an error');
        vi.spyOn(console, 'error').mockImplementation(() => {});

        const outcome = await run([row('Coffee'), row('Rent')], {
            rowNumbers: [4, 7],
        });

        expect(outcome.errors.map((error) => error.rowNumber)).toEqual([4, 7]);
        expect(outcome.errors[0].error).toBe('Unknown error');
    });

    // Console output lands in Sentry breadcrumbs, so a failed row is logged
    // by its number and message only: never its description or amount, nor
    // the raw error, whose request config carries the row it sent.
    it('logs a failed row without the row or the request it sent', async () => {
        const consoleError = vi
            .spyOn(console, 'error')
            .mockImplementation(() => {});
        create.mockImplementation(async (data) =>
            Promise.reject(
                Object.assign(new Error('Server said no'), {
                    config: { data: JSON.stringify(data) },
                }),
            ),
        );

        await run([row('Rent', { amount: -90000 })]);

        expect(consoleError).toHaveBeenCalledWith(
            'Transaction 1 failed:',
            'Server said no',
        );
        const logged = JSON.stringify(consoleError.mock.calls);
        expect(logged).not.toContain('Rent');
        expect(logged).not.toContain('90000');
    });

    it('creates the rows in batches of twenty and reports progress after each', async () => {
        const onProgress = vi.fn();
        const rows = Array.from({ length: 45 }, (_, index) =>
            row(`Row ${index + 1}`),
        );

        await run(rows, { onProgress });

        expect(onProgress.mock.calls).toEqual([[20], [40], [45]]);
        expect(sent().map((data) => data.description)).toEqual(
            rows.map((one) => one.description),
        );
    });

    it('applies no rule without the encryption key', async () => {
        const outcome = await run([row('Coffee')], {
            automationRules: [rule],
        });

        expect(evaluateRules).not.toHaveBeenCalled();
        expect(outcome.uncategorizedCount).toBe(1);
    });

    it("applies the rules with the user's key, and sends a rule's note decrypted", async () => {
        vi.mocked(getStoredKey).mockReturnValue('stored-key');
        vi.mocked(decrypt).mockResolvedValue('Monthly rent');
        evaluateRules.mockImplementation(async (data) =>
            data.description === 'Rent'
                ? {
                      rule,
                      categoryId: 'category-1',
                      labelIds: ['label-1'],
                      labels: [],
                      note: 'encrypted-note',
                      noteIv: 'note-iv',
                  }
                : null,
        );

        const outcome = await run(
            [row('Rent', { amount: -90000 }), row('Coffee')],
            { automationRules: [rule] },
        );

        expect(evaluateRules).toHaveBeenCalledWith(
            expect.objectContaining({
                description: 'Rent',
                amount: -900,
                account_id: 'account-1',
            }),
            [rule],
            [],
            [checking],
            [],
            expect.anything(),
        );
        expect(decrypt).toHaveBeenCalledWith(
            'encrypted-note',
            expect.anything(),
            'note-iv',
        );
        // Rows of a batch are created in parallel: a row waiting on its rule
        // can go out after the next one.
        const sentFor = (description: string) =>
            sent().find((data) => data.description === description);

        expect(sentFor('Rent')).toMatchObject({
            category_id: 'category-1',
            label_ids: ['label-1'],
            notes: 'Monthly rent',
            notes_iv: null,
        });
        expect(sentFor('Coffee')).toMatchObject({
            category_id: null,
            notes: null,
        });
        expect(outcome.uncategorizedCount).toBe(1);
    });

    it("writes each day's balance the file carried, once per day", async () => {
        await run([
            row('Coffee', { transaction_date: '2026-03-02', balance: 9550 }),
            row('Rent', { transaction_date: '2026-03-02', balance: 10000 }),
            row('Salary', { transaction_date: '2026-03-01', balance: 0 }),
        ]);

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(
            fetchMock.mock.calls.map((call) =>
                JSON.parse(
                    (call as unknown as [string, RequestInit])[1]
                        .body as string,
                ),
            ),
        ).toEqual([
            { balance_date: '2026-03-02', balance: 9550 },
            { balance_date: '2026-03-01', balance: 0 },
        ]);
    });

    it('writes no balance for a credit card', async () => {
        await run(
            [row('Coffee', { transaction_date: '2026-03-02', balance: 9550 })],
            { account: creditCard },
        );

        expect(create).toHaveBeenCalledTimes(1);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it("leaves the rows' balances to a caller that writes them itself", async () => {
        await run(
            [row('Coffee', { transaction_date: '2026-03-02', balance: 9550 })],
            { writeRowBalances: false },
        );

        expect(create).toHaveBeenCalledTimes(1);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it("sends a broker row's own id and currency, and a mapped row neither", async () => {
        await run([
            row('Card payment', { external_id: 'tr-1', currency_code: 'USD' }),
            row('Coffee'),
        ]);

        const [broker, mapped] = sent();

        expect(broker).toMatchObject({
            external_transaction_id: 'tr-1',
            currency_code: 'USD',
        });
        expect(mapped).not.toHaveProperty('external_transaction_id');
        expect(mapped.currency_code).toBe('EUR');
    });
});

describe('storeBalancesInBulk', () => {
    beforeEach(() => {
        axiosPost.mockReset();
    });

    it('sends the balances in requests of at most five thousand days', async () => {
        axiosPost.mockImplementation(
            async (_url: string, body: { balances: unknown[] }) => ({
                data: { written: body.balances.length },
            }),
        );

        const balances = Array.from({ length: 5001 }, (_, day) => ({
            balance_date: `2026-01-${String((day % 28) + 1).padStart(2, '0')}`,
            balance: day,
        }));

        const written = await storeBalancesInBulk(ACCOUNT_ID, balances);

        expect(written).toBe(5001);
        expect(axiosPost).toHaveBeenCalledTimes(2);
        expect(axiosPost.mock.calls[0][0]).toBe(
            `/api/accounts/${ACCOUNT_ID}/balances/bulk`,
        );
        expect(axiosPost.mock.calls[0][1].balances).toHaveLength(5000);
        expect(axiosPost.mock.calls[1][1].balances).toHaveLength(1);
    });

    it('reports what each request wrote, so a failed one keeps the earlier ones counted', async () => {
        axiosPost
            .mockResolvedValueOnce({ data: { written: 4990 } })
            .mockRejectedValueOnce(new Error('boom'));
        const onProgress = vi.fn();

        const balances = Array.from({ length: 5001 }, (_, day) => ({
            balance_date: '2026-01-01',
            balance: day,
        }));

        await expect(
            storeBalancesInBulk(ACCOUNT_ID, balances, onProgress),
        ).rejects.toThrow('boom');
        expect(onProgress).toHaveBeenCalledTimes(1);
        expect(onProgress).toHaveBeenCalledWith(4990, 5000);
    });

    it('sends nothing when there are no balances', async () => {
        expect(await storeBalancesInBulk(ACCOUNT_ID, [])).toBe(0);
        expect(axiosPost).not.toHaveBeenCalled();
    });
});
