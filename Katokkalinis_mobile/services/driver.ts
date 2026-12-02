import AsyncStorage from "@react-native-async-storage/async-storage";
import { apiRequest } from "./api";

export interface BarangayItem {
  id: number;
  number: number;
  name: string;
  code: string;
  city: string;
  latitude: number;
  longitude: number;
  route_number: number;
  route_name: string;
  assigned_truck: string;
  description?: string;
  today_collected_tons?: number;
  today_logs_count?: number;
}

export interface CollectionLogAuditItem {
  id: number;
  action: string;
  user?: { id: number; name: string; email: string };
  old_values?: any;
  new_values?: any;
  reason?: string;
  created_at: string;
}

export interface CollectionLogItem {
  id: number;
  driver_id: number;
  truck_id?: number;
  barangay_id?: number;
  barangay_name: string;
  amount_collected: number;
  unit: string;
  waste_type: string;
  notes?: string;
  photo_url?: string;
  idempotency_key: string;
  is_finalized: boolean;
  finalized_at?: string;
  server_timestamp: string;
  created_at: string;
  updated_at: string;
  driver?: { id: number; name: string; email: string };
  truck?: { id: number; truck_number: string; plate_number: string };
  audits?: CollectionLogAuditItem[];
}

export interface CreateCollectionLogPayload {
  amount_collected: number;
  unit?: string;
  barangay_name: string;
  current_location?: string;
  barangay_id?: number;
  waste_type?: string;
  truck_id?: number;
  plate_number?: string;
  notes?: string;
  photo_url?: string;
}

export interface TypoCorrectionPayload {
  amount_collected?: number;
  waste_type?: string;
  notes?: string;
  barangay_name?: string;
  photo_url?: string;
  reason?: string;
}

/**
 * Generate a unique idempotency key (UUID v4) for network-safe concurrent submissions
 */
export function generateIdempotencyKey(): string {
  return "dlog-" + "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, function (c) {
    const r = (Math.random() * 16) | 0;
    const v = c === "x" ? r : (r & 0x3) | 0x8;
    return v.toString(16);
  }) + "-" + Date.now();
}

/**
 * Fetch list of Barangays 1 through 40 with routes and GPS coordinates in Cagayan de Oro
 */
export async function getBarangays1to40(): Promise<BarangayItem[]> {
  try {
    const res = await apiRequest("/barangays/1-to-40");
    if (res?.data && Array.isArray(res.data)) {
      return res.data;
    }
  } catch (err) {
    console.warn("Unable to load barangays from backend:", err);
  }
  return [];
}

/**
 * Fetch actual collection logs for the authenticated driver
 */
export async function getDriverCollectionLogs(params?: {
  myLogsOnly?: boolean;
  isFinalized?: boolean;
  barangay?: string;
}): Promise<CollectionLogItem[]> {
  const queryParts: string[] = [];
  if (params?.myLogsOnly !== undefined) queryParts.push(`my_logs_only=${params.myLogsOnly ? 1 : 0}`);
  if (params?.isFinalized !== undefined) queryParts.push(`is_finalized=${params.isFinalized ? 1 : 0}`);
  if (params?.barangay) queryParts.push(`barangay=${encodeURIComponent(params.barangay)}`);

  const qs = queryParts.length ? `?${queryParts.join("&")}` : "";

  try {
    const res = await apiRequest(`/driver/collection-logs${qs}`);
    if (res?.data && Array.isArray(res.data)) {
      return res.data;
    }
    return [];
  } catch (e) {
    console.warn("Could not load driver collection logs:", e);
    return [];
  }
}

/**
 * Submit an insert-only collection log with idempotency key
 */
export async function submitCollectionLog(
  payload: CreateCollectionLogPayload,
  idempotencyKey?: string
): Promise<{ success: boolean; data?: CollectionLogItem; message?: string }> {
  const key = idempotencyKey || generateIdempotencyKey();

  const body = {
    ...payload,
    idempotency_key: key,
  };

  try {
    const res = await apiRequest("/driver/collection-logs", {
      method: "POST",
      body: JSON.stringify(body),
    });
    return res;
  } catch (err: any) {
    return { success: false, message: err?.message || "Could not submit collection log." };
  }
}

/**
 * Edit a typographical error before finalization
 */
export async function correctTypoCollectionLog(
  id: number,
  payload: TypoCorrectionPayload
): Promise<{ success: boolean; data?: CollectionLogItem; message?: string }> {
  const res = await apiRequest(`/driver/collection-logs/${id}`, {
    method: "PUT",
    body: JSON.stringify(payload),
  });

  return res;
}

/**
 * Finalize and permanently lock a collection log
 */
export async function finalizeCollectionLog(
  id: number
): Promise<{ success: boolean; data?: CollectionLogItem; message?: string }> {
  const res = await apiRequest(`/driver/collection-logs/${id}/finalize`, {
    method: "POST",
  });

  return res;
}

/**
 * Update assigned truck operating status (available vs on_route)
 * Broadcasts driver route state to the central web dashboard live.
 */
export async function updateDriverTruckStatus(
  status: "available" | "on_route" | "maintenance" | "inactive",
  truckId?: number,
  plateNumber?: string
): Promise<{ success: boolean; message?: string; truck?: any; status?: string; timestamp?: string }> {
  try {
    const res = await apiRequest("/driver/truck-status", {
      method: "POST",
      body: JSON.stringify({ status, truck_id: truckId, plate_number: plateNumber }),
    });
    if (res?.success) return res;
    return { success: false, message: res?.message || "Failed to update truck status." };
  } catch (err: any) {
    console.error("Failed to update truck status:", err);
    return { success: false, message: err?.message };
  }
}

/**
 * Directly update the truck's Current Location inputted by the driver.
 * Syncs immediately with Web Monitor Truck and Analytics Current Route Location.
 */
export async function updateDriverCurrentLocation(
  currentLocation: string,
  truckId?: number,
  plateNumber?: string
): Promise<{
  success: boolean;
  message?: string;
  current_location?: string;
  location_updated_at?: string;
  truck?: any;
}> {
  try {
    const res = await apiRequest("/driver/current-location", {
      method: "POST",
      body: JSON.stringify({
        current_location: currentLocation.trim(),
        truck_id: truckId,
        plate_number: plateNumber,
      }),
    });
    if (res?.success) return res;
    return { success: false, message: res?.message || "Failed to update current location." };
  } catch (err: any) {
    console.error("Failed to update driver current location:", err);
    return { success: false, message: err?.message || "Failed to update current location." };
  }
}

/**
 * Complete full collection for the active truck:
 * Finalizes all unfinalized disposal logs and records all logged waste as the total amount collected.
 */
export async function completeDriverFullCollection(params?: {
  truckId?: number;
  plateNumber?: string;
  currentLocation?: string;
  notes?: string;
}): Promise<{
  success: boolean;
  message?: string;
  finalized_count?: number;
  recorded_run_tons?: number;
  total_weight_collected?: number;
  today_weight_collected?: number;
  current_location?: string;
  truck?: any;
}> {
  try {
    const res = await apiRequest("/driver/complete-collection", {
      method: "POST",
      body: JSON.stringify({
        truck_id: params?.truckId,
        plate_number: params?.plateNumber,
        current_location: params?.currentLocation,
        notes: params?.notes,
      }),
    });
    if (res?.success) return res;
    return { success: false, message: res?.message || "Failed to complete full collection." };
  } catch (err: any) {
    console.error("Failed to complete full collection:", err);
    return { success: false, message: err?.message || "Failed to complete full collection." };
  }
}

/**
 * Fetch current real-time driver & truck fleet statuses from the server
 */
export async function getDriverFleetStatus(): Promise<{
  success: boolean;
  my_truck?: AssignedTruckInfo;
  drivers?: AssignedTruckInfo[];
  message?: string;
}> {
  try {
    const res = await apiRequest("/driver/status");
    if (res?.success) return res;
    return { success: false, message: res?.message };
  } catch (err: any) {
    return { success: false, message: err?.message };
  }
}

export interface TruckLocationPingPayload {
  latitude: number;
  longitude: number;
  speed?: number;
  heading?: number;
  plate_number?: string;
  truck_id?: number;
  status?: "available" | "on_route" | "maintenance" | "inactive";
  notes?: string;
}

/**
 * Record a live location ping for a truck.
 * Automatically synchronizes with Superadmin Dashboard map in real-time.
 */
export async function recordTruckLocation(
  payload: TruckLocationPingPayload
): Promise<{ success: boolean; location?: any; truck?: any; message?: string }> {
  try {
    const res = await apiRequest("/driver/location", {
      method: "POST",
      body: JSON.stringify(payload),
    });
    if (res?.success) return res;
    return { success: false, message: res?.message };
  } catch (err: any) {
    console.error("Failed to record truck location:", err);
    return { success: false, message: err?.message };
  }
}

/**
 * Fetch central live tracking data for all trucks and active routes
 */
export async function getTruckLiveTracking(): Promise<{
  success: boolean;
  trucks?: any[];
  routes?: any[];
  active_on_route?: number;
  total_trucks?: number;
}> {
  try {
    const res = await apiRequest("/trucks/live-tracking");
    if (res?.success) return res;
  } catch (e) {
    console.warn("Could not fetch live truck tracking:", e);
  }

  return { success: false, trucks: [], routes: [] };
}

export interface AssignedTruckInfo {
  truck_id?: number;
  truck_number?: string;
  plate_number?: string;
  truck_type?: string;
  capacity?: string | null;
  capacity_tons?: number | null;
  max_capacity_tons?: number | null;
  current_load_tons?: number | null;
  fill_percentage?: number | null;
  capacity_missing?: boolean;
  operating_zone?: string;
  current_location?: string | null;
  current_location_source?: string | null;
  location_updated_at?: string | null;
  total_weight_collected?: number;
  today_weight_collected?: number;
  pending_logs_count?: number;
  last_collection_total_tons?: number | null;
  last_collection_completed_at?: string | null;
  operating_status?: string;
  contractor_id?: number;
  contractor_name?: string;
  driver_id?: number;
  driver_name?: string;
  driver_email?: string;
  driver_employee_code?: string;
  driver_phone?: string;
  driver_status?: string;
  status_label?: string;
}

export interface AvailableVehicleItem {
  id: number;
  truck_id: number;
  truck_number: string;
  plate_number: string;
  truck_type?: string | null;
  capacity?: string | null;
  capacity_tons?: number | null;
  max_capacity_tons?: number | null;
  current_load_tons?: number | null;
  fill_percentage?: number | null;
  capacity_missing?: boolean;
  status: string;
  operating_zone?: string | null;
  is_assigned_to_me: boolean;
}

/**
 * Fetch available/assignable vehicles for the authenticated driver from the database.
 */
export async function getDriverAvailableVehicles(): Promise<{
  success: boolean;
  vehicles: AvailableVehicleItem[];
  message?: string;
}> {
  try {
    const res = await apiRequest("/driver/vehicles");
    if (res?.success && Array.isArray(res.vehicles)) {
      return { success: true, vehicles: res.vehicles };
    }
    return { success: false, vehicles: [], message: res?.message || "Unable to load vehicles." };
  } catch (err: any) {
    return { success: false, vehicles: [], message: err?.message || "Unable to load vehicles." };
  }
}

/**
 * Assign/select an available vehicle for the authenticated driver via the Laravel API.
 */
export async function selectDriverVehicle(
  truckId: number
): Promise<{ success: boolean; truck?: AssignedTruckInfo; message?: string }> {
  try {
    const res = await apiRequest("/driver/select-vehicle", {
      method: "POST",
      body: JSON.stringify({ truck_id: truckId }),
    });
    if (res?.success) {
      if (res.truck) {
        await AsyncStorage.setItem(ASSIGNED_TRUCK_CACHE_KEY, JSON.stringify(res.truck));
      }
      return res;
    }
    return { success: false, message: res?.message || "Could not select vehicle." };
  } catch (err: any) {
    return { success: false, message: err?.message || "Could not select vehicle." };
  }
}

/**
 * Update the authenticated driver's truck estimated garbage fill level (0-100%).
 * Server computes current_load_tons from the vehicle's database maximum capacity.
 */
export async function updateDriverGarbageCapacity(
  fillPercentage: number,
  truckId?: number
): Promise<{
  success: boolean;
  fill_percentage?: number;
  current_load_tons?: number;
  max_capacity_tons?: number;
  message?: string;
}> {
  try {
    const res = await apiRequest("/driver/garbage-capacity", {
      method: "POST",
      body: JSON.stringify({
        fill_percentage: Math.max(0, Math.min(100, Math.round(fillPercentage))),
        truck_id: truckId,
      }),
    });
    if (res?.success) return res;
    return { success: false, message: res?.message || "Could not update garbage capacity." };
  } catch (err: any) {
    return { success: false, message: err?.message || "Could not update garbage capacity." };
  }
}
const ASSIGNED_TRUCK_CACHE_KEY = "driver_assigned_truck";

/**
 * Resolve and cache the logged-in driver's assigned truck from Monitor Truck backend.
 */
export async function resolveMyAssignedTruck(): Promise<AssignedTruckInfo | null> {
  try {
    const fleetRes: any = await apiRequest("/driver/status");
    const [storedId, storedEmail, storedName] = await Promise.all([
      AsyncStorage.getItem("userId"),
      AsyncStorage.getItem("userEmail"),
      AsyncStorage.getItem("userName"),
    ]);

    const driversList: AssignedTruckInfo[] = Array.isArray(fleetRes?.drivers)
      ? fleetRes.drivers
      : [];

    let matched: AssignedTruckInfo | null = null;
    if (fleetRes?.my_truck && (!storedId || Number(fleetRes.my_truck.driver_id) === Number(storedId))) {
      matched = fleetRes.my_truck;
    }

    if (!matched && driversList.length > 0) {
      matched =
        driversList.find((d) => storedId && Number(d.driver_id) === Number(storedId)) ||
        driversList.find(
          (d) =>
            storedEmail &&
            d.driver_email &&
            d.driver_email.toLowerCase() === storedEmail.toLowerCase()
        ) ||
        driversList.find(
          (d) =>
            storedName &&
            d.driver_name &&
            d.driver_name.toLowerCase() === storedName.toLowerCase()
        ) ||
        fleetRes?.my_truck ||
        null;
    }

    if (matched) {
      await AsyncStorage.setItem(ASSIGNED_TRUCK_CACHE_KEY, JSON.stringify(matched));
      if (matched.driver_name && matched.driver_name !== "Unassigned Driver") {
        await AsyncStorage.setItem("userName", matched.driver_name);
      }
      return matched;
    }
    // Server explicitly returned no assigned truck for this driver -> clear stale cache
    await AsyncStorage.removeItem(ASSIGNED_TRUCK_CACHE_KEY);
    return null;
  } catch (err) {
    console.warn("Falling back to cached assigned truck:", err);
  }

  try {
    const cached = await AsyncStorage.getItem(ASSIGNED_TRUCK_CACHE_KEY);
    if (cached) {
      return JSON.parse(cached);
    }
  } catch { }

  return null;
}

export interface DriverRouteProgressPayload {
  action:
  | "start_route"
  | "complete_stop"
  | "record_waste"
  | "report_issue"
  | "delay_route"
  | "complete_route"
  | "update_status"
  | "add_stop"
  | "update_stop";
  status?: "scheduled" | "ongoing" | "completed" | "delayed";
  stop_order?: number;
  stop_name?: string;
  old_stop_name?: string;
  new_stop_name?: string;
  remove?: boolean;
  duration_minutes?: number;
  completed?: boolean;
  waste_tonnage?: number;
  waste_category?: string;
  unit?: string;
  issue_type?: string;
  issue_description?: string;
  mark_delayed?: boolean;
  driver_id?: number;
}

export interface DriverManualRoutePayload {
  route_name: string;
  truck_id?: number;
  assigned_personnel_id?: number;
  start_location: string;
  end_location: string;
  collection_stops: (string | { name: string; duration_minutes?: number })[];
  collection_date: string;
  start_time: string;
  estimated_duration_minutes?: number;
  status?: "scheduled" | "ongoing" | "completed" | "delayed";
  notes?: string;
}

/**
 * Create a manual collection schedule route directly from the Driver mobile module
 */
export async function createDriverManualRoute(
  payload: DriverManualRoutePayload
): Promise<{ success: boolean; route?: any; message?: string }> {
  try {
    const res = await apiRequest("/driver/collection-routes", {
      method: "POST",
      body: JSON.stringify(payload),
    });
    if (res?.success) return res;
    return { success: false, message: res?.message || "Could not create manual schedule." };
  } catch (err: any) {
    return { success: false, message: err?.message || "Could not create manual schedule." };
  }
}

/**
 * Edit an existing collection route's date, time, locations, district, or stops from Driver mobile module
 */
export async function updateDriverCollectionRoute(
  routeId: number,
  payload: Partial<DriverManualRoutePayload>
): Promise<{ success: boolean; route?: any; message?: string }> {
  try {
    const res = await apiRequest(`/driver/collection-routes/${routeId}`, {
      method: "PUT",
      body: JSON.stringify(payload),
    });
    if (res?.success) return res;
    return { success: false, message: res?.message || "Could not update collection schedule." };
  } catch (err: any) {
    return { success: false, message: err?.message || "Could not update collection schedule." };
  }
}

/**
 * Fetch assigned collection schedules/routes strictly scoped to the authenticated driver.
 */
export async function getDriverAssignedRoutes(params?: {
  driverId?: number;
  truckId?: number;
  plateNumber?: string;
}): Promise<any[]> {
  // Primary: dedicated auth-scoped driver schedules endpoint
  try {
    const res = await apiRequest("/driver/schedules");
    if (res?.success) {
      if (Array.isArray(res.schedules)) return res.schedules;
      if (Array.isArray(res.routes)) return res.routes;
    }
  } catch (e) {
    console.warn("Primary /driver/schedules failed, falling back to filtered /collection-routes:", e);
  }

  // Fallback: filtered /collection-routes (never unfiltered, to prevent cross-driver leaks)
  const qsParts: string[] = [];
  if (params?.driverId) qsParts.push(`driver_id=${encodeURIComponent(String(params.driverId))}`);
  if (params?.truckId) qsParts.push(`truck_id=${encodeURIComponent(String(params.truckId))}`);
  if (params?.plateNumber) qsParts.push(`plate_number=${encodeURIComponent(params.plateNumber)}`);
  if (qsParts.length === 0) return [];

  try {
    const res = await apiRequest(`/collection-routes?${qsParts.join("&")}`);
    if (res?.routes && Array.isArray(res.routes)) {
      return res.routes;
    }
  } catch (e) {
    console.warn("Could not fetch collection routes:", e);
  }

  return [];
}

/**
 * Update driver collection route progress, stop completion, waste tonnage/category, or operational issues
 */
export async function updateDriverRouteProgress(
  routeId: number,
  payload: DriverRouteProgressPayload
): Promise<{ success: boolean; route?: any; message?: string }> {
  try {
    const res = await apiRequest(`/collection-routes/${routeId}/progress`, {
      method: "POST",
      body: JSON.stringify(payload),
    });
    if (res?.success) return res;
    return { success: false, message: res?.message || "Failed to update route progress." };
  } catch (err: any) {
    return { success: false, message: err?.message || "Failed to update route progress." };
  }
}

export async function getDriverAttendance(): Promise<{ success: boolean; today?: any; data?: any[] }> {
  try {
    return await apiRequest("/driver/attendance", { method: "GET" });
  } catch {
    return { success: false, data: [] };
  }
}

export async function checkInDriverAttendance(): Promise<any> {
  return apiRequest("/attendance/check-in", { method: "POST", body: JSON.stringify({}) });
}

export async function checkOutDriverAttendance(): Promise<any> {
  return apiRequest("/attendance/check-out", { method: "POST", body: JSON.stringify({}) });
}
export interface RouteQrScanPayload {
  stage: "depot_departure" | "barangay_arrival" | "disposal_arrival";
  qr_code?: string;
  stop_order?: number;
  stop_name?: string;
  net_weight_tons?: number;
  destination_type?: "sanitary_landfill" | "mrf";
  waste_type?: string;
}

/**
 * Scan Truck Depot QR, Barangay Stop QR, or MRF/Landfill Weighbridge Verification QR.
 */
export async function scanDriverRouteQr(
  routeId: number,
  payload: RouteQrScanPayload
): Promise<{ success: boolean; route?: any; message?: string }> {
  try {
    const res = await apiRequest(`/collection-routes/${routeId}/scan-qr`, {
      method: "POST",
      body: JSON.stringify(payload),
    });
    if (res?.success) return res;
    return { success: false, message: res?.message || "Failed to verify QR scan." };
  } catch (err: any) {
    return { success: false, message: err?.message || "Failed to verify QR scan." };
  }
}

export interface RouteEmergencyPayload {
  emergency_type: "breakdown" | "full_capacity" | "missed_checkpoint";
  current_load_tons?: number;
  notes?: string;
}

/**
 * Escalate a truck breakdown or 100% full-capacity event to the central DSS Emergency Monitoring Queue.
 */
export async function reportDriverRouteEmergency(
  routeId: number,
  payload: RouteEmergencyPayload
): Promise<{ success: boolean; route?: any; message?: string }> {
  try {
    const res = await apiRequest(`/collection-routes/${routeId}/emergency`, {
      method: "POST",
      body: JSON.stringify(payload),
    });
    if (res?.success) return res;
    return { success: false, message: res?.message || "Failed to submit emergency report." };
  } catch (err: any) {
    return { success: false, message: err?.message || "Failed to submit emergency report." };
  }
}



