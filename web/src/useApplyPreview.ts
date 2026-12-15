import { useState } from 'react';
import { ApiError, applyPreview } from './api';
import type { ApplyResult } from './api';

export function useApplyPreview(previewId: number | null) {
  const [confirming, setConfirming] = useState(false);
  const [applying, setApplying] = useState(false);
  const [applyError, setApplyError] = useState('');
  const [outdated, setOutdated] = useState(false);
  const [applyResult, setApplyResult] = useState<ApplyResult | null>(null);

  function requestApply() {
    setConfirming(true);
  }

  function cancelApply() {
    setConfirming(false);
    setApplyError('');
  }

  function resetApply() {
    setOutdated(false);
    setApplyError('');
    setConfirming(false);
    setApplyResult(null);
  }

  async function onApply(confirmEmptySnapshot = false) {
    if (previewId === null || applying || outdated || applyResult) return;
    setApplying(true);
    setApplyError('');
    try {
      const result = await applyPreview(previewId, confirmEmptySnapshot);
      setApplyResult(result);
      setConfirming(false);
    } catch (error: unknown) {
      if (error instanceof ApiError && error.status === 409 && error.resultStatus === 'outdated') {
        setOutdated(true);
        setConfirming(false);
      } else {
        setApplyError(error instanceof Error ? error.message : 'Could not apply the import.');
      }
    } finally {
      setApplying(false);
    }
  }

  return {
    confirming, applying, applyError, outdated, applyResult,
    requestApply, cancelApply, resetApply, onApply,
  };
}
