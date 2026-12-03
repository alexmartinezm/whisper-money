import { DashboardLayoutView } from '@/components/dashboard/widgets/dashboard-layout-view';
import {
    SYSTEM_DASHBOARD_LAYOUT,
    type SystemWidgetId,
} from '@/components/dashboard/widgets/registry';
import { PageHeader } from '@/components/page-header';
import { Button } from '@/components/ui/button';
import {
    EmptyState,
    EmptyStateContent,
    EmptyStateDescription,
    EmptyStateHeader,
    EmptyStateMedia,
    EmptyStateTitle,
} from '@/components/ui/empty-state';
import {
    type DashboardProps,
    type SelectedDashboard,
    type WidgetDefinitionSummary,
} from '@/types/dashboard';
import { __ } from '@/utils/i18n';
import { SafeModeNotice } from '@/widgets/runtime/safe-mode-notice';
import { Check, LayoutGrid, Pencil } from 'lucide-react';
import { type ReactNode, useMemo, useState } from 'react';
import { AddWidgetMenu } from './add-widget-menu';
import { AiDashboardGuideDialog } from './ai-dashboard-guide-dialog';
import { dashboardActions } from './dashboard-actions';
import { DashboardGrid, EditableDashboardGrid } from './dashboard-grid';
import { DashboardNameDialog } from './dashboard-name-dialog';
import { DashboardPicker } from './dashboard-picker';
import {
    missingSystemWidgets,
    missingUserWidgets,
    type PlacedWidget,
    placedWidgets,
} from './grid-layout';
import { systemDashboardName } from './labels';
import { ManageDashboardsDialog } from './manage-dashboards-dialog';
import { useUserWidgetSlots } from './use-user-widget-slots';

interface Props {
    data: DashboardProps;
    /** The page's title and description, drawn as its PageHeader. */
    title: string;
    description: string;
    /** Drawn between the header and the widgets, as on the system dashboard. */
    notice: ReactNode;
}

/**
 * The dashboard page with the user's own dashboards: a picker in the page
 * header's actions, and the selected dashboard drawn on the 12-column grid.
 * The system dashboard keeps its fixed, read-only layout.
 */
export function CustomDashboardsView({
    data,
    title,
    description,
    notice,
}: Props) {
    const { auth } = data;
    const selected = data.selectedDashboard;
    // The CustomDashboards flag already let the user in: there is no plan to
    // check here, only the shared demo account, which cannot write.
    const canManage = !auth.isDemoAccount;
    const canEdit = canManage;

    // Edit mode belongs to one dashboard: opening another one reads it.
    const [editingId, setEditingId] = useState<string | null>(null);
    const [creating, setCreating] = useState(false);
    const [managing, setManaging] = useState(false);
    const [aiGuideOpen, setAiGuideOpen] = useState(false);

    // The list is deferred; until it lands, the one on screen is all we know.
    const dashboards =
        data.dashboards ??
        (selected
            ? [{ id: selected.id, name: selected.name, position: 0 }]
            : []);

    const isEditing = canEdit && selected !== null && editingId === selected.id;
    const placed = useMemo(
        () => placedWidgets(selected?.widgets ?? [], data.userWidgets),
        [selected?.widgets, data.userWidgets],
    );

    return (
        <>
            <PageHeader
                title={title}
                description={description}
                actions={
                    <>
                        {/* An empty dashboard offers its own Add widget button. */}
                        {isEditing && placed.length > 0 && (
                            <AddWidgetMenu
                                available={missingSystemWidgets(placed)}
                                onAdd={(widget) =>
                                    dashboardActions.addWidget(
                                        selected.id,
                                        widget,
                                    )
                                }
                                userWidgets={missingUserWidgets(
                                    placed,
                                    data.widgetDefinitions ?? [],
                                )}
                                onAddUserWidget={(definitionId) =>
                                    dashboardActions.addUserWidget(
                                        selected.id,
                                        definitionId,
                                    )
                                }
                            />
                        )}
                        {canEdit && selected !== null && (
                            <Button
                                variant={isEditing ? 'default' : 'outline'}
                                size="sm"
                                onClick={() =>
                                    setEditingId(isEditing ? null : selected.id)
                                }
                            >
                                {isEditing ? (
                                    <Check className="size-4" />
                                ) : (
                                    <Pencil className="size-4" />
                                )}
                                {isEditing ? __('Done') : __('Edit')}
                            </Button>
                        )}
                        <DashboardPicker
                            dashboards={dashboards}
                            selectedId={selected?.id ?? null}
                            selectedName={
                                selected?.name ?? systemDashboardName()
                            }
                            defaultId={data.defaultDashboardId}
                            canCreate={canEdit}
                            canManage={canManage}
                            isLoading={data.dashboards === undefined}
                            onCreate={() => setCreating(true)}
                            onCreateWithAi={() => setAiGuideOpen(true)}
                            onManage={() => setManaging(true)}
                        />
                    </>
                }
            />

            {notice}

            {selected === null ? (
                <DashboardLayoutView
                    layout={SYSTEM_DASHBOARD_LAYOUT}
                    data={data}
                />
            ) : (
                <UserDashboard
                    dashboard={selected}
                    widgets={placed}
                    data={data}
                    isEditing={isEditing}
                    canEdit={canEdit}
                    onStartEditing={() => setEditingId(selected.id)}
                />
            )}

            <DashboardNameDialog open={creating} onOpenChange={setCreating} />
            <AiDashboardGuideDialog
                open={aiGuideOpen}
                onOpenChange={setAiGuideOpen}
            />
            <ManageDashboardsDialog
                open={managing}
                onOpenChange={setManaging}
                dashboards={dashboards}
                defaultId={data.defaultDashboardId}
                canEdit={canEdit}
            />
        </>
    );
}

function UserDashboard({
    dashboard,
    widgets,
    data,
    isEditing,
    canEdit,
    onStartEditing,
}: {
    dashboard: SelectedDashboard;
    widgets: PlacedWidget[];
    data: DashboardProps;
    isEditing: boolean;
    canEdit: boolean;
    onStartEditing: () => void;
}) {
    const { gate, slots, dialogs } = useUserWidgetSlots({
        dashboard,
        placed: widgets,
        data,
        canEdit,
        isEditing,
    });

    if (widgets.length === 0) {
        return (
            <EmptyDashboard
                canEdit={canEdit}
                userWidgets={data.widgetDefinitions ?? []}
                onAdd={(widget) => {
                    onStartEditing();
                    dashboardActions.addWidget(dashboard.id, widget);
                }}
                onAddUserWidget={(definitionId) => {
                    onStartEditing();
                    dashboardActions.addUserWidget(dashboard.id, definitionId);
                }}
            />
        );
    }

    return (
        <>
            {gate.mode === 'safe' && (
                <SafeModeNotice reason={gate.reason} onExit={gate.exit} />
            )}
            {dialogs}
            {isEditing ? (
                <EditableDashboardGrid
                    widgets={widgets}
                    data={data}
                    userWidgets={slots}
                    onReorder={(ids) =>
                        dashboardActions.reorderWidgets(
                            dashboard.id,
                            withUndrawnPlacements(ids, dashboard),
                        )
                    }
                    onResize={(id, size) =>
                        dashboardActions.resizeWidget(dashboard.id, id, size)
                    }
                    onRemove={(id) =>
                        dashboardActions.removeWidget(dashboard.id, id)
                    }
                />
            ) : (
                <DashboardGrid
                    widgets={widgets}
                    data={data}
                    userWidgets={slots}
                />
            )}
        </>
    );
}

/**
 * The new order with the placements the page does not draw (a widget that
 * is gone) kept after it, so every placement gets a position of its own.
 */
function withUndrawnPlacements(
    ids: string[],
    dashboard: SelectedDashboard,
): string[] {
    const drawn = new Set(ids);

    return [
        ...ids,
        ...[...dashboard.widgets]
            .sort((a, b) => a.position - b.position)
            .map(({ id }) => id)
            .filter((id) => !drawn.has(id)),
    ];
}

function EmptyDashboard({
    canEdit,
    userWidgets,
    onAdd,
    onAddUserWidget,
}: {
    canEdit: boolean;
    userWidgets: WidgetDefinitionSummary[];
    onAdd: (widget: SystemWidgetId) => void;
    onAddUserWidget: (definitionId: string) => void;
}) {
    return (
        <EmptyState>
            <EmptyStateHeader>
                <EmptyStateMedia>
                    <LayoutGrid />
                </EmptyStateMedia>
                <EmptyStateTitle>
                    {__('This dashboard is empty')}
                </EmptyStateTitle>
                {canEdit && (
                    <EmptyStateDescription>
                        {__(
                            'Add the widgets you want to see here, then drag them into place.',
                        )}
                    </EmptyStateDescription>
                )}
            </EmptyStateHeader>
            {canEdit && (
                <EmptyStateContent>
                    <AddWidgetMenu
                        variant="default"
                        available={missingSystemWidgets([])}
                        onAdd={onAdd}
                        userWidgets={userWidgets}
                        onAddUserWidget={onAddUserWidget}
                    />
                </EmptyStateContent>
            )}
        </EmptyState>
    );
}
