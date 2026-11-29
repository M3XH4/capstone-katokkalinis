import { apiRequest } from "./api";

export type CapacityOption = 50 | 70 | 100;

export interface DssTrip {
  id: number;
  trip_code: string;
  trip_qr_code: string;
  collection_date: string;
  expected_start_time?: string;
  disposal_destination?: string;
  status: string;
  latest_capacity_pct?: CapacityOption | null;
  is_full?: boolean;
  is_delayed?: boolean;
  total_checkpoints?: number;
  scanned_checkpoints?: number;
  progress_percentage?: number;
  truck?: {
    id: number;
    truck_number: string;
    plate_number: string;
    qr_code?: string;
    size?: string;
  };
  barangay?: { id: number; name: string };
  driver?: { id: number; name: string };
  checkpoint_scans?: Array<{
    id: number;
    checkpoint_id: number;
    scanned_at: string;
    status: string;
    delay_minutes: number;
    checkpoint?: { id: number; name: string; purok?: string };
  }>;
  incidents?: Array<{
    id: number;
    category: string;
    description: string;
    reported_at: string;
  }>;
  reassignments?: Array<{
    id: number;
    status: string;
    reason: string;
    backup_truck?: { truck_number: string; plate_number: string };
  }>;
}

export async function getDssTrips(): Promise<DssTrip[]> {
  const res = await apiRequest("/dss/trips");
  return res?.trips || [];
}

export async function getDssTripDetail(id: number) {
  return apiRequest(`/dss/trips/${id}`);
}

export async function scanTruckQr(tripId: number, qrCode: string) {
  return apiRequest(`/dss/trips/${tripId}/scan-truck-qr`, "POST", {
    qr_code: qrCode,
  });
}

export async function scanCheckpointQr(tripId: number, qrCode: string, notes?: string) {
  return apiRequest(`/dss/trips/${tripId}/scan-checkpoint-qr`, "POST", {
    qr_code: qrCode,
    notes,
  });
}

export async function recordTripCapacity(
  tripId: number,
  capacityPercentage: CapacityOption,
  notes?: string
) {
  return apiRequest(`/dss/trips/${tripId}/capacity`, "POST", {
    capacity_percentage: capacityPercentage,
    notes,
  });
}

export async function reportTripIncident(
  tripId: number,
  payload: {
    category:
      | "truck_breakdown"
      | "road_construction"
      | "flooded_street"
      | "driver_emergency"
      | "blocked_road"
      | "other";
    description: string;
    photo_base64?: string;
  }
) {
  return apiRequest(`/dss/trips/${tripId}/incidents`, "POST", payload);
}

export async function submitDisposal(payload: {
  trip_qr_code: string;
  destination_name?: string;
  gross_weight_kg?: number;
  tare_weight_kg?: number;
  net_weight_kg?: number;
  status?: "verified" | "exception";
  exception_reason?: string;
  remarks?: string;
}) {
  return apiRequest("/dss/disposals", "POST", payload);
}

export async function getMyDisposalRecords() {
  const res = await apiRequest("/dss/disposals/my-records");
  return res?.records || [];
}

export async function getResidentTimeline(barangayId?: number) {
  const q = barangayId ? `?barangay_id=${barangayId}` : "";
  return apiRequest(`/dss/resident-timeline${q}`);
}
