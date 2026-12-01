import AsyncStorage from "@react-native-async-storage/async-storage";
import { MaterialCommunityIcons } from "@expo/vector-icons";
import { useRouter } from "expo-router";
import * as Haptics from "expo-haptics";
import React, { useEffect, useState } from "react";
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
import TopNotificationBanner from "../../components/TopNotificationBanner";
import {
  BarangayItem,
  CollectionLogItem,
  correctTypoCollectionLog,
  finalizeCollectionLog,
  getBarangays1to40,
  getDriverCollectionLogs,
  submitCollectionLog,
  updateDriverTruckStatus,
} from "../../services/driver";
import { getDssRoutes } from "../../services/dss";

const ROUTE_DEFINITIONS = [
  { id: 1, label: "Route 1", truck: "KAL-101", sector: "Poblacion North", start: 1, end: 10 },
  { id: 2, label: "Route 2", truck: "KAL-102", sector: "Central Poblacion", start: 11, end: 20 },
  { id: 3, label: "Route 3", truck: "KAL-103", sector: "East Poblacion", start: 21, end: 30 },
  { id: 4, label: "Route 4", truck: "KAL-104", sector: "South Poblacion", start: 31, end: 40 },
] as const;

export default function DriverDashboard() {
  const router = useRouter();
  const [userName, setUserName] = useState("John Driver");
  const [routesList, setRoutesList] = useState<
    Array<{ id: number; label: string; truck: string; sector: string; start: number; end: number }>
  >([...ROUTE_DEFINITIONS]);
  const [selectedRoute, setSelectedRoute] = useState<number>(1);
  const activeRoute = routesList.find((r) => r.id === selectedRoute) || routesList[0];
  const truckPlate = activeRoute.truck;
  const [isCollecting, setIsCollecting] = useState(false);
  const [routeCompleted, setRouteCompleted] = useState(false);

  // Barangay data
  const [barangaysList, setBarangaysList] = useState<BarangayItem[]>([]);
  const [selectedBrgy, setSelectedBrgy] = useState("Barangay 1");
  const [selectedBrgyId, setSelectedBrgyId] = useState<number | undefined>(1);

  const routeBarangays: BarangayItem[] = Array.from(
    { length: activeRoute.end - activeRoute.start + 1 },
    (_, idx) => {
      const num = activeRoute.start + idx;
      const found = barangaysList.find(
        (b) => b.name === `Barangay ${num}` || b.id === num
      );
      return (
        found || ({
          id: num,
          number: num,
          name: `Barangay ${num}`,
          code: `BRG-${num.toString().padStart(3, "0")}`,
          city: "Cagayan de Oro",
          latitude: 8.4542,
          longitude: 124.6319,
          route_number: activeRoute.id,
          route_name: activeRoute.label,
          assigned_truck: activeRoute.truck,
          description: `${activeRoute.sector} • Route #${activeRoute.id}`,
        } as BarangayItem)
      );
    }
  );

  // Collection Logs
  const [collectionLogs, setCollectionLogs] = useState<CollectionLogItem[]>([]);
  const [loadingLogs, setLoadingLogs] = useState(false);

  // Record Collection Modal (Insert-Only)
  const [recordModalVisible, setRecordModalVisible] = useState(false);
  const [amountCollected, setAmountCollected] = useState("");
  const [unit] = useState("tons");
  const [wasteType, setWasteType] = useState("Residual");
  const [notes, setNotes] = useState("");
  const [submittingLog, setSubmittingLog] = useState(false);

  // Typo Edit Modal (Before Finalization)
  const [editModalVisible, setEditModalVisible] = useState(false);
  const [editingLog, setEditingLog] = useState<CollectionLogItem | null>(null);
  const [correctedAmount, setCorrectedAmount] = useState("");
  const [correctionReason, setCorrectionReason] = useState("Typographical correction from driver mobile app");
  const [savingCorrection, setSavingCorrection] = useState(false);

  // Audit Trail Modal
  const [auditModalVisible, setAuditModalVisible] = useState(false);
  const [viewingAuditsLog, setViewingAuditsLog] = useState<CollectionLogItem | null>(null);

  // Top Banner
  const [banner, setBanner] = useState({
    visible: false,
    title: "",
    message: "",
    type: "truck" as "truck" | "info" | "success" | "warning",
  });

  useEffect(() => {
    loadUserData();
    checkCollectionState();
    loadBarangays();
    loadCollectionLogs();
    getDssRoutes().then((routes) => {
      if (routes && routes.length > 0) {
        setRoutesList(
          routes.map((r) => {
            const def = ROUTE_DEFINITIONS.find((d) => d.id === r.route_number);
            return {
              id: r.route_number || r.id,
              label: r.name || `Route ${r.route_number}`,
              truck: r.default_truck_code || r.route_code,
              sector: r.sector || def?.sector || "CDO Sector",
              start: def?.start ?? 1,
              end: def?.end ?? 10,
            };
          })
        );
      }
    });
  }, []);

  const loadUserData = async () => {
    try {
      const name = await AsyncStorage.getItem("userName");
      if (name) setUserName(name);
    } catch (e) {
      console.error(e);
    }
  };

  const checkCollectionState = async () => {
    try {
      const collecting = await AsyncStorage.getItem("driver_is_collecting");
      if (collecting === "true") setIsCollecting(true);
    } catch (e) {
      console.error(e);
    }
  };

  const loadBarangays = async () => {
    try {
      const data = await getBarangays1to40();
      setBarangaysList(data);
    } catch (e) {
      console.warn("Could not load barangays 1-40:", e);
    }
  };

  const loadCollectionLogs = async () => {
    try {
      setLoadingLogs(true);
      const logs = await getDriverCollectionLogs({ myLogsOnly: true });
      setCollectionLogs(logs);
    } catch (e) {
      console.warn("Could not load collection logs:", e);
    } finally {
      setLoadingLogs(false);
    }
  };

  const handleStartCollection = async () => {
    setIsCollecting(true);
    setRouteCompleted(false);
    await AsyncStorage.setItem("driver_is_collecting", "true");

    // Broadcast status update to backend & web live
    updateDriverTruckStatus("on_route", undefined, truckPlate).catch((err) => {
      console.warn("Could not sync truck on_route status to server:", err);
    });

    setBanner({
      visible: true,
      title: "Collection Started",
      message: "Truck status updated to ON ROUTE. Broadcasting live to central web dashboard.",
      type: "truck",
    });
  };

  const handleEndCollection = async () => {
    Alert.alert(
      "End Collection",
      "Are you sure you want to end current collection run and return to depot?",
      [
        { text: "Cancel", style: "cancel" },
        {
          text: "End Run",
          style: "destructive",
          onPress: async () => {
            setIsCollecting(false);
            await AsyncStorage.setItem("driver_is_collecting", "false");

            // Broadcast status update to backend & web live
            updateDriverTruckStatus("available", undefined, truckPlate).catch((err) => {
              console.warn("Could not sync truck available status to server:", err);
            });

            setBanner({
              visible: true,
              title: "Collection Ended",
              message: "Truck status updated to AVAILABLE on web dashboard. Remember to finalize collection logs.",
              type: "info",
            });
          },
        },
      ]
    );
  };


  // 1. Submit New Collection Log (Insert-Only)
  const handleSaveCollectionRecord = async () => {
    const amountVal = parseFloat(amountCollected);
    if (isNaN(amountVal) || amountVal <= 0) {
      Alert.alert("Validation Error", "Please enter a valid amount collected (e.g. 3.5 tons).");
      return;
    }

    try {
      setSubmittingLog(true);
      const res = await submitCollectionLog({
        amount_collected: amountVal,
        unit,
        barangay_name: selectedBrgy,
        barangay_id: selectedBrgyId,
        waste_type: wasteType,
        notes: notes.trim() || undefined,
      });

      if (res?.success) {
        try {
          await Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success);
        } catch {
          // Haptics fallback
        }
        setRecordModalVisible(false);
        setAmountCollected("");
        setNotes("");

        setBanner({
          visible: true,
          title: "Collection Logged (Insert-Only)",
          message: `Saved ${amountVal} ${unit} for ${selectedBrgy}. Server timestamp recorded.`,
          type: "success",
        });

        // Reload logs list
        loadCollectionLogs();
      } else {
        Alert.alert("Submission Failed", res?.message || "Could not save collection log.");
      }
    } catch (err: any) {
      console.error(err);
      Alert.alert("Network/Server Error", err?.message || "Could not record collection.");
    } finally {
      setSubmittingLog(false);
    }
  };

  // 2. Open Typo Correction Modal
  const openTypoEditModal = (log: CollectionLogItem) => {
    if (log.is_finalized) {
      Alert.alert("Record Locked", "This collection entry is finalized and cannot be modified.");
      return;
    }
    setEditingLog(log);
    setCorrectedAmount(String(log.amount_collected));
    setCorrectionReason("Driver corrected typographical error prior to finalization");
    setEditModalVisible(true);
  };

  // 3. Save Typo Correction
  const handleSaveCorrection = async () => {
    if (!editingLog) return;
    const newAmt = parseFloat(correctedAmount);
    if (isNaN(newAmt) || newAmt <= 0) {
      Alert.alert("Validation", "Please enter a valid corrected amount.");
      return;
    }

    try {
      setSavingCorrection(true);
      const res = await correctTypoCollectionLog(editingLog.id, {
        amount_collected: newAmt,
        reason: correctionReason,
      });

      if (res?.success) {
        setEditModalVisible(false);
        setEditingLog(null);
        setBanner({
          visible: true,
          title: "Correction Saved",
          message: `Updated amount to ${newAmt} tons. Audit trail logged.`,
          type: "info",
        });
        loadCollectionLogs();
      } else {
        Alert.alert("Correction Failed", res?.message || "Could not save correction.");
      }
    } catch (err: any) {
      Alert.alert("Error", err?.message || "Could not save typographical correction.");
    } finally {
      setSavingCorrection(false);
    }
  };

  // 4. Finalize & Permanently Lock Log
  const handleFinalizeLog = (log: CollectionLogItem) => {
    if (log.is_finalized) {
      Alert.alert("Already Finalized", "This log is already locked permanently.");
      return;
    }

    Alert.alert(
      "Finalize & Permanently Lock",
      `Are you sure you want to finalize ${log.amount_collected} ${log.unit} for ${log.barangay_name}?\n\nOnce finalized, this entry is locked and can NEVER be edited or deleted.`,
      [
        { text: "Cancel", style: "cancel" },
        {
          text: "Yes, Finalize & Lock",
          style: "default",
          onPress: async () => {
            try {
              const res = await finalizeCollectionLog(log.id);
              if (res?.success) {
                try {
                  await Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success);
                } catch {
                  // Haptics fallback
                }
                setBanner({
                  visible: true,
                  title: "Record Locked",
                  message: `Collection log #${log.id} is now permanently finalized.`,
                  type: "success",
                });
                loadCollectionLogs();
              } else {
                Alert.alert("Finalize Failed", res?.message || "Could not finalize record.");
              }
            } catch (err: any) {
              Alert.alert("Error", err?.message || "Could not finalize collection record.");
            }
          },
        },
      ]
    );
  };


  return (
    <View style={styles.container}>
      <TopNotificationBanner
        visible={banner.visible}
        title={banner.title}
        message={banner.message}
        type={banner.type}
        onDismiss={() => setBanner((prev: any) => ({ ...prev, visible: false }))}
      />

      {/* TOP HEADER */}
      <View style={styles.topHeader}>
        <KatokLogo variant="header" showTagline={false} />

        <TouchableOpacity
          style={styles.greetingRight}
          activeOpacity={0.85}
          onPress={() => router.push("/driver/profile" as any)}
        >
          <View style={styles.greetingTextContainer}>
            <Text style={styles.greetingTitle}>Hello, {userName}!</Text>
            <View style={styles.statusBadgeRow}>
              <View style={[styles.statusDot, isCollecting ? styles.statusDotActive : styles.statusDotIdle]} />
              <Text style={styles.greetingSub}>
                {routeCompleted ? "Route Done" : isCollecting ? "Collecting" : "On Standby"}
              </Text>
            </View>
          </View>
          <View style={styles.avatarCircle}>
            <MaterialCommunityIcons name="account" size={22} color="#2E7D32" />
          </View>
        </TouchableOpacity>
      </View>

      <ScrollView
        contentContainerStyle={styles.scrollContent}
        showsVerticalScrollIndicator={false}
      >
        {/* HERO CARD */}
        <View style={styles.heroCard}>
          <View style={styles.heroLeft}>
            <View style={styles.truckPlateBadge}>
              <MaterialCommunityIcons name="truck-check" size={14} color="#2E7D32" />
              <Text style={styles.truckPlateText}>Truck {truckPlate}</Text>
            </View>
            <Text style={styles.heroTitle}>Compactor Route #0{activeRoute.id}</Text>
            <Text style={styles.heroSubtitle}>
              Barangays {activeRoute.start} - {activeRoute.end} • {activeRoute.sector} CDO
            </Text>
            <View style={styles.stopsIndicatorRow}>
              <MaterialCommunityIcons name="map-marker-path" size={14} color="#1E5E22" />
              <Text style={styles.stopsIndicatorText}>
                {routeCompleted ? "All Stops Cleared" : isCollecting ? "Active Collection Run" : "Standby for Run"}
              </Text>
            </View>
          </View>

          <View style={styles.heroRightStatus}>
            <View
              style={[
                styles.liveStatusPill,
                routeCompleted ? styles.liveStatusCompleted : isCollecting ? styles.liveStatusCollecting : styles.liveStatusStandby,
              ]}
            >
              <Text
                style={[
                  styles.liveStatusPillText,
                  routeCompleted ? styles.liveStatusTextCompleted : isCollecting ? styles.liveStatusTextCollecting : styles.liveStatusTextStandby,
                ]}
              >
                {routeCompleted ? "COMPLETED" : isCollecting ? "ACTIVE" : "READY"}
              </Text>
            </View>
          </View>
        </View>

        {/* QUICK ACTIONS */}
        <Text style={styles.sectionTitle}>Driver Quick Actions</Text>

        <View style={styles.quickActionsGrid}>
          {/* Action 1: Record Collection */}
          <TouchableOpacity
            style={[styles.actionGridCard, { borderColor: "#81C784" }]}
            activeOpacity={0.85}
            onPress={() => setRecordModalVisible(true)}
          >
            <View style={[styles.actionIconBox, { backgroundColor: "#E8F5E9" }]}>
              <MaterialCommunityIcons name="plus-box" size={26} color="#2E7D32" />
            </View>
            <Text style={[styles.actionLabel, { fontWeight: "800", color: "#1E331B" }]}>Record Log</Text>
          </TouchableOpacity>

          {/* Action 2: Start Collection */}
          <TouchableOpacity
            style={[styles.actionGridCard, isCollecting && styles.actionGridCardDisabled]}
            activeOpacity={0.85}
            onPress={handleStartCollection}
          >
            <View style={[styles.actionIconBox, { backgroundColor: "#E3F2FD" }]}>
              <MaterialCommunityIcons name="play-circle-outline" size={26} color="#1976D2" />
            </View>
            <Text style={styles.actionLabel}>Start Run</Text>
          </TouchableOpacity>

          {/* Action 3: QR & DSS Trip Workflow */}
          <TouchableOpacity
            style={styles.actionGridCard}
            activeOpacity={0.85}
            onPress={() => router.push("/driver/dss-trip" as any)}
          >
            <View style={[styles.actionIconBox, { backgroundColor: "#E8F5E9" }]}>
              <MaterialCommunityIcons name="qrcode-scan" size={24} color="#15803D" />
            </View>
            <Text style={styles.actionLabel}>QR &amp; DSS Trip</Text>
          </TouchableOpacity>

          {/* Action 3b: Route Map */}
          <TouchableOpacity
            style={styles.actionGridCard}
            activeOpacity={0.85}
            onPress={() => router.push("/driver/map" as any)}
          >
            <View style={[styles.actionIconBox, { backgroundColor: "#FFF3E0" }]}>
              <MaterialCommunityIcons name="map-marker-radius" size={24} color="#E65100" />
            </View>
            <Text style={styles.actionLabel}>Route Map</Text>
          </TouchableOpacity>

          {/* Action 4: End Collection */}
          <TouchableOpacity
            style={[styles.actionGridCard, !isCollecting && styles.actionGridCardDisabled]}
            activeOpacity={0.85}
            onPress={handleEndCollection}
          >
            <View style={[styles.actionIconBox, { backgroundColor: "#FFEBEE" }]}>
              <MaterialCommunityIcons name="stop-circle-outline" size={26} color="#C62828" />
            </View>
            <Text style={styles.actionLabel}>End Run</Text>
          </TouchableOpacity>
        </View>

        {/* BARANGAY ROUTES SECTION (ROUTES 1, 2, 3, 4) */}
        <View style={styles.sectionHeaderRow}>
          <View>
            <Text style={styles.sectionTitle}>Barangay Collection Routes</Text>
            <Text style={styles.sectionSub}>Select Route 1, 2, 3 or 4 to view assigned barangays</Text>
          </View>
          <Text style={styles.sectionBadgeText}>{routeBarangays.length} Barangays</Text>
        </View>

        <ScrollView
          horizontal
          showsHorizontalScrollIndicator={false}
          contentContainerStyle={styles.routeTabsRow}
        >
          {routesList.map((route) => {
            const isActive = selectedRoute === route.id;
            return (
              <TouchableOpacity
                key={route.id}
                style={[styles.routeTabPill, isActive && styles.routeTabPillActive]}
                activeOpacity={0.85}
                onPress={() => {
                  setSelectedRoute(route.id);
                  setSelectedBrgy(`Barangay ${route.start}`);
                  setSelectedBrgyId(route.start);
                }}
              >
                <MaterialCommunityIcons
                  name="routes"
                  size={15}
                  color={isActive ? "#FFFFFF" : "#2E7D32"}
                />
                <View>
                  <Text style={[styles.routeTabTitle, isActive && styles.routeTabTitleActive]}>
                    {route.label}
                  </Text>
                  <Text style={[styles.routeTabSub, isActive && styles.routeTabSubActive]}>
                    Brgy {route.start}-{route.end} • {route.truck}
                  </Text>
                </View>
              </TouchableOpacity>
            );
          })}
        </ScrollView>

        <View style={styles.routeBarangaysCard}>
          {routeBarangays.map((brgy, idx: number) => (
            <TouchableOpacity
              key={brgy.id || idx}
              style={[
                styles.routeBarangayRow,
                idx < routeBarangays.length - 1 && styles.routeBarangayRowBorder,
              ]}
              activeOpacity={0.75}
              onPress={() => {
                setSelectedBrgy(brgy.name);
                setSelectedBrgyId(brgy.id);
                setRecordModalVisible(true);
              }}
            >
              <View style={styles.routeBarangayNum}>
                <Text style={styles.routeBarangayNumText}>{idx + 1}</Text>
              </View>
              <View style={{ flex: 1 }}>
                <Text style={styles.routeBarangayName}>{brgy.name}</Text>
                <Text style={styles.routeBarangayDesc} numberOfLines={1}>
                  {brgy.description || `${activeRoute.sector} • ${activeRoute.label}`}
                </Text>
              </View>
              <View style={styles.routeBarangayAction}>
                <MaterialCommunityIcons name="plus-circle-outline" size={16} color="#2E7D32" />
                <Text style={styles.routeBarangayActionText}>Log</Text>
              </View>
            </TouchableOpacity>
          ))}
        </View>


        {/* ACTUAL COLLECTION LOGS SECTION */}
        <View style={[styles.sectionHeaderRow, { marginTop: 18 }]}>
          <View>
            <Text style={styles.sectionTitle}>Actual Collection Logs</Text>
            <Text style={styles.sectionSub}>Submitted directly via mobile app • Insert-only</Text>
          </View>
          <TouchableOpacity
            style={styles.refreshBtn}
            onPress={loadCollectionLogs}
            disabled={loadingLogs}
          >
            {loadingLogs ? (
              <ActivityIndicator size="small" color="#2E7D32" />
            ) : (
              <MaterialCommunityIcons name="refresh" size={20} color="#2E7D32" />
            )}
          </TouchableOpacity>
        </View>

        {collectionLogs.length === 0 ? (
          <View style={styles.emptyCard}>
            <MaterialCommunityIcons name="clipboard-text-outline" size={36} color="#A5B8A3" />
            <Text style={styles.emptyTitle}>No Collection Logs Yet</Text>
            <Text style={styles.emptySub}>
              All garbage collection data is recorded directly from driver mobile submissions. Tap &quot;Record Log&quot; to submit your first entry.
            </Text>
          </View>
        ) : (
          collectionLogs.map((log: any) => {
            const isFinalized = Boolean(log.is_finalized);
            const serverDate = new Date(log.server_timestamp || log.created_at);
            const timeStr = !isNaN(serverDate.getTime())
              ? serverDate.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" }) +
              " • " +
              serverDate.toLocaleDateString("en-US", { month: "short", day: "numeric" })
              : "Just now";

            return (
              <View key={log.id} style={styles.logCard}>
                <View style={styles.logHeader}>
                  <View style={styles.logBrgyBox}>
                    <MaterialCommunityIcons name="map-marker" size={16} color="#2E7D32" />
                    <Text style={styles.logBrgyTitle}>{log.barangay_name}</Text>
                  </View>

                  <View
                    style={[
                      styles.logStatusBadge,
                      isFinalized ? styles.logStatusFinalized : styles.logStatusPending,
                    ]}
                  >
                    <MaterialCommunityIcons
                      name={isFinalized ? "lock" : "lock-open-outline"}
                      size={12}
                      color={isFinalized ? "#2E7D32" : "#E65100"}
                    />
                    <Text
                      style={[
                        styles.logStatusText,
                        { color: isFinalized ? "#2E7D32" : "#E65100" },
                      ]}
                    >
                      {isFinalized ? "FINALIZED & LOCKED" : "UNFINALIZED"}
                    </Text>
                  </View>
                </View>

                {/* Amount and Waste Type */}
                <View style={styles.logDataRow}>
                  <View style={styles.logStatItem}>
                    <Text style={styles.logStatLabel}>AMOUNT COLLECTED</Text>
                    <Text style={styles.logStatValue}>
                      {log.amount_collected} <Text style={styles.logStatUnit}>{log.unit}</Text>
                    </Text>
                  </View>

                  <View style={styles.logStatItem}>
                    <Text style={styles.logStatLabel}>WASTE TYPE</Text>
                    <Text style={styles.logStatValue}>{log.waste_type || "Residual"}</Text>
                  </View>

                  <View style={styles.logStatItem}>
                    <Text style={styles.logStatLabel}>SERVER TIMESTAMP</Text>
                    <Text style={styles.logTimestamp}>{timeStr}</Text>
                  </View>
                </View>

                {log.notes ? (
                  <Text style={styles.logNotes}>Note: {log.notes}</Text>
                ) : null}

                {/* ACTION BUTTONS (TYPO CORRECTION & FINALIZE) */}
                <View style={styles.logActionsRow}>
                  {/* Audit Trail Button */}
                  <TouchableOpacity
                    style={styles.auditBtn}
                    onPress={() => {
                      setViewingAuditsLog(log);
                      setAuditModalVisible(true);
                    }}
                  >
                    <MaterialCommunityIcons name="history" size={14} color="#556655" />
                    <Text style={styles.auditBtnText}>Audit Trail ({log.audits?.length || 1})</Text>
                  </TouchableOpacity>

                  {!isFinalized ? (
                    <View style={styles.actionButtonGroup}>
                      {/* Typo Edit Button */}
                      <TouchableOpacity
                        style={styles.typoBtn}
                        onPress={() => openTypoEditModal(log)}
                      >
                        <MaterialCommunityIcons name="pencil-outline" size={14} color="#1976D2" />
                        <Text style={styles.typoBtnText}>Fix Typo</Text>
                      </TouchableOpacity>

                      {/* Finalize Button */}
                      <TouchableOpacity
                        style={styles.finalizeBtn}
                        onPress={() => handleFinalizeLog(log)}
                      >
                        <MaterialCommunityIcons name="check-decagram" size={14} color="#FFFFFF" />
                        <Text style={styles.finalizeBtnText}>Finalize</Text>
                      </TouchableOpacity>
                    </View>
                  ) : (
                    <View style={styles.lockedIndicator}>
                      <MaterialCommunityIcons name="shield-check" size={14} color="#2E7D32" />
                      <Text style={styles.lockedIndicatorText}>Locked at DB Level</Text>
                    </View>
                  )}
                </View>
              </View>
            );
          })
        )}
      </ScrollView>

      {/* MODAL 1: RECORD NEW COLLECTION (INSERT-ONLY) */}
      <Modal visible={recordModalVisible} transparent animationType="fade">
        <View style={styles.modalBackdrop}>
          <View style={styles.modalCard}>
            <View style={styles.modalHeader}>
              <View>
                <Text style={styles.modalTitle}>Record Collection Log</Text>
                <Text style={styles.modalSubTitle}>Insert-Only • Server Timestamp Enforced</Text>
              </View>
              <TouchableOpacity
                onPress={() => setRecordModalVisible(false)}
                hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }}
              >
                <MaterialCommunityIcons name="close" size={22} color="#556655" />
              </TouchableOpacity>
            </View>

            <ScrollView showsVerticalScrollIndicator={false} contentContainerStyle={styles.modalScroll}>
              <Text style={styles.modalLabel}>Barangay (CDO 1 to 40)</Text>
              <ScrollView horizontal showsHorizontalScrollIndicator={false} style={styles.chipScroll}>
                {barangaysList.slice(0, 40).map((b: any) => (
                  <TouchableOpacity
                    key={b.id}
                    style={[styles.modalChip, selectedBrgy === b.name && styles.modalChipActive]}
                    onPress={() => {
                      setSelectedBrgy(b.name);
                      setSelectedBrgyId(b.id);
                    }}
                  >
                    <Text style={[styles.modalChipText, selectedBrgy === b.name && styles.modalChipTextActive]}>
                      {b.name}
                    </Text>
                  </TouchableOpacity>
                ))}
              </ScrollView>

              <Text style={styles.modalLabel}>Amount Collected (Tons / Volume)</Text>
              <View style={styles.modalInputBox}>
                <MaterialCommunityIcons name="scale" size={18} color="#2E7D32" />
                <TextInput
                  style={styles.modalInput}
                  placeholder="e.g. 4.50"
                  placeholderTextColor="#9AA998"
                  value={amountCollected}
                  onChangeText={setAmountCollected}
                  keyboardType="numeric"
                />
                <Text style={styles.unitBadge}>tons</Text>
              </View>

              <Text style={styles.modalLabel}>Waste Classification</Text>
              <View style={styles.modalSelectRow}>
                {["Residual", "Biodegradable", "Recyclable", "Commercial"].map((t) => (
                  <TouchableOpacity
                    key={t}
                    style={[styles.modalChip, wasteType === t && styles.modalChipActive]}
                    onPress={() => setWasteType(t)}
                  >
                    <Text style={[styles.modalChipText, wasteType === t && styles.modalChipTextActive]}>
                      {t}
                    </Text>
                  </TouchableOpacity>
                ))}
              </View>

              <Text style={styles.modalLabel}>Operational Notes (Optional)</Text>
              <View style={[styles.modalInputBox, { height: 65, alignItems: "flex-start", paddingTop: 8 }]}>
                <TextInput
                  style={[styles.modalInput, { height: "100%" }]}
                  placeholder="e.g. Cleared commercial junction at Main Ave."
                  placeholderTextColor="#9AA998"
                  value={notes}
                  onChangeText={setNotes}
                  multiline
                />
              </View>

              <TouchableOpacity
                style={[styles.modalSubmitBtn, submittingLog && { opacity: 0.7 }]}
                onPress={handleSaveCollectionRecord}
                activeOpacity={0.88}
                disabled={submittingLog}
              >
                {submittingLog ? (
                  <ActivityIndicator color="#FFFFFF" />
                ) : (
                  <Text style={styles.modalSubmitText}>Submit Actual Collection Log</Text>
                )}
              </TouchableOpacity>
            </ScrollView>
          </View>
        </View>
      </Modal>

      {/* MODAL 2: EDIT TYPOGRAPHICAL ERROR (BEFORE FINALIZATION ONLY) */}
      <Modal visible={editModalVisible} transparent animationType="fade">
        <View style={styles.modalBackdrop}>
          <View style={styles.modalCard}>
            <View style={styles.modalHeader}>
              <View>
                <Text style={styles.modalTitle}>Fix Typographical Error</Text>
                <Text style={[styles.modalSubTitle, { color: "#C62828" }]}>
                  Only allowed prior to finalization • Audited
                </Text>
              </View>
              <TouchableOpacity
                onPress={() => setEditModalVisible(false)}
                hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }}
              >
                <MaterialCommunityIcons name="close" size={22} color="#556655" />
              </TouchableOpacity>
            </View>

            <ScrollView showsVerticalScrollIndicator={false} contentContainerStyle={styles.modalScroll}>
              <Text style={styles.modalInfoNotice}>
                Log #{editingLog?.id} • {editingLog?.barangay_name}. This update is only to fix typographical mistakes (e.g. 5 tons corrected to 4 tons). Both original and new values will be preserved in the audit trail.
              </Text>

              <Text style={styles.modalLabel}>Correct Amount (Tons)</Text>
              <View style={styles.modalInputBox}>
                <MaterialCommunityIcons name="scale" size={18} color="#1976D2" />
                <TextInput
                  style={styles.modalInput}
                  placeholder="e.g. 4.00"
                  placeholderTextColor="#9AA998"
                  value={correctedAmount}
                  onChangeText={setCorrectedAmount}
                  keyboardType="numeric"
                />
                <Text style={styles.unitBadge}>tons</Text>
              </View>

              <Text style={styles.modalLabel}>Reason for Correction</Text>
              <View style={[styles.modalInputBox, { height: 60 }]}>
                <TextInput
                  style={styles.modalInput}
                  value={correctionReason}
                  onChangeText={setCorrectionReason}
                  placeholder="Explain why this entry is being modified"
                />
              </View>

              <TouchableOpacity
                style={[styles.modalSubmitBtn, { backgroundColor: "#1976D2" }, savingCorrection && { opacity: 0.7 }]}
                onPress={handleSaveCorrection}
                activeOpacity={0.88}
                disabled={savingCorrection}
              >
                {savingCorrection ? (
                  <ActivityIndicator color="#FFFFFF" />
                ) : (
                  <Text style={styles.modalSubmitText}>Save Typo Correction & Audit</Text>
                )}
              </TouchableOpacity>
            </ScrollView>
          </View>
        </View>
      </Modal>

      {/* MODAL 3: AUDIT TRAIL VIEWER */}
      <Modal visible={auditModalVisible} transparent animationType="fade">
        <View style={styles.modalBackdrop}>
          <View style={styles.modalCard}>
            <View style={styles.modalHeader}>
              <View>
                <Text style={styles.modalTitle}>Permanent Audit Trail</Text>
                <Text style={styles.modalSubTitle}>
                  Log #{viewingAuditsLog?.id} • {viewingAuditsLog?.barangay_name}
                </Text>
              </View>
              <TouchableOpacity
                onPress={() => setAuditModalVisible(false)}
                hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }}
              >
                <MaterialCommunityIcons name="close" size={22} color="#556655" />
              </TouchableOpacity>
            </View>

            <ScrollView showsVerticalScrollIndicator={false} contentContainerStyle={styles.modalScroll}>
              <View style={styles.auditList}>
                {viewingAuditsLog?.audits && viewingAuditsLog.audits.length > 0 ? (
                  viewingAuditsLog.audits.map((a: any, idx: number) => (
                    <View key={a.id || idx} style={styles.auditItem}>
                      <View style={styles.auditItemHeader}>
                        <View style={styles.actionChip}>
                          <Text style={styles.actionChipText}>{a.action}</Text>
                        </View>
                        <Text style={styles.auditDate}>
                          {new Date(a.created_at).toLocaleString()}
                        </Text>
                      </View>
                      <Text style={styles.auditReason}>{a.reason || "Action logged"}</Text>
                      {a.old_values && (
                        <Text style={styles.auditDiff}>
                          Old Value: {JSON.stringify(a.old_values)}
                        </Text>
                      )}
                      {a.new_values && (
                        <Text style={styles.auditDiffNew}>
                          New Value: {JSON.stringify(a.new_values)}
                        </Text>
                      )}
                    </View>
                  ))
                ) : (
                  <Text style={styles.noAuditsText}>
                    Initial entry submitted at {new Date(viewingAuditsLog?.server_timestamp || Date.now()).toLocaleString()}.
                  </Text>
                )}
              </View>
            </ScrollView>
          </View>
        </View>
      </Modal>

      {/* BOTTOM NAVIGATION */}
      <View style={styles.bottomNav}>
        <TouchableOpacity
          style={styles.navItem}
          activeOpacity={0.8}
          onPress={() => router.push("/driver/map" as any)}
        >
          <MaterialCommunityIcons name="map-marker-distance" size={24} color="#7A8D78" />
          <Text style={styles.navItemText}>Route</Text>
        </TouchableOpacity>

        <TouchableOpacity
          style={styles.navItem}
          activeOpacity={0.8}
          onPress={() => { }}
        >
          <MaterialCommunityIcons name="truck-fast" size={24} color="#2E7D32" />
          <Text style={[styles.navItemText, styles.navItemTextActive]}>Collection</Text>
        </TouchableOpacity>

        <TouchableOpacity
          style={styles.navItem}
          activeOpacity={0.8}
          onPress={() => router.push("/driver/profile" as any)}
        >
          <MaterialCommunityIcons name="account-outline" size={24} color="#7A8D78" />
          <Text style={styles.navItemText}>Profile</Text>
        </TouchableOpacity>
      </View>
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
  greetingRight: {
    flexDirection: "row",
    alignItems: "center",
  },
  greetingTextContainer: {
    alignItems: "flex-end",
    marginRight: 10,
  },
  greetingTitle: {
    fontSize: 13,
    fontWeight: "800",
    color: "#1E331B",
  },
  statusBadgeRow: {
    flexDirection: "row",
    alignItems: "center",
    marginTop: 2,
  },
  statusDot: {
    width: 6,
    height: 6,
    borderRadius: 3,
    marginRight: 4,
  },
  statusDotActive: {
    backgroundColor: "#2E7D32",
  },
  statusDotIdle: {
    backgroundColor: "#D97706",
  },
  greetingSub: {
    fontSize: 10,
    color: "#688264",
    fontWeight: "600",
  },
  avatarCircle: {
    width: 36,
    height: 36,
    borderRadius: 18,
    backgroundColor: "#E8F8EE",
    alignItems: "center",
    justifyContent: "center",
    borderWidth: 1,
    borderColor: "#C5EBD2",
  },
  scrollContent: {
    paddingHorizontal: 16,
    paddingTop: 14,
    paddingBottom: 95,
  },
  heroCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 16,
    padding: 16,
    borderWidth: 1,
    borderColor: "#E5ECE4",
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.05,
    shadowRadius: 6,
    elevation: 2,
    marginBottom: 16,
  },
  heroLeft: {
    flex: 1,
  },
  truckPlateBadge: {
    flexDirection: "row",
    alignItems: "center",
    backgroundColor: "#E8F8EE",
    paddingHorizontal: 8,
    paddingVertical: 3,
    borderRadius: 6,
    alignSelf: "flex-start",
    marginBottom: 6,
    gap: 4,
  },
  truckPlateText: {
    fontSize: 11,
    fontWeight: "800",
    color: "#2E7D32",
  },
  heroTitle: {
    fontSize: 16,
    fontWeight: "900",
    color: "#1E331B",
  },
  heroSubtitle: {
    fontSize: 11,
    color: "#688264",
    marginTop: 2,
  },
  stopsIndicatorRow: {
    flexDirection: "row",
    alignItems: "center",
    marginTop: 6,
    gap: 4,
  },
  stopsIndicatorText: {
    fontSize: 11,
    fontWeight: "600",
    color: "#1E5E22",
  },
  heroRightStatus: {
    marginLeft: 8,
  },
  liveStatusPill: {
    paddingVertical: 6,
    paddingHorizontal: 10,
    borderRadius: 8,
  },
  liveStatusCollecting: {
    backgroundColor: "#E8F8EE",
    borderWidth: 1,
    borderColor: "#A5D6A7",
  },
  liveStatusCompleted: {
    backgroundColor: "#EDE7F6",
    borderWidth: 1,
    borderColor: "#D1C4E9",
  },
  liveStatusStandby: {
    backgroundColor: "#FFF8E1",
    borderWidth: 1,
    borderColor: "#FFE082",
  },
  liveStatusPillText: {
    fontSize: 10,
    fontWeight: "800",
  },
  liveStatusTextCollecting: {
    color: "#2E7D32",
  },
  liveStatusTextCompleted: {
    color: "#512DA8",
  },
  liveStatusTextStandby: {
    color: "#F57F17",
  },
  sectionTitle: {
    fontSize: 15,
    fontWeight: "800",
    color: "#1E331B",
  },
  sectionSub: {
    fontSize: 10,
    color: "#688264",
    marginTop: 1,
  },
  sectionHeaderRow: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    marginBottom: 8,
  },
  sectionBadgeText: {
    fontSize: 11,
    fontWeight: "700",
    color: "#2E7D32",
  },
  routeTabsRow: {
    gap: 8,
    paddingBottom: 10,
  },
  routeTabPill: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
    backgroundColor: "#FFFFFF",
    borderWidth: 1,
    borderColor: "#D8E5D7",
    borderRadius: 12,
    paddingHorizontal: 12,
    paddingVertical: 8,
  },
  routeTabPillActive: {
    backgroundColor: "#2E7D32",
    borderColor: "#2E7D32",
  },
  routeTabTitle: {
    fontSize: 12,
    fontWeight: "800",
    color: "#1E331B",
  },
  routeTabTitleActive: {
    color: "#FFFFFF",
  },
  routeTabSub: {
    fontSize: 10,
    color: "#688264",
    fontWeight: "600",
  },
  routeTabSubActive: {
    color: "#E8F5E9",
  },
  routeBarangaysCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 14,
    borderWidth: 1,
    borderColor: "#E5ECE4",
    paddingHorizontal: 12,
    marginBottom: 8,
    elevation: 1,
  },
  routeBarangayRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 10,
    paddingVertical: 10,
  },
  routeBarangayRowBorder: {
    borderBottomWidth: 1,
    borderBottomColor: "#F0F4EF",
  },
  routeBarangayNum: {
    width: 24,
    height: 24,
    borderRadius: 12,
    backgroundColor: "#E8F5E9",
    alignItems: "center",
    justifyContent: "center",
  },
  routeBarangayNumText: {
    fontSize: 11,
    fontWeight: "800",
    color: "#2E7D32",
  },
  routeBarangayName: {
    fontSize: 13,
    fontWeight: "700",
    color: "#1E331B",
  },
  routeBarangayDesc: {
    fontSize: 10,
    color: "#688264",
    marginTop: 1,
  },
  routeBarangayAction: {
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
    backgroundColor: "#E8F8EE",
    paddingHorizontal: 8,
    paddingVertical: 4,
    borderRadius: 8,
  },
  routeBarangayActionText: {
    fontSize: 11,
    fontWeight: "700",
    color: "#2E7D32",
  },
  quickActionsGrid: {
    flexDirection: "row",
    justifyContent: "space-between",
    marginTop: 10,
    marginBottom: 16,
    gap: 8,
  },
  actionGridCard: {
    flex: 1,
    backgroundColor: "#FFFFFF",
    borderRadius: 12,
    paddingVertical: 12,
    alignItems: "center",
    borderWidth: 1,
    borderColor: "#E5ECE4",
    elevation: 1,
  },
  actionGridCardDisabled: {
    opacity: 0.45,
  },
  actionIconBox: {
    width: 44,
    height: 44,
    borderRadius: 22,
    alignItems: "center",
    justifyContent: "center",
    marginBottom: 6,
  },
  actionLabel: {
    fontSize: 10,
    fontWeight: "700",
    color: "#3F563E",
    textAlign: "center",
  },
  refreshBtn: {
    padding: 6,
    backgroundColor: "#E8F8EE",
    borderRadius: 8,
  },
  emptyCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 14,
    padding: 24,
    alignItems: "center",
    borderWidth: 1,
    borderColor: "#E5ECE4",
    marginTop: 8,
  },
  emptyTitle: {
    fontSize: 14,
    fontWeight: "800",
    color: "#1E331B",
    marginTop: 8,
  },
  emptySub: {
    fontSize: 11,
    color: "#688264",
    textAlign: "center",
    marginTop: 4,
    lineHeight: 16,
  },
  logCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 14,
    padding: 14,
    borderWidth: 1,
    borderColor: "#E0EAE0",
    marginBottom: 10,
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.04,
    shadowRadius: 4,
    elevation: 1,
  },
  logHeader: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    borderBottomWidth: 1,
    borderBottomColor: "#F0F4EF",
    paddingBottom: 8,
  },
  logBrgyBox: {
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
  },
  logBrgyTitle: {
    fontSize: 14,
    fontWeight: "800",
    color: "#1E331B",
  },
  logStatusBadge: {
    flexDirection: "row",
    alignItems: "center",
    paddingVertical: 3,
    paddingHorizontal: 7,
    borderRadius: 6,
    gap: 3,
  },
  logStatusFinalized: {
    backgroundColor: "#E8F8EE",
    borderWidth: 1,
    borderColor: "#C5EBD2",
  },
  logStatusPending: {
    backgroundColor: "#FFF3E0",
    borderWidth: 1,
    borderColor: "#FFE0B2",
  },
  logStatusText: {
    fontSize: 9,
    fontWeight: "800",
  },
  logDataRow: {
    flexDirection: "row",
    justifyContent: "space-between",
    marginTop: 10,
  },
  logStatItem: {
    flex: 1,
  },
  logStatLabel: {
    fontSize: 9,
    fontWeight: "700",
    color: "#7A8D78",
  },
  logStatValue: {
    fontSize: 13,
    fontWeight: "800",
    color: "#1E331B",
    marginTop: 2,
  },
  logStatUnit: {
    fontSize: 10,
    fontWeight: "600",
    color: "#688264",
  },
  logTimestamp: {
    fontSize: 10,
    color: "#556655",
    marginTop: 2,
    fontWeight: "600",
  },
  logNotes: {
    fontSize: 11,
    color: "#4A6148",
    marginTop: 8,
    fontStyle: "italic",
  },
  logActionsRow: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    marginTop: 12,
    paddingTop: 10,
    borderTopWidth: 1,
    borderTopColor: "#F4F7F3",
  },
  auditBtn: {
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
    paddingVertical: 4,
    paddingHorizontal: 8,
    borderRadius: 6,
    backgroundColor: "#F0F4EF",
  },
  auditBtnText: {
    fontSize: 10,
    fontWeight: "700",
    color: "#4A6148",
  },
  actionButtonGroup: {
    flexDirection: "row",
    gap: 6,
  },
  typoBtn: {
    flexDirection: "row",
    alignItems: "center",
    backgroundColor: "#E3F2FD",
    paddingVertical: 5,
    paddingHorizontal: 8,
    borderRadius: 6,
    gap: 3,
  },
  typoBtnText: {
    fontSize: 11,
    fontWeight: "700",
    color: "#1976D2",
  },
  finalizeBtn: {
    flexDirection: "row",
    alignItems: "center",
    backgroundColor: "#2E7D32",
    paddingVertical: 5,
    paddingHorizontal: 10,
    borderRadius: 6,
    gap: 3,
  },
  finalizeBtnText: {
    fontSize: 11,
    fontWeight: "800",
    color: "#FFFFFF",
  },
  lockedIndicator: {
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
  },
  lockedIndicatorText: {
    fontSize: 10,
    fontWeight: "700",
    color: "#2E7D32",
  },
  modalBackdrop: {
    flex: 1,
    backgroundColor: "rgba(0, 0, 0, 0.5)",
    justifyContent: "center",
    alignItems: "center",
    padding: 16,
  },
  modalCard: {
    width: "100%",
    maxHeight: "85%",
    backgroundColor: "#FFFFFF",
    borderRadius: 18,
    padding: 18,
  },
  modalHeader: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "flex-start",
    marginBottom: 12,
  },
  modalTitle: {
    fontSize: 16,
    fontWeight: "900",
    color: "#1E331B",
  },
  modalSubTitle: {
    fontSize: 10,
    fontWeight: "700",
    color: "#688264",
    marginTop: 2,
  },
  modalScroll: {
    paddingBottom: 10,
  },
  modalInfoNotice: {
    fontSize: 11,
    color: "#556655",
    backgroundColor: "#FFF9C4",
    padding: 8,
    borderRadius: 8,
    marginBottom: 12,
    lineHeight: 16,
  },
  modalLabel: {
    fontSize: 11,
    fontWeight: "800",
    color: "#3F563E",
    marginTop: 10,
    marginBottom: 6,
  },
  chipScroll: {
    flexDirection: "row",
    marginBottom: 6,
  },
  modalSelectRow: {
    flexDirection: "row",
    flexWrap: "wrap",
    gap: 6,
  },
  modalChip: {
    paddingHorizontal: 10,
    paddingVertical: 6,
    borderRadius: 8,
    backgroundColor: "#F0F4EF",
    borderWidth: 1,
    borderColor: "#D8E6D7",
  },
  modalChipActive: {
    backgroundColor: "#2E7D32",
    borderColor: "#2E7D32",
  },
  modalChipText: {
    fontSize: 11,
    fontWeight: "700",
    color: "#4A6148",
  },
  modalChipTextActive: {
    color: "#FFFFFF",
  },
  modalInputBox: {
    flexDirection: "row",
    alignItems: "center",
    backgroundColor: "#F7FAF6",
    borderRadius: 10,
    borderWidth: 1,
    borderColor: "#D8E6D7",
    paddingHorizontal: 12,
    height: 44,
  },
  modalInput: {
    flex: 1,
    marginLeft: 8,
    fontSize: 13,
    color: "#1E331B",
    fontWeight: "600",
  },
  unitBadge: {
    fontSize: 11,
    fontWeight: "800",
    color: "#688264",
  },
  modalSubmitBtn: {
    backgroundColor: "#2E7D32",
    borderRadius: 12,
    paddingVertical: 13,
    alignItems: "center",
    marginTop: 18,
  },
  modalSubmitText: {
    fontSize: 13,
    fontWeight: "800",
    color: "#FFFFFF",
  },
  auditList: {
    gap: 8,
  },
  auditItem: {
    backgroundColor: "#F7FAF6",
    borderRadius: 10,
    padding: 10,
    borderWidth: 1,
    borderColor: "#E5ECE4",
  },
  auditItemHeader: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    marginBottom: 4,
  },
  actionChip: {
    backgroundColor: "#E8F8EE",
    paddingVertical: 2,
    paddingHorizontal: 6,
    borderRadius: 4,
  },
  actionChipText: {
    fontSize: 9,
    fontWeight: "800",
    color: "#2E7D32",
  },
  auditDate: {
    fontSize: 10,
    color: "#7A8D78",
  },
  auditReason: {
    fontSize: 11,
    color: "#1E331B",
    fontWeight: "600",
  },
  auditDiff: {
    fontSize: 10,
    color: "#C62828",
    marginTop: 2,
  },
  auditDiffNew: {
    fontSize: 10,
    color: "#2E7D32",
    marginTop: 1,
  },
  noAuditsText: {
    fontSize: 11,
    color: "#688264",
    textAlign: "center",
    marginVertical: 12,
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