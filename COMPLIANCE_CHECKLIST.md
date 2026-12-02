# KatokKalinis — Capstone Compliance & Revision Checklist

> Cross-referenced against the **KatokKalinis Capstone Manuscript (Nov 2026)** and the **Panel / Adviser Revision Requirements**.
> Work through each phase **one by one**, checking off items after backend + frontend + verification are complete.

---

## Key Gaps Found in Current Codebase (Baseline Audit)
- **Driver Duplication Bug Confirmed**: `TruckController::store` & `update` only validate `exists:users,id` with no uniqueness check — allowing the same driver on multiple trucks (visible even in the manuscript screenshot on p. 118, where *John Driver* is assigned to both `KAL-103` and `ABC-1234`).
- **Driver Registration Duplicate Gaps**: `EmployeeController::store` only checks unique `email`; it does not prevent duplicate `license_number`, `employee_code`, or duplicate driver profiles.
- **Broken Historical Seeder**: `ClenroPileupReportSeeder` fails on `waste_category` (`residential_household` not in MySQL enum), blocking the historical CLENRO dataset (p. 116–117) from seeding.
- **No Dispatch Conflict / Availability Checks**: `CollectionRouteController` does not block overlapping dispatches for the same truck/driver, does not check if a driver is `on_leave`/`inactive`, and does not enforce the **1 Truck = 1 Driver** rule.
- **No First-Class Reschedule Flow**: No dedicated reschedule endpoint/status/reason tracking when a driver is unavailable or a truck breaks down.
- **Historical Data Not Connected to Dispatch Decision**: CLENRO historical volume/tonnage analytics are isolated on `clenro-reports.html` instead of guiding **which barangay needs pickup**, **how many trucks/trips are needed from volume**, and **which truck should pull out**.

---

## Master Compliance Checklist (Execute One by One)

### Phase 1 — Prevent Driver Duplication & System Master Data Updates (Section 1 + Critical Rule)
- [x] **1.1 Enforce Strict 1-Truck = 1-Driver Rule (Backend + DB Integrity)**
  - Reject assigning a `driver_id` in `TruckController::store` / `update` if that driver is already assigned to another truck (return HTTP `422` naming the conflicting truck).
  - Update `EmployeeController::syncTruckAssignment` so assigning a truck already held by another driver is blocked (instead of silently stealing it) unless explicitly unassigned first.
  - Ensure seeders / existing DB rows have zero duplicate `driver_id` entries across `trucks` (enforced with DB unique index `trucks_driver_id_unique`).
- [x] **1.2 Prevent Duplicate Drivers & Strengthen Add Driver (`EmployeeController` + `employees.html`)**
  - Enforce unique `email`, `employee_code`, and `license_number` (DB unique indexes + `EmployeeController` + `AuthController::updateProfile` + case-insensitive duplicate active full-name check).
  - Mark already-assigned trucks clearly and disable them in the `employees.html` truck dropdown and already-assigned drivers in the `trucks.html` driver dropdown; stop `trucks.html` & `users.html` from swallowing HTTP 422 duplicate errors.
- [x] **1.3 Verify Add Barangay & Add Truck (`barangays.html` + `trucks.html`)**
  - Confirm **Add Barangay** supports all CDO barangays (1–40 + expanded named barangays from p. 117 like Lumbia, Carmen, Bulua, etc.), prevents duplicates (DB `barangays_name_unique` + code normalization), and immediately feeds Dispatch/Schedule dropdowns.
  - Ensure **Add Truck** stores structured numeric payload capacity (`capacity_tons`) and crew/manpower count (`crew_size`) + normalizes plate numbers (`KAL 101` vs. `KAL-101`).

### Phase 2 — Fix Historical Data & CLENRO Decision Support Engine (Section 4 & 6)
- [x] **2.1 Fix `ClenroPileupReportSeeder` & Schema Enum Alignment**
  - Fix the `waste_category` / `root_cause` schema mismatch so `ClenroPileupReportSeeder` seeds cleanly with all historical CDO barangay data (matching manuscript pp. 116–117), and fix the `c/**` runtime crash in `frontend/js/clenro-historical-data.js`.
- [x] **2.2 Historical-Data-Driven Dispatch Recommendations API**
  - Added `GET /api/dispatch/recommendations` (`DispatchDecisionController`) analyzing historical `clenro_pileup_reports`, `collection_logs`, open `reports`, `attendances`, and last collection dates to output:
    1. **Priority Barangays** (ranked by expected waste volume/tonnage, days since last pickup, and open pileup alerts).
    2. **Trucks / Trips Needed from Volume**: `ceil(expected_tons / avg_truck_capacity_tons)`.
    3. **Recommended Truck(s) to Pull Out**: Available trucks (with available assigned drivers) matched to required capacity and operating zone.
    4. **Capacity & Manpower Rate Metrics**: Total available fleet tonnage capacity vs. demand, driver availability rate, and active crew headcount.

### Phase 3 — Unified Manual CLENRO Process: 1 Truck + 1 Driver = 1 Complete Process (Section 2 & 5)
- [x] **3.1 Clean Out Any Remaining Auto-Schedule Artifacts**
  - Confirmed manual CLENRO dispatch is the single source of truth (automated schedules schema removed and legacy keys purged).
- [x] **3.2 Enforce 1-Truck + 1-Driver Pairing & Availability on Dispatch (`CollectionRouteController`)**
  - When creating/updating a dispatch, automatically bind the truck's assigned driver (1:1) and block mismatched pairings unless explicitly marked as a relief/substitute dispatch.
  - Block dispatching a truck that is `maintenance` or `inactive`, or a driver whose status is `on_leave` / `inactive` / `maintenance` or marked `absent` / `on_leave` in Attendance.
  - Allow **same vehicle, different place** across **non-overlapping** time windows (Trip 1 -> Trip 2), while blocking **overlapping** double-bookings for the same truck or same driver on the same date/time window (plus sequential stop order & driver ownership checks in `progress()`).
- [ ] **3.3 Guided 1 → 2 → 3 Dispatch Console UI (`schedule.html` / Dispatch Dashboard)**
  - **Step 1 — Dashboard & Pick Where/When**: Visual priority cards from historical data ("What Barangay needs pickup?") + Date & Time window picker.
  - **Step 2 — Volume Check & Pick Truck + Driver**: Live "Estimated Trucks/Trips Needed from Volume" calculator + visual picker showing only Available Truck+Driver pairs ("What truck needs to pull out?") with capacity & manpower badges.
  - **Step 3 — Dispatch & Complete Process**: One-click Dispatch -> auto-syncs `CollectionRoute`, `CollectionSchedule`, truck status (`on_route`), and pushes notifications to Driver & Barangay Residents -> closes the loop when waste tonnage is logged on completion.

### Phase 4 — End-to-End Tracking, Unavailable Driver & Reschedule Support (Section 3)
- [ ] **4.1 Unavailable Driver Handling & Relief Reassignment** *(Backend API `POST /api/collection-routes/{id}/reassign-driver` + availability checks done; web UI quick-action remaining)*
  - Add quick action to mark a driver **Unavailable / On Leave** (from Attendance/Employees or directly on a scheduled dispatch).
  - Flag affected upcoming dispatches as **Needs Reassignment / Reschedule** and allow assigning an available unassigned relief driver or swapping to another available Truck+Driver pair (preserving 1:1 rule).
- [ ] **4.2 Dedicated Reschedule Workflow** *(Backend API `POST /api/collection-routes/{id}/reschedule` + `rescheduled` status/history + stale schedule cleanup done; web UI modal remaining)*
  - Add `POST /api/collection-routes/{id}/reschedule` (and `rescheduled` status/history tracking with reason: `driver_unavailable`, `truck_breakdown`, `weather_or_road_block`, `operational_adjustment`).
  - Automatically update linked `CollectionSchedule`, log to `ActivityLog`, and notify affected residents & driver.
- [ ] **4.3 Fleet & Pickup Availability Board ("Availability to Pick Up")** *(Backend data in `GET /api/dispatch/recommendations` done; web UI board remaining)*
  - Clear visual status board showing: **Ready to Pull Out (Available Truck + Available Driver)**, **Currently Deployed (Where & When + Next Free Slot for Same Vehicle, Different Place)**, **Pulled Out of Service (Maintenance/Inactive)**, and **Driver Unavailable**.

### Phase 5 — Monitoring, Role Alignment & End-to-End Verification (Section 6 + Capstone Alignment)
- [ ] **5.1 Capacity, Manpower Rate & User Monitoring Widgets**
  - Display live KPIs on the Command Dashboard: **Fleet Capacity Utilization**, **Manpower / Driver Readiness Rate**, **Trips Needed vs. Dispatched**, and **User/Driver Activity**.
- [ ] **5.2 Role Access & Capstone Manuscript Alignment Check**
  - Verify CLENRO Super Admin vs. Barangay Admin permissions (including read-only report resolution per manuscript p. 14, and confirm dispatch permission scope).
  - Verify Mobile App (Driver & Resident) cleanly reflects new dispatches, reschedules, unavailable/reassigned alerts, and completion logging (aligning with manuscript's digital-log focus).
- [ ] **5.3 End-to-End Smoke Test (All 1 Complete Process Steps)**
  - Test full flow: Add Barangay -> Add Driver (test duplicate block) -> Add Truck (test 1-driver-per-truck block) -> View Historical Priority -> Dispatch Step 1-2-3 -> Same Vehicle 2nd Trip (non-overlapping succeeds, overlapping blocked) -> Mark Driver Unavailable & Reschedule -> Driver Completes & Logs Tonnage -> Historical DSS Updates.
