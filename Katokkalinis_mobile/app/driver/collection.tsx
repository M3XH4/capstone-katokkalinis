import AsyncStorage from "@react-native-async-storage/async-storage";
import { MaterialCommunityIcons } from "@expo/vector-icons";
import { useFocusEffect, useRouter } from "expo-router";
import * as Haptics from "expo-haptics";
import React, { useCallback, useState } from "react";
import {
  ActivityIndicator,
  Alert,
  LayoutChangeEvent,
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
import DriverHotbar from "../../components/DriverHotbar";
import InitialsAvatar from "../../components/InitialsAvatar";
import KatokLogo from "../../components/KatokLogo";
import TopNotificationBanner from "../../components/TopNotificationBanner";
import VehicleIllustration from "../../components/VehicleIllustration";
import { apiRequest, getStoredAuthToken } from "../../services/api";
import {
  AssignedTruckInfo,
  getDriverAssignedRoutes,
  resolveMyAssignedTruck,
  updateDriverGarbageCapacity,
  updateDriverRouteProgress,
  updateDriverTruckStatus,
} from "../../services/driver";
import { fetchScopedProfile, getCachedScopedProfile } from "../../services/profileStorage";

function getCapacityStatus(fillPct: number | null): { label: string; bg: string; color: string } {
  if (fillPct === null) return { label: "UNSET", bg: "#F3F4F6", color: "#4B5563" };
  if (fillPct >= 95) return { label: "Full", bg: "#FEE2E2", color: "#B91C1C" };
  if (fillPct >= 75) return { label: "Near Full", bg: "#FEF3C7", color: "#B45309" };
  if (fillPct >= 40) return { label: "Moderate", bg: "#FEF3C7", color: "#B45309" };
  return { label: "Normal", bg: "#DCFCE7", color: "#15803D" };
}

export default function DriverActiveCollectionScreen() {
  const router = useRouter();

  const [driverName, setDriverName] = useState<string>("");
  const [driverId, setDriverId] = useState<number | undefined>(undefined);
  const [avatarUri, setAvatarUri] = useState<string | null>(null);
  const [unreadNotifCount, setUnreadNotifCount] = useState<number>(0);

  const [loading, setLoading] = useState<boolean>(true);
  const [refreshing, setRefreshing] = useState<boolean>(false);
  const [apiError, setApiError] = useState<string | null>(null);
  const [assignedTruck, setAssignedTruck] = useState<AssignedTruckInfo | null>(null);
  const [activeRoute, setActiveRoute] = useState<any | null>(null);
  const [updatingStatus, setUpdatingStatus] = useState<boolean>(false);

  // Screen 4: Update Garbage Capacity Modal
  const [capacityModalVisible, setCapacityModalVisible] = useState<boolean>(false);
  const [sliderPercent, setSliderPercent] = useState<number>(0);
  const [sliderTrackWidth, setSliderTrackWidth] = useState<number>(260);
  const [savingCapacity, setSavingCapacity] = useState<boolean>(false);

  // Issue Modal
  const [issueModalVisible, setIssueModalVisible] = useState<boolean>(false);
  const [issueCategory, setIssueCategory] = useState<string>("Vehicle Breakdown");
  const [issueDescription, setIssueDescription] = useState<string>("");
  const [submittingIssue, setSubmittingIssue] = useState<boolean>(false);

  const [banner, setBanner] = useState({
    visible: false,
    title: "",
    message: "",
    type: "info" as "truck" | "info" | "success" | "warning",
  });

  const loadProfile = useCallback(async () => {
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

  const loadActiveData = useCallback(async (isRefresh = false) => {
    const token = await getStoredAuthToken();
    if (!token) {
      router.replace("/driver/login" as any);
      return;
    }

    if (isRefresh) setRefreshing(true);
    else setLoading(true);
    setApiError(null);

    try {
      const [truck, routes, notifRes] = await Promise.all([
        resolveMyAssignedTruck(),
        getDriverAssignedRoutes({ driverId }),
        apiRequest("/notifications/latest").catch(() => null),
      ]);

      setAssignedTruck(truck);
      if (notifRes?.success && typeof notifRes.unread_count === "number") {
        setUnreadNotifCount(notifRes.unread_count);
      }

      const list = Array.isArray(routes) ? routes : [];
      const selected =
        list.find((r) => ["ongoing", "in_progress"].includes(String(r.status || "").toLowerCase())) ||
        list.find((r) => ["scheduled", "pending", "delayed"].includes(String(r.status || "").toLowerCase())) ||
        null;
      setActiveRoute(selected);

      setSliderPercent(truck?.fill_percentage != null ? Number(truck.fill_percentage) : 0);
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

  useFocusEffect(
    useCallback(() => {
      loadProfile();
      loadActiveData(false);
    }, [loadProfile, loadActiveData])
  );

  // Dynamic stop progress from actual assigned route
  const rawStops: any[] = Array.isArray(activeRoute?.collection_stops) ? activeRoute.collection_stops : [];
  const totalStops = rawStops.length;
  const completedCount = rawStops.filter((s) => String(s?.status || "").toLowerCase() === "completed").length;
  const completionPct = totalStops > 0 ? Math.round((completedCount / totalStops) * 100) : 0;

  const currentIdx = rawStops.findIndex((s) => String(s?.status || "").toLowerCase() !== "completed");
  const currentStop = currentIdx >= 0 ? rawStops[currentIdx] : null;
  const previousStop =
    currentIdx > 0
      ? rawStops[currentIdx - 1]
      : currentIdx === -1 && totalStops > 0
      ? rawStops[totalStops - 1]
      : null;
  const nextStop = currentIdx >= 0 && currentIdx + 1 < totalStops ? rawStops[currentIdx + 1] : null;

  const routeStatusLower = String(activeRoute?.status || "").toLowerCase();
  const isInProgress = routeStatusLower === "ongoing" || routeStatusLower === "in_progress";

  const maxCapTons = assignedTruck?.max_capacity_tons ?? assignedTruck?.capacity_tons ?? null;
  const fillPct = assignedTruck?.fill_percentage ?? null;
  const capStatus = getCapacityStatus(fillPct);

  const handleOpenCapacityModal = () => {
    if (!assignedTruck) {
      Alert.alert("No Vehicle Assigned", "Select a vehicle on the Driver Dashboard first.");
      return;
    }
    setSliderPercent(fillPct !== null ? fillPct : 0);
    setCapacityModalVisible(true);
  };

  const handleSliderLayout = (e: LayoutChangeEvent) => {
    if (e.nativeEvent.layout.width > 0) {
      setSliderTrackWidth(e.nativeEvent.layout.width);
    }
  };

  const handleSliderTouch = (locationX: number) => {
    if (sliderTrackWidth <= 0) return;
    const pct = Math.max(0, Math.min(100, Math.round((locationX / sliderTrackWidth) * 100)));
    setSliderPercent(pct);
  };

  const handleSaveCapacity = async () => {
    if (!assignedTruck) return;
    setSavingCapacity(true);
    try {
      const res = await updateDriverGarbageCapacity(sliderPercent, assignedTruck.truck_id);
      if (res.success) {
        try { await Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success); } catch {}
        setCapacityModalVisible(false);
        setBanner({
          visible: true,
          title: "Capacity Updated",
          message: `Saved ${res.fill_percentage ?? sliderPercent}% (${res.current_load_tons ?? "--"} / ${res.max_capacity_tons ?? "--"} tons).`,
          type: "success",
        });
        await loadActiveData(true);
      } else {
        Alert.alert("Update Failed", res.message || "Could not update garbage capacity.");
      }
    } finally {
      setSavingCapacity(false);
    }
  };

  const handleUpdateCollectionStatus = async () => {
    if (!activeRoute) return;
    setUpdatingStatus(true);
    try {
      if (!isInProgress) {
        if (assignedTruck) {
          await updateDriverTruckStatus("on_route", assignedTruck.truck_id, assignedTruck.plate_number);
        }
        const startRes = await updateDriverRouteProgress(Number(activeRoute.id), {
          action: "start_route",
          status: "ongoing",
        });
        if (startRes.success) {
          setBanner({ visible: true, title: "Collection Started", message: "Route is now IN PROGRESS.", type: "success" });
          await loadActiveData(true);
        } else {
          Alert.alert("Error", startRes.message || "Could not start route.");
        }
        return;
      }

      if (currentStop) {
        const stopLabel = currentStop.purok ? `${currentStop.name} (${currentStop.purok})` : currentStop.name;
        const res = await updateDriverRouteProgress(Number(activeRoute.id), {
          action: "complete_stop",
          stop_order: currentStop.stop_order || currentIdx + 1,
          stop_name: currentStop.name,
          completed: true,
        });
        if (res.success) {
          try { await Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success); } catch {}
          setBanner({
            visible: true,
            title: "Stop Completed",
            message: `${stopLabel} marked completed and synced to Super Admin.`,
            type: "success",
          });
          await loadActiveData(true);
        } else {
          Alert.alert("Error", res.message || "Could not update stop status.");
        }
      } else {
        const res = await updateDriverRouteProgress(Number(activeRoute.id), {
          action: "complete_route",
          status: "completed",
        });
        if (assignedTruck) {
          await updateDriverTruckStatus("available", assignedTruck.truck_id, assignedTruck.plate_number);
        }
        if (res.success) {
          setBanner({ visible: true, title: "Collection Completed", message: "All stops completed and synced.", type: "success" });
          await loadActiveData(true);
        } else {
          Alert.alert("Error", res.message || "Could not complete route.");
        }
      }
    } finally {
      setUpdatingStatus(false);
    }
  };

  const handleSubmitIssue = async () => {
    if (!activeRoute) return;
    if (!issueDescription.trim()) {
      Alert.alert("Description Required", "Please describe the issue.");
      return;
    }
    setSubmittingIssue(true);
    try {
      const res = await updateDriverRouteProgress(Number(activeRoute.id), {
        action: "report_issue",
        issue_type: issueCategory,
        issue_description: issueDescription.trim(),
      });
      if (res.success) {
        setIssueModalVisible(false);
        setIssueDescription("");
        setBanner({ visible: true, title: "Issue Reported", message: "Super Admin has been notified.", type: "warning" });
        await loadActiveData(true);
      } else {
        Alert.alert("Error", res.message || "Could not report issue.");
      }
    } finally {
      setSubmittingIssue(false);
    }
  };

  return (
    <View style={styles.webBackdrop}>
      <View style={styles.phoneShell}>
        <TopNotificationBanner
          visible={banner.visible}
          title={banner.title}
          message={banner.message}
          type={banner.type}
          onDismiss={() => setBanner((p) => ({ ...p, visible: false }))}
        />

        {/* COMPACT HEADER (Matches Reference Screen 3) */}
        <View style={styles.header}>
          <KatokLogo variant="header" />
          <View style={styles.headerRight}>
            <TouchableOpacity style={styles.iconBtn} onPress={() => router.push("/notifications" as any)}>
              <MaterialCommunityIcons name="bell-outline" size={21} color="#1F2937" />
              {unreadNotifCount > 0 && (
                <View style={styles.notifDot}>
                  <Text style={styles.notifDotText}>{unreadNotifCount > 9 ? "9+" : unreadNotifCount}</Text>
                </View>
              )}
            </TouchableOpacity>
            <TouchableOpacity style={styles.profileChip} onPress={() => router.push("/driver/profile" as any)}>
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
            <RefreshControl refreshing={refreshing} onRefresh={() => loadActiveData(true)} colors={["#2E7D32"]} />
          }
        >
          {loading && !refreshing ? (
            <View style={styles.centerCard}>
              <ActivityIndicator size="large" color="#2E7D32" />
              <Text style={styles.mutedText}>Loading active collection...</Text>
            </View>
          ) : apiError ? (
            <View style={styles.errorCard}>
              <MaterialCommunityIcons name="alert-circle-outline" size={28} color="#DC2626" />
              <Text style={styles.errorText}>{apiError}</Text>
              <TouchableOpacity style={styles.greenBtn} onPress={() => loadActiveData(false)}>
                <Text style={styles.greenBtnText}>Try Again</Text>
              </TouchableOpacity>
            </View>
          ) : !activeRoute ? (
            <View style={styles.centerCard}>
              <MaterialCommunityIcons name="truck-check-outline" size={40} color="#9CA3AF" />
              <Text style={styles.emptyTitle}>No Active Collection</Text>
              <Text style={styles.mutedText}>
                You have no active collection schedule assigned right now.
              </Text>
              <TouchableOpacity style={styles.outlineBtn} onPress={() => router.replace("/driver/dashboard" as any)}>
                <Text style={styles.outlineBtnText}>Back to Dashboard</Text>
              </TouchableOpacity>
            </View>
          ) : (
            <>
              {/* ACTIVE COLLECTION CARD (Matches Reference Screen 3) */}
              <View style={styles.card}>
                <View style={styles.rowBetween}>
                  <View style={styles.titleIconRow}>
                    <MaterialCommunityIcons name="truck-fast-outline" size={17} color="#2E7D32" />
                    <Text style={styles.cardTitle}>Active Collection</Text>
                  </View>
                  <View style={[styles.badge, { backgroundColor: isInProgress ? "#DCFCE7" : "#FEF3C7" }]}>
                    <Text style={[styles.badgeText, { color: isInProgress ? "#15803D" : "#B45309" }]}>
                      {isInProgress ? "IN PROGRESS" : String(activeRoute.status || "SCHEDULED").toUpperCase()}
                    </Text>
                  </View>
                </View>

                <View style={styles.activeHeroRow}>
                  <View>
                    <Text style={styles.bigCounter}>
                      {completedCount} / {totalStops}
                    </Text>
                    <Text style={styles.counterLabel}>Stops completed</Text>
                  </View>
                  <View style={{ flex: 1, alignItems: "flex-end" }}>
                    <Text style={styles.routeHeadline} numberOfLines={1}>
                      {activeRoute.route_name || activeRoute.barangay_name || "Assigned Route"}
                    </Text>
                    <Text style={styles.metaLine} numberOfLines={1}>
                      {activeRoute.barangay_name || activeRoute.barangay?.name || "--"}
                    </Text>
                  </View>
                </View>

                <View style={styles.progressTrack}>
                  <View style={[styles.progressFill, { width: `${completionPct}%` }]} />
                </View>
                <Text style={styles.progressCaption}>{completionPct}% of collection route completed</Text>
              </View>

              {/* GARBAGE CAPACITY CARD (Matches Reference Screen 3) */}
              <View style={styles.card}>
                <View style={styles.rowBetween}>
                  <View style={styles.titleIconRow}>
                    <MaterialCommunityIcons name="delete-variant" size={17} color="#2E7D32" />
                    <Text style={styles.cardTitle}>Garbage Capacity</Text>
                  </View>
                  <View style={[styles.badge, { backgroundColor: capStatus.bg }]}>
                    <Text style={[styles.badgeText, { color: capStatus.color }]}>{capStatus.label}</Text>
                  </View>
                </View>

                <View style={styles.capRow}>
                  <View style={{ flex: 1 }}>
                    <Text style={styles.bigCapPct}>
                      {fillPct !== null ? `${fillPct}%` : "--"}
                    </Text>
                    <Text style={styles.metaLine}>
                      {maxCapTons !== null
                        ? `${Number(assignedTruck?.current_load_tons || 0).toFixed(2)} / ${Number(maxCapTons).toFixed(2)} tons`
                        : assignedTruck?.capacity || "Max capacity not configured"}
                    </Text>
                  </View>
                  <View style={{ alignItems: "flex-end", gap: 6 }}>
                    <VehicleIllustration truckType={assignedTruck?.truck_type} width={66} height={42} />
                    <TouchableOpacity style={styles.viewDetailsBtn} onPress={handleOpenCapacityModal}>
                      <Text style={styles.viewDetailsBtnText}>View Details &gt;</Text>
                    </TouchableOpacity>
                  </View>
                </View>

                <View style={styles.progressTrack}>
                  <View
                    style={[
                      styles.progressFill,
                      {
                        width: `${fillPct !== null ? fillPct : 0}%`,
                        backgroundColor: (fillPct ?? 0) >= 85 ? "#DC2626" : (fillPct ?? 0) >= 60 ? "#D97706" : "#2E7D32",
                      },
                    ]}
                  />
                </View>
              </View>

              {/* CURRENT COLLECTION AREA CARD (Matches Reference Screen 3) */}
              <View style={styles.card}>
                <View style={styles.rowBetween}>
                  <View style={styles.titleIconRow}>
                    <MaterialCommunityIcons name="map-marker-outline" size={17} color="#2E7D32" />
                    <Text style={styles.cardTitle}>Current Collection Area</Text>
                  </View>
                  <View style={[styles.badge, { backgroundColor: "#DCFCE7" }]}>
                    <Text style={[styles.badgeText, { color: "#15803D" }]}>
                      {currentStop ? "COLLECTING" : "DONE"}
                    </Text>
                  </View>
                </View>

                <Text style={styles.areaHeadline}>
                  {currentStop ? currentStop.purok || currentStop.name : "All Stops Completed"}
                </Text>
                <Text style={styles.metaLine}>
                  {activeRoute.barangay_name || activeRoute.barangay?.name || "--"} &bull;{" "}
                  {currentStop ? `Step ${currentIdx + 1} of ${totalStops}` : `${totalStops} of ${totalStops} completed`}
                </Text>

                <View style={styles.areaKeyVals}>
                  <View style={styles.rowBetween}>
                    <Text style={styles.kvLabel}>Collection Status</Text>
                    <Text style={[styles.kvVal, { color: "#15803D" }]}>
                      {isInProgress ? "Ongoing" : String(activeRoute.status || "Scheduled")}
                    </Text>
                  </View>
                  <View style={styles.rowBetween}>
                    <Text style={styles.kvLabel}>Previous Stop</Text>
                    <Text style={styles.kvVal}>
                      {previousStop ? `${previousStop.purok || previousStop.name} • Completed` : "None"}
                    </Text>
                  </View>
                  <View style={styles.rowBetween}>
                    <Text style={styles.kvLabel}>Next Stop</Text>
                    <Text style={styles.kvVal}>
                      {nextStop ? nextStop.purok || nextStop.name : "None"}
                    </Text>
                  </View>
                </View>

                <TouchableOpacity
                  style={styles.viewLocationBtn}
                  onPress={() => router.push("/driver/map" as any)}
                >
                  <MaterialCommunityIcons name="map-marker-radius-outline" size={16} color="#2E7D32" />
                  <Text style={styles.viewLocationBtnText}>View Collection Location</Text>
                </TouchableOpacity>
              </View>

              {/* COLLECTION PROGRESS (Dynamic Vertical List matching Reference Screen 3) */}
              <View style={styles.card}>
                <Text style={styles.cardTitle}>Collection Progress</Text>
                {rawStops.length === 0 ? (
                  <View style={styles.emptyBox}>
                    <Text style={styles.emptyTitle}>No Collection Stops Available</Text>
                  </View>
                ) : (
                  <View style={styles.stopsList}>
                    {rawStops.map((stop, idx) => {
                      const isCompleted = String(stop?.status || "").toLowerCase() === "completed";
                      const isCurrent = !isCompleted && idx === currentIdx;
                      const stopLabel = stop.purok ? `${stop.name} — ${stop.purok}` : stop.name;

                      return (
                        <View
                          key={`${stop.name}-${idx}`}
                          style={[styles.stopRow, isCurrent && styles.stopRowCurrent]}
                        >
                          <View
                            style={[
                              styles.stopDot,
                              isCompleted
                                ? styles.stopDotDone
                                : isCurrent
                                ? styles.stopDotCurrent
                                : styles.stopDotUpcoming,
                            ]}
                          >
                            {isCompleted ? (
                              <MaterialCommunityIcons name="check" size={13} color="#FFFFFF" />
                            ) : isCurrent ? (
                              <MaterialCommunityIcons name="truck-fast" size={13} color="#FFFFFF" />
                            ) : (
                              <Text style={styles.stopDotNum}>{idx + 1}</Text>
                            )}
                          </View>
                          <View style={{ flex: 1 }}>
                            <Text style={[styles.stopName, isCurrent && { color: "#14532D" }]}>
                              {stopLabel}
                            </Text>
                            {stop.completed_at ? (
                              <Text style={styles.stopMeta}>Completed at {stop.completed_at}</Text>
                            ) : null}
                          </View>
                          <View
                            style={[
                              styles.badge,
                              isCompleted
                                ? { backgroundColor: "#DCFCE7" }
                                : isCurrent
                                ? { backgroundColor: "#FEF3C7" }
                                : { backgroundColor: "#F3F4F6" },
                            ]}
                          >
                            <Text
                              style={[
                                styles.badgeText,
                                isCompleted
                                  ? { color: "#15803D" }
                                  : isCurrent
                                  ? { color: "#B45309" }
                                  : { color: "#6B7280" },
                              ]}
                            >
                              {isCompleted ? "Completed" : isCurrent ? "Collecting" : "Upcoming"}
                            </Text>
                          </View>
                        </View>
                      );
                    })}
                  </View>
                )}
              </View>

              {/* ACTION BUTTONS (Matches Reference Screen 3) */}
              <TouchableOpacity
                style={styles.primaryActionBtn}
                onPress={handleUpdateCollectionStatus}
                disabled={updatingStatus}
              >
                {updatingStatus ? (
                  <ActivityIndicator size="small" color="#FFFFFF" />
                ) : (
                  <>
                    <MaterialCommunityIcons name="check-circle-outline" size={19} color="#FFFFFF" />
                    <Text style={styles.primaryActionText}>Update Collection Status</Text>
                  </>
                )}
              </TouchableOpacity>

              <TouchableOpacity style={styles.reportIssueBtn} onPress={() => setIssueModalVisible(true)}>
                <MaterialCommunityIcons name="alert-outline" size={19} color="#DC2626" />
                <Text style={styles.reportIssueText}>Report Issue</Text>
              </TouchableOpacity>
            </>
          )}
        </ScrollView>

        {/* SCREEN 4: UPDATE GARBAGE CAPACITY MODAL (Centered Floating Card matching Reference Screen 4) */}
        <Modal
          visible={capacityModalVisible}
          transparent
          animationType="fade"
          onRequestClose={() => setCapacityModalVisible(false)}
        >
          <View style={styles.centeredModalOverlay}>
            <View style={styles.floatingModalCard}>
              <View style={styles.rowBetween}>
                <View style={styles.titleIconRow}>
                  <MaterialCommunityIcons name="truck-check-outline" size={19} color="#2E7D32" />
                  <Text style={styles.modalTitle}>Update Garbage Capacity</Text>
                </View>
                <TouchableOpacity onPress={() => setCapacityModalVisible(false)}>
                  <MaterialCommunityIcons name="close" size={20} color="#4B5563" />
                </TouchableOpacity>
              </View>
              <Text style={styles.modalDesc}>
                Select the current capacity of the truck, including any attachments you are using.
              </Text>

              {/* Supported Base Capacity Card (from DB; no invented extension attachment) */}
              <View style={styles.capacityConfigCard}>
                <VehicleIllustration truckType={assignedTruck?.truck_type} width={72} height={46} />
                <View style={{ flex: 1 }}>
                  <Text style={styles.configCardTitle}>Base Capacity (Standard)</Text>
                  <Text style={styles.configCardPct}>{sliderPercent}%</Text>
                  <Text style={styles.configCardSub}>
                    {maxCapTons !== null ? `Max ${Number(maxCapTons).toFixed(2)} tons` : "Max capacity not set in DB"}
                  </Text>
                </View>
                <MaterialCommunityIcons name="check-circle" size={22} color="#2E7D32" />
              </View>

              {/* ESTIMATED FILL LEVEL SLIDER (0% - 100%) */}
              <View style={styles.sliderSection}>
                <View style={styles.rowBetween}>
                  <Text style={styles.sliderLabel}>Estimated Fill Level</Text>
                  <View style={styles.sliderPctPill}>
                    <Text style={styles.sliderPctPillText}>{sliderPercent}%</Text>
                  </View>
                </View>

                <View
                  style={styles.sliderTrackWrap}
                  onLayout={handleSliderLayout}
                  onStartShouldSetResponder={() => true}
                  onMoveShouldSetResponder={() => true}
                  onResponderGrant={(e) => handleSliderTouch(e.nativeEvent.locationX)}
                  onResponderMove={(e) => handleSliderTouch(e.nativeEvent.locationX)}
                >
                  <View style={styles.sliderTrackBg}>
                    <View style={[styles.sliderTrackFill, { width: `${sliderPercent}%` }]} />
                  </View>
                  <View style={[styles.sliderThumb, { left: `${sliderPercent}%` }]} />
                </View>

                <View style={styles.rowBetween}>
                  <Text style={styles.sliderBound}>0% (Empty)</Text>
                  <View style={styles.stepperRow}>
                    <TouchableOpacity
                      style={styles.stepperBtn}
                      onPress={() => setSliderPercent((p) => Math.max(0, p - 5))}
                    >
                      <Text style={styles.stepperBtnText}>-5%</Text>
                    </TouchableOpacity>
                    <TouchableOpacity
                      style={styles.stepperBtn}
                      onPress={() => setSliderPercent((p) => Math.min(100, p + 5))}
                    >
                      <Text style={styles.stepperBtnText}>+5%</Text>
                    </TouchableOpacity>
                  </View>
                  <Text style={styles.sliderBound}>100% (Full)</Text>
                </View>
              </View>

              {/* INFORMATION CALLOUT */}
              <View style={styles.infoBox}>
                <MaterialCommunityIcons name="information-outline" size={17} color="#15803D" />
                <Text style={styles.infoBoxText}>
                  {maxCapTons !== null
                    ? `Current estimated load: ${(maxCapTons * (sliderPercent / 100)).toFixed(2)} of ${maxCapTons.toFixed(2)} tons (standard vehicle capacity configured by Super Admin).`
                    : "Maximum vehicle capacity is configured by Super Admin in the database."}
                </Text>
              </View>

              {/* MODAL BUTTONS */}
              <TouchableOpacity
                style={styles.primaryActionBtn}
                onPress={handleSaveCapacity}
                disabled={savingCapacity}
              >
                {savingCapacity ? (
                  <ActivityIndicator size="small" color="#FFFFFF" />
                ) : (
                  <>
                    <MaterialCommunityIcons name="check" size={19} color="#FFFFFF" />
                    <Text style={styles.primaryActionText}>Save Capacity</Text>
                  </>
                )}
              </TouchableOpacity>

              <TouchableOpacity style={styles.cancelBtn} onPress={() => setCapacityModalVisible(false)}>
                <Text style={styles.cancelBtnText}>Cancel</Text>
              </TouchableOpacity>
            </View>
          </View>
        </Modal>

        {/* REPORT ISSUE MODAL */}
        <Modal
          visible={issueModalVisible}
          transparent
          animationType="fade"
          onRequestClose={() => setIssueModalVisible(false)}
        >
          <View style={styles.centeredModalOverlay}>
            <View style={styles.floatingModalCard}>
              <View style={styles.rowBetween}>
                <Text style={styles.modalTitle}>Report Issue</Text>
                <TouchableOpacity onPress={() => setIssueModalVisible(false)}>
                  <MaterialCommunityIcons name="close" size={20} color="#4B5563" />
                </TouchableOpacity>
              </View>
              <View style={styles.pillRow}>
                {["Vehicle Breakdown", "Road Blocked", "Full Capacity", "Other"].map((cat) => (
                  <TouchableOpacity
                    key={cat}
                    style={[styles.choicePill, issueCategory === cat && styles.choicePillActive]}
                    onPress={() => setIssueCategory(cat)}
                  >
                    <Text style={[styles.choicePillText, issueCategory === cat && styles.choicePillTextActive]}>
                      {cat}
                    </Text>
                  </TouchableOpacity>
                ))}
              </View>
              <TextInput
                style={styles.textInput}
                multiline
                placeholder="Describe the issue..."
                value={issueDescription}
                onChangeText={setIssueDescription}
              />
              <TouchableOpacity
                style={[styles.primaryActionBtn, { backgroundColor: "#DC2626" }]}
                onPress={handleSubmitIssue}
                disabled={submittingIssue}
              >
                <Text style={styles.primaryActionText}>
                  {submittingIssue ? "Submitting..." : "Submit Issue"}
                </Text>
              </TouchableOpacity>
            </View>
          </View>
        </Modal>

        {/* BOTTOM NAVIGATION: Collection highlighted */}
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
  scrollContent: { padding: 14, paddingBottom: 92, gap: 12 },
  card: {
    backgroundColor: "#FFFFFF",
    borderRadius: 16,
    padding: 14,
    borderWidth: 1,
    borderColor: "#E2EDE1",
    elevation: 2,
    gap: 8,
  },
  rowBetween: { flexDirection: "row", alignItems: "center", justifyContent: "space-between", gap: 8 },
  titleIconRow: { flexDirection: "row", alignItems: "center", gap: 6 },
  cardTitle: { fontSize: 14, fontWeight: "800", color: "#111827" },
  badge: { paddingHorizontal: 9, paddingVertical: 3, borderRadius: 999 },
  badgeText: { fontSize: 10, fontWeight: "800" },
  activeHeroRow: { flexDirection: "row", alignItems: "center", justifyContent: "space-between", gap: 12 },
  bigCounter: { fontSize: 24, fontWeight: "900", color: "#111827" },
  counterLabel: { fontSize: 11, color: "#6B7280", fontWeight: "600" },
  routeHeadline: { fontSize: 14.5, fontWeight: "800", color: "#14532D" },
  metaLine: { fontSize: 11.5, color: "#4B5563", fontWeight: "500" },
  progressTrack: { height: 8, borderRadius: 999, backgroundColor: "#E5E7EB", overflow: "hidden" },
  progressFill: { height: "100%", backgroundColor: "#2E7D32", borderRadius: 999 },
  progressCaption: { fontSize: 11, color: "#6B7280", fontWeight: "600" },
  capRow: { flexDirection: "row", alignItems: "center", justifyContent: "space-between", gap: 10 },
  bigCapPct: { fontSize: 28, fontWeight: "900", color: "#2E7D32" },
  viewDetailsBtn: {
    backgroundColor: "#F0FDF4",
    borderWidth: 1,
    borderColor: "#BBF7D0",
    paddingHorizontal: 10,
    paddingVertical: 5,
    borderRadius: 8,
  },
  viewDetailsBtnText: { fontSize: 11, fontWeight: "800", color: "#15803D" },
  areaHeadline: { fontSize: 16, fontWeight: "800", color: "#111827" },
  areaKeyVals: {
    backgroundColor: "#F8FAF8",
    borderRadius: 10,
    padding: 10,
    borderWidth: 1,
    borderColor: "#EEF2EE",
    gap: 5,
  },
  kvLabel: { fontSize: 11.5, color: "#6B7280", fontWeight: "600" },
  kvVal: { fontSize: 12, color: "#111827", fontWeight: "700" },
  viewLocationBtn: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 6,
    backgroundColor: "#F0FDF4",
    borderWidth: 1,
    borderColor: "#BBF7D0",
    paddingVertical: 8,
    borderRadius: 10,
  },
  viewLocationBtnText: { fontSize: 12, fontWeight: "800", color: "#15803D" },
  stopsList: { gap: 7, marginTop: 2 },
  stopRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 9,
    padding: 9,
    borderRadius: 11,
    borderWidth: 1,
    borderColor: "#EEF2EE",
    backgroundColor: "#FFFFFF",
  },
  stopRowCurrent: {
    borderColor: "#F59E0B",
    backgroundColor: "#FFFBEB",
  },
  stopDot: {
    width: 24,
    height: 24,
    borderRadius: 12,
    alignItems: "center",
    justifyContent: "center",
  },
  stopDotDone: { backgroundColor: "#2E7D32" },
  stopDotCurrent: { backgroundColor: "#D97706" },
  stopDotUpcoming: { backgroundColor: "#E5E7EB" },
  stopDotNum: { fontSize: 11, fontWeight: "800", color: "#374151" },
  stopName: { fontSize: 12.5, fontWeight: "700", color: "#111827" },
  stopMeta: { fontSize: 10.5, color: "#6B7280", marginTop: 1 },
  primaryActionBtn: {
    backgroundColor: "#2E7D32",
    borderRadius: 12,
    paddingVertical: 13,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 8,
  },
  primaryActionText: { color: "#FFFFFF", fontSize: 14, fontWeight: "800" },
  reportIssueBtn: {
    backgroundColor: "#FFFFFF",
    borderRadius: 12,
    paddingVertical: 12,
    borderWidth: 1.5,
    borderColor: "#FECACA",
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 7,
  },
  reportIssueText: { color: "#DC2626", fontSize: 13.5, fontWeight: "800" },
  centerCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 16,
    padding: 28,
    alignItems: "center",
    gap: 10,
    borderWidth: 1,
    borderColor: "#E5EFE4",
  },
  emptyBox: { alignItems: "center", paddingVertical: 14 },
  emptyTitle: { fontSize: 14.5, fontWeight: "800", color: "#374151" },
  mutedText: { fontSize: 12, color: "#6B7280", textAlign: "center" },
  outlineBtn: {
    marginTop: 6,
    paddingHorizontal: 16,
    paddingVertical: 9,
    borderRadius: 10,
    borderWidth: 1.5,
    borderColor: "#2E7D32",
  },
  outlineBtnText: { color: "#2E7D32", fontWeight: "700", fontSize: 13 },
  errorCard: {
    backgroundColor: "#FEF2F2",
    borderRadius: 16,
    padding: 20,
    alignItems: "center",
    gap: 8,
    borderWidth: 1,
    borderColor: "#FECACA",
  },
  errorText: { fontSize: 12.5, color: "#991B1B", fontWeight: "700", textAlign: "center" },
  greenBtn: { backgroundColor: "#2E7D32", paddingHorizontal: 16, paddingVertical: 8, borderRadius: 8 },
  greenBtnText: { color: "#FFFFFF", fontWeight: "700", fontSize: 12.5 },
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
    gap: 11,
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 10 },
    shadowOpacity: 0.18,
    shadowRadius: 20,
    elevation: 10,
  },
  modalTitle: { fontSize: 15.5, fontWeight: "800", color: "#111827" },
  modalDesc: { fontSize: 12, color: "#4B5563", lineHeight: 17 },
  capacityConfigCard: {
    flexDirection: "row",
    alignItems: "center",
    gap: 12,
    padding: 12,
    borderRadius: 14,
    borderWidth: 1.5,
    borderColor: "#2E7D32",
    backgroundColor: "#F0FDF4",
  },
  configCardTitle: { fontSize: 13, fontWeight: "800", color: "#14532D" },
  configCardPct: { fontSize: 20, fontWeight: "900", color: "#2E7D32", marginTop: 1 },
  configCardSub: { fontSize: 11.5, color: "#374151" },
  sliderSection: { gap: 7, marginTop: 2 },
  sliderLabel: { fontSize: 13, fontWeight: "800", color: "#111827" },
  sliderPctPill: {
    backgroundColor: "#2E7D32",
    paddingHorizontal: 9,
    paddingVertical: 3,
    borderRadius: 8,
  },
  sliderPctPillText: { fontSize: 12, fontWeight: "800", color: "#FFFFFF" },
  sliderTrackWrap: { height: 32, justifyContent: "center", position: "relative" },
  sliderTrackBg: { height: 9, borderRadius: 999, backgroundColor: "#E5E7EB", overflow: "hidden" },
  sliderTrackFill: { height: "100%", backgroundColor: "#2E7D32", borderRadius: 999 },
  sliderThumb: {
    position: "absolute",
    width: 22,
    height: 22,
    borderRadius: 11,
    backgroundColor: "#2E7D32",
    borderWidth: 3,
    borderColor: "#FFFFFF",
    marginLeft: -11,
    elevation: 3,
  },
  sliderBound: { fontSize: 10.5, color: "#6B7280", fontWeight: "700" },
  stepperRow: { flexDirection: "row", gap: 8 },
  stepperBtn: {
    paddingHorizontal: 10,
    paddingVertical: 4,
    borderRadius: 7,
    backgroundColor: "#F3F4F6",
    borderWidth: 1,
    borderColor: "#D1D5DB",
  },
  stepperBtnText: { fontSize: 11.5, fontWeight: "700", color: "#1F2937" },
  infoBox: {
    flexDirection: "row",
    alignItems: "flex-start",
    gap: 8,
    backgroundColor: "#F0FDF4",
    borderWidth: 1,
    borderColor: "#BBF7D0",
    borderRadius: 10,
    padding: 9,
  },
  infoBoxText: { flex: 1, fontSize: 11.5, color: "#166534", lineHeight: 16 },
  cancelBtn: {
    backgroundColor: "#FFFFFF",
    borderWidth: 1,
    borderColor: "#D1D5DB",
    borderRadius: 12,
    paddingVertical: 11,
    alignItems: "center",
  },
  cancelBtnText: { fontSize: 13.5, fontWeight: "700", color: "#374151" },
  pillRow: { flexDirection: "row", flexWrap: "wrap", gap: 7 },
  choicePill: {
    paddingHorizontal: 10,
    paddingVertical: 6,
    borderRadius: 999,
    borderWidth: 1,
    borderColor: "#D1D5DB",
    backgroundColor: "#F9FAFB",
  },
  choicePillActive: { borderColor: "#DC2626", backgroundColor: "#FEE2E2" },
  choicePillText: { fontSize: 11.5, fontWeight: "600", color: "#374151" },
  choicePillTextActive: { color: "#B91C1C", fontWeight: "800" },
  textInput: {
    borderWidth: 1,
    borderColor: "#D1D5DB",
    borderRadius: 10,
    paddingHorizontal: 12,
    paddingVertical: 9,
    height: 76,
    textAlignVertical: "top",
    fontSize: 13,
    color: "#111827",
  },
});
