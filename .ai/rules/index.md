# Project Rules Index

Before planning or editing, find the row whose globs match the file's path and read that rule file.

| Applies to | Rule file |
| --- | --- |
| app/Console/Commands/AgentDatabaseCommand.php | .ai/rules/agent-db.md |
| app/Http/Controllers/Api/V1/**, app/Http/Requests/Api/V1/**, app/Http/Resources/V1/**, app/Services/SavingsGoals/SavingsGoalIncomeWithholding.php, app/Mcp/**, app/Services/TransactionSplitter.php, routes/ai.php | .ai/rules/api.md |
| app/Services/Banking/*Client.php, app/Services/Banking/{EnableBankingProvider.php,Concerns/TranslatesTransportFailures.php}, app/Services/Banking/EnableBankingProvider.php | .ai/rules/banking.md |
| resources/js/lib/{broker-imports/**,transaction-import.ts}, resources/js/components/transactions/import-step-broker*.tsx | .ai/rules/broker-imports.md |
| {app/Http/Controllers/CashflowController.php,resources/js/**/cashflow/**} | .ai/rules/cashflow.md |
| resources/js/**/*.tsx, resources/css/** | .ai/rules/design-system.md |
| {app/Console/Commands/SendBankReconnect*.php,app/Jobs/Drip/SendBankReconnectEmailJob.php} | .ai/rules/drip.md |
| {app/Http/Controllers/TransactionController.php,app/Http/Requests/UpdateTransactionRequest.php,app/Http/Requests/BulkUpdateTransactionsRequest.php,app/Http/Requests/Concerns/ValidatesTransactionShare.php,app/Features/TransactionShare.php}, app/Http/Middleware/HandleInertiaRequests.php, app/Models/Transaction.php | .ai/rules/features.md |
| {app/**/Forecast/**,app/**/*Forecast*.php,tests/**/Forecast/**} | .ai/rules/forecast.md |
| ** | .ai/rules/general.md |
| app/Jobs/** | .ai/rules/jobs.md |
| resources/js/{**/forecast/**,components/*/forecast-*.tsx,hooks/use-forecast-*.ts,types/forecast*.ts} | .ai/rules/js-forecast.md |
| {routes/settings.php,app/Http/Controllers/Settings/AccountController.php,app/Http/Controllers/AccountController.php,resources/js/pages/Accounts/**,resources/js/components/accounts/**,resources/js/lib/readable-account-name.ts} | .ai/rules/js-lib.md |
| resources/js/** | .ai/rules/js.md |
| app/{Rules/AssignableLabel.php,Services/Labels/**} | .ai/rules/labels.md |
| resources/js/lib/{sentry,failed-navigation-toast,unattended-requests,leave-page}.ts, resources/js/app.tsx | .ai/rules/lib.md |
| app/Http/Middleware/HandleInertiaRequests.php | .ai/rules/middleware.md |
| {app/Models/User.php,config/mail.php} | .ai/rules/models.md |
| {app/Actions/OpenBanking/**,app/Http/Controllers/OpenBanking/**,app/Models/BankingConnection.php} | .ai/rules/open-banking-models.md |
| resources/js/{providers/menu-item-provider.tsx,components/app-sidebar.tsx,components/mobile-more-tab.tsx} | .ai/rules/providers.md |
| {routes/web.php,routes/console.php,app/Features/*.php,app/Mcp/Servers/WhisperMoneyServer.php,app/Enums/SystemWidget.php,resources/js/providers/menu-item-provider.tsx} | .ai/rules/recurring-retired.md |
| app/Services/Cashflow*.php, app/Services/TransactionCsvExporter.php | .ai/rules/services.md |
| {routes/settings.php,app/Http/Requests/Settings/**,app/Http/Controllers/Settings/ProfileController.php,app/Http/Controllers/Settings/ApiTokenController.php,app/Http/Controllers/Settings/McpTokenController.php,app/Providers/AppServiceProvider.php,tests/Feature/Settings/PasswordConfirmedRoutesTest.php} | .ai/rules/settings.md |
| {docker-compose.production.yml,tests/Feature/SupervisorShutdownOrderTest.php,docker/supervisor/**} | .ai/rules/supervisor.md |
| {config/banking.php,app/Support/BankLogo.php} | .ai/rules/support.md |
| tests/** | .ai/rules/tests.md |
| resources/js/pages/transactions/index.tsx, resources/js/components/transactions/transaction-list.tsx, resources/js/components/transactions/transaction-table.tsx, resources/js/components/transactions/transaction-columns.tsx, resources/js/components/transactions/transaction-table-row.tsx, resources/js/components/transactions/transaction-row-dialogs.tsx, resources/js/components/transactions/transaction-delete-dialogs.tsx, resources/js/components/transactions/transaction-remove-labels-dialog.tsx, resources/js/components/transactions/transaction-filter-summary.tsx, resources/js/components/transactions/transaction-list-row.tsx, resources/js/components/transactions/transaction-day-header.tsx, resources/js/components/transactions/transaction-list-skeleton.tsx, resources/js/components/transactions/responsive-transaction-table.tsx, resources/js/hooks/use-transaction-row-editing.ts, resources/js/hooks/use-transaction-bulk-actions.ts, resources/js/hooks/use-in-memory-transaction-source.ts, resources/js/hooks/use-server-transaction-source.ts, resources/js/types/transaction-table-source.ts, resources/js/lib/compact-list-style.ts, resources/js/lib/transaction-day-groups.ts, resources/js/components/transactions/split-transaction-dialog.tsx, resources/js/components/transactions/unsplit-transaction-dialog.tsx, resources/js/components/transactions/split-origin-popover.tsx, resources/js/components/transactions/split-parts-list.tsx, resources/js/lib/transaction-splits.ts, app/Services/TransactionDayTotals.php, app/Services/TransactionFilterSummary.php, resources/js/lib/transaction-share.ts, resources/js/components/transactions/transaction-share-*.tsx, resources/js/components/transactions/bulk-share-select.tsx, resources/js/hooks/use-transaction-share-*.ts, resources/js/hooks/use-format-share-percentage.ts, resources/js/components/dashboard/custom-dashboards/widget-transaction-table.tsx | .ai/rules/transactions-table.md |
| resources/js/{app.tsx,hooks/use-back-closes.ts,hooks/back-closes-test-page.ts,components/shortcuts/shortcut-layer.tsx,components/transactions/edit-transaction-dialog.tsx,components/transactions/split-transaction-dialog.tsx,components/transactions/recurring-charges-panel.tsx} | .ai/rules/transactions.md |
| resources/js/{layouts/settings/layout.tsx,lib/settings-visibility.ts,components/nav-user.tsx,components/user-menu/**} | .ai/rules/user-menu.md |
| resources/js/widgets/** | .ai/rules/widgets.md |
