import AsyncStorage from "@react-native-async-storage/async-storage";
import { MaterialCommunityIcons } from "@expo/vector-icons";
import { useFocusEffect, useRouter } from "expo-router";
import * as Haptics from "expo-haptics";
import React, { useCallback, useState } from "react";
import {
  ActivityIndicator,
  Alert,
  AppState,
  Modal,
  Platform,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  TouchableOpacity,
  View,
} from "react-native";
import InitialsAvatar from "../../components/InitialsAvatar";
import DriverHotbar from "../../components/DriverHotbar";
import KatokLogo from "../../components/KatokLogo";
import TopNotificationBanner from "../../components/TopNotificationBanner";
import VehicleIllustration from "../../components/VehicleIllustration";
import { apiRequest, getStoredAuthToken } from "../../services/api";
import { fetchScopedProfile, getCachedScopedProfile } from "../../services/profileStorage";
import { submitReport } from "../../services/resident";
import {
  AssignedTruckInfo,
  AvailableVehicleItem,
  CollectionLogItem,
  completeDriverFullCollection,
  getDriverAssignedRoutes,
  getDriverAvailableVehicles,
  getDriverCollectionLogs,
  resolveMyAssignedTruck,
  selectDriverVehicle,
  submitCollectionLog,
  updateDriverRouteProgress,
  updateDriverTruckStatus,
} from "../../services/driver";

function formatBadgeLabel(status?: string | null): string {
  const s = String(status || "").toLowerCase();
  if (s === "on_route" || s === "ongoing" || s === "in_progress") return "IN PROGRESS";
  if (s === "completed") return "COMPLETED";
  if (s === "delayed") return "DELAYED";
  if (s === "maintenance") return "MAINTENANCE";
  if (s === "available") return "READY";
  if (s === "scheduled" || s === "pending") return "READY";
  return s ? s.toUpperCase() : "STANDBY";
}

export default function DriverDashboard() {
  const router = useRouter();

  // Authenticated Driver Profile (no hardcoded names)
  const [driverName, setDriverName] = useState<string>("");
  const [driverId, setDriverId] = useState<number | undefined>(undefined);
  const [avatarUri, setAvatarUri] = useState<string | null>(null);

  // Live Super Admin / Database State
  const [loading, setLoading] = useState<boolean>(true);
  const [refreshing, setRefreshing] = useState<boolean>(false);
  const [apiError, setApiError] = useState<string | null>(null);
  const [assignedTruck, setAssignedTruck] = useState<AssignedTruckInfo | null>(null);
  const [assignedRoutes, setAssignedRoutes] = useState<any[]>([]);
  const [collectionLogs, setCollectionLogs] = useState<CollectionLogItem[]>([]);
  const [loadingLogs, setLoadingLogs] = useState<boolean>(false);
  const [unreadNotifCount, setUnreadNotifCount] = useState<number>(0);

  // Banner
  const [banner, setBanner] = useState({
    visible: false,
    title: "",
    message: "",
    type: "truck" as "truck" | "info" | "success" | "warning",
  });

  // Screen 2: Select Vehicle Modal
  const [vehicleModalVisible, setVehicleModalVisible] = useState(false);
  const [availableVehicles, setAvailableVehicles] = useState<AvailableVehicleItem[]>([]);
  const [loadingVehicles, setLoadingVehicles] = useState(false);
  const [selectedVehicleId, setSelectedVehicleId] = useState<number | null>(null);
  const [savingVehicle, setSavingVehicle] = useState(false);
  const [pendingStartAfterSelect, setPendingStartAfterSelect] = useState(false);

  // Quick Action Modals
  const [recordModalVisible, setRecordModalVisible] = useState(false);
  const [amountCollected, setAmountCollected] = useState("");
  const [wasteType, setWasteType] = useState("Residual");
  const [logNotes, setLogNotes] = useState("");
  const [submittingLog, setSubmittingLog] = useState(false);

  const [inspectModalVisible, setInspectModalVisible] = useState(false);
  const [truckCondition, setTruckCondition] = useState<"operational" | "maintenance">("operational");
  const [brakesTiresOk, setBrakesTiresOk] = useState(true);
  const [hydraulicsOk, setHydraulicsOk] = useState(true);
  const [lightsSafetyOk, setLightsSafetyOk] = useState(true);
  const [inspectNotes, setInspectNotes] = useState("");
  const [savingInspect, setSavingInspect] = useState(false);

  const [issueModalVisible, setIssueModalVisible] = useState(false);
  const [issueCategory, setIssueCategory] = useState("Vehicle Breakdown");
  const [issueDescription, setIssueDescription] = useState("");
  const [submittingIssue, setSubmittingIssue] = useState(false);

  const [actionBusy, setActionBusy] = useState(false);

  const primarySchedule =
    assignedRoutes.find((r) => ["ongoing", "in_progress"].includes(String(r.status || "").toLowerCase())) ||
    assignedRoutes.find((r) => ["scheduled", "pending", "delayed"].includes(String(r.status || "").toLowerCase())) ||
    assignedRoutes[0] ||
    null;

  const isRunActive =
    Boolean(primarySchedule && ["ongoing", "in_progress"].includes(String(primarySchedule.status || "").toLowerCase())) ||
    assignedTruck?.operating_status === "on_route";

  const showBannerMsg = (
    title: string,
    message: string,
    type: "truck" | "info" | "success" | "warning" = "info"
  ) => {
    setBanner({ visible: true, title, message, type });
  };

  const loadUserProfile = useCallback(async () => {
    try {
      const cached = await getCachedScopedProfile("driver");
      if (cached?.name) setDriverName(cached.name);
      if (cached?.avatarUri) setAvatarUri(cached.avatarUri);

      const storedId = await AsyncStorage.getItem("userId");
      if (storedId && Number(storedId) > 0) setDriverId(Number(storedId));

      const live = await fetchScopedProfile("driver");
      if (live.success && live.snapshot) {
        if (live.snapshot.name) setDriverName(live.snapshot.name);
        setAvatarUri(live.snapshot.avatarUri ?? null);
      }
    } catch {}
  }, []);

  const loadDashboardData = useCallback(async (isPullRefresh = false) => {
    const token = await getStoredAuthToken();
    if (!token) {
      router.replace("/driver/login" as any);
      return;
    }

    if (isPullRefresh) setRefreshing(true);
    else setLoading(true);
    setApiError(null);

    try {
      const [truck, routes, logs] = await Promise.all([
        resolveMyAssignedTruck(),
        getDriverAssignedRoutes({ driverId }),
        getDriverCollectionLogs({ myLogsOnly: true }),
      ]);

      setAssignedTruck(truck);
      setAssignedRoutes(Array.isArray(routes) ? routes : []);
      setCollectionLogs(Array.isArray(logs) ? logs : []);

      if (truck?.driver_name && truck.driver_name !== "Unassigned Driver") {
        setDriverName((prev) => prev || truck.driver_name || "");
      }
      setTruckCondition(truck?.operating_status === "maintenance" ? "maintenance" : "operational");
    } catch (err: any) {
      if (err?.status === 401) {
        router.replace("/driver/login" as any);
        return;
      }
      setApiError("Unable to load collection information. Please try again.");
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, [driverId, router]);

  const loadNotifCount = useCallback(async () => {
    try {
      const token = await getStoredAuthToken();
      if (!token) return;
      const res = await apiRequest("/notifications/latest");
      if (res?.success && typeof res.unread_count === "number") {
        setUnreadNotifCount(res.unread_count);
      }
    } catch {}
  }, []);

  const refreshLogsOnly = async () => {
    setLoadingLogs(true);
    try {
      const logs = await getDriverCollectionLogs({ myLogsOnly: true });
      setCollectionLogs(Array.isArray(logs) ? logs : []);
    } catch {
      showBannerMsg("Error", "Unable to load collection information. Please try again.", "warning");
    } finally {
      setLoadingLogs(false);
    }
  };

  useFocusEffect(
    useCallback(() => {
      loadUserProfile();
      loadDashboardData(false);
      loadNotifCount();
      const timer = setInterval(() => {
        if (AppState.currentState === "active") {
          loadNotifCount();
        }
      }, 45000);
      return () => clearInterval(timer);
    }, [loadUserProfile, loadDashboardData, loadNotifCount])
  );

  // --- Screen 2: Select Vehicle Modal ---
  const openSelectVehicleModal = async (startAfterSelect = false) => {
    const token = await getStoredAuthToken();
    if (!token) {
      router.replace("/driver/login" as any);
      return;
    }
    setPendingStartAfterSelect(startAfterSelect);
    setVehicleModalVisible(true);
    setLoadingVehicles(true);
    setSelectedVehicleId(assignedTruck?.truck_id ?? null);
    try {
      const res = await getDriverAvailableVehicles();
      if (res.success) {
        setAvailableVehicles(res.vehicles);
        const mine = res.vehicles.find((v) => v.is_assigned_to_me);
        setSelectedVehicleId(mine ? mine.id : null);
      } else {
        setAvailableVehicles([]);
      }
    } finally {
      setLoadingVehicles(false);
    }
  };

  const handleConfirmVehicleSelection = async () => {
    if (!selectedVehicleId) return;
    setSavingVehicle(true);
    try {
      const res = await selectDriverVehicle(selectedVehicleId);
      if (res.success) {
        try { await Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success); } catch {}
        setVehicleModalVisible(false);
        showBannerMsg("Vehicle Selected", res.message || "Assigned vehicle updated.", "success");
        await loadDashboardData(true);
        if (pendingStartAfterSelect) {
          setPendingStartAfterSelect(false);
          if (primarySchedule) {
            router.push("/driver/collection" as any);
          }
        }
      } else {
        Alert.alert("Vehicle Selection Failed", res.message || "Could not assign this vehicle.");
      }
    } finally {
      setSavingVehicle(false);
    }
  };

  // --- Quick Actions ---
  const handleStartRun = async () => {
    if (!assignedTruck) {
      await openSelectVehicleModal(true);
      return;
    }
    if (!primarySchedule) {
      Alert.alert("No Collection Schedule Assigned", "Wait for Super Admin to assign a collection schedule.");
      return;
    }
    setActionBusy(true);
    try {
      await updateDriverTruckStatus("on_route", assignedTruck.truck_id, assignedTruck.plate_number);
      await updateDriverRouteProgress(Number(primarySchedule.id), { action: "start_route", status: "ongoing" });
      await loadDashboardData(true);
      router.push("/driver/collection" as any);
    } catch {
      Alert.alert("Error", "Unable to start collection run. Please try again.");
    } finally {
      setActionBusy(false);
    }
  };

  const handleEndRun = async () => {
    if (!assignedTruck) {
      Alert.alert("No Vehicle Assigned", "Select a vehicle first.");
      return;
    }
    const doEndRun = async () => {
      setActionBusy(true);
      try {
        if (primarySchedule) {
          await updateDriverRouteProgress(Number(primarySchedule.id), { action: "complete_route", status: "completed" });
        }
        await completeDriverFullCollection({
          truckId: assignedTruck.truck_id,
          plateNumber: assignedTruck.plate_number,
        });
        await updateDriverTruckStatus("available", assignedTruck.truck_id, assignedTruck.plate_number);
        showBannerMsg("Run Completed", "Collection run completed and synced to Super Admin.", "success");
        await loadDashboardData(true);
      } catch {
        Alert.alert("Error", "Unable to complete run. Please try again.");
      } finally {
        setActionBusy(false);
      }
    };

    if (Platform.OS === "web") {
      await doEndRun();
      return;
    }

    Alert.alert("End Collection Run", "Complete this collection run and sync final status to Super Admin?", [
      { text: "Cancel", style: "cancel" },
      { text: "End Run", style: "default", onPress: doEndRun },
    ]);
  };

  const handleSubmitCollectionLog = async () => {
    const parsedAmount = parseFloat(amountCollected);
    if (!Number.isFinite(parsedAmount) || parsedAmount <= 0) {
      Alert.alert("Invalid Weight", "Enter a valid positive weight in tons.");
      return;
    }
    const targetBrgyName =
      primarySchedule?.barangay_name || primarySchedule?.barangay?.name || assignedTruck?.operating_zone || "";
    if (!targetBrgyName) {
      Alert.alert("No Assigned Barangay", "A collection schedule or barangay assignment is required to log collection.");
      return;
    }
    setSubmittingLog(true);
    try {
      const res = await submitCollectionLog({
        amount_collected: parsedAmount,
        unit: "tons",
        barangay_name: targetBrgyName,
        barangay_id: primarySchedule?.barangay_id ? Number(primarySchedule.barangay_id) : undefined,
        waste_type: wasteType,
        truck_id: assignedTruck?.truck_id,
        plate_number: assignedTruck?.plate_number,
        notes: logNotes.trim() || undefined,
      });
      if (res.success) {
        setRecordModalVisible(false);
        setAmountCollected("");
        setLogNotes("");
        showBannerMsg("Log Recorded", `Saved ${parsedAmount} tons for ${targetBrgyName}.`, "success");
        await refreshLogsOnly();
      } else {
        Alert.alert("Log Failed", res.message || "Could not submit collection log.");
      }
    } finally {
      setSubmittingLog(false);
    }
  };

  const handleSaveTruckInspection = async () => {
    if (!assignedTruck) {
      await openSelectVehicleModal(false);
      return;
    }
    setSavingInspect(true);
    try {
      const nextStatus = truckCondition === "maintenance" ? "maintenance" : isRunActive ? "on_route" : "available";
      const res = await updateDriverTruckStatus(nextStatus, assignedTruck.truck_id, assignedTruck.plate_number);
      if (res.success) {
        setInspectModalVisible(false);
        showBannerMsg("Vehicle Check Saved", `${assignedTruck.truck_number} marked as ${nextStatus}.`, "success");
        await loadDashboardData(true);
      } else {
        Alert.alert("Error", res.message || "Could not save vehicle inspection.");
      }
    } finally {
      setSavingInspect(false);
    }
  };

  const handleSubmitIssue = async () => {
    if (!issueDescription.trim()) {
      Alert.alert("Description Required", "Please describe the operational issue.");
      return;
    }
    setSubmittingIssue(true);
    try {
      if (primarySchedule?.id) {
        await updateDriverRouteProgress(Number(primarySchedule.id), {
          action: "report_issue",
          issue_type: issueCategory,
          issue_description: issueDescription.trim(),
        });
      } else {
        await submitReport({
          title: `Driver Issue: ${issueCategory}`,
          description: issueDescription.trim(),
          barangay_id: primarySchedule?.barangay_id,
          category: "driver_issue",
        } as any);
      }
      setIssueModalVisible(false);
      setIssueDescription("");
      showBannerMsg("Issue Reported", "Your report has been sent to Super Admin.", "warning");
      await loadDashboardData(true);
    } catch {
      Alert.alert("Error", "Unable to submit issue report. Please try again.");
    } finally {
      setSubmittingIssue(false);
    }
  };

  const assignedBarangayLabel =
    primarySchedule?.barangay_name || primarySchedule?.barangay?.name || assignedTruck?.operating_zone || "Unassigned";
  const statusPillLabel = formatBadgeLabel(
    isRunActive ? "on_route" : assignedTruck?.operating_status || primarySchedule?.status
  );

  return (
    <View style={styles.webBackdrop}>
      <View style={styles.phoneShell}>
        <TopNotificationBanner
          visible={banner.visible}
          title={banner.title}
          message={banner.message}
          type={banner.type}
          onDismiss={() => setBanner((prev) => ({ ...prev, visible: false }))}
        />

        {/* COMPACT HEADER (Matches Original Reference Screen 1) */}
        <View style={styles.header}>
          <KatokLogo variant="header" />
          <View style={styles.headerRight}>
            <TouchableOpacity
              style={styles.iconBtn}
              onPress={() => router.push("/notifications" as any)}
              accessibilityLabel="Notifications"
            >
              <MaterialCommunityIcons name="bell-outline" size={21} color="#1F2937" />
              {unreadNotifCount > 0 && (
                <View style={styles.notifDot}>
                  <Text style={styles.notifDotText}>{unreadNotifCount > 9 ? "9+" : unreadNotifCount}</Text>
                </View>
              )}
            </TouchableOpacity>
            <TouchableOpacity
              style={styles.profileChip}
              onPress={() => router.push("/driver/profile" as any)}
              activeOpacity={0.8}
            >
              <View style={{ alignItems: "flex-end" }}>
                <Text style={styles.greetingName} numberOfLines={1}>
                  Hello, {driverName || "Driver"}!
                </Text>
                <Text style={styles.greetingSub}>On-Site Collector</Text>
              </View>
              <InitialsAvatar name={driverName || "Driver"} avatarUri={avatarUri} size={32} />
            </TouchableOpacity>
          </View>
        </View>

        <ScrollView
          contentContainerStyle={styles.scrollContent}
          showsVerticalScrollIndicator={false}
          refreshControl={
            <RefreshControl refreshing={refreshing} onRefresh={() => loadDashboardData(true)} colors={["#2E7D32"]} />
          }
        >
          {loading && !refreshing ? (
            <View style={styles.loadingCard}>
              <ActivityIndicator size="large" color="#2E7D32" />
              <Text style={styles.loadingText}>Loading assigned schedule &amp; vehicle...</Text>
            </View>
          ) : apiError ? (
            <View style={styles.errorCard}>
              <MaterialCommunityIcons name="alert-circle-outline" size={28} color="#DC2626" />
              <Text style={styles.errorText}>{apiError}</Text>
              <TouchableOpacity style={styles.retryBtn} onPress={() => loadDashboardData(false)}>
                <Text style={styles.retryBtnText}>Try Again</Text>
              </TouchableOpacity>
            </View>
          ) : (
            <>
              {/* UNIFIED ASSIGNED TRUCK & SCHEDULE CARD (Matches Original Reference Screen 1) */}
              <View style={styles.heroCard}>
                {/* Top Pill Row */}
                <View style={styles.rowBetween}>
                  <TouchableOpacity
                    style={styles.truckPill}
                    activeOpacity={0.8}
                    onPress={() => openSelectVehicleModal(false)}
                  >
                    <MaterialCommunityIcons name="truck-fast-outline" size={14} color="#15803D" />
                    <Text style={styles.truckPillText}>
                      {assignedTruck
                        ? `${assignedTruck.truck_number} • ${assignedTruck.plate_number}`
                        : "No Vehicle Assigned"}
                    </Text>
                  </TouchableOpacity>
                  <View
                    style={[
                      styles.statusBadge,
                      isRunActive ? styles.badgeGreen : styles.badgeAmber,
                    ]}
                  >
                    <Text
                      style={[
                        styles.statusBadgeText,
                        isRunActive ? styles.badgeTextGreen : styles.badgeTextAmber,
                      ]}
                    >
                      {statusPillLabel}
                    </Text>
                  </View>
                </View>

                {/* Vehicle & Route Main Info */}
                {!assignedTruck ? (
                  <View style={styles.noVehicleBox}>
                    <Text style={styles.emptyCardTitle}>No Vehicle Assigned</Text>
                    <TouchableOpacity
                      style={styles.selectVehicleCta}
                      onPress={() => openSelectVehicleModal(false)}
                    >
                      <MaterialCommunityIcons name="truck-check-outline" size={16} color="#FFFFFF" />
                      <Text style={styles.selectVehicleCtaText}>Select Vehicle to be Used</Text>
                    </TouchableOpacity>
                  </View>
                ) : (
                  <TouchableOpacity
                    activeOpacity={0.85}
                    onPress={() => {
                      if (primarySchedule) router.push("/driver/collection" as any);
                    }}
                    style={styles.heroMainBlock}
                  >
                    <View style={styles.heroTitleRow}>
                      <View style={{ flex: 1 }}>
                        <Text style={styles.heroRouteTitle}>
                          {primarySchedule?.route_name || assignedTruck.truck_type || assignedTruck.truck_number}
                        </Text>
                        <Text style={styles.heroRouteSub}>
                          {assignedTruck.truck_type || "Vehicle"} &bull; {assignedBarangayLabel}
                        </Text>
                        <View style={styles.readyLine}>
                          <View
                            style={[
                              styles.statusDot,
                              { backgroundColor: isRunActive ? "#16A34A" : "#2E7D32" },
                            ]}
                          />
                          <Text style={styles.readyText}>
                            {isRunActive ? "Collection In Progress — Tap to Open" : "Ready for Run"}
                          </Text>
                        </View>
                      </View>
                      <VehicleIllustration truckType={assignedTruck.truck_type} width={66} height={42} />
                    </View>

                    <TouchableOpacity
                      style={styles.changeVehicleChip}
                      onPress={() => openSelectVehicleModal(false)}
                    >
                      <MaterialCommunityIcons name="swap-horizontal" size={14} color="#2E7D32" />
                      <Text style={styles.changeVehicleText}>Select / Change Vehicle</Text>
                    </TouchableOpacity>
                  </TouchableOpacity>
                )}

                {/* Divider */}
                <View style={styles.cardDivider} />

                {/* Schedule Line */}
                <TouchableOpacity
                  style={styles.scheduleStrip}
                  activeOpacity={primarySchedule ? 0.8 : 1}
                  onPress={() => {
                    if (primarySchedule) router.push("/driver/collection" as any);
                  }}
                >
                  <MaterialCommunityIcons name="calendar-clock" size={15} color="#2E7D32" />
                  <Text style={styles.scheduleStripText} numberOfLines={2}>
                    {primarySchedule
                      ? `Schedule: ${primarySchedule.collection_date || "--"} • ${
                          primarySchedule.start_time_formatted || primarySchedule.start_time || "--"
                        } (${assignedBarangayLabel})`
                      : "No Collection Schedule Assigned"}
                  </Text>
                </TouchableOpacity>

                {/* 3-Column Mini Status Row (Matches Reference Screen 1) */}
                <View style={styles.miniMetricsRow}>
                  <View style={styles.miniMetric}>
                    <Text style={styles.miniMetricLabel}>ASSIGNED SECTOR</Text>
                    <Text style={styles.miniMetricValue} numberOfLines={1}>
                      {assignedBarangayLabel}
                    </Text>
                  </View>
                  <View style={styles.miniMetric}>
                    <Text style={styles.miniMetricLabel}>TRUCK CONDITION</Text>
                    <Text style={[styles.miniMetricValue, { color: "#15803D" }]} numberOfLines={1}>
                      {truckCondition === "maintenance" ? "Maintenance" : "Operational"}
                    </Text>
                  </View>
                  <View style={styles.miniMetric}>
                    <Text style={styles.miniMetricLabel}>TRACKER STATUS</Text>
                    <Text style={[styles.miniMetricValue, { color: "#2563EB" }]} numberOfLines={1}>
                      {isRunActive ? "Active" : "Standby"}
                    </Text>
                  </View>
                </View>
              </View>

              {/* DRIVER QUICK ACTIONS (6-Button Grid matching Reference Screen 1) */}
              <Text style={styles.sectionTitle}>Driver Quick Actions</Text>
              <View style={styles.actionsGrid}>
                <TouchableOpacity style={styles.actionTile} onPress={() => setRecordModalVisible(true)}>
                  <View style={[styles.actionIconCircle, { backgroundColor: "#DCFCE7" }]}>
                    <MaterialCommunityIcons name="clipboard-text-outline" size={20} color="#15803D" />
                  </View>
                  <Text style={styles.actionLabel}>Record Log</Text>
                </TouchableOpacity>

                <TouchableOpacity style={styles.actionTile} onPress={() => setInspectModalVisible(true)}>
                  <View style={[styles.actionIconCircle, { backgroundColor: "#DBEAFE" }]}>
                    <MaterialCommunityIcons name="car-wrench" size={20} color="#1D4ED8" />
                  </View>
                  <Text style={styles.actionLabel}>Inspect Truck</Text>
                </TouchableOpacity>

                <TouchableOpacity style={styles.actionTile} onPress={() => setIssueModalVisible(true)}>
                  <View style={[styles.actionIconCircle, { backgroundColor: "#FEE2E2" }]}>
                    <MaterialCommunityIcons name="alert-outline" size={20} color="#DC2626" />
                  </View>
                  <Text style={styles.actionLabel}>Report Issue</Text>
                </TouchableOpacity>

                <TouchableOpacity style={styles.actionTile} onPress={handleStartRun} disabled={actionBusy}>
                  <View style={[styles.actionIconCircle, { backgroundColor: "#E0F2FE" }]}>
                    <MaterialCommunityIcons name="play-circle-outline" size={20} color="#0284C7" />
                  </View>
                  <Text style={styles.actionLabel}>Start Run</Text>
                </TouchableOpacity>

                <TouchableOpacity style={styles.actionTile} onPress={handleEndRun} disabled={actionBusy}>
                  <View style={[styles.actionIconCircle, { backgroundColor: "#FCE7F3" }]}>
                    <MaterialCommunityIcons name="stop-circle-outline" size={20} color="#BE185D" />
                  </View>
                  <Text style={styles.actionLabel}>End Run</Text>
                </TouchableOpacity>

                <TouchableOpacity style={styles.actionTile} onPress={() => router.push("/driver/map" as any)}>
                  <View style={[styles.actionIconCircle, { backgroundColor: "#F3E8FF" }]}>
                    <MaterialCommunityIcons name="map-marker-path" size={20} color="#7E22CE" />
                  </View>
                  <Text style={styles.actionLabel}>Assigned Routes</Text>
                </TouchableOpacity>
              </View>

              {/* ACTUAL COLLECTION LOGS (Matches Reference Screen 1) */}
              <View style={styles.logsSectionHeader}>
                <View>
                  <Text style={styles.sectionTitle}>Actual Collection Logs</Text>
                  <Text style={styles.logsSubtitle}>Recorded directly from mobile app (insert-only)</Text>
                </View>
                <TouchableOpacity
                  onPress={refreshLogsOnly}
                  style={styles.refreshCircleBtn}
                  accessibilityLabel="Refresh collection logs"
                >
                  {loadingLogs ? (
                    <ActivityIndicator size="small" color="#2E7D32" />
                  ) : (
                    <MaterialCommunityIcons name="refresh" size={18} color="#2E7D32" />
                  )}
                </TouchableOpacity>
              </View>

              <View style={styles.logsCard}>
                {collectionLogs.length === 0 ? (
                  <View style={styles.emptyLogsBox}>
                    <MaterialCommunityIcons name="clipboard-text-outline" size={30} color="#9CA3AF" />
                    <Text style={styles.emptyCardTitle}>No Collection Logs Yet</Text>
                    <Text style={styles.emptyCardSub}>
                      Tap Record Log above to submit a new collection record.
                    </Text>
                  </View>
                ) : (
                  collectionLogs.slice(0, 8).map((log) => (
                    <View key={log.id} style={styles.logRow}>
                      <View style={{ flex: 1 }}>
                        <Text style={styles.logActivity}>
                          {log.barangay_name} &bull; {log.amount_collected} {log.unit || "tons"} ({log.waste_type || "Residual"})
                        </Text>
                        <Text style={styles.logDate}>
                          {log.created_at ? new Date(log.created_at).toLocaleString() : ""}
                        </Text>
                      </View>
                      <View style={[styles.statusBadge, log.is_finalized ? styles.badgeGreen : styles.badgeAmber]}>
                        <Text style={[styles.statusBadgeText, log.is_finalized ? styles.badgeTextGreen : styles.badgeTextAmber]}>
                          {log.is_finalized ? "FINALIZED" : "PENDING"}
                        </Text>
                      </View>
                    </View>
                  ))
                )}
              </View>
            </>
          )}
        </ScrollView>

        {/* SCREEN 2: SELECT VEHICLE TO BE USED MODAL (Centered Floating Card matching Reference Screen 2) */}
        <Modal
          visible={vehicleModalVisible}
          transparent
          animationType="fade"
          onRequestClose={() => setVehicleModalVisible(false)}
        >
          <View style={styles.centeredModalOverlay}>
            <View style={styles.floatingModalCard}>
              <View style={styles.modalHeaderRow}>
                <View style={styles.modalHeaderTitleWrap}>
                  <MaterialCommunityIcons name="truck-outline" size={20} color="#2E7D32" />
                  <Text style={styles.modalTitle}>Select Vehicle to be Used</Text>
                </View>
                <TouchableOpacity
                  onPress={() => setVehicleModalVisible(false)}
                  hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}
                  accessibilityLabel="Close modal"
                >
                  <MaterialCommunityIcons name="close" size={20} color="#4B5563" />
                </TouchableOpacity>
              </View>

              {loadingVehicles ? (
                <View style={styles.modalLoadingBox}>
                  <ActivityIndicator size="small" color="#2E7D32" />
                  <Text style={styles.loadingText}>Loading eligible vehicles from database...</Text>
                </View>
              ) : availableVehicles.length === 0 ? (
                <View style={styles.emptyLogsBox}>
                  <MaterialCommunityIcons name="truck-remove-outline" size={34} color="#9CA3AF" />
                  <Text style={styles.emptyCardTitle}>No Vehicle Available. Please contact the administrator.</Text>
                </View>
              ) : (
                <ScrollView style={{ maxHeight: 360 }} showsVerticalScrollIndicator={false}>
                  {availableVehicles.map((v) => {
                    const isSelected = selectedVehicleId === v.id;
                    const capDesc =
                      v.max_capacity_tons != null
                        ? `${Number(v.max_capacity_tons).toFixed(2)} tons max`
                        : v.capacity || "Capacity not set";

                    return (
                      <TouchableOpacity
                        key={v.id}
                        style={[styles.vehicleOptionCard, isSelected && styles.vehicleOptionSelected]}
                        activeOpacity={0.85}
                        onPress={() => setSelectedVehicleId(v.id)}
                      >
                        <VehicleIllustration truckType={v.truck_type} width={64} height={42} />
                        <View style={{ flex: 1 }}>
                          <Text style={styles.vehicleOptionName}>
                            {v.truck_type || v.truck_number}
                          </Text>
                          <Text style={styles.vehicleOptionDesc}>
                            {v.truck_number} ({v.plate_number}) &bull; {capDesc}
                          </Text>
                          {v.is_assigned_to_me && (
                            <Text style={styles.assignedTag}>Currently Assigned to You</Text>
                          )}
                        </View>
                        <View style={[styles.radioOuter, isSelected && styles.radioOuterSelected]}>
                          {isSelected && <View style={styles.radioInner} />}
                        </View>
                      </TouchableOpacity>
                    );
                  })}
                </ScrollView>
              )}

              <TouchableOpacity
                style={[styles.confirmBtn, (!selectedVehicleId || savingVehicle) && styles.confirmBtnDisabled]}
                disabled={!selectedVehicleId || savingVehicle}
                onPress={handleConfirmVehicleSelection}
              >
                {savingVehicle ? (
                  <ActivityIndicator size="small" color="#FFFFFF" />
                ) : (
                  <Text style={styles.confirmBtnText}>Confirm</Text>
                )}
              </TouchableOpacity>
            </View>
          </View>
        </Modal>

        {/* RECORD COLLECTION LOG MODAL */}
        <Modal visible={recordModalVisible} transparent animationType="fade" onRequestClose={() => setRecordModalVisible(false)}>
          <View style={styles.centeredModalOverlay}>
            <View style={styles.floatingModalCard}>
              <View style={styles.modalHeaderRow}>
                <Text style={styles.modalTitle}>Record Collection Log</Text>
                <TouchableOpacity onPress={() => setRecordModalVisible(false)}>
                  <MaterialCommunityIcons name="close" size={20} color="#4B5563" />
                </TouchableOpacity>
              </View>
              <Text style={styles.inputLabel}>Weight Collected (tons) *</Text>
              <TextInput
                style={styles.textInput}
                keyboardType="decimal-pad"
                placeholder="e.g. 1.5"
                value={amountCollected}
                onChangeText={setAmountCollected}
              />
              <Text style={styles.inputLabel}>Waste Type</Text>
              <View style={styles.pillRow}>
                {["Residual", "Biodegradable", "Recyclable", "Mixed"].map((wt) => (
                  <TouchableOpacity
                    key={wt}
                    style={[styles.choicePill, wasteType === wt && styles.choicePillActive]}
                    onPress={() => setWasteType(wt)}
                  >
                    <Text style={[styles.choicePillText, wasteType === wt && styles.choicePillTextActive]}>{wt}</Text>
                  </TouchableOpacity>
                ))}
              </View>
              <Text style={styles.inputLabel}>Notes (Optional)</Text>
              <TextInput
                style={[styles.textInput, { height: 68, textAlignVertical: "top" }]}
                multiline
                placeholder="Optional collection notes..."
                value={logNotes}
                onChangeText={setLogNotes}
              />
              <TouchableOpacity style={styles.confirmBtn} onPress={handleSubmitCollectionLog} disabled={submittingLog}>
                <Text style={styles.confirmBtnText}>{submittingLog ? "Saving..." : "Submit Collection Log"}</Text>
              </TouchableOpacity>
            </View>
          </View>
        </Modal>

        {/* INSPECT TRUCK (DRIVER PRE-TRIP CHECK) MODAL */}
        <Modal visible={inspectModalVisible} transparent animationType="fade" onRequestClose={() => setInspectModalVisible(false)}>
          <View style={styles.centeredModalOverlay}>
            <View style={styles.floatingModalCard}>
              <View style={styles.modalHeaderRow}>
                <Text style={styles.modalTitle}>Inspect Truck (Pre-Trip Check)</Text>
                <TouchableOpacity onPress={() => setInspectModalVisible(false)}>
                  <MaterialCommunityIcons name="close" size={20} color="#4B5563" />
                </TouchableOpacity>
              </View>
              <TouchableOpacity style={styles.checkRow} onPress={() => setBrakesTiresOk(!brakesTiresOk)}>
                <MaterialCommunityIcons name={brakesTiresOk ? "checkbox-marked" : "checkbox-blank-outline"} size={20} color="#2E7D32" />
                <Text style={styles.checkText}>Brakes &amp; Tires Operational</Text>
              </TouchableOpacity>
              <TouchableOpacity style={styles.checkRow} onPress={() => setHydraulicsOk(!hydraulicsOk)}>
                <MaterialCommunityIcons name={hydraulicsOk ? "checkbox-marked" : "checkbox-blank-outline"} size={20} color="#2E7D32" />
                <Text style={styles.checkText}>Compactor / Hydraulics Operational</Text>
              </TouchableOpacity>
              <TouchableOpacity style={styles.checkRow} onPress={() => setLightsSafetyOk(!lightsSafetyOk)}>
                <MaterialCommunityIcons name={lightsSafetyOk ? "checkbox-marked" : "checkbox-blank-outline"} size={20} color="#2E7D32" />
                <Text style={styles.checkText}>Lights &amp; Safety Gear Complete</Text>
              </TouchableOpacity>
              <Text style={styles.inputLabel}>Vehicle Condition</Text>
              <View style={styles.pillRow}>
                <TouchableOpacity
                  style={[styles.choicePill, truckCondition === "operational" && styles.choicePillActive]}
                  onPress={() => setTruckCondition("operational")}
                >
                  <Text style={[styles.choicePillText, truckCondition === "operational" && styles.choicePillTextActive]}>Operational</Text>
                </TouchableOpacity>
                <TouchableOpacity
                  style={[styles.choicePill, truckCondition === "maintenance" && styles.choicePillActive]}
                  onPress={() => setTruckCondition("maintenance")}
                >
                  <Text style={[styles.choicePillText, truckCondition === "maintenance" && styles.choicePillTextActive]}>Needs Maintenance</Text>
                </TouchableOpacity>
              </View>
              <TextInput
                style={styles.textInput}
                placeholder="Optional check remarks..."
                value={inspectNotes}
                onChangeText={setInspectNotes}
              />
              <TouchableOpacity style={styles.confirmBtn} onPress={handleSaveTruckInspection} disabled={savingInspect}>
                <Text style={styles.confirmBtnText}>{savingInspect ? "Saving..." : "Save Vehicle Check"}</Text>
              </TouchableOpacity>
            </View>
          </View>
        </Modal>

        {/* REPORT ISSUE MODAL */}
        <Modal visible={issueModalVisible} transparent animationType="fade" onRequestClose={() => setIssueModalVisible(false)}>
          <View style={styles.centeredModalOverlay}>
            <View style={styles.floatingModalCard}>
              <View style={styles.modalHeaderRow}>
                <Text style={styles.modalTitle}>Report Issue</Text>
                <TouchableOpacity onPress={() => setIssueModalVisible(false)}>
                  <MaterialCommunityIcons name="close" size={20} color="#4B5563" />
                </TouchableOpacity>
              </View>
              <Text style={styles.inputLabel}>Issue Type</Text>
              <View style={styles.pillRow}>
                {["Vehicle Breakdown", "Road Blocked", "Full Capacity", "Other"].map((cat) => (
                  <TouchableOpacity
                    key={cat}
                    style={[styles.choicePill, issueCategory === cat && styles.choicePillActive]}
                    onPress={() => setIssueCategory(cat)}
                  >
                    <Text style={[styles.choicePillText, issueCategory === cat && styles.choicePillTextActive]}>{cat}</Text>
                  </TouchableOpacity>
                ))}
              </View>
              <Text style={styles.inputLabel}>Details *</Text>
              <TextInput
                style={[styles.textInput, { height: 76, textAlignVertical: "top" }]}
                multiline
                placeholder="Describe the issue..."
                value={issueDescription}
                onChangeText={setIssueDescription}
              />
              <TouchableOpacity style={[styles.confirmBtn, { backgroundColor: "#DC2626" }]} onPress={handleSubmitIssue} disabled={submittingIssue}>
                <Text style={styles.confirmBtnText}>{submittingIssue ? "Submitting..." : "Submit Issue"}</Text>
              </TouchableOpacity>
            </View>
          </View>
        </Modal>

        {/* BOTTOM NAVIGATION: Route | Collection | Profile */}
        <DriverHotbar activeTab="collection" />
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  webBackdrop: {
    flex: 1,
    backgroundColor: Platform.OS === "web" ? "#E9EFE8" : "#F5F7F5",
    alignItems: "center",
  },
  phoneShell: {
    flex: 1,
    width: "100%",
    maxWidth: 430,
    backgroundColor: "#F5F7F5",
    position: "relative",
    overflow: "hidden",
  },
  header: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    paddingHorizontal: 14,
    paddingTop: Platform.OS === "web" ? 12 : 44,
    paddingBottom: 10,
    backgroundColor: "#FFFFFF",
    borderBottomWidth: 1,
    borderBottomColor: "#E5EFE4",
  },
  headerRight: { flexDirection: "row", alignItems: "center", gap: 8 },
  iconBtn: { padding: 5, position: "relative" },
  notifDot: {
    position: "absolute",
    top: 1,
    right: 1,
    backgroundColor: "#DC2626",
    borderRadius: 9,
    minWidth: 15,
    height: 15,
    alignItems: "center",
    justifyContent: "center",
    paddingHorizontal: 3,
  },
  notifDotText: { color: "#FFFFFF", fontSize: 9, fontWeight: "800" },
  profileChip: { flexDirection: "row", alignItems: "center", gap: 7, maxWidth: 170 },
  greetingName: { fontSize: 12.5, fontWeight: "800", color: "#111827", maxWidth: 122 },
  greetingSub: { fontSize: 10, color: "#6B7280", fontWeight: "600" },
  scrollContent: { padding: 14, paddingBottom: 88, gap: 12 },
  heroCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 16,
    padding: 14,
    borderWidth: 1,
    borderColor: "#E2EDE1",
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.04,
    shadowRadius: 6,
    elevation: 2,
    gap: 10,
  },
  rowBetween: { flexDirection: "row", alignItems: "center", justifyContent: "space-between", gap: 8 },
  truckPill: {
    flexDirection: "row",
    alignItems: "center",
    gap: 5,
    backgroundColor: "#ECFDF5",
    borderWidth: 1,
    borderColor: "#BBF7D0",
    paddingHorizontal: 9,
    paddingVertical: 4,
    borderRadius: 999,
  },
  truckPillText: { fontSize: 11, fontWeight: "800", color: "#15803D" },
  statusBadge: { paddingHorizontal: 9, paddingVertical: 3, borderRadius: 999 },
  badgeGreen: { backgroundColor: "#DCFCE7" },
  badgeAmber: { backgroundColor: "#FEF3C7" },
  statusBadgeText: { fontSize: 10, fontWeight: "800" },
  badgeTextGreen: { color: "#15803D" },
  badgeTextAmber: { color: "#B45309" },
  noVehicleBox: { alignItems: "center", paddingVertical: 10, gap: 8 },
  selectVehicleCta: {
    backgroundColor: "#2E7D32",
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
    paddingHorizontal: 14,
    paddingVertical: 9,
    borderRadius: 10,
  },
  selectVehicleCtaText: { color: "#FFFFFF", fontSize: 12.5, fontWeight: "700" },
  heroMainBlock: { gap: 8 },
  heroTitleRow: { flexDirection: "row", alignItems: "center", gap: 10 },
  heroRouteTitle: { fontSize: 15.5, fontWeight: "800", color: "#111827" },
  heroRouteSub: { fontSize: 12, color: "#4B5563", marginTop: 2 },
  readyLine: { flexDirection: "row", alignItems: "center", gap: 6, marginTop: 5 },
  statusDot: { width: 7, height: 7, borderRadius: 4 },
  readyText: { fontSize: 11.5, fontWeight: "700", color: "#2E7D32" },
  changeVehicleChip: {
    alignSelf: "flex-start",
    flexDirection: "row",
    alignItems: "center",
    gap: 5,
    paddingHorizontal: 10,
    paddingVertical: 5,
    borderRadius: 8,
    backgroundColor: "#F0FDF4",
    borderWidth: 1,
    borderColor: "#BBF7D0",
  },
  changeVehicleText: { fontSize: 11.5, fontWeight: "700", color: "#2E7D32" },
  cardDivider: { height: 1, backgroundColor: "#EEF2EE" },
  scheduleStrip: { flexDirection: "row", alignItems: "center", gap: 7 },
  scheduleStripText: { flex: 1, fontSize: 12, fontWeight: "700", color: "#1F2937" },
  miniMetricsRow: {
    flexDirection: "row",
    justifyContent: "space-between",
    backgroundColor: "#F8FAF8",
    borderRadius: 10,
    padding: 9,
    borderWidth: 1,
    borderColor: "#EEF2EE",
    gap: 6,
  },
  miniMetric: { flex: 1 },
  miniMetricLabel: { fontSize: 9, fontWeight: "700", color: "#6B7280", letterSpacing: 0.3 },
  miniMetricValue: { fontSize: 11.5, fontWeight: "800", color: "#111827", marginTop: 2 },
  sectionTitle: { fontSize: 14, fontWeight: "800", color: "#111827" },
  actionsGrid: {
    flexDirection: "row",
    flexWrap: "wrap",
    justifyContent: "space-between",
    gap: 9,
  },
  actionTile: {
    width: "31%",
    backgroundColor: "#FFFFFF",
    borderRadius: 14,
    paddingVertical: 13,
    paddingHorizontal: 6,
    alignItems: "center",
    borderWidth: 1,
    borderColor: "#E5EFE4",
    elevation: 1,
  },
  actionIconCircle: {
    width: 38,
    height: 38,
    borderRadius: 19,
    alignItems: "center",
    justifyContent: "center",
    marginBottom: 6,
  },
  actionLabel: { fontSize: 11, fontWeight: "700", color: "#1F2937", textAlign: "center" },
  logsSectionHeader: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    marginTop: 2,
  },
  logsSubtitle: { fontSize: 10.5, color: "#6B7280", marginTop: 1 },
  refreshCircleBtn: {
    width: 32,
    height: 32,
    borderRadius: 16,
    backgroundColor: "#ECFDF5",
    alignItems: "center",
    justifyContent: "center",
    borderWidth: 1,
    borderColor: "#BBF7D0",
  },
  logsCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 14,
    padding: 14,
    borderWidth: 1,
    borderColor: "#E5EFE4",
  },
  emptyLogsBox: { alignItems: "center", paddingVertical: 16, gap: 6 },
  emptyCardTitle: { fontSize: 13.5, fontWeight: "800", color: "#374151", textAlign: "center" },
  emptyCardSub: { fontSize: 11.5, color: "#6B7280", textAlign: "center" },
  logRow: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    paddingVertical: 9,
    borderBottomWidth: 1,
    borderBottomColor: "#F3F4F6",
    gap: 10,
  },
  logActivity: { fontSize: 12.5, fontWeight: "700", color: "#111827" },
  logDate: { fontSize: 10.5, color: "#6B7280", marginTop: 2 },
  loadingCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 16,
    padding: 28,
    alignItems: "center",
    gap: 10,
  },
  loadingText: { fontSize: 12.5, color: "#4B5563", fontWeight: "600", textAlign: "center" },
  errorCard: {
    backgroundColor: "#FEF2F2",
    borderRadius: 16,
    padding: 20,
    alignItems: "center",
    borderWidth: 1,
    borderColor: "#FECACA",
    gap: 8,
  },
  errorText: { fontSize: 12.5, color: "#991B1B", fontWeight: "700", textAlign: "center" },
  retryBtn: { backgroundColor: "#2E7D32", paddingHorizontal: 16, paddingVertical: 8, borderRadius: 8 },
  retryBtnText: { color: "#FFFFFF", fontSize: 12.5, fontWeight: "700" },
  centeredModalOverlay: {
    flex: 1,
    backgroundColor: "rgba(15, 23, 42, 0.52)",
    justifyContent: "center",
    alignItems: "center",
    padding: 16,
  },
  floatingModalCard: {
    width: "100%",
    maxWidth: 368,
    maxHeight: "88%",
    backgroundColor: "#FFFFFF",
    borderRadius: 20,
    padding: 18,
    gap: 12,
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 10 },
    shadowOpacity: 0.18,
    shadowRadius: 20,
    elevation: 10,
  },
  modalHeaderRow: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    gap: 8,
  },
  modalHeaderTitleWrap: { flexDirection: "row", alignItems: "center", gap: 8 },
  modalTitle: { fontSize: 15.5, fontWeight: "800", color: "#111827" },
  modalLoadingBox: { alignItems: "center", paddingVertical: 20, gap: 8 },
  vehicleOptionCard: {
    flexDirection: "row",
    alignItems: "center",
    gap: 11,
    padding: 12,
    borderRadius: 14,
    borderWidth: 1.5,
    borderColor: "#E5E7EB",
    backgroundColor: "#FFFFFF",
    marginBottom: 10,
  },
  vehicleOptionSelected: {
    borderColor: "#2E7D32",
    backgroundColor: "#F0FDF4",
  },
  vehicleOptionName: { fontSize: 13.5, fontWeight: "800", color: "#111827" },
  vehicleOptionDesc: { fontSize: 11.5, color: "#4B5563", marginTop: 2 },
  assignedTag: { fontSize: 10.5, fontWeight: "700", color: "#15803D", marginTop: 2 },
  radioOuter: {
    width: 20,
    height: 20,
    borderRadius: 10,
    borderWidth: 2,
    borderColor: "#CBD5E1",
    alignItems: "center",
    justifyContent: "center",
  },
  radioOuterSelected: { borderColor: "#2E7D32" },
  radioInner: { width: 10, height: 10, borderRadius: 5, backgroundColor: "#2E7D32" },
  confirmBtn: {
    backgroundColor: "#2E7D32",
    borderRadius: 12,
    paddingVertical: 13,
    alignItems: "center",
    marginTop: 4,
  },
  confirmBtnDisabled: { backgroundColor: "#CBD5E1" },
  confirmBtnText: { color: "#FFFFFF", fontSize: 14, fontWeight: "800" },
  inputLabel: { fontSize: 12, fontWeight: "700", color: "#374151" },
  textInput: {
    borderWidth: 1,
    borderColor: "#D1D5DB",
    borderRadius: 10,
    paddingHorizontal: 12,
    paddingVertical: 9,
    fontSize: 13,
    color: "#111827",
  },
  pillRow: { flexDirection: "row", flexWrap: "wrap", gap: 7 },
  choicePill: {
    paddingHorizontal: 10,
    paddingVertical: 6,
    borderRadius: 999,
    borderWidth: 1,
    borderColor: "#D1D5DB",
    backgroundColor: "#F9FAFB",
  },
  choicePillActive: { borderColor: "#2E7D32", backgroundColor: "#DCFCE7" },
  choicePillText: { fontSize: 11.5, fontWeight: "600", color: "#374151" },
  choicePillTextActive: { color: "#15803D", fontWeight: "800" },
  checkRow: { flexDirection: "row", alignItems: "center", gap: 9, paddingVertical: 4 },
  checkText: { fontSize: 13, fontWeight: "600", color: "#1F2937" },
});
