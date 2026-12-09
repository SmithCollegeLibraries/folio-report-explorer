import { useQueryClient } from '@tanstack/react-query';
import { removeDashboardWidget, togglePin } from '../api/client';
import { useToast } from '../components/ToastProvider';
import { acrlAccessError } from '../services/acrlAccess';
import { isExplicitlyAllowed } from '../utils/savedQueryPermissions';
import type { DashboardItem } from '../types';

export function getReportWidgetTemplateId(item: DashboardItem): number | undefined {
  return item.source === 'report'
    ? item.query_definition?.widget_template_id as number | undefined
    : undefined;
}

export function canUnpinDashboardItem(item: DashboardItem): boolean {
  return isExplicitlyAllowed(item.canEdit) || Boolean(getReportWidgetTemplateId(item));
}

export function useDashboardUnpin(onRemoved: (id: number) => void) {
  const queryClient = useQueryClient();
  const toast = useToast();

  return async (item: DashboardItem) => {
    const widgetTemplateId = getReportWidgetTemplateId(item);
    try {
      if (widgetTemplateId) await removeDashboardWidget(widgetTemplateId);
      else await togglePin(item.id);
      onRemoved(item.id);
      void queryClient.invalidateQueries({ queryKey: ['pinnedQueries'] });
    } catch (error) {
      if (!widgetTemplateId && acrlAccessError(error)?.status === 403) {
        toast.error('You do not have permission to unpin this saved query.');
        void queryClient.invalidateQueries({ queryKey: ['pinnedQueries'] });
      }
    }
  };
}
