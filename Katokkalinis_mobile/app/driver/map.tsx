import AsyncStorage from "@react-native-async-storage/async-storage";
import { MaterialCommunityIcons } from "@expo/vector-icons";
import { useRouter } from "expo-router";
import React, { useEffect, useMemo, useState } from "react";
import {
  ActivityIndicator,
  Alert,
  Modal,
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  TouchableOpacity,
  View,
} from "react-native";
import KatokLogo from "../../components/KatokLogo";
import DriverHotbar from "../../components/DriverHotbar";
import LocationDropdownPicker, {
  CDO_DISTRICTS_AND_LOCATIONS,
  LocationOption,
} from "../../components/LocationDropdownPicker";
import TopNotificationBanner from "../../components/TopNotificationBanner";
import { getStoredAuthToken } from "../../services/api";
import {
  AssignedTruckInfo,
  BarangayItem,
  createDriverManualRoute,
  getBarangays1to40,
  getDriverAssignedRoutes,
  reportDriverRouteEmergency,
  resolveMyAssignedTruck,
  scanDriverRouteQr,
  updateDriverCollectionRoute,
  updateDriverCurrentLocation,
  updateDriverRouteProgress,
} from "../../services/driver";

interface DistrictPreset {
  key: string;
  label: string;
  shortLabel: string;
  color: string;
  locations: string[];
}

const DISTRICT_PRESETS: DistrictPreset[] = [
  {
    key: "poblacion_north",
    label: "Poblacion North (Brgy 1–10)",
    shortLabel: "Poblacion 1–10",
    color: "#166534",
    locations: Array.from({ length: 10 }, (_, i) => `Barangay ${i + 1}`),
  },
  {
    key: "poblacion_central",
    label: "Poblacion Central (Brgy 11–20)",
    shortLabel: "Poblacion 11–20",
    color: "#1D4ED8",
    locations: Array.from({ length: 10 }, (_, i) => `Barangay ${i + 11}`),
  },
  {
    key: "poblacion_east",
    label: "Poblacion East (Brgy 21–30)",
    shortLabel: "Poblacion 21–30",
    color: "#0F766E",
    locations: Array.from({ length: 10 }, (_, i) => `Barangay ${i + 21}`),
  },
  {
    key: "poblacion_south",
    label: "Poblacion South (Brgy 31–40)",
    shortLabel: "Poblacion 31–40",
    color: "#6D28D9",
    locations: Array.from({ length: 10 }, (_, i) => `Barangay ${i + 31}`),
  },
  {
    key: "public_markets",
    label: "Public Markets (Cogon & Carmen)",
    shortLabel: "Public Markets",
    color: "#15803D",
    locations: ["Cogon Public Market", "Carmen Public Market"],
  },
];

const WASTE_CATEGORIES = [
  "Biodegradable",
  "Recyclable",
  "Residual",
  "Special Waste",
];

const ISSUE_TYPES = [
  "Blocked Road",
  "Vehicle Breakdown",
  "100% Full Capacity (Need Cycle 2)",
  "Heavy Traffic / Delay",
  "Access Obstruction",
];

const QUICK_START_TIMES = ["07:00", "08:00", "09:00", "13:00", "15:00"];

const CLEARED_STOPS_STORAGE_KEY = "driver_cleared_stops_v1";

function formatTodayYmd(offsetDays = 0): string {
  const d = new Date();
  d.setDate(d.getDate() + offsetDays);
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, "0");
  const day = String(d.getDate()).padStart(2, "0");
  return `${y}-${m}-${day}`;
}

export default function DriverMap() {
  const router = useRouter();
  const [driverUser, setDriverUser] = useState<any>(null);
  const [assignedTruck, setAssignedTruck] = useState<AssignedTruckInfo | null>(null);
  const [assignedRoutes, setAssignedRoutes] = useState<any[]>([]);
  const [selectedAssignedIdx, setSelectedAssignedIdx] = useState(0);
  const [loadingRoutes, setLoadingRoutes] = useState(false);
  const [actionLoading, setActionLoading] = useState(false);

  // Driver Current Location State (No GPS — Direct Click & Manual Input)
  const [currentLocationText, setCurrentLocationText] = useState("");
  const [manualLocationInput, setManualLocationInput] = useState("");
  const [savingCurrentLoc, setSavingCurrentLoc] = useState(false);

  // District / Barangay Sector Explorer State
  const [selectedDistrictKey, setSelectedDistrictKey] = useState<string>("poblacion_north");
  const [barangays, setBarangays] = useState<BarangayItem[]>([]);
  const [clearedStops, setClearedStops] = useState<Record<string, boolean>>({});

  // Stop Waste Logging Modal State
  const [stopModalVisible, setStopModalVisible] = useState(false);
  const [activeStop, setActiveStop] = useState<any>(null);
  const [stopTonnage, setStopTonnage] = useState("1.5");
  const [stopWasteCategory, setStopWasteCategory] = useState("Residual");

  // Add / Edit Barangay Stop Modal State
  const [stopEditorVisible, setStopEditorVisible] = useState(false);
  const [stopEditorMode, setStopEditorMode] = useState<"add" | "edit">("add");
  const [editingStopTarget, setEditingStopTarget] = useState<any>(null);
  const [stopLocationDraft, setStopLocationDraft] = useState("");

  // Manual Schedule & Edit Route Schedule Modal State
  const [scheduleModalVisible, setScheduleModalVisible] = useState(false);
  const [scheduleModalMode, setScheduleModalMode] = useState<"create" | "edit">("create");
  const [schedRouteName, setSchedRouteName] = useState("");
  const [schedDistrictKey, setSchedDistrictKey] = useState("poblacion_north");
  const [schedStartLoc, setSchedStartLoc] = useState("CLENRO Central Depot");
  const [schedEndLoc, setSchedEndLoc] = useState("Pagalungan Sanitary Landfill Facility");
  const [schedDate, setSchedDate] = useState(formatTodayYmd(0));
  const [schedStartTime, setSchedStartTime] = useState("07:00");
  const [schedDurationMins, setSchedDurationMins] = useState("120");
  const [schedStopsList, setSchedStopsList] = useState<string[]>(["Barangay 1", "Barangay 2"]);
  const [schedAddStopDraft, setSchedAddStopDraft] = useState("");
  const [schedNotes, setSchedNotes] = useState("");
  const [savingSchedule, setSavingSchedule] = useState(false);

  // Operational Issue Modal State (Muted Rose-Crimson Palette + Search/Dropdown Combobox)
  const [issueModalVisible, setIssueModalVisible] = useState(false);
  const [issueType, setIssueType] = useState("Blocked Road");
  const [issueLocation, setIssueLocation] = useState("");
  const [issueDescription, setIssueDescription] = useState("");

  // QR Verification & MRF/Landfill Net Weight Modal State
  const [qrModalVisible, setQrModalVisible] = useState(false);
  const [qrStage, setQrStage] = useState<"depot_departure" | "barangay_arrival" | "disposal_arrival">("depot_departure");
  const [qrCodeInput, setQrCodeInput] = useState("");
  const [qrNetWeight, setQrNetWeight] = useState("4.0");
  const [qrDestType, setQrDestType] = useState<"sanitary_landfill" | "mrf">("sanitary_landfill");
  const [qrWasteType, setQrWasteType] = useState("Residual");

  const [banner, setBanner] = useState({
    visible: false,
    title: "",
    message: "",
    type: "truck" as "truck" | "info" | "success" | "warning",
  });

  useEffect(() => {
    (async () => {
      const token = await getStoredAuthToken();
      if (!token) {
        router.replace("/driver/login" as any);
        return;
      }
      initDriverRoutes();
      loadBarangays();
      loadClearedStops();
    })();
  }, []);

  const initDriverRoutes = async () => {
    setLoadingRoutes(true);
    try {
      let user: any = null;
      const rawUser =
        (await AsyncStorage.getItem("katokkalinis_user")) ||
        (await AsyncStorage.getItem("user"));
      if (rawUser) {
        try {
          user = JSON.parse(rawUser);
        } catch {}
      }
      setDriverUser(user);
      const myTruck = await resolveMyAssignedTruck();
      if (myTruck) {
        setAssignedTruck(myTruck);
        if (myTruck.current_location) {
          setCurrentLocationText(myTruck.current_location);
        }
      }
      const routes = await getDriverAssignedRoutes({
        driverId: user?.id ? Number(user.id) : myTruck?.driver_id,
        truckId: myTruck?.truck_id,
        plateNumber: myTruck?.plate_number,
      });
      setAssignedRoutes(routes);
      setSelectedAssignedIdx(0);
    } catch (e) {
      console.warn("Failed to load assigned routes", e);
    } finally {
      setLoadingRoutes(false);
    }
  };

  const refreshAssignedRoutes = async () => {
    setLoadingRoutes(true);
    try {
      const [myTruck, routes] = await Promise.all([
        resolveMyAssignedTruck(),
        getDriverAssignedRoutes({
          driverId: driverUser?.id ? Number(driverUser.id) : assignedTruck?.driver_id,
          truckId: assignedTruck?.truck_id,
          plateNumber: assignedTruck?.plate_number,
        }),
      ]);
      if (myTruck) {
        setAssignedTruck(myTruck);
        if (myTruck.current_location) setCurrentLocationText(myTruck.current_location);
      }
      setAssignedRoutes(routes);
    } catch {}
    setLoadingRoutes(false);
  };

  const loadBarangays = async () => {
    try {
      const data = await getBarangays1to40();
      setBarangays(data);
    } catch (e) {
      console.warn("Failed to load barangays", e);
    }
  };

  const loadClearedStops = async () => {
    try {
      const raw = await AsyncStorage.getItem(CLEARED_STOPS_STORAGE_KEY);
      if (raw) {
        setClearedStops(JSON.parse(raw));
      }
    } catch {}
  };

  const currentAssignedRoute = assignedRoutes[selectedAssignedIdx] || null;
  const activeDistrict =
    DISTRICT_PRESETS.find((d) => d.key === selectedDistrictKey) || DISTRICT_PRESETS[0];

  const routeStopOptions = useMemo<LocationOption[]>(() => {
    const stops = currentAssignedRoute?.collection_stops || [];
    return stops
      .filter((s: any) => s && s.name)
      .map((s: any, idx: number) => ({
        label: String(s.name),
        subtitle: `Stop #${idx + 1} • ${s.status === "completed" ? "Completed" : "Scheduled"}`,
        tag: "ROUTE STOP",
      }));
  }, [currentAssignedRoute]);

  const handleSetCurrentLocation = async (locationName: string, markClearedLocally = false) => {
    const trimmed = locationName.trim();
    if (trimmed.length < 2) {
      Alert.alert("Location Required", "Please select or enter a valid current location.");
      return;
    }

    try {
      setSavingCurrentLoc(true);
      const res = await updateDriverCurrentLocation(
        trimmed,
        assignedTruck?.truck_id,
        assignedTruck?.plate_number
      );
      if (!res?.success) {
        Alert.alert("Update Error", res?.message || "Could not save current location.");
        return;
      }
      setCurrentLocationText(res?.current_location || trimmed);
      setManualLocationInput("");

      if (markClearedLocally) {
        const updated = { ...clearedStops, [trimmed]: true };
        setClearedStops(updated);
        AsyncStorage.setItem(CLEARED_STOPS_STORAGE_KEY, JSON.stringify(updated)).catch(() => {});
      }

      setBanner({
        visible: true,
        title: "Current Location Updated",
        message: `Live location set to "${trimmed}" and synced to Monitor Truck & Analytics.`,
        type: "success",
      });
    } catch (err: any) {
      Alert.alert("Update Error", err?.message || "Could not save current location.");
    } finally {
      setSavingCurrentLoc(false);
    }
  };

  const toggleDistrictStop = async (stopName: string) => {
    const nextDone = !clearedStops[stopName];
    const updated = { ...clearedStops, [stopName]: nextDone };
    setClearedStops(updated);
    AsyncStorage.setItem(CLEARED_STOPS_STORAGE_KEY, JSON.stringify(updated)).catch(() => {});
    if (nextDone) {
      await handleSetCurrentLocation(stopName, false);
    }
  };

  // Start / QR Verification / Complete Route Actions
  const handleStartRoute = async () => {
    if (!currentAssignedRoute) return;
    setActionLoading(true);
    try {
      const qrToken = assignedTruck?.plate_number
        ? `KK-TRK-${assignedTruck.plate_number.replace(/[^A-Za-z0-9]/g, "")}`
        : `KK-ROUTE-${currentAssignedRoute.id}`;
      await scanDriverRouteQr(currentAssignedRoute.id, {
        stage: "depot_departure",
        qr_code: qrToken,
      }).catch(() => {});

      const res = await updateDriverRouteProgress(currentAssignedRoute.id, {
        action: "start_route",
        driver_id: driverUser?.id,
      });
      if (res?.success && res.route) {
        const next = [...assignedRoutes];
        next[selectedAssignedIdx] = res.route;
        setAssignedRoutes(next);
        setBanner({
          visible: true,
          title: "Depot Truck QR Verified • Ongoing",
          message: `${res.route.route_name || "Route"} departed depot (${qrToken}). Progress synced with CLENRO.`,
          type: "success",
        });
      } else {
        Alert.alert("Action Blocked", res?.message || "Could not start this collection route.");
      }
    } finally {
      setActionLoading(false);
    }
  };

  const openQrVerifyModal = (preferredStage?: "depot_departure" | "barangay_arrival" | "disposal_arrival") => {
    if (!currentAssignedRoute) return;
    const stage: "depot_departure" | "barangay_arrival" | "disposal_arrival" = preferredStage || (
      !currentAssignedRoute.depot_qr_verified_at
        ? "depot_departure"
        : Number(currentAssignedRoute.completed_stops_count || 0) < Number(currentAssignedRoute.total_stops_count || 1)
        ? "barangay_arrival"
        : "disposal_arrival"
    );
    setQrStage(stage);
    setQrCodeInput(
      stage === "depot_departure"
        ? `KK-TRK-${assignedTruck?.plate_number || currentAssignedRoute.id}`
        : stage === "barangay_arrival"
        ? `KK-BRGY-${(currentAssignedRoute.collection_stops?.[0]?.name || "STOP").replace(/\s+/g, "").toUpperCase()}`
        : currentAssignedRoute.destination_type === "mrf"
        ? "KK-MRF-DAGONG"
        : "KK-LANDFILL-PAGALUNGAN"
    );
    setQrDestType(currentAssignedRoute.destination_type === "mrf" ? "mrf" : "sanitary_landfill");
    setQrNetWeight(String(currentAssignedRoute.expected_tonnage || "4.0"));
    setQrModalVisible(true);
  };

  const handleSubmitQrVerification = async () => {
    if (!currentAssignedRoute) return;
    const netWeightVal = parseFloat(qrNetWeight);
    if (qrStage === "disposal_arrival" && (!Number.isFinite(netWeightVal) || netWeightVal <= 0)) {
      Alert.alert("Net Weight Required", "Please enter the weighbridge net tonnage (t) to close the trip at MRF/Landfill.");
      return;
    }
    setActionLoading(true);
    try {
      const payload: any = {
        stage: qrStage,
        qr_code: qrCodeInput.trim() || undefined,
      };
      if (qrStage === "disposal_arrival") {
        payload.net_weight_tons = netWeightVal;
        payload.destination_type = qrDestType;
        payload.waste_type = qrWasteType;
      }
      const res = await scanDriverRouteQr(currentAssignedRoute.id, payload);
      if (res?.success && res.route) {
        const next = [...assignedRoutes];
        next[selectedAssignedIdx] = res.route;
        setAssignedRoutes(next);
        setQrModalVisible(false);
        setBanner({
          visible: true,
          title: qrStage === "disposal_arrival" ? "MRF/Landfill Verified & Trip Closed" : "QR Checkpoint Verified",
          message: res.message || "QR checkpoint and tonnage synced to historical DSS records.",
          type: "success",
        });
      } else {
        Alert.alert("Verification Failed", res?.message || "Could not verify QR scan.");
      }
    } finally {
      setActionLoading(false);
    }
  };

  const handleCompleteRoute = async () => {
    if (!currentAssignedRoute) return;
    if (!currentAssignedRoute.disposal_qr_verified_at) {
      openQrVerifyModal("disposal_arrival");
      return;
    }
    setActionLoading(true);
    try {
      const res = await updateDriverRouteProgress(currentAssignedRoute.id, {
        action: "complete_route",
        driver_id: driverUser?.id,
      });
      if (res?.success && res.route) {
        const next = [...assignedRoutes];
        next[selectedAssignedIdx] = res.route;
        setAssignedRoutes(next);
        setBanner({
          visible: true,
          title: "Collection Route Completed",
          message: `${res.route.route_name || "Route"} completed and saved to historical records.`,
          type: "success",
        });
      } else {
        Alert.alert("Action Blocked", res?.message || "Could not complete this collection route.");
      }
    } finally {
      setActionLoading(false);
    }
  };

  // Stop Waste Logging
  const openStopCompletionModal = (stop: any) => {
    setActiveStop(stop);
    setStopTonnage(stop?.waste_tonnage ? String(stop.waste_tonnage) : "1.5");
    setStopWasteCategory(stop?.waste_category || "Residual");
    setStopModalVisible(true);
  };

  const handleConfirmStopWaste = async () => {
    if (!currentAssignedRoute || !activeStop) return;
    setActionLoading(true);
    try {
      const res = await updateDriverRouteProgress(currentAssignedRoute.id, {
        action: "complete_stop",
        stop_order: activeStop.stop_order,
        stop_name: activeStop.name,
        completed: true,
        waste_tonnage: parseFloat(stopTonnage) || 1.2,
        waste_category: stopWasteCategory,
        driver_id: driverUser?.id,
      });
      if (res?.success && res.route) {
        const next = [...assignedRoutes];
        next[selectedAssignedIdx] = res.route;
        setAssignedRoutes(next);
        setCurrentLocationText(activeStop.name);
        setStopModalVisible(false);
        setBanner({
          visible: true,
          title: `Stop Cleared • ${activeStop.name}`,
          message: `Recorded ${stopTonnage}t (${stopWasteCategory}) and updated Current Location.`,
          type: "success",
        });
      }
    } finally {
      setActionLoading(false);
    }
  };

  // Add New Stop or Edit Existing Stop Location
  const openAddStopModal = () => {
    if (!currentAssignedRoute) {
      openCreateManualScheduleModal();
      return;
    }
    setStopEditorMode("add");
    setEditingStopTarget(null);
    setStopLocationDraft("");
    setStopEditorVisible(true);
  };

  const openEditStopModal = (stop: any) => {
    setStopEditorMode("edit");
    setEditingStopTarget(stop);
    setStopLocationDraft(String(stop?.name || ""));
    setStopEditorVisible(true);
  };

  const handleSaveStopEditor = async () => {
    if (!currentAssignedRoute) return;
    const trimmed = stopLocationDraft.trim();
    if (trimmed.length < 2) {
      Alert.alert("Location Required", "Please select or enter a barangay or location name.");
      return;
    }

    setActionLoading(true);
    try {
      const payload =
        stopEditorMode === "add"
          ? {
              action: "add_stop" as const,
              stop_name: trimmed,
              driver_id: driverUser?.id,
            }
          : {
              action: "update_stop" as const,
              stop_order: editingStopTarget?.stop_order,
              old_stop_name: editingStopTarget?.name,
              new_stop_name: trimmed,
              driver_id: driverUser?.id,
            };

      const res = await updateDriverRouteProgress(currentAssignedRoute.id, payload);
      if (res?.success && res.route) {
        const next = [...assignedRoutes];
        next[selectedAssignedIdx] = res.route;
        setAssignedRoutes(next);
        setStopEditorVisible(false);
        setBanner({
          visible: true,
          title: stopEditorMode === "add" ? "Barangay Stop Added" : "Stop Location Updated",
          message:
            stopEditorMode === "add"
              ? `Added "${trimmed}" to ${res.route.route_name || "assigned route"}.`
              : `Changed "${editingStopTarget?.name}" to "${trimmed}".`,
          type: "success",
        });
      } else {
        Alert.alert("Update Failed", res?.message || "Could not update route stops.");
      }
    } finally {
      setActionLoading(false);
    }
  };

  const handleRemoveStop = async () => {
    if (!currentAssignedRoute || !editingStopTarget) return;
    setActionLoading(true);
    try {
      const res = await updateDriverRouteProgress(currentAssignedRoute.id, {
        action: "update_stop",
        stop_order: editingStopTarget.stop_order,
        old_stop_name: editingStopTarget.name,
        remove: true,
        driver_id: driverUser?.id,
      });
      if (res?.success && res.route) {
        const next = [...assignedRoutes];
        next[selectedAssignedIdx] = res.route;
        setAssignedRoutes(next);
        setStopEditorVisible(false);
        setBanner({
          visible: true,
          title: "Stop Removed",
          message: `Removed "${editingStopTarget.name}" from the route.`,
          type: "info",
        });
      } else {
        Alert.alert("Cannot Remove", res?.message || "Route must retain at least one stop.");
      }
    } finally {
      setActionLoading(false);
    }
  };

  // Manual Schedule Creation & Edit Schedule Modal
  const openCreateManualScheduleModal = () => {
    const preset = activeDistrict;
    setScheduleModalMode("create");
    setSchedDistrictKey(preset.key);
    setSchedRouteName(`Manual Run • ${preset.shortLabel}`);
    setSchedStartLoc("CLENRO Central Depot");
    setSchedEndLoc("Pagalungan Sanitary Landfill Facility");
    setSchedDate(formatTodayYmd(0));
    setSchedStartTime("07:00");
    setSchedDurationMins("120");
    setSchedStopsList(preset.locations.slice(0, 3));
    setSchedAddStopDraft("");
    setSchedNotes("");
    setScheduleModalVisible(true);
  };

  const openEditScheduleModal = () => {
    if (!currentAssignedRoute) {
      openCreateManualScheduleModal();
      return;
    }
    setScheduleModalMode("edit");
    setSchedRouteName(currentAssignedRoute.route_name || `Route #${currentAssignedRoute.id}`);
    setSchedStartLoc(currentAssignedRoute.start_location || "CLENRO Central Depot");
    setSchedEndLoc(currentAssignedRoute.end_location || "Pagalungan Sanitary Landfill Facility");
    setSchedDate(currentAssignedRoute.collection_date || formatTodayYmd(0));
    const rawTime = String(currentAssignedRoute.start_time || "07:00").slice(0, 5);
    setSchedStartTime(/^\d{2}:\d{2}$/.test(rawTime) ? rawTime : "07:00");
    setSchedDurationMins(String(currentAssignedRoute.estimated_duration_minutes || 120));
    const existingStops = Array.isArray(currentAssignedRoute.collection_stops)
      ? currentAssignedRoute.collection_stops.map((s: any) => String(s?.name || "")).filter(Boolean)
      : ["Barangay 1", "Barangay 2"];
    setSchedStopsList(existingStops.length > 0 ? existingStops : ["Barangay 1", "Barangay 2"]);
    setSchedAddStopDraft("");
    setSchedNotes(currentAssignedRoute.notes || "");
    setScheduleModalVisible(true);
  };

  const applyDistrictToScheduleForm = (preset: DistrictPreset) => {
    setSchedDistrictKey(preset.key);
    if (scheduleModalMode === "create") {
      setSchedRouteName(`Manual Run • ${preset.shortLabel}`);
    }
    setSchedStopsList(preset.locations.slice(0, 4));
  };

  const handleAddStopToScheduleForm = (stopLabel?: string) => {
    const trimmed = (stopLabel ?? schedAddStopDraft).trim();
    if (!trimmed) return;
    if (!schedStopsList.some((s) => s.toLowerCase() === trimmed.toLowerCase())) {
      setSchedStopsList((prev) => [...prev, trimmed]);
    }
    setSchedAddStopDraft("");
  };

  const handleSaveScheduleModal = async () => {
    if (!schedRouteName.trim()) {
      Alert.alert("Required", "Please enter a route or schedule name.");
      return;
    }
    if (schedStopsList.length === 0) {
      Alert.alert("Required", "Please add at least one barangay or location stop.");
      return;
    }
    if (!/^\d{4}-\d{2}-\d{2}$/.test(schedDate.trim())) {
      Alert.alert("Invalid Date", "Please use YYYY-MM-DD format (e.g. 2026-11-26).");
      return;
    }
    if (!/^([01]\d|2[0-3]):([0-5]\d)$/.test(schedStartTime.trim())) {
      Alert.alert("Invalid Time", "Please use 24-hour HH:MM format (e.g. 07:00 or 14:30).");
      return;
    }

    try {
      setSavingSchedule(true);
      const duration = Math.max(15, parseInt(schedDurationMins, 10) || 120);
      const payload = {
        route_name: schedRouteName.trim(),
        truck_id: assignedTruck?.truck_id,
        assigned_personnel_id: driverUser?.id ? Number(driverUser.id) : assignedTruck?.driver_id,
        start_location: schedStartLoc.trim() || "CLENRO Central Depot",
        end_location: schedEndLoc.trim() || "Pagalungan Sanitary Landfill Facility",
        collection_stops: schedStopsList,
        collection_date: schedDate.trim(),
        start_time: schedStartTime.trim(),
        estimated_duration_minutes: duration,
        status: (scheduleModalMode === "create" ? "scheduled" : currentAssignedRoute?.status || "scheduled") as any,
        notes: schedNotes.trim() || undefined,
      };

      const res =
        scheduleModalMode === "create"
          ? await createDriverManualRoute(payload)
          : await updateDriverCollectionRoute(currentAssignedRoute.id, payload);

      if (res?.success && res.route) {
        if (scheduleModalMode === "create") {
          setAssignedRoutes((prev) => [res.route, ...prev]);
          setSelectedAssignedIdx(0);
        } else {
          const next = [...assignedRoutes];
          next[selectedAssignedIdx] = res.route;
          setAssignedRoutes(next);
        }
        setScheduleModalVisible(false);
        setBanner({
          visible: true,
          title: scheduleModalMode === "create" ? "Manual Schedule Created" : "Schedule Updated",
          message: `${res.route.route_name} (${res.route.collection_date} • ${res.route.start_time_formatted || schedStartTime}) synced.`,
          type: "success",
        });
      } else {
        Alert.alert("Save Failed", res?.message || "Could not save collection schedule.");
      }
    } finally {
      setSavingSchedule(false);
    }
  };

  // Operational Route Issue Reporting (Muted Rose-Crimson Palette + Search/Dropdown)
  const openReportIssueModal = () => {
    setIssueType("Blocked Road");
    setIssueLocation(
      currentLocationText ||
        currentAssignedRoute?.collection_stops?.[0]?.name ||
        currentAssignedRoute?.start_location ||
        "Barangay 1"
    );
    setIssueDescription("");
    setIssueModalVisible(true);
  };

  const handleSubmitIssue = async () => {
    if (!currentAssignedRoute) return;
    if (!issueLocation.trim()) {
      Alert.alert("Location Required", "Please select or search the affected stop or location.");
      return;
    }
    setActionLoading(true);
    try {
      const lowerType = issueType.toLowerCase();
      if (lowerType.includes("breakdown") || lowerType.includes("full capacity")) {
        const emType = lowerType.includes("full capacity") ? "full_capacity" : "breakdown";
        await reportDriverRouteEmergency(currentAssignedRoute.id, {
          emergency_type: emType,
          notes: issueDescription.trim() || `${issueType} reported at ${issueLocation.trim()}.`,
        }).catch(() => {});
      }

      const res = await updateDriverRouteProgress(currentAssignedRoute.id, {
        action: "report_issue",
        issue_type: issueType,
        stop_name: issueLocation.trim(),
        issue_description:
          issueDescription.trim() || `${issueType} reported at ${issueLocation.trim()}.`,
        mark_delayed: true,
        driver_id: driverUser?.id,
      });
      if (res?.success && res.route) {
        const next = [...assignedRoutes];
        next[selectedAssignedIdx] = res.route;
        setAssignedRoutes(next);
        setIssueModalVisible(false);
        setBanner({
          visible: true,
          title: lowerType.includes("full capacity") ? "100% Full Capacity Escalated (DSS Cycle 2 Ready)" : "Operational Issue Reported",
          message: `${issueType} at ${issueLocation.trim()} logged and escalated to CLENRO DSS queue.`,
          type: "warning",
        });
      }
    } finally {
      setActionLoading(false);
    }
  };

  const getStatusBadgeStyle = (status?: string) => {
    const s = String(status || "scheduled").toLowerCase();
    if (s === "completed") {
      return { bg: "#DCFCE7", text: "#166534", label: "Completed" };
    }
    if (s === "ongoing" || s === "in_progress") {
      return { bg: "#DBEAFE", text: "#1E40AF", label: "Ongoing" };
    }
    if (s === "delayed") {
      return { bg: "#FFE4E6", text: "#9F1239", label: "Delayed" };
    }
    return { bg: "#FEF3C7", text: "#92400E", label: "Scheduled" };
  };

  // Interactive Route Trail Stops: prioritize active assigned route stops, fallback to active district stops
  const activeRouteTrailStops: { name: string; status: "completed" | "pending" }[] = useMemo(() => {
    if (
      currentAssignedRoute &&
      Array.isArray(currentAssignedRoute.collection_stops) &&
      currentAssignedRoute.collection_stops.length > 0
    ) {
      return currentAssignedRoute.collection_stops.map((s: any) => ({
        name: String(s?.name || ""),
        status: s?.status === "completed" ? "completed" : "pending",
      }));
    }
    return activeDistrict.locations.map((loc) => ({
      name: loc,
      status: clearedStops[loc] ? "completed" : "pending",
    }));
  }, [currentAssignedRoute, activeDistrict, clearedStops]);

  const districtClearedCount = activeDistrict.locations.filter(
    (loc) => clearedStops[loc] || loc.toLowerCase() === currentLocationText.trim().toLowerCase()
  ).length;

  return (
    <View style={styles.container}>
      <TopNotificationBanner
        visible={banner.visible}
        title={banner.title}
        message={banner.message}
        type={banner.type}
        onDismiss={() => setBanner((prev) => ({ ...prev, visible: false }))}
      />

      {/* 1. TOP HEADER */}
      <View style={styles.topHeader}>
        <View style={styles.headerLeft}>
          <TouchableOpacity
            style={styles.backBtn}
            onPress={() => router.back()}
            hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}
          >
            <MaterialCommunityIcons name="arrow-left" size={24} color="#1E331B" />
          </TouchableOpacity>
          <KatokLogo variant="header" showTagline={false} />
        </View>

        <TouchableOpacity
          style={styles.truckActiveBadge}
          onPress={refreshAssignedRoutes}
          activeOpacity={0.8}
        >
          <MaterialCommunityIcons name="sync" size={14} color="#2E7D32" />
          <Text style={styles.truckActiveText} numberOfLines={1}>
            {currentAssignedRoute?.assigned_vehicle?.plate_number || assignedTruck?.plate_number || "Assigned Truck"} •{" "}
            {assignedTruck?.truck_number || "Assigned Run"}
          </Text>
        </TouchableOpacity>
      </View>

      <ScrollView
        contentContainerStyle={styles.scrollContent}
        showsVerticalScrollIndicator={false}
        keyboardShouldPersistTaps="handled"
      >
        {/* 2. TITLE SECTION */}
        <View style={styles.titleSection}>
          <Text style={styles.pageTitle}>Assigned Collection Routes</Text>
          <Text style={styles.pageSubtitle}>
            Tap your Current Location • Manual &amp; Website Schedules • Editable Stops (Asia/Manila)
          </Text>
        </View>

        {/* 3. LIVE CURRENT LOCATION TRACKER (REPLACES GPS — TAP TO SET CURRENT LOCATION + MANUAL INPUT) */}
        <View style={styles.currentLocCard}>
          <View style={styles.currentLocCardHeader}>
            <View style={{ flexDirection: "row", alignItems: "center", gap: 7, flex: 1 }}>
              <View style={styles.locPulseCircle}>
                <MaterialCommunityIcons name="map-marker-check" size={17} color="#15803D" />
              </View>
              <View style={{ flex: 1 }}>
                <Text style={styles.currentLocTitle}>Current Location Tracker</Text>
                <Text style={styles.currentLocSub}>
                  Tap a stop below or enter your location manually (no GPS needed)
                </Text>
              </View>
            </View>
            <View style={styles.liveLocationPill}>
              <Text style={styles.liveLocationPillText} numberOfLines={1}>
                {currentLocationText || "Not Set"}
              </Text>
            </View>
          </View>

          {/* Clickable Trail: e.g. Barangay 1 (Done) -> Barangay 2 (Done) -> Barangay 3 (Current) */}
          <Text style={styles.trailLabel}>TAP LOCATION TO UPDATE CURRENT POSITION:</Text>
          <View style={styles.trailWrap}>
            {activeRouteTrailStops.map((st, idx) => {
              const isCurrent =
                currentLocationText.trim().toLowerCase() === st.name.trim().toLowerCase();
              const isDone = st.status === "completed" || Boolean(clearedStops[st.name]);
              return (
                <React.Fragment key={`${st.name}-${idx}`}>
                  <TouchableOpacity
                    style={[
                      styles.trailChip,
                      isDone && styles.trailChipDone,
                      isCurrent && styles.trailChipCurrent,
                    ]}
                    activeOpacity={0.82}
                    disabled={savingCurrentLoc}
                    onPress={() => handleSetCurrentLocation(st.name, true)}
                  >
                    <MaterialCommunityIcons
                      name={
                        isCurrent
                          ? "map-marker"
                          : isDone
                          ? "check-circle"
                          : "checkbox-blank-circle-outline"
                      }
                      size={13}
                      color={isCurrent ? "#FFFFFF" : isDone ? "#15803D" : "#64748B"}
                    />
                    <Text
                      style={[
                        styles.trailChipText,
                        isDone && styles.trailChipTextDone,
                        isCurrent && styles.trailChipTextCurrent,
                      ]}
                    >
                      {st.name}
                      {isCurrent ? " (Current)" : isDone ? " (Done)" : ""}
                    </Text>
                  </TouchableOpacity>
                  {idx < activeRouteTrailStops.length - 1 ? (
                    <MaterialCommunityIcons name="arrow-right" size={13} color="#94A3B8" />
                  ) : null}
                </React.Fragment>
              );
            })}
          </View>

          {/* Manual Input for Current Location */}
          <View style={styles.manualLocRow}>
            <View style={{ flex: 1 }}>
              <LocationDropdownPicker
                value={manualLocationInput}
                onChange={(val) => setManualLocationInput(val)}
                currentLocation={currentLocationText}
                extraOptions={routeStopOptions}
                barangays={barangays}
                placeholder="Manual current location (e.g. Barangay 1, Cogon Public Market...)"
              />
            </View>
            <TouchableOpacity
              style={[styles.manualLocSetBtn, savingCurrentLoc && { opacity: 0.65 }]}
              activeOpacity={0.85}
              disabled={savingCurrentLoc}
              onPress={() => handleSetCurrentLocation(manualLocationInput, true)}
            >
              {savingCurrentLoc ? (
                <ActivityIndicator size="small" color="#FFFFFF" />
              ) : (
                <Text style={styles.manualLocSetBtnText}>Set</Text>
              )}
            </TouchableOpacity>
          </View>
        </View>

        {/* 4. WEBSITE-ASSIGNED & MANUAL COLLECTION SCHEDULE CARD */}
        <View style={styles.assignedCard}>
          <View style={styles.assignedCardHeader}>
            <View style={{ flexDirection: "row", alignItems: "center", gap: 6, flex: 1 }}>
              <MaterialCommunityIcons name="routes" size={20} color="#15803D" />
              <Text style={styles.assignedCardTitle}>Collection Schedule</Text>
            </View>
            <View style={{ flexDirection: "row", alignItems: "center", gap: 6 }}>
              <TouchableOpacity
                style={styles.headerMiniBtnPrimary}
                activeOpacity={0.85}
                onPress={openCreateManualScheduleModal}
              >
                <MaterialCommunityIcons name="plus" size={14} color="#FFFFFF" />
                <Text style={styles.headerMiniBtnPrimaryText}>Manual</Text>
              </TouchableOpacity>
              {currentAssignedRoute ? (
                <TouchableOpacity
                  style={styles.headerMiniBtnOutline}
                  activeOpacity={0.85}
                  onPress={openEditScheduleModal}
                >
                  <MaterialCommunityIcons name="pencil-outline" size={13} color="#15803D" />
                  <Text style={styles.headerMiniBtnOutlineText}>Edit</Text>
                </TouchableOpacity>
              ) : null}
            </View>
          </View>

          {/* Route Selector Pills if multiple routes exist */}
          {assignedRoutes.length > 1 && (
            <ScrollView
              horizontal
              showsHorizontalScrollIndicator={false}
              contentContainerStyle={styles.filterPillsRow}
            >
              {assignedRoutes.map((rt, idx) => {
                const isSelected = idx === selectedAssignedIdx;
                return (
                  <TouchableOpacity
                    key={rt.id}
                    style={[
                      styles.routeFilterPill,
                      isSelected && {
                        backgroundColor: "#15803D",
                        borderColor: "#15803D",
                      },
                    ]}
                    onPress={() => setSelectedAssignedIdx(idx)}
                  >
                    <Text
                      style={[
                        styles.routeFilterPillText,
                        isSelected && { color: "#FFFFFF", fontWeight: "800" },
                      ]}
                    >
                      {rt.route_name || `Route #${rt.id}`} ({rt.collection_date})
                    </Text>
                  </TouchableOpacity>
                );
              })}
            </ScrollView>
          )}

          {loadingRoutes ? (
            <View style={{ paddingVertical: 20, alignItems: "center" }}>
              <ActivityIndicator color="#15803D" size="small" />
              <Text style={{ fontSize: 12, color: "#688264", marginTop: 6 }}>
                Syncing assigned routes from CLENRO central database...
              </Text>
            </View>
          ) : currentAssignedRoute ? (
            <>
              {/* Route Title + Status Row */}
              <View style={styles.routeMetaTopRow}>
                <Text style={styles.routeMetaName} numberOfLines={1}>
                  {currentAssignedRoute.route_name || `Route #${currentAssignedRoute.id}`}
                </Text>
                <View
                  style={[
                    styles.statusBadge,
                    { backgroundColor: getStatusBadgeStyle(currentAssignedRoute.status).bg },
                  ]}
                >
                  <Text
                    style={[
                      styles.statusBadgeText,
                      { color: getStatusBadgeStyle(currentAssignedRoute.status).text },
                    ]}
                  >
                    {getStatusBadgeStyle(currentAssignedRoute.status).label}
                  </Text>
                </View>
              </View>

              {/* Start Location & End Location Banner (Tappable to Edit) */}
              <TouchableOpacity
                style={styles.startEndBox}
                activeOpacity={0.85}
                onPress={openEditScheduleModal}
              >
                <View style={styles.startEndRow}>
                  <View style={[styles.endpointDot, { backgroundColor: "#16A34A" }]} />
                  <View style={{ flex: 1 }}>
                    <Text style={styles.endpointLabel}>START LOCATION (TAP TO EDIT)</Text>
                    <Text style={styles.endpointValue}>
                      {currentAssignedRoute.start_location || "CLENRO Central Depot"}
                    </Text>
                  </View>
                </View>
                <View style={styles.endpointConnector} />
                <View style={styles.startEndRow}>
                  <View style={[styles.endpointDot, { backgroundColor: "#9F1239" }]} />
                  <View style={{ flex: 1 }}>
                    <Text style={styles.endpointLabel}>END DESTINATION</Text>
                    <Text style={styles.endpointValue}>
                      {currentAssignedRoute.end_location || "Pagalungan Sanitary Landfill Facility"}
                    </Text>
                  </View>
                </View>
              </TouchableOpacity>

              {/* Editable Date, Starting Time, Travel Duration, & Estimated Arrival */}
              <TouchableOpacity
                style={styles.metricsGrid}
                activeOpacity={0.85}
                onPress={openEditScheduleModal}
              >
                <View style={styles.metricCell}>
                  <Text style={styles.metricLabel}>COLLECTION DATE</Text>
                  <Text style={styles.metricValue}>
                    {currentAssignedRoute.collection_date || "Today"}
                  </Text>
                </View>
                <View style={styles.metricCell}>
                  <Text style={styles.metricLabel}>STARTING TIME</Text>
                  <Text style={styles.metricValue}>
                    {currentAssignedRoute.start_time_formatted || "07:00 AM"}
                  </Text>
                </View>
                <View style={styles.metricCell}>
                  <Text style={styles.metricLabel}>EST. DURATION</Text>
                  <Text style={[styles.metricValue, { color: "#15803D" }]}>
                    {currentAssignedRoute.estimated_duration || "2 hours"}
                  </Text>
                </View>
                <View style={styles.metricCell}>
                  <Text style={styles.metricLabel}>EST. ARRIVAL</Text>
                  <Text style={[styles.metricValue, { color: "#1E40AF" }]}>
                    {currentAssignedRoute.estimated_arrival_formatted || "09:00 AM"}
                  </Text>
                </View>
              </TouchableOpacity>

              {/* Assigned Barangay Collection Stops + Add / Edit Controls */}
              <View style={styles.stopsSectionHeader}>
                <View style={{ flex: 1 }}>
                  <Text style={styles.stopsSubheading}>Assigned Barangay Collection Stops</Text>
                  <Text style={styles.stopsHint}>
                    Tap stop to log waste • Tap pencil to change location
                  </Text>
                </View>
                <TouchableOpacity
                  style={styles.addStopBtn}
                  activeOpacity={0.85}
                  onPress={openAddStopModal}
                >
                  <MaterialCommunityIcons name="map-marker-plus" size={14} color="#15803D" />
                  <Text style={styles.addStopBtnText}>Add Barangay</Text>
                </TouchableOpacity>
              </View>

              <View style={{ gap: 8, marginBottom: 12 }}>
                {(currentAssignedRoute.collection_stops || []).map(
                  (stop: any, sIdx: number) => {
                    const isStopDone = stop.status === "completed";
                    return (
                      <View
                        key={`${stop.name}-${sIdx}`}
                        style={[
                          styles.orderedStopRow,
                          isStopDone && styles.orderedStopRowDone,
                        ]}
                      >
                        <TouchableOpacity
                          style={{ flexDirection: "row", alignItems: "center", gap: 9, flex: 1 }}
                          onPress={() => openStopCompletionModal(stop)}
                          activeOpacity={0.85}
                        >
                          <View
                            style={[
                              styles.stopSeqBadge,
                              isStopDone && { backgroundColor: "#16A34A" },
                            ]}
                          >
                            <Text style={styles.stopSeqText}>{sIdx + 1}</Text>
                          </View>
                          <View style={{ flex: 1 }}>
                            <Text style={styles.orderedStopName}>{stop.name}</Text>
                            <Text style={styles.orderedStopSub}>
                              Est. {stop.arrival_time || "Scheduled"} • {stop.duration_minutes || 20}m
                              {stop.waste_tonnage
                                ? ` • ${stop.waste_tonnage}t (${stop.waste_category || "Residual"})`
                                : ""}
                            </Text>
                          </View>
                        </TouchableOpacity>

                        <View style={{ flexDirection: "row", alignItems: "center", gap: 5 }}>
                          <TouchableOpacity
                            style={styles.stopEditIconBtn}
                            onPress={() => openEditStopModal(stop)}
                            hitSlop={{ top: 6, bottom: 6, left: 6, right: 6 }}
                          >
                            <MaterialCommunityIcons name="pencil-outline" size={15} color="#475569" />
                          </TouchableOpacity>
                          <TouchableOpacity
                            style={[
                              styles.stopActionPill,
                              isStopDone && { backgroundColor: "#DCFCE7" },
                            ]}
                            onPress={() => openStopCompletionModal(stop)}
                          >
                            <MaterialCommunityIcons
                              name={isStopDone ? "check-circle" : "scale"}
                              size={13}
                              color={isStopDone ? "#166534" : "#15803D"}
                            />
                            <Text
                              style={[
                                styles.stopActionPillText,
                                isStopDone && { color: "#166534" },
                              ]}
                            >
                              {isStopDone ? "Done" : "Log"}
                            </Text>
                          </TouchableOpacity>
                        </View>
                      </View>
                    );
                  }
                )}
              </View>

              {/* Route Schedule Timeline */}
              <View style={styles.timelineContainer}>
                <Text style={styles.timelineTitle}>
                  Route Schedule Timeline ({currentAssignedRoute.route_name || "Active Route"})
                </Text>
                {(currentAssignedRoute.timeline || []).map((step: any, tIdx: number) => {
                  const dotColor =
                    step.type === "start"
                      ? "#16A34A"
                      : step.type === "end"
                      ? "#9F1239"
                      : step.status === "completed"
                      ? "#16A34A"
                      : "#2563EB";
                  const lineText =
                    step.type === "start"
                      ? `${step.time} – Collection Starts (${step.location})`
                      : step.type === "end"
                      ? `${step.time} – Estimated Arrival (${step.location})`
                      : `${step.time} – ${step.label}`;
                  return (
                    <View key={`tl-${tIdx}`} style={styles.timelineStepRow}>
                      <View style={[styles.timelineDot, { backgroundColor: dotColor }]} />
                      <Text style={styles.timelineStepText}>{lineText}</Text>
                    </View>
                  );
                })}
              </View>

              {/* Driver Operational Action Buttons (Refined Muted Rose-Crimson for Report Issue + QR Checkpoint) */}
              <View style={styles.driverActionsRow}>
                <TouchableOpacity
                  style={[styles.driverActionBtn, { backgroundColor: "#15803D" }]}
                  onPress={handleStartRoute}
                  disabled={actionLoading}
                >
                  <MaterialCommunityIcons name="play-circle" size={16} color="#FFF" />
                  <Text style={styles.driverActionBtnText}>Start Run</Text>
                </TouchableOpacity>

                <TouchableOpacity
                  style={[styles.driverActionBtn, { backgroundColor: "#0F766E" }]}
                  onPress={() => openQrVerifyModal()}
                  disabled={actionLoading}
                >
                  <MaterialCommunityIcons name="qrcode-scan" size={16} color="#FFF" />
                  <Text style={styles.driverActionBtnText}>QR Scan</Text>
                </TouchableOpacity>

                <TouchableOpacity
                  style={[styles.driverActionBtn, { backgroundColor: "#9F1239" }]}
                  onPress={openReportIssueModal}
                  disabled={actionLoading}
                >
                  <MaterialCommunityIcons name="alert-octagon" size={16} color="#FFF" />
                  <Text style={styles.driverActionBtnText}>Alert</Text>
                </TouchableOpacity>

                <TouchableOpacity
                  style={[styles.driverActionBtn, { backgroundColor: "#1E3A8A" }]}
                  onPress={handleCompleteRoute}
                  disabled={actionLoading}
                >
                  <MaterialCommunityIcons name="check-decagram" size={16} color="#FFF" />
                  <Text style={styles.driverActionBtnText}>Complete</Text>
                </TouchableOpacity>
              </View>
            </>
          ) : (
            <View style={{ alignItems: "center", paddingVertical: 14 }}>
              <Text style={{ fontSize: 12, color: "#688264", textAlign: "center", marginBottom: 10 }}>
                No collection routes assigned yet. Create a Manual Schedule now or wait for Admin dispatch.
              </Text>
              <TouchableOpacity
                style={styles.headerMiniBtnPrimary}
                onPress={openCreateManualScheduleModal}
              >
                <MaterialCommunityIcons name="plus" size={14} color="#FFFFFF" />
                <Text style={styles.headerMiniBtnPrimaryText}>Create Manual Schedule</Text>
              </TouchableOpacity>
            </View>
          )}
        </View>

        {/* 5. DISTRICT & BARANGAY ROUTE CHECKLIST (NO GPS — TAP ANY BARANGAY TO SET CURRENT LOCATION) */}
        <View style={styles.corridorCard}>
          <View style={styles.corridorCardHeader}>
            <View style={styles.corridorCardTitleRow}>
              <MaterialCommunityIcons name="map-marker-path" size={18} color="#15803D" />
              <Text style={styles.corridorCardTitle}>{activeDistrict.label}</Text>
            </View>
            <Text style={styles.stopsProgressPill}>
              {districtClearedCount}/{activeDistrict.locations.length} Visited
            </Text>
          </View>

          {/* District / Barangay Group Selector */}
          <ScrollView
            horizontal
            showsHorizontalScrollIndicator={false}
            contentContainerStyle={styles.filterPillsRow}
          >
            {DISTRICT_PRESETS.map((preset) => {
              const isSelected = selectedDistrictKey === preset.key;
              return (
                <TouchableOpacity
                  key={preset.key}
                  style={[
                    styles.routeFilterPill,
                    isSelected && {
                      backgroundColor: preset.color,
                      borderColor: preset.color,
                    },
                  ]}
                  onPress={() => setSelectedDistrictKey(preset.key)}
                  activeOpacity={0.85}
                >
                  <Text
                    style={[
                      styles.routeFilterPillText,
                      isSelected && { color: "#FFFFFF", fontWeight: "800" },
                    ]}
                  >
                    {preset.shortLabel}
                  </Text>
                </TouchableOpacity>
              );
            })}
          </ScrollView>

          <Text style={[styles.stopsSubheading, { marginTop: 10 }]}>
            Sector Barangays (Tap to mark done &amp; set as Current Location)
          </Text>
          <View style={styles.stopsGrid}>
            {activeDistrict.locations.map((locName) => {
              const isCurrent =
                currentLocationText.trim().toLowerCase() === locName.trim().toLowerCase();
              const isDone = Boolean(clearedStops[locName]);
              return (
                <TouchableOpacity
                  key={locName}
                  style={[
                    styles.stopChip,
                    isDone && styles.stopChipDone,
                    isCurrent && styles.stopChipCurrent,
                  ]}
                  onPress={() => toggleDistrictStop(locName)}
                  activeOpacity={0.8}
                >
                  <MaterialCommunityIcons
                    name={
                      isCurrent
                        ? "map-marker"
                        : isDone
                        ? "check-circle"
                        : "checkbox-blank-circle-outline"
                    }
                    size={15}
                    color={isCurrent ? "#15803D" : isDone ? "#2E7D32" : "#7A8D78"}
                  />
                  <View style={{ flex: 1 }}>
                    <Text
                      style={[
                        styles.stopChipTitle,
                        (isDone || isCurrent) && styles.stopChipTitleDone,
                      ]}
                      numberOfLines={1}
                    >
                      {locName}
                    </Text>
                    <Text style={styles.stopChipMeta}>
                      {isCurrent ? "Current Location" : isDone ? "Done" : "Tap to Check In"}
                    </Text>
                  </View>
                </TouchableOpacity>
              );
            })}
          </View>
        </View>
      </ScrollView>

      {/* MODAL 1: RECORD WASTE TONNAGE & CATEGORY FOR BARANGAY STOP */}
      <Modal
        visible={stopModalVisible}
        transparent
        animationType="slide"
        onRequestClose={() => setStopModalVisible(false)}
      >
        <View style={styles.modalOverlay}>
          <View style={styles.modalCard}>
            <Text style={styles.modalTitle}>
              Complete Stop &amp; Log Waste: {activeStop?.name || "Barangay Stop"}
            </Text>
            <Text style={styles.modalSubtitle}>
              Record collected waste tonnage and automatically update your Current Location.
            </Text>

            <Text style={styles.inputLabel}>Collected Waste Tonnage (Metric Tons)</Text>
            <TextInput
              style={styles.textInput}
              value={stopTonnage}
              onChangeText={setStopTonnage}
              keyboardType="decimal-pad"
              placeholder="e.g. 1.5"
            />

            <Text style={styles.inputLabel}>Waste Category</Text>
            <View style={styles.categoryChipsWrap}>
              {WASTE_CATEGORIES.map((cat) => {
                const active = stopWasteCategory === cat;
                return (
                  <TouchableOpacity
                    key={cat}
                    style={[styles.categoryChip, active && styles.categoryChipActive]}
                    onPress={() => setStopWasteCategory(cat)}
                  >
                    <Text
                      style={[
                        styles.categoryChipText,
                        active && styles.categoryChipTextActive,
                      ]}
                    >
                      {cat}
                    </Text>
                  </TouchableOpacity>
                );
              })}
            </View>

            <View style={styles.modalBtnRow}>
              <TouchableOpacity
                style={styles.modalCancelBtn}
                onPress={() => setStopModalVisible(false)}
              >
                <Text style={styles.modalCancelBtnText}>Cancel</Text>
              </TouchableOpacity>
              <TouchableOpacity
                style={styles.modalSubmitBtn}
                onPress={handleConfirmStopWaste}
                disabled={actionLoading}
              >
                <Text style={styles.modalSubmitBtnText}>
                  {actionLoading ? "Saving..." : "Save & Mark Done"}
                </Text>
              </TouchableOpacity>
            </View>
          </View>
        </View>
      </Modal>

      {/* MODAL 2: ADD NEW BARANGAY STOP OR CHANGE EXISTING STOP LOCATION */}
      <Modal
        visible={stopEditorVisible}
        transparent
        animationType="slide"
        onRequestClose={() => setStopEditorVisible(false)}
      >
        <View style={styles.modalOverlay}>
          <View style={styles.modalCard}>
            <Text style={styles.modalTitle}>
              {stopEditorMode === "add"
                ? "Add New Barangay Stop"
                : `Change Stop: ${editingStopTarget?.name || ""}`}
            </Text>
            <Text style={styles.modalSubtitle}>
              {stopEditorMode === "add"
                ? "Search or pick a barangay, district, or custom location to add to this route."
                : "Replace this stop with another barangay or location."}
            </Text>

            <Text style={styles.inputLabel}>Select or Search Barangay / Location</Text>
            <LocationDropdownPicker
              value={stopLocationDraft}
              onChange={(val) => setStopLocationDraft(val)}
              currentLocation={currentLocationText}
              barangays={barangays}
              placeholder="Search Barangay 1–40 or Public Market..."
            />

            <View style={[styles.modalBtnRow, { justifyContent: "space-between" }]}>
              {stopEditorMode === "edit" ? (
                <TouchableOpacity
                  style={styles.modalDeleteBtn}
                  onPress={handleRemoveStop}
                  disabled={actionLoading}
                >
                  <Text style={styles.modalDeleteBtnText}>Remove</Text>
                </TouchableOpacity>
              ) : (
                <View />
              )}
              <View style={{ flexDirection: "row", gap: 8 }}>
                <TouchableOpacity
                  style={styles.modalCancelBtn}
                  onPress={() => setStopEditorVisible(false)}
                >
                  <Text style={styles.modalCancelBtnText}>Cancel</Text>
                </TouchableOpacity>
                <TouchableOpacity
                  style={styles.modalSubmitBtn}
                  onPress={handleSaveStopEditor}
                  disabled={actionLoading}
                >
                  <Text style={styles.modalSubmitBtnText}>
                    {actionLoading
                      ? "Saving..."
                      : stopEditorMode === "add"
                      ? "Add Stop"
                      : "Update Stop"}
                  </Text>
                </TouchableOpacity>
              </View>
            </View>
          </View>
        </View>
      </Modal>

      {/* MODAL 3: MANUAL SCHEDULE CREATOR & EDIT ROUTE SCHEDULE (DATE, TIME, DISTRICT, LOCATION, STOPS) */}
      <Modal
        visible={scheduleModalVisible}
        transparent
        animationType="slide"
        onRequestClose={() => setScheduleModalVisible(false)}
      >
        <View style={styles.modalOverlay}>
          <View style={[styles.modalCard, { maxHeight: "88%" }]}>
            <View style={styles.modalTopHeaderRow}>
              <View style={{ flex: 1 }}>
                <Text style={styles.modalTitle}>
                  {scheduleModalMode === "create"
                    ? "Create Manual Collection Schedule"
                    : "Edit Collection Schedule"}
                </Text>
                <Text style={styles.modalSubtitle}>
                  Customize district, barangay stops, date, time, and route locations.
                </Text>
              </View>
              <TouchableOpacity onPress={() => setScheduleModalVisible(false)}>
                <MaterialCommunityIcons name="close" size={22} color="#475569" />
              </TouchableOpacity>
            </View>

            <ScrollView showsVerticalScrollIndicator={false} keyboardShouldPersistTaps="handled">
              <Text style={styles.inputLabel}>Select District / Corridor Preset</Text>
              <ScrollView
                horizontal
                showsHorizontalScrollIndicator={false}
                contentContainerStyle={{ gap: 6, paddingVertical: 4 }}
              >
                {DISTRICT_PRESETS.map((preset) => {
                  const active = schedDistrictKey === preset.key;
                  return (
                    <TouchableOpacity
                      key={`sched-${preset.key}`}
                      style={[
                        styles.categoryChip,
                        active && { backgroundColor: preset.color, borderColor: preset.color },
                      ]}
                      onPress={() => applyDistrictToScheduleForm(preset)}
                    >
                      <Text
                        style={[
                          styles.categoryChipText,
                          active && styles.categoryChipTextActive,
                        ]}
                      >
                        {preset.shortLabel}
                      </Text>
                    </TouchableOpacity>
                  );
                })}
              </ScrollView>

              <Text style={styles.inputLabel}>Schedule / Route Name</Text>
              <TextInput
                style={styles.textInput}
                value={schedRouteName}
                onChangeText={setSchedRouteName}
                placeholder="e.g. Manual Run • Poblacion 1–10"
              />

              <View style={styles.twoColRow}>
                <View style={{ flex: 1 }}>
                  <Text style={styles.inputLabel}>Collection Date (YYYY-MM-DD)</Text>
                  <TextInput
                    style={styles.textInput}
                    value={schedDate}
                    onChangeText={setSchedDate}
                    placeholder="2026-11-26"
                  />
                  <View style={{ flexDirection: "row", gap: 6, marginTop: 4 }}>
                    <TouchableOpacity
                      style={styles.tinyChip}
                      onPress={() => setSchedDate(formatTodayYmd(0))}
                    >
                      <Text style={styles.tinyChipText}>Today</Text>
                    </TouchableOpacity>
                    <TouchableOpacity
                      style={styles.tinyChip}
                      onPress={() => setSchedDate(formatTodayYmd(1))}
                    >
                      <Text style={styles.tinyChipText}>Tomorrow</Text>
                    </TouchableOpacity>
                  </View>
                </View>

                <View style={{ flex: 1 }}>
                  <Text style={styles.inputLabel}>Start Time (HH:MM)</Text>
                  <TextInput
                    style={styles.textInput}
                    value={schedStartTime}
                    onChangeText={setSchedStartTime}
                    placeholder="07:00"
                  />
                  <ScrollView
                    horizontal
                    showsHorizontalScrollIndicator={false}
                    contentContainerStyle={{ gap: 4, marginTop: 4 }}
                  >
                    {QUICK_START_TIMES.map((tm) => (
                      <TouchableOpacity
                        key={tm}
                        style={[
                          styles.tinyChip,
                          schedStartTime === tm && { backgroundColor: "#15803D" },
                        ]}
                        onPress={() => setSchedStartTime(tm)}
                      >
                        <Text
                          style={[
                            styles.tinyChipText,
                            schedStartTime === tm && { color: "#FFFFFF" },
                          ]}
                        >
                          {tm}
                        </Text>
                      </TouchableOpacity>
                    ))}
                  </ScrollView>
                </View>
              </View>

              <View style={styles.twoColRow}>
                <View style={{ flex: 1 }}>
                  <Text style={styles.inputLabel}>Start Location</Text>
                  <TextInput
                    style={styles.textInput}
                    value={schedStartLoc}
                    onChangeText={setSchedStartLoc}
                    placeholder="CLENRO Central Depot"
                  />
                </View>
                <View style={{ flex: 1 }}>
                  <Text style={styles.inputLabel}>End Destination</Text>
                  <TextInput
                    style={styles.textInput}
                    value={schedEndLoc}
                    onChangeText={setSchedEndLoc}
                    placeholder="Pagalungan Sanitary Landfill Facility"
                  />
                </View>
              </View>

              <Text style={styles.inputLabel}>
                Barangay Collection Stops ({schedStopsList.length})
              </Text>
              <View style={styles.selectedStopsWrap}>
                {schedStopsList.map((st, i) => (
                  <View key={`${st}-${i}`} style={styles.removableStopChip}>
                    <Text style={styles.removableStopChipText}>
                      {i + 1}. {st}
                    </Text>
                    <TouchableOpacity
                      onPress={() =>
                        setSchedStopsList((prev) => prev.filter((_, idx) => idx !== i))
                      }
                    >
                      <MaterialCommunityIcons name="close-circle" size={15} color="#64748B" />
                    </TouchableOpacity>
                  </View>
                ))}
              </View>

              <View style={styles.manualLocRow}>
                <View style={{ flex: 1 }}>
                  <LocationDropdownPicker
                    value={schedAddStopDraft}
                    onChange={(val) => setSchedAddStopDraft(val)}
                    currentLocation={currentLocationText}
                    barangays={barangays}
                    placeholder="Search barangay / district to add..."
                  />
                </View>
                <TouchableOpacity
                  style={styles.manualLocSetBtn}
                  onPress={() => handleAddStopToScheduleForm()}
                >
                  <Text style={styles.manualLocSetBtnText}>+ Add</Text>
                </TouchableOpacity>
              </View>

              <View style={styles.twoColRow}>
                <View style={{ flex: 1 }}>
                  <Text style={styles.inputLabel}>Est. Duration (Mins)</Text>
                  <TextInput
                    style={styles.textInput}
                    value={schedDurationMins}
                    onChangeText={setSchedDurationMins}
                    keyboardType="numeric"
                    placeholder="120"
                  />
                </View>
                <View style={{ flex: 2 }}>
                  <Text style={styles.inputLabel}>Notes (Optional)</Text>
                  <TextInput
                    style={styles.textInput}
                    value={schedNotes}
                    onChangeText={setSchedNotes}
                    placeholder="Dispatch remarks..."
                  />
                </View>
              </View>

              <View style={styles.modalBtnRow}>
                <TouchableOpacity
                  style={styles.modalCancelBtn}
                  onPress={() => setScheduleModalVisible(false)}
                >
                  <Text style={styles.modalCancelBtnText}>Cancel</Text>
                </TouchableOpacity>
                <TouchableOpacity
                  style={styles.modalSubmitBtn}
                  onPress={handleSaveScheduleModal}
                  disabled={savingSchedule}
                >
                  <Text style={styles.modalSubmitBtnText}>
                    {savingSchedule
                      ? "Saving..."
                      : scheduleModalMode === "create"
                      ? "Create Schedule"
                      : "Save Changes"}
                  </Text>
                </TouchableOpacity>
              </View>
            </ScrollView>
          </View>
        </View>
      </Modal>

      {/* MODAL 4: REPORT OPERATIONAL ROUTE ISSUE (MUTED ROSE-CRIMSON + COMBINED DROPDOWN & SEARCH BAR) */}
      <Modal
        visible={issueModalVisible}
        transparent
        animationType="slide"
        onRequestClose={() => setIssueModalVisible(false)}
      >
        <View style={styles.modalOverlay}>
          <View style={[styles.modalCard, { maxHeight: "86%" }]}>
            <View style={styles.modalTopHeaderRow}>
              <View style={{ flex: 1 }}>
                <Text style={[styles.modalTitle, { color: "#881337" }]}>
                  Report Operational Route Issue
                </Text>
                <Text style={styles.modalSubtitle}>
                  Flag blocked roads, vehicle breakdowns, or delays to notify CLENRO Admin.
                </Text>
              </View>
              <TouchableOpacity onPress={() => setIssueModalVisible(false)}>
                <MaterialCommunityIcons name="close" size={22} color="#64748B" />
              </TouchableOpacity>
            </View>

            <ScrollView showsVerticalScrollIndicator={false} keyboardShouldPersistTaps="handled">
              <Text style={styles.inputLabel}>Issue Classification</Text>
              <View style={styles.categoryChipsWrap}>
                {ISSUE_TYPES.map((t) => {
                  const active = issueType === t;
                  return (
                    <TouchableOpacity
                      key={t}
                      style={[
                        styles.categoryChip,
                        active && { backgroundColor: "#9F1239", borderColor: "#9F1239" },
                      ]}
                      onPress={() => setIssueType(t)}
                    >
                      <Text
                        style={[
                          styles.categoryChipText,
                          active && styles.categoryChipTextActive,
                        ]}
                      >
                        {t}
                      </Text>
                    </TouchableOpacity>
                  );
                })}
              </View>

              <Text style={styles.inputLabel}>
                Affected Stop / Location (Search Bar &amp; Dropdown)
              </Text>
              <LocationDropdownPicker
                value={issueLocation}
                onChange={(val) => setIssueLocation(val)}
                currentLocation={currentLocationText}
                extraOptions={[
                  ...routeStopOptions,
                  ...CDO_DISTRICTS_AND_LOCATIONS.slice(0, 6),
                ]}
                barangays={barangays}
                accentColor="#9F1239"
                placeholder="Search or pick Current Location, stop, or barangay..."
              />

              <Text style={styles.inputLabel}>Operational Details</Text>
              <TextInput
                style={[styles.textInput, { height: 70, textAlignVertical: "top" }]}
                value={issueDescription}
                onChangeText={setIssueDescription}
                multiline
                placeholder="Describe the road obstruction, breakdown, or delay..."
              />

              <View style={styles.modalBtnRow}>
                <TouchableOpacity
                  style={styles.modalCancelBtn}
                  onPress={() => setIssueModalVisible(false)}
                >
                  <Text style={styles.modalCancelBtnText}>Cancel</Text>
                </TouchableOpacity>
                <TouchableOpacity
                  style={[styles.modalSubmitBtn, { backgroundColor: "#9F1239" }]}
                  onPress={handleSubmitIssue}
                  disabled={actionLoading}
                >
                  <Text style={styles.modalSubmitBtnText}>
                    {actionLoading ? "Submitting..." : "Submit Issue & Flag Delay"}
                  </Text>
                </TouchableOpacity>
              </View>
            </ScrollView>
          </View>
        </View>
      </Modal>

      {/* QR Checkpoint & MRF/Landfill Net Weight Verification Modal */}
      <Modal
        visible={qrModalVisible}
        transparent
        animationType="slide"
        onRequestClose={() => setQrModalVisible(false)}
      >
        <View style={styles.modalOverlay}>
          <View style={[styles.modalCard, { maxHeight: "88%" }]}>
            <View style={styles.modalTopHeaderRow}>
              <View style={{ flex: 1 }}>
                <Text style={styles.modalTitle}>QR Scan &amp; MRF / Landfill Verification</Text>
                <Text style={styles.modalSubtitle}>
                  Verify Truck Depot departure, Barangay arrival, or weighbridge net weight to close trip.
                </Text>
              </View>
              <TouchableOpacity onPress={() => setQrModalVisible(false)}>
                <MaterialCommunityIcons name="close" size={22} color="#64748B" />
              </TouchableOpacity>
            </View>

            <ScrollView showsVerticalScrollIndicator={false} keyboardShouldPersistTaps="handled">
              <Text style={styles.inputLabel}>Workflow Checkpoint</Text>
              <View style={styles.categoryChipsWrap}>
                {[
                  { key: "depot_departure", label: "Depot Truck QR" },
                  { key: "barangay_arrival", label: "Barangay Stop QR" },
                  { key: "disposal_arrival", label: "MRF / Landfill Net Weight" },
                ].map((opt) => {
                  const active = qrStage === opt.key;
                  return (
                    <TouchableOpacity
                      key={opt.key}
                      style={[
                        styles.categoryChip,
                        active && { backgroundColor: "#0F766E", borderColor: "#0F766E" },
                      ]}
                      onPress={() => setQrStage(opt.key as any)}
                    >
                      <Text
                        style={[
                          styles.categoryChipText,
                          active && styles.categoryChipTextActive,
                        ]}
                      >
                        {opt.label}
                      </Text>
                    </TouchableOpacity>
                  );
                })}
              </View>

              <Text style={styles.inputLabel}>QR Token / Checkpoint Code</Text>
              <TextInput
                style={styles.textInput}
                value={qrCodeInput}
                onChangeText={setQrCodeInput}
                placeholder="e.g. KK-TRK-KAL101"
              />

              {qrStage === "disposal_arrival" && (
                <>
                  <Text style={styles.inputLabel}>Disposal Facility Destination</Text>
                  <View style={styles.categoryChipsWrap}>
                    {[
                      { key: "sanitary_landfill", label: "Sanitary Landfill" },
                      { key: "mrf", label: "Centralized MRF" },
                    ].map((d) => {
                      const active = qrDestType === d.key;
                      return (
                        <TouchableOpacity
                          key={d.key}
                          style={[
                            styles.categoryChip,
                            active && { backgroundColor: "#15803D", borderColor: "#15803D" },
                          ]}
                          onPress={() => setQrDestType(d.key as any)}
                        >
                          <Text
                            style={[
                              styles.categoryChipText,
                              active && styles.categoryChipTextActive,
                            ]}
                          >
                            {d.label}
                          </Text>
                        </TouchableOpacity>
                      );
                    })}
                  </View>

                  <Text style={styles.inputLabel}>Verified Weighbridge Net Weight (Tons) *</Text>
                  <TextInput
                    style={styles.textInput}
                    value={qrNetWeight}
                    onChangeText={setQrNetWeight}
                    keyboardType="decimal-pad"
                    placeholder="e.g. 5.8"
                  />

                  <Text style={styles.inputLabel}>WACS Primary Category</Text>
                  <View style={styles.categoryChipsWrap}>
                    {WASTE_CATEGORIES.map((wc) => {
                      const active = qrWasteType === wc;
                      return (
                        <TouchableOpacity
                          key={wc}
                          style={[
                            styles.categoryChip,
                            active && styles.categoryChipActive,
                          ]}
                          onPress={() => setQrWasteType(wc)}
                        >
                          <Text
                            style={[
                              styles.categoryChipText,
                              active && styles.categoryChipTextActive,
                            ]}
                          >
                            {wc}
                          </Text>
                        </TouchableOpacity>
                      );
                    })}
                  </View>
                </>
              )}

              <View style={styles.modalBtnRow}>
                <TouchableOpacity
                  style={styles.modalCancelBtn}
                  onPress={() => setQrModalVisible(false)}
                >
                  <Text style={styles.modalCancelBtnText}>Cancel</Text>
                </TouchableOpacity>
                <TouchableOpacity
                  style={[styles.modalSubmitBtn, { backgroundColor: "#0F766E" }]}
                  onPress={handleSubmitQrVerification}
                  disabled={actionLoading}
                >
                  <Text style={styles.modalSubmitBtnText}>
                    {actionLoading ? "Verifying..." : "Confirm QR & Sync"}
                  </Text>
                </TouchableOpacity>
              </View>
            </ScrollView>
          </View>
        </View>
      </Modal>

      {/* 6. BOTTOM NAVIGATION */}
      <DriverHotbar activeTab="route" />
    </View>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: "#FBFDFB",
    paddingTop: 45,
  },
  topHeader: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    paddingHorizontal: 18,
    paddingVertical: 12,
    borderBottomWidth: 1,
    borderBottomColor: "#EEF5ED",
    backgroundColor: "#FFFFFF",
  },
  headerLeft: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
  },
  backBtn: {
    width: 36,
    height: 36,
    borderRadius: 18,
    backgroundColor: "#F2F7F1",
    alignItems: "center",
    justifyContent: "center",
  },
  truckActiveBadge: {
    flexDirection: "row",
    alignItems: "center",
    backgroundColor: "#E8F8EE",
    paddingVertical: 5,
    paddingHorizontal: 10,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: "#C5EBD2",
    gap: 5,
    maxWidth: 195,
  },
  truckActiveText: {
    fontSize: 11,
    fontWeight: "800",
    color: "#2E7D32",
    flexShrink: 1,
  },
  scrollContent: {
    paddingHorizontal: 16,
    paddingTop: 14,
    paddingBottom: 95,
  },
  titleSection: {
    marginBottom: 12,
  },
  pageTitle: {
    fontSize: 20,
    fontWeight: "900",
    color: "#1E331B",
  },
  pageSubtitle: {
    fontSize: 11,
    color: "#688264",
    marginTop: 2,
    fontWeight: "500",
  },
  currentLocCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 14,
    padding: 13,
    borderWidth: 1.5,
    borderColor: "#86EFAC",
    marginBottom: 14,
    shadowColor: "#000",
    shadowOpacity: 0.04,
    shadowRadius: 6,
    shadowOffset: { width: 0, height: 2 },
    elevation: 2,
  },
  currentLocCardHeader: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    gap: 8,
    marginBottom: 10,
  },
  locPulseCircle: {
    width: 34,
    height: 34,
    borderRadius: 10,
    backgroundColor: "#DCFCE7",
    alignItems: "center",
    justifyContent: "center",
  },
  currentLocTitle: {
    fontSize: 13.5,
    fontWeight: "900",
    color: "#14532D",
  },
  currentLocSub: {
    fontSize: 10.5,
    color: "#52796F",
    marginTop: 1,
  },
  liveLocationPill: {
    backgroundColor: "#ECFDF5",
    borderWidth: 1,
    borderColor: "#86EFAC",
    paddingHorizontal: 9,
    paddingVertical: 4,
    borderRadius: 999,
    maxWidth: 125,
  },
  liveLocationPillText: {
    fontSize: 10.5,
    fontWeight: "800",
    color: "#15803D",
  },
  trailLabel: {
    fontSize: 9.5,
    fontWeight: "800",
    color: "#52796F",
    letterSpacing: 0.4,
    marginBottom: 7,
  },
  trailWrap: {
    flexDirection: "row",
    flexWrap: "wrap",
    alignItems: "center",
    gap: 6,
    marginBottom: 12,
  },
  trailChip: {
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
    backgroundColor: "#F8FAFC",
    borderWidth: 1,
    borderColor: "#CBD5E1",
    paddingHorizontal: 9,
    paddingVertical: 6,
    borderRadius: 999,
  },
  trailChipDone: {
    backgroundColor: "#ECFDF5",
    borderColor: "#86EFAC",
  },
  trailChipCurrent: {
    backgroundColor: "#15803D",
    borderColor: "#15803D",
  },
  trailChipText: {
    fontSize: 11,
    fontWeight: "700",
    color: "#334155",
  },
  trailChipTextDone: {
    color: "#15803D",
    fontWeight: "800",
  },
  trailChipTextCurrent: {
    color: "#FFFFFF",
    fontWeight: "800",
  },
  manualLocRow: {
    flexDirection: "row",
    alignItems: "flex-start",
    gap: 8,
  },
  manualLocSetBtn: {
    backgroundColor: "#15803D",
    height: 44,
    paddingHorizontal: 14,
    borderRadius: 10,
    alignItems: "center",
    justifyContent: "center",
  },
  manualLocSetBtnText: {
    fontSize: 12,
    fontWeight: "800",
    color: "#FFFFFF",
  },
  assignedCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 14,
    padding: 13,
    borderWidth: 1.5,
    borderColor: "#BBF7D0",
    marginBottom: 16,
    shadowColor: "#000",
    shadowOpacity: 0.05,
    shadowRadius: 8,
    shadowOffset: { width: 0, height: 2 },
    elevation: 2,
  },
  assignedCardHeader: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    marginBottom: 10,
    gap: 6,
  },
  assignedCardTitle: {
    fontSize: 14,
    fontWeight: "900",
    color: "#14532D",
  },
  headerMiniBtnPrimary: {
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
    backgroundColor: "#15803D",
    paddingHorizontal: 10,
    paddingVertical: 6,
    borderRadius: 8,
  },
  headerMiniBtnPrimaryText: {
    fontSize: 11,
    fontWeight: "800",
    color: "#FFFFFF",
  },
  headerMiniBtnOutline: {
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
    backgroundColor: "#ECFDF5",
    borderWidth: 1,
    borderColor: "#86EFAC",
    paddingHorizontal: 9,
    paddingVertical: 5,
    borderRadius: 8,
  },
  headerMiniBtnOutlineText: {
    fontSize: 11,
    fontWeight: "800",
    color: "#15803D",
  },
  routeMetaTopRow: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    gap: 8,
    marginBottom: 8,
  },
  routeMetaName: {
    fontSize: 13,
    fontWeight: "800",
    color: "#0F172A",
    flex: 1,
  },
  statusBadge: {
    paddingHorizontal: 10,
    paddingVertical: 4,
    borderRadius: 999,
  },
  statusBadgeText: {
    fontSize: 10.5,
    fontWeight: "800",
  },
  startEndBox: {
    backgroundColor: "#F0FDF4",
    borderRadius: 10,
    padding: 10,
    borderWidth: 1,
    borderColor: "#DCFCE7",
    marginBottom: 10,
  },
  startEndRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 10,
  },
  endpointDot: {
    width: 10,
    height: 10,
    borderRadius: 5,
  },
  endpointConnector: {
    width: 2,
    height: 12,
    backgroundColor: "#86EFAC",
    marginLeft: 4,
    marginVertical: 2,
  },
  endpointLabel: {
    fontSize: 9,
    fontWeight: "800",
    color: "#688264",
    letterSpacing: 0.4,
  },
  endpointValue: {
    fontSize: 12.5,
    fontWeight: "800",
    color: "#0F172A",
  },
  metricsGrid: {
    flexDirection: "row",
    flexWrap: "wrap",
    justifyContent: "space-between",
    backgroundColor: "#F8FAF8",
    borderRadius: 10,
    padding: 9,
    borderWidth: 1,
    borderColor: "#E2ECE1",
    marginBottom: 10,
    gap: 6,
  },
  metricCell: {
    width: "48%",
  },
  metricLabel: {
    fontSize: 8.5,
    fontWeight: "800",
    color: "#688264",
  },
  metricValue: {
    fontSize: 12,
    fontWeight: "900",
    color: "#0F172A",
    marginTop: 1,
  },
  stopsSectionHeader: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    gap: 8,
    marginBottom: 8,
  },
  stopsSubheading: {
    fontSize: 11.5,
    fontWeight: "800",
    color: "#1E331B",
  },
  stopsHint: {
    fontSize: 10,
    color: "#64748B",
    marginTop: 1,
  },
  addStopBtn: {
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
    backgroundColor: "#ECFDF5",
    borderWidth: 1,
    borderColor: "#86EFAC",
    paddingHorizontal: 9,
    paddingVertical: 5,
    borderRadius: 8,
  },
  addStopBtnText: {
    fontSize: 10.5,
    fontWeight: "800",
    color: "#15803D",
  },
  orderedStopRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
    backgroundColor: "#F8FAF8",
    borderWidth: 1,
    borderColor: "#E2ECE1",
    borderRadius: 10,
    paddingVertical: 8,
    paddingHorizontal: 10,
  },
  orderedStopRowDone: {
    backgroundColor: "#ECFDF3",
    borderColor: "#86EFAC",
  },
  stopSeqBadge: {
    width: 24,
    height: 24,
    borderRadius: 12,
    backgroundColor: "#1E3A8A",
    alignItems: "center",
    justifyContent: "center",
  },
  stopSeqText: {
    fontSize: 11,
    fontWeight: "800",
    color: "#FFFFFF",
  },
  orderedStopName: {
    fontSize: 12,
    fontWeight: "800",
    color: "#1E331B",
  },
  orderedStopSub: {
    fontSize: 10,
    color: "#556B53",
    fontWeight: "600",
    marginTop: 1,
  },
  stopEditIconBtn: {
    width: 28,
    height: 28,
    borderRadius: 7,
    backgroundColor: "#F1F5F9",
    alignItems: "center",
    justifyContent: "center",
    borderWidth: 1,
    borderColor: "#E2E8F0",
  },
  stopActionPill: {
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
    backgroundColor: "#E8F5E9",
    paddingHorizontal: 8,
    paddingVertical: 5,
    borderRadius: 8,
  },
  stopActionPillText: {
    fontSize: 10,
    fontWeight: "800",
    color: "#15803D",
  },
  timelineContainer: {
    backgroundColor: "#F9FAFB",
    borderRadius: 10,
    padding: 10,
    borderWidth: 1,
    borderColor: "#E5E7EB",
    marginBottom: 12,
    gap: 5,
  },
  timelineTitle: {
    fontSize: 11,
    fontWeight: "800",
    color: "#166534",
    marginBottom: 4,
  },
  timelineStepRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
  },
  timelineDot: {
    width: 8,
    height: 8,
    borderRadius: 4,
  },
  timelineStepText: {
    fontSize: 11,
    fontWeight: "700",
    color: "#1F2937",
    flex: 1,
  },
  driverActionsRow: {
    flexDirection: "row",
    justifyContent: "space-between",
    gap: 6,
  },
  driverActionBtn: {
    flex: 1,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 4,
    paddingVertical: 10,
    borderRadius: 9,
  },
  driverActionBtnText: {
    fontSize: 10.5,
    fontWeight: "800",
    color: "#FFFFFF",
  },
  corridorCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 14,
    padding: 13,
    borderWidth: 1,
    borderColor: "#DCEBDD",
    marginBottom: 16,
  },
  corridorCardHeader: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    marginBottom: 8,
    gap: 8,
  },
  corridorCardTitleRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
    flex: 1,
  },
  corridorCardTitle: {
    fontSize: 13,
    fontWeight: "800",
    color: "#1E331B",
    flexShrink: 1,
  },
  stopsProgressPill: {
    fontSize: 10.5,
    fontWeight: "700",
    color: "#15803D",
    backgroundColor: "#DCFCE7",
    paddingHorizontal: 8,
    paddingVertical: 3,
    borderRadius: 999,
  },
  filterPillsRow: {
    flexDirection: "row",
    gap: 6,
    paddingBottom: 10,
  },
  routeFilterPill: {
    paddingVertical: 6,
    paddingHorizontal: 11,
    borderRadius: 999,
    borderWidth: 1,
    borderColor: "#D6E3D5",
    backgroundColor: "#F4F8F4",
  },
  routeFilterPillText: {
    fontSize: 10.5,
    fontWeight: "700",
    color: "#435941",
  },
  scheduleSummaryBox: {
    flexDirection: "row",
    justifyContent: "space-between",
    backgroundColor: "#F4FBF6",
    borderRadius: 10,
    paddingVertical: 9,
    paddingHorizontal: 10,
    borderWidth: 1,
    borderColor: "#D1FAE5",
  },
  scheduleCol: {
    flex: 1,
  },
  scheduleLabel: {
    fontSize: 8.5,
    fontWeight: "800",
    color: "#688264",
    letterSpacing: 0.4,
  },
  scheduleValue: {
    fontSize: 10.5,
    fontWeight: "800",
    color: "#0F172A",
    marginTop: 2,
  },
  stopsGrid: {
    flexDirection: "row",
    flexWrap: "wrap",
    justifyContent: "space-between",
    gap: 8,
    marginTop: 8,
  },
  stopChip: {
    width: "48.5%",
    flexDirection: "row",
    alignItems: "center",
    gap: 7,
    backgroundColor: "#F8FAF8",
    borderWidth: 1,
    borderColor: "#E2ECE1",
    borderRadius: 10,
    paddingVertical: 8,
    paddingHorizontal: 9,
  },
  stopChipDone: {
    backgroundColor: "#ECFDF3",
    borderColor: "#A7F3D0",
  },
  stopChipCurrent: {
    backgroundColor: "#DCFCE7",
    borderColor: "#15803D",
    borderWidth: 1.5,
  },
  stopChipTitle: {
    fontSize: 11.5,
    fontWeight: "800",
    color: "#1E331B",
  },
  stopChipTitleDone: {
    color: "#166534",
  },
  stopChipMeta: {
    fontSize: 9.5,
    color: "#688264",
    fontWeight: "600",
  },
  modalOverlay: {
    flex: 1,
    backgroundColor: "rgba(15, 23, 42, 0.55)",
    justifyContent: "center",
    padding: 16,
  },
  modalCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 16,
    padding: 18,
  },
  modalTopHeaderRow: {
    flexDirection: "row",
    alignItems: "flex-start",
    justifyContent: "space-between",
    gap: 10,
  },
  modalTitle: {
    fontSize: 15.5,
    fontWeight: "900",
    color: "#14532D",
  },
  modalSubtitle: {
    fontSize: 11.5,
    color: "#4B5563",
    marginTop: 3,
    marginBottom: 10,
  },
  inputLabel: {
    fontSize: 11,
    fontWeight: "800",
    color: "#374151",
    marginBottom: 4,
    marginTop: 9,
  },
  textInput: {
    borderWidth: 1,
    borderColor: "#D1D5DB",
    borderRadius: 9,
    paddingHorizontal: 10,
    paddingVertical: 8,
    fontSize: 13,
    color: "#111827",
    backgroundColor: "#F9FAFB",
  },
  twoColRow: {
    flexDirection: "row",
    gap: 10,
  },
  tinyChip: {
    backgroundColor: "#ECFDF5",
    borderWidth: 1,
    borderColor: "#BBF7D0",
    paddingHorizontal: 8,
    paddingVertical: 3,
    borderRadius: 6,
  },
  tinyChipText: {
    fontSize: 10,
    fontWeight: "700",
    color: "#15803D",
  },
  selectedStopsWrap: {
    flexDirection: "row",
    flexWrap: "wrap",
    gap: 6,
    marginBottom: 8,
  },
  removableStopChip: {
    flexDirection: "row",
    alignItems: "center",
    gap: 5,
    backgroundColor: "#ECFDF5",
    borderWidth: 1,
    borderColor: "#A7F3D0",
    borderRadius: 999,
    paddingHorizontal: 9,
    paddingVertical: 5,
  },
  removableStopChipText: {
    fontSize: 11,
    fontWeight: "700",
    color: "#14532D",
  },
  categoryChipsWrap: {
    flexDirection: "row",
    flexWrap: "wrap",
    gap: 6,
    marginTop: 4,
  },
  categoryChip: {
    paddingHorizontal: 10,
    paddingVertical: 6,
    borderRadius: 999,
    borderWidth: 1,
    borderColor: "#D1D5DB",
    backgroundColor: "#F3F4F6",
  },
  categoryChipActive: {
    backgroundColor: "#15803D",
    borderColor: "#15803D",
  },
  categoryChipText: {
    fontSize: 11,
    fontWeight: "700",
    color: "#374151",
  },
  categoryChipTextActive: {
    color: "#FFFFFF",
  },
  modalBtnRow: {
    flexDirection: "row",
    justifyContent: "flex-end",
    gap: 8,
    marginTop: 16,
  },
  modalCancelBtn: {
    paddingVertical: 9,
    paddingHorizontal: 14,
    borderRadius: 8,
    backgroundColor: "#E5E7EB",
  },
  modalCancelBtnText: {
    fontSize: 12,
    fontWeight: "700",
    color: "#374151",
  },
  modalDeleteBtn: {
    paddingVertical: 9,
    paddingHorizontal: 13,
    borderRadius: 8,
    backgroundColor: "#FFF1F2",
    borderWidth: 1,
    borderColor: "#FECDD3",
  },
  modalDeleteBtnText: {
    fontSize: 12,
    fontWeight: "800",
    color: "#9F1239",
  },
  modalSubmitBtn: {
    paddingVertical: 9,
    paddingHorizontal: 16,
    borderRadius: 8,
    backgroundColor: "#15803D",
  },
  modalSubmitBtnText: {
    fontSize: 12,
    fontWeight: "800",
    color: "#FFFFFF",
  },
  bottomNav: {
    position: "absolute",
    bottom: 0,
    left: 0,
    right: 0,
    height: 65,
    backgroundColor: "#FFFFFF",
    borderTopWidth: 1,
    borderTopColor: "#EEF5ED",
    flexDirection: "row",
    justifyContent: "space-around",
    alignItems: "center",
    paddingBottom: 4,
  },
  navItem: {
    alignItems: "center",
    paddingVertical: 4,
  },
  navItemText: {
    fontSize: 10,
    color: "#7A8D78",
    marginTop: 2,
    fontWeight: "600",
  },
  navItemTextActive: {
    color: "#2E7D32",
    fontWeight: "800",
  },
});
