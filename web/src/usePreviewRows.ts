import { useEffect, useState } from 'react';
import { getRows } from './api';
import type { ActionFilter, ImportSummary, PreviewGroup, PreviewPage } from './api';

export function usePreviewRows(summary: ImportSummary | null, group: PreviewGroup) {
  const [filter, setFilter] = useState<ActionFilter>('all');
  const [page, setPage] = useState(1);
  const [pageData, setPageData] = useState<PreviewPage | null>(null);
  const [rowsLoading, setRowsLoading] = useState(false);
  const [rowsError, setRowsError] = useState('');
  const [retryKey, setRetryKey] = useState(0);

  useEffect(() => {
    if (!summary) return;
    const controller = new AbortController();
    getRows(summary.id, page, filter, controller.signal, group)
      .then((result) => {
        setPageData(result);
        setRowsError('');
      })
      .catch((error: unknown) => {
        if (controller.signal.aborted) return;
        setPageData(null);
        setRowsError(error instanceof Error ? error.message : 'Could not load preview rows.');
      })
      .finally(() => {
        if (!controller.signal.aborted) setRowsLoading(false);
      });
    return () => controller.abort();
  }, [summary, page, filter, retryKey, group]);

  function prepareForPreview() {
    setFilter('all');
    setPage(1);
    setRowsLoading(true);
  }

  function clearRows() {
    setPageData(null);
    setRowsError('');
    setFilter('all');
    setPage(1);
  }

  function changeFilter(next: ActionFilter) {
    if (next === filter && page === 1) return;
    setRowsLoading(true);
    setPageData(null);
    setFilter(next);
    setPage(1);
  }

  function changePage(next: number) {
    setRowsLoading(true);
    setPageData(null);
    setPage(next);
  }

  function retryRows() {
    setRowsLoading(true);
    setRetryKey((value) => value + 1);
  }

  return {
    filter, page, pageData, rowsLoading, rowsError,
    prepareForPreview, clearRows, changeFilter, changePage, retryRows,
  };
}
