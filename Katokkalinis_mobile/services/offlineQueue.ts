/**
 * Offline Queue Service for KatokKalinis Driver App
 * Queues field actions in AsyncStorage when offline and batch-syncs via /api/offline/sync.
 */

import AsyncStorage from "@react-native-async-storage/async-storage";
import { apiRequest, checkApiHealth } from "./api";

const QUEUE_KEY = "katokkalinis_offline_queue";

export type OfflineActionType =
  | "scan_truck_qr"
  | "scan_checkpoint"
  | "capacity_report"
  | "incident_report"
  | "rejection_audit";

export interface OfflineAction {
  idempotency_key: string;
  action_type: OfflineActionType;
  payload: Record<string, unknown>;
  device_id: string;
  created_at: string;
  synced: boolean;
  sync_error?: string;
}

function generateIdempotencyKey(): string {
  const rand = () => Math.floor((1 + Math.random()) * 0x10000).toString(16).substring(1);
  return `${Date.now().toString(36)}-${rand()}-${rand()}-${rand()}`;
}

export async function getQueue(): Promise<OfflineAction[]> {
  try {
    const raw = await AsyncStorage.getItem(QUEUE_KEY);
    return raw ? JSON.parse(raw) : [];
  } catch {
    return [];
  }
}

async function saveQueue(queue: OfflineAction[]): Promise<void> {
  await AsyncStorage.setItem(QUEUE_KEY, JSON.stringify(queue));
}

export async function queueAction(
  actionType: OfflineActionType,
  payload: Record<string, unknown>
): Promise<OfflineAction> {
  const queue = await getQueue();
  const action: OfflineAction = {
    idempotency_key: generateIdempotencyKey(),
    action_type: actionType,
    payload,
    device_id: "driver-mobile",
    created_at: new Date().toISOString(),
    synced: false,
  };
  queue.push(action);
  await saveQueue(queue);
  return action;
}

export async function getPendingCount(): Promise<number> {
  const queue = await getQueue();
  return queue.filter((a) => !a.synced).length;
}

export async function clearSynced(): Promise<void> {
  const queue = await getQueue();
  await saveQueue(queue.filter((a) => !a.synced));
}

export async function isOnline(): Promise<boolean> {
  try {
    const health = await checkApiHealth();
    return health.ok;
  } catch {
    return false;
  }
}

export async function syncAll(
  onProgress?: (synced: number, total: number) => void
): Promise<{ success: number; failed: number; errors: string[] }> {
  const queue = await getQueue();
  const pending = queue.filter((a) => !a.synced);
  if (!pending.length) {
    return { success: 0, failed: 0, errors: [] };
  }

  const online = await isOnline();
  if (!online) {
    return { success: 0, failed: pending.length, errors: ["Device is offline"] };
  }

  let success = 0;
  let failed = 0;
  const errors: string[] = [];

  try {
    const data = await apiRequest("/offline/sync", {
      method: "POST",
      body: JSON.stringify({
        actions: pending.map((a) => ({
          action_type: a.action_type,
          payload: a.payload,
          idempotency_key: a.idempotency_key,
          device_id: a.device_id,
        })),
      }),
    });

    if (data?.success) {
      const syncedKeys = new Set<string>(
        (data.synced || []).map((s: { idempotency_key: string }) => s.idempotency_key)
      );
      const errorMap: Record<string, string> = {};
      for (const err of data.errors || []) {
        errorMap[err.idempotency_key] = err.error || "Sync failed";
      }

      const updated = queue.map((action) => {
        if (!action.synced && syncedKeys.has(action.idempotency_key)) {
          success++;
          return { ...action, synced: true, sync_error: undefined };
        }
        if (!action.synced && errorMap[action.idempotency_key]) {
          failed++;
          errors.push(errorMap[action.idempotency_key]);
          return { ...action, sync_error: errorMap[action.idempotency_key] };
        }
        return action;
      });

      await saveQueue(updated);
    } else {
      failed = pending.length;
      errors.push(data?.message || "Batch sync failed");
    }
  } catch (e: any) {
    failed = pending.length;
    errors.push(e?.message || "Network error during sync");
  }

  onProgress?.(success, pending.length);
  await clearSynced();
  return { success, failed, errors };
}
