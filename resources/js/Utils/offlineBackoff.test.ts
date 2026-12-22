import { describe, expect, it, vi } from "vitest";

// offlineDb opens the IndexedDB store at module load; stub idb so the pure
// backoff helpers can be imported in the default node test environment.
vi.mock("idb", () => ({
    openDB: vi.fn(() => Promise.resolve({})),
}));

import {
    backoffDelayMs,
    canAutoRetry,
    chunkOfflineQueue,
    salespersonIdFromScopeKey,
    warehouseIdFromScopeKey,
    withOfflineSaleContext,
    OFFLINE_MAX_ATTEMPTS,
    OFFLINE_SYNC_BATCH_SIZE,
} from "@/Utils/offlineDb";

describe("offline backoff", () => {
    it("is immediate for a record that never failed", () => {
        expect(backoffDelayMs(0)).toBe(0);
        expect(backoffDelayMs(-1)).toBe(0);
    });

    it("grows exponentially and caps at 10 minutes", () => {
        expect(backoffDelayMs(1)).toBe(30_000);
        expect(backoffDelayMs(2)).toBe(60_000);
        expect(backoffDelayMs(3)).toBe(120_000);
        expect(backoffDelayMs(4)).toBe(240_000);
        expect(backoffDelayMs(5)).toBe(480_000);
        // 960_000 would exceed the cap.
        expect(backoffDelayMs(6)).toBe(600_000);
        expect(backoffDelayMs(20)).toBe(600_000);
    });

    it("exhausts after OFFLINE_MAX_ATTEMPTS", () => {
        expect(OFFLINE_MAX_ATTEMPTS).toBe(8);
    });

    it("canAutoRetry respects the attempt cap and backoff window", () => {
        const now = 1_000_000;

        // Never failed: eligible.
        expect(canAutoRetry({ attempts: 0 }, now)).toBe(true);
        expect(canAutoRetry({ attempts: 2 }, now)).toBe(true);

        // At the cap: exhausted.
        expect(
            canAutoRetry({ attempts: OFFLINE_MAX_ATTEMPTS, next_attempt_at: null }, now)
        ).toBe(false);

        // Still inside the backoff window.
        expect(
            canAutoRetry(
                { attempts: 2, next_attempt_at: new Date(now + 5_000).toISOString() },
                now
            )
        ).toBe(false);

        // Past the backoff window.
        expect(
            canAutoRetry(
                { attempts: 2, next_attempt_at: new Date(now - 5_000).toISOString() },
                now
            )
        ).toBe(true);

        // No next_attempt_at: eligible even when failed.
        expect(canAutoRetry({ attempts: 1, next_attempt_at: null }, now)).toBe(true);
    });
});
describe("offline sync chunking (queue > 50)", () => {
    it("splits queues into server-sized batches preserving order", () => {
        expect(OFFLINE_SYNC_BATCH_SIZE).toBe(50);

        const rows = Array.from({ length: 120 }, (_, i) => ({ id: i + 1 }));
        const chunks = chunkOfflineQueue(rows);

        expect(chunks.map((chunk) => chunk.length)).toEqual([50, 50, 20]);
        expect(chunks.flat().map((row) => row.id)).toEqual(
            rows.map((row) => row.id)
        );
    });

    it("handles empty, exact-boundary and one-over queues", () => {
        expect(chunkOfflineQueue([])).toEqual([]);
        expect(chunkOfflineQueue(Array(50).fill({}))).toHaveLength(1);
        expect(
            chunkOfflineQueue(Array(51).fill({})).map((chunk) => chunk.length)
        ).toEqual([50, 1]);
    });
});

describe("offline sale context preservation", () => {
    it("parses the warehouse from the scope key", () => {
        expect(warehouseIdFromScopeKey("7:3")).toBe(3);
        expect(warehouseIdFromScopeKey("7:none")).toBeNull();
        expect(warehouseIdFromScopeKey(null)).toBeNull();
    });

    it("parses the salesperson from the scope key", () => {
        expect(salespersonIdFromScopeKey("7:3")).toBe(7);
        expect(salespersonIdFromScopeKey("guest:none")).toBeNull();
        expect(salespersonIdFromScopeKey(null)).toBeNull();
    });

    it("fills warehouse_id, salesperson_id and sold_at for legacy queued rows", () => {
        const data = withOfflineSaleContext(
            {
                data: { client_uuid: "u1" },
                scope_key: "7:3",
                created_at: "2026-12-20T10:00:00.000Z",
            },
            "7:3"
        );

        expect(data.warehouse_id).toBe(3);
        expect(data.salesperson_id).toBe(7);
        expect(data.sold_at).toBe("2026-12-20T10:00:00.000Z");
    });

    it("never overwrites warehouse/shift/salesperson/date already in the payload", () => {
        const data = withOfflineSaleContext(
            {
                data: {
                    warehouse_id: 9,
                    cashier_shift_id: 44,
                    salesperson_id: 12,
                    sold_at: "2026-12-19T09:00:00.000Z",
                },
                scope_key: "7:3",
                created_at: "2026-12-20T10:00:00.000Z",
            },
            "7:3"
        );

        expect(data.warehouse_id).toBe(9);
        expect(data.cashier_shift_id).toBe(44);
        expect(data.salesperson_id).toBe(12);
        expect(data.sold_at).toBe("2026-12-19T09:00:00.000Z");
    });
});
