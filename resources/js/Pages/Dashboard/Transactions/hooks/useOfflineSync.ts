import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import toast from "react-hot-toast";
import { syncOfflineTransactions } from "@/Services/transactions";
import { useTranslation } from "react-i18next";
import {
    getPendingTransactions,
    getPendingCount,
    getQueueRecords,
    updatePendingTransaction,
    removePendingTransaction,
    retryQueueRecord,
    discardQueueRecord,
    overrideQueueData,
    backoffDelayMs,
    canAutoRetry,
    chunkOfflineQueue,
    withOfflineSaleContext,
    OFFLINE_MAX_ATTEMPTS,
} from "@/Utils/offlineDb";

/**
 * Offline sync orchestration for the POS.
 *
 * Owns the queue state (records, status counts, last-sync timestamp) so the
 * UI can render an observability card, and exposes the interventions:
 * retry a failed record, resolve a conflict (keep server / override qty /
 * discard), and force a flush. Auto-retry follows exponential backoff
 * (see `backoffDelayMs`) and stops at `OFFLINE_MAX_ATTEMPTS`.
 */
export default function useOfflineSync(offlineScopeKey) {
    const { t } = useTranslation();
    const [pendingSyncCount, setPendingSyncCount] = useState(0);
    const [queueRecords, setQueueRecords] = useState([]);
    const [lastSyncedAt, setLastSyncedAt] = useState(null);
    const flushPromiseRef = useRef(null);
    const retryTimerRef = useRef(null);

    const refresh = useCallback(async () => {
        try {
            const [records, count] = await Promise.all([
                getQueueRecords(offlineScopeKey),
                getPendingCount(offlineScopeKey),
            ]);
            setQueueRecords(records);
            setPendingSyncCount(count);
        } catch {
            // IndexedDB unavailable (private mode, etc.)
        }
    }, [offlineScopeKey]);

    const flushPendingTransactions = useCallback(async () => {
        if (!navigator.onLine) return;
        if (flushPromiseRef.current) return flushPromiseRef.current;

        flushPromiseRef.current = (async () => {
            const pending = await getPendingTransactions(offlineScopeKey);

            // Only records that are not exhausted and past their backoff
            // window are sent automatically; the rest wait for manual retry.
            const sendable = pending.filter(
                (row) =>
                    ["pending", "failed"].includes(row.status) &&
                    canAutoRetry(row)
            );

            if (sendable.length === 0) {
                await refresh();

                return;
            }

            // Server accepts at most 50 per request: flush larger queues
            // in sequential chunks. A transport failure stops the flush so
            // later chunks do not burn retry attempts while unreachable.
            let synced = 0;
            let lastSuccessAt = null;

            for (const chunk of chunkOfflineQueue(sendable)) {
                const attemptAt = new Date().toISOString();
                await Promise.all(
                    chunk.map((row) =>
                        updatePendingTransaction(row.id, {
                            status: "syncing",
                            attempts: (row.attempts ?? 0) + 1,
                            last_attempt_at: attemptAt,
                            next_attempt_at: new Date(
                                Date.now() +
                                    backoffDelayMs((row.attempts ?? 0) + 1)
                            ).toISOString(),
                        })
                    )
                );

                let data;
                try {
                    ({ data } = await syncOfflineTransactions(
                        chunk.map((row) => ({
                            ...withOfflineSaleContext(row, offlineScopeKey),
                            queue_id: row.id,
                        }))
                    ));
                } catch (error) {
                    // Axios-style error: response.data.message carries the server reason.
                    const requestError = error as {
                        response?: { data?: { message?: string } };
                    };
                    const reason =
                        requestError.response?.data?.message ||
                        t("transactions.serverUnavailableRetry");
                    await Promise.all(
                        chunk.map((row) =>
                            updatePendingTransaction(row.id, {
                                status: "failed",
                                last_error: reason,
                                last_attempt_at: new Date().toISOString(),
                                next_attempt_at: new Date(
                                    Date.now() +
                                        backoffDelayMs(
                                            (row.attempts ?? 0) + 1
                                        )
                                ).toISOString(),
                            })
                        )
                    );
                    break;
                }

                const results = data?.data?.results || [];
                const resultsByUuid = new Map(
                    results
                        .filter((result) => result?.client_uuid)
                        .map((result) => [result.client_uuid, result])
                );

                for (let i = 0; i < chunk.length; i++) {
                    const row = chunk[i];
                    const result =
                        resultsByUuid.get(row.data?.client_uuid ?? row.client_uuid) ??
                        results[i];
                    const now = new Date().toISOString();

                    if (!result) {
                        await updatePendingTransaction(row.id, {
                            status: "failed",
                            last_error: t("transactions.incompleteSyncResult"),
                            last_attempt_at: now,
                            next_attempt_at: new Date(
                                Date.now() + backoffDelayMs((row.attempts ?? 0) + 1)
                            ).toISOString(),
                        });
                        continue;
                    }

                    if (
                        ["synced", "pending_approval", "duplicate"].includes(
                            result.status
                        )
                    ) {
                        await updatePendingTransaction(row.id, {
                            status:
                                result.status === "pending_approval"
                                    ? "synced"
                                    : result.status,
                            synced_at: now,
                            last_attempt_at: now,
                            last_error: null,
                            next_attempt_at: null,
                        });
                        await removePendingTransaction(row.id);
                        synced++;
                        lastSuccessAt = now;
                    } else {
                        // Payment mismatch is deterministic (collected amount
                        // vs server total): stop auto-retrying, keep the
                        // record for explicit adjustment + manual retry.
                        const paymentMismatch = result.code === "payment_mismatch";
                        await updatePendingTransaction(row.id, {
                            status: result.status === "conflict" ? "conflict" : "failed",
                            attempts: paymentMismatch
                                ? OFFLINE_MAX_ATTEMPTS
                                : (row.attempts ?? 0) + 1,
                            last_error: result.reason || t("transactions.unknownError"),
                            last_attempt_at: now,
                            next_attempt_at: paymentMismatch
                                ? null
                                : new Date(
                                      Date.now() + backoffDelayMs((row.attempts ?? 0) + 1)
                                  ).toISOString(),
                        });
                        toast.error(
                            t("transactions.syncFailed", {
                                message: result.reason || t("transactions.unknownError"),
                            })
                        );
                    }
                }
            }

            if (synced > 0) {
                setLastSyncedAt(lastSuccessAt);
                toast.success(
                    t("transactions.syncSuccess", { count: synced }),
                    { duration: 2500 }
                );
                router.reload({ only: ["carts", "carts_total"] });
            }

            await refresh();
        })().finally(() => {
            flushPromiseRef.current = null;
        });

        return flushPromiseRef.current;
    }, [offlineScopeKey, refresh, t]);

    const retryRecord = useCallback(
        async (id) => {
            await retryQueueRecord(id);
            await refresh();
            await flushPendingTransactions();
        },
        [refresh, flushPendingTransactions]
    );

    const discardRecord = useCallback(
        async (id) => {
            await discardQueueRecord(id);
            await refresh();
            toast.success(t("transactions.queue.discarded"));
        },
        [refresh, t]
    );

    const overrideRecordQty = useCallback(
        async (id, qty) => {
            const current = (await getQueueRecords(offlineScopeKey)).find(
                (row) => row.id === id
            );
            if (!current) return;

            const data = {
                ...current.data,
                items: (current.data?.items || []).map((item) => ({
                    ...item,
                    qty,
                })),
            };
            await overrideQueueData(id, data);
            await retryQueueRecord(id);
            await refresh();
            await flushPendingTransactions();
            toast.success(t("transactions.queue.qtyOverridden"));
        },
        [offlineScopeKey, refresh, flushPendingTransactions, t]
    );

    useEffect(() => {
        refresh();

        if (navigator.onLine) {
            flushPendingTransactions().catch(() => {});
        }
    }, [refresh, flushPendingTransactions]);

    useEffect(() => {
        const handleOnline = () => {
            flushPendingTransactions().catch(() => {});
        };

        window.addEventListener("online", handleOnline);

        return () => window.removeEventListener("online", handleOnline);
    }, [flushPendingTransactions]);

    // Schedule the next automatic retry for records still inside their
    // backoff window, so a queued sale does not wait for a manual refresh.
    useEffect(() => {
        clearTimeout(retryTimerRef.current);
        retryTimerRef.current = null;

        if (!navigator.onLine) return;

        const pendingAt = queueRecords
            // Exhausted records (incl. payment mismatches) wait for manual
            // retry; scheduling them would spin the flush loop.
            .filter(
                (row) =>
                    ["pending", "failed"].includes(row.status) &&
                    (row.attempts ?? 0) < OFFLINE_MAX_ATTEMPTS
            )
            .map((row) => {
                const next = Date.parse(row.next_attempt_at || "");

                return Number.isFinite(next) ? next : Date.now();
            });

        if (pendingAt.length === 0) return;

        const delay = Math.max(...pendingAt.map((at) => at - Date.now()));

        if (delay <= 0) {
            flushPendingTransactions().catch(() => {});

            return;
        }

        retryTimerRef.current = setTimeout(() => {
            flushPendingTransactions().catch(() => {});
        }, delay);

        return () => {
            if (retryTimerRef.current) clearTimeout(retryTimerRef.current);
        };
    }, [queueRecords, flushPendingTransactions]);

    const queueSummary = useMemo(() => {
        const byStatus = { pending: 0, syncing: 0, failed: 0, conflict: 0 };

        for (const row of queueRecords) {
            if (row.status in byStatus) byStatus[row.status] += 1;
        }

        return {
            pending: byStatus.pending,
            syncing: byStatus.syncing,
            failed: byStatus.failed,
            conflict: byStatus.conflict,
            total: queueRecords.length,
            exhausted: queueRecords.filter(
                (row) => (row.attempts ?? 0) >= OFFLINE_MAX_ATTEMPTS
            ).length,
            lastSyncedAt,
        };
    }, [queueRecords, lastSyncedAt]);

    return {
        pendingSyncCount,
        queueRecords,
        queueSummary,
        lastSyncedAt,
        refreshPendingCount: refresh,
        flushPendingTransactions,
        retryRecord,
        discardRecord,
        overrideRecordQty,
    };
}