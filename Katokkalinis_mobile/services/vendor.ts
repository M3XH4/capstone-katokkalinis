import { apiRequest } from "./api";

export async function fetchVendorStatus() {
  return apiRequest("/me?role=vendor", { method: "GET" });
}

export interface VendorEvaluation {
  id: number | null;
  grade: string;
  total_score: number;
  hygiene_score: number;
  premises_score: number;
  pest_control_score: number;
  violations_count: number;
  notes: string;
  inspected_at: string;
  inspected_at_formatted: string;
  valid_through: string;
  inspector_name: string;
  status: string;
  decision: string;
  updated_at: string;
  has_pending_change?: boolean;
}

export async function fetchVendorEvaluation(vendorId?: number | string): Promise<{
  success: boolean;
  has_evaluation?: boolean;
  vendor_id?: number;
  evaluation?: VendorEvaluation;
  message?: string;
}> {
  try {
    const endpoint = vendorId ? `/vendor/evaluation?vendor_id=${encodeURIComponent(String(vendorId))}` : "/vendor/evaluation";
    const res = await apiRequest(endpoint, { method: "GET" });
    if (res && res.success) {
      return res;
    }
  } catch (err: any) {
    console.warn("fetchVendorEvaluation error:", err?.message || err);
  }

  return {
    success: false,
    message: "Unable to retrieve vendor evaluation.",
  };
}

export async function fetchViolations() {
  return apiRequest("/violations", { method: "GET" });
}

export async function fetchVendorInspections() {
  return apiRequest("/vendor/inspections", { method: "GET" });
}

