import { MaterialCommunityIcons } from "@expo/vector-icons";
import { CameraView, useCameraPermissions } from "expo-camera";
import * as ImagePicker from "expo-image-picker";
import { useRouter } from "expo-router";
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
import {
  CapacityOption,
  DssTrip,
  getDssTripDetail,
  getDssTrips,
  recordTripCapacity,
  reportTripIncident,
  scanCheckpointQr,
  scanTruckQr,
} from "../../services/dss";

const CAPACITY_OPTIONS: Array<{ value: CapacityOption; label: string; color: string }> = [
  { value: 50, label: "50% – Half Capacity", color: "#2563eb" },
  { value: 70, label: "70% – High Capacity", color: "#d97706" },
  { value: 100, label: "100% – Full Capacity", color: "#dc2626" },
];

const INCIDENT_CATEGORIES = [
  { key: "truck_breakdown", label: "Truck Breakdown" },
  { key: "road_construction", label: "Road Construction" },
  { key: "flooded_street", label: "Flooded Street" },
  { key: "driver_emergency", label: "Driver Emergency" },
  { key: "blocked_road", label: "Blocked Road" },
  { key: "other", label: "Other Problem" },
] as const;

export default function DriverDssTripScreen() {
  const router = useRouter();
  const [permission, requestPermission] = useCameraPermissions();

  const [trips, setTrips] = useState<DssTrip[]>([]);
  const [selectedTrip, setSelectedTrip] = useState<DssTrip | null>(null);
  const [remainingCheckpoints, setRemainingCheckpoints] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);
  const [qrInput, setQrInput] = useState("");
  const [scannerMode, setScannerMode] = useState<"truck" | "checkpoint" | null>(null);

  // Incident modal
  const [incidentOpen, setIncidentOpen] = useState(false);
  const [incidentCat, setIncidentCat] =
    useState<(typeof INCIDENT_CATEGORIES)[number]["key"]>("truck_breakdown");
  const [incidentDesc, setIncidentDesc] = useState("");
  const [incidentPhoto, setIncidentPhoto] = useState<string | undefined>(undefined);

  useEffect(() => {
    loadTrips();
  }, []);

  const loadTrips = async () => {
    setLoading(true);
    try {
      const list = await getDssTrips();
      setTrips(list);
      if (list.length > 0 && !selectedTrip) {
        await selectTrip(list[0].id);
      } else if (selectedTrip) {
        await selectTrip(selectedTrip.id);
      }
    } catch (e: any) {
      Alert.alert("Error", e.message || "Failed to load assigned trips.");
    } finally {
      setLoading(false);
    }
  };

  const selectTrip = async (id: number) => {
    try {
      const res = await getDssTripDetail(id);
      if (res?.trip) {
        setSelectedTrip(res.trip);
        setRemainingCheckpoints(res.remaining_checkpoints || []);
      }
    } catch (e) {
      console.error(e);
    }
  };

  const handleQrSubmit = async (mode: "truck" | "checkpoint", code: string) => {
    if (!selectedTrip || !code.trim()) return;
    try {
      const res =
        mode === "truck"
          ? await scanTruckQr(selectedTrip.id, code.trim())
          : await scanCheckpointQr(selectedTrip.id, code.trim());
      Alert.alert("QR Verified", res.message || "Success");
      setQrInput("");
      setScannerMode(null);
      await loadTrips();
    } catch (e: any) {
      Alert.alert("QR Verification Failed", e.message || "Invalid QR code.");
    }
  };

  const openCameraScanner = async (mode: "truck" | "checkpoint") => {
    if (!permission?.granted) {
      const res = await requestPermission();
      if (!res.granted) {
        Alert.alert("Camera Permission", "Camera permission is required to scan QR codes.");
        return;
      }
    }
    setScannerMode(mode);
  };

  const handleCapacity = async (pct: CapacityOption) => {
    if (!selectedTrip) return;
    try {
      const res = await recordTripCapacity(selectedTrip.id, pct);
      Alert.alert("Capacity Recorded", res.message);
      await loadTrips();
    } catch (e: any) {
      Alert.alert("Error", e.message || "Failed to record capacity.");
    }
  };

  const pickIncidentPhoto = async () => {
    const res = await ImagePicker.launchImageLibraryAsync({
      mediaTypes: ImagePicker.MediaTypeOptions.Images,
      base64: true,
      quality: 0.5,
    });
    if (!res.canceled && res.assets[0]?.base64) {
      setIncidentPhoto(`data:image/jpeg;base64,${res.assets[0].base64}`);
    }
  };

  const submitIncident = async () => {
    if (!selectedTrip || !incidentDesc.trim()) {
      Alert.alert("Validation", "Please describe the incident.");
      return;
    }
    try {
      const res = await reportTripIncident(selectedTrip.id, {
        category: incidentCat,
        description: incidentDesc.trim(),
        photo_base64: incidentPhoto,
      });
      Alert.alert("Incident Submitted", res.message);
      setIncidentOpen(false);
      setIncidentDesc("");
      setIncidentPhoto(undefined);
      await loadTrips();
    } catch (e: any) {
      Alert.alert("Error", e.message || "Failed to submit incident.");
    }
  };

  return (
    <ScrollView style={styles.container} contentContainerStyle={{ padding: 16 }}>
      <View style={styles.headerRow}>
        <TouchableOpacity onPress={() => router.back()} style={styles.backBtn}>
          <MaterialCommunityIcons name="arrow-left" size={22} color="#15803d" />
        </TouchableOpacity>
        <Text style={styles.title}>Driver QR &amp; DSS Workflow</Text>
        <TouchableOpacity onPress={loadTrips}>
          <MaterialCommunityIcons name="refresh" size={22} color="#15803d" />
        </TouchableOpacity>
      </View>

      {loading && <ActivityIndicator size="large" color="#15803d" style={{ marginVertical: 20 }} />}

      {/* Trip Selector */}
      <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ marginBottom: 12 }}>
        {trips.map((t) => (
          <TouchableOpacity
            key={t.id}
            style={[styles.tripChip, selectedTrip?.id === t.id && styles.tripChipActive]}
            onPress={() => selectTrip(t.id)}
          >
            <Text style={[styles.tripChipText, selectedTrip?.id === t.id && { color: "#fff" }]}>
              {t.trip_code} ({t.status})
            </Text>
          </TouchableOpacity>
        ))}
      </ScrollView>

      {selectedTrip ? (
        <>
          <View style={styles.card}>
            <Text style={styles.cardTitle}>
              {selectedTrip.trip_code} — {selectedTrip.barangay?.name}
            </Text>
            <Text style={styles.meta}>
              Truck: {selectedTrip.truck?.truck_number} ({selectedTrip.truck?.plate_number})
            </Text>
            <Text style={styles.meta}>Status: {selectedTrip.status.toUpperCase()}</Text>
            <Text style={styles.meta}>
              Trip QR (for MRF): {selectedTrip.trip_qr_code}
            </Text>
            <Text style={styles.meta}>
              Latest Capacity: {selectedTrip.latest_capacity_pct ? `${selectedTrip.latest_capacity_pct}%` : "Not recorded"}
            </Text>
          </View>

          {/* Stage 1 & 2: QR Scanning */}
          <View style={styles.card}>
            <Text style={styles.cardTitle}>QR Verification</Text>
            <TextInput
              style={styles.input}
              placeholder="Enter or scan QR code..."
              value={qrInput}
              onChangeText={setQrInput}
            />
            <View style={styles.btnRow}>
              <TouchableOpacity
                style={[styles.actionBtn, { backgroundColor: "#15803d" }]}
                onPress={() =>
                  qrInput.trim()
                    ? handleQrSubmit("truck", qrInput)
                    : openCameraScanner("truck")
                }
              >
                <Text style={styles.btnText}>Scan Truck QR</Text>
              </TouchableOpacity>
              <TouchableOpacity
                style={[styles.actionBtn, { backgroundColor: "#2563eb" }]}
                onPress={() =>
                  qrInput.trim()
                    ? handleQrSubmit("checkpoint", qrInput)
                    : openCameraScanner("checkpoint")
                }
              >
                <Text style={styles.btnText}>Scan Checkpoint QR</Text>
              </TouchableOpacity>
            </View>
          </View>

          {/* Stage 3: Capacity (50%, 70%, 100% ONLY) */}
          <View style={styles.card}>
            <Text style={styles.cardTitle}>Record Truck Load Capacity</Text>
            {CAPACITY_OPTIONS.map((opt) => (
              <TouchableOpacity
                key={opt.value}
                style={[styles.capBtn, { borderColor: opt.color }]}
                onPress={() => handleCapacity(opt.value)}
              >
                <Text style={[styles.capText, { color: opt.color }]}>{opt.label}</Text>
              </TouchableOpacity>
            ))}
          </View>

          {/* Remaining Checkpoints */}
          <View style={styles.card}>
            <Text style={styles.cardTitle}>
              Remaining Checkpoints ({remainingCheckpoints.length})
            </Text>
            {remainingCheckpoints.length === 0 ? (
              <Text style={styles.meta}>All checkpoints scanned! Proceed to {selectedTrip.disposal_destination}.</Text>
            ) : (
              remainingCheckpoints.map((cp) => (
                <Text key={cp.id} style={styles.meta}>
                  • {cp.name} ({cp.purok || "Route"}) — Expected {cp.expected_arrival_time || "N/A"}
                </Text>
              ))
            )}
          </View>

          {/* Incident Reporting */}
          <TouchableOpacity
            style={[styles.actionBtn, { backgroundColor: "#dc2626", marginBottom: 24 }]}
            onPress={() => setIncidentOpen(true)}
          >
            <Text style={styles.btnText}>Report Incident / Breakdown / Blocked Road</Text>
          </TouchableOpacity>
        </>
      ) : (
        !loading && <Text style={styles.meta}>No trips assigned to you.</Text>
      )}

      {/* Camera QR Scanner Modal */}
      <Modal visible={scannerMode !== null} animationType="slide">
        <View style={{ flex: 1, backgroundColor: "#000" }}>
          <CameraView
            style={{ flex: 1 }}
            barcodeScannerSettings={{ barcodeTypes: ["qr"] }}
            onBarcodeScanned={({ data }) => {
              if (scannerMode && data) {
                const m = scannerMode;
                setScannerMode(null);
                handleQrSubmit(m, data);
              }
            }}
          />
          <TouchableOpacity
            style={[styles.actionBtn, { backgroundColor: "#dc2626", margin: 20 }]}
            onPress={() => setScannerMode(null)}
          >
            <Text style={styles.btnText}>Cancel Scanner</Text>
          </TouchableOpacity>
        </View>
      </Modal>

      {/* Incident Modal */}
      <Modal visible={incidentOpen} animationType="slide" transparent>
        <View style={styles.modalOverlay}>
          <View style={styles.modalBox}>
            <Text style={styles.cardTitle}>Report Collection Incident</Text>
            <View style={{ flexDirection: "row", flexWrap: "wrap", gap: 6, marginBottom: 10 }}>
              {INCIDENT_CATEGORIES.map((c) => (
                <TouchableOpacity
                  key={c.key}
                  style={[styles.catChip, incidentCat === c.key && styles.catChipActive]}
                  onPress={() => setIncidentCat(c.key)}
                >
                  <Text style={{ fontSize: 12, color: incidentCat === c.key ? "#fff" : "#374151" }}>
                    {c.label}
                  </Text>
                </TouchableOpacity>
              ))}
            </View>
            <TextInput
              style={[styles.input, { height: 80, textAlignVertical: "top" }]}
              multiline
              placeholder="Describe the issue..."
              value={incidentDesc}
              onChangeText={setIncidentDesc}
            />
            <TouchableOpacity
              style={[styles.actionBtn, { backgroundColor: "#4b5563", marginBottom: 10 }]}
              onPress={pickIncidentPhoto}
            >
              <Text style={styles.btnText}>
                {incidentPhoto ? "Photo Attached ✓" : "Attach Photo Evidence (Optional)"}
              </Text>
            </TouchableOpacity>
            <View style={styles.btnRow}>
              <TouchableOpacity
                style={[styles.actionBtn, { backgroundColor: "#dc2626" }]}
                onPress={submitIncident}
              >
                <Text style={styles.btnText}>Submit Incident</Text>
              </TouchableOpacity>
              <TouchableOpacity
                style={[styles.actionBtn, { backgroundColor: "#9ca3af" }]}
                onPress={() => setIncidentOpen(false)}
              >
                <Text style={styles.btnText}>Cancel</Text>
              </TouchableOpacity>
            </View>
          </View>
        </View>
      </Modal>
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1, backgroundColor: "#f3f4f6" },
  headerRow: { flexDirection: "row", alignItems: "center", justifyContent: "space-between", marginBottom: 14, marginTop: 24 },
  backBtn: { padding: 6 },
  title: { fontSize: 18, fontWeight: "700", color: "#111827" },
  tripChip: { paddingHorizontal: 14, paddingVertical: 8, borderRadius: 20, backgroundColor: "#e5e7eb", marginRight: 8 },
  tripChipActive: { backgroundColor: "#15803d" },
  tripChipText: { fontSize: 12.5, fontWeight: "600", color: "#374151" },
  card: { backgroundColor: "#fff", borderRadius: 12, padding: 14, marginBottom: 12, borderWidth: 1, borderColor: "#e5e7eb" },
  cardTitle: { fontSize: 15, fontWeight: "700", color: "#111827", marginBottom: 6 },
  meta: { fontSize: 13, color: "#4b5563", marginBottom: 3 },
  input: { borderWidth: 1, borderColor: "#d1d5db", borderRadius: 8, padding: 10, marginBottom: 10, backgroundColor: "#fff" },
  btnRow: { flexDirection: "row", gap: 8 },
  actionBtn: { flex: 1, paddingVertical: 12, borderRadius: 8, alignItems: "center" },
  btnText: { color: "#fff", fontWeight: "700", fontSize: 13 },
  capBtn: { borderWidth: 2, borderRadius: 8, paddingVertical: 10, alignItems: "center", marginBottom: 8 },
  capText: { fontWeight: "700", fontSize: 14 },
  modalOverlay: { flex: 1, backgroundColor: "rgba(0,0,0,0.5)", justifyContent: "center", padding: 16 },
  modalBox: { backgroundColor: "#fff", borderRadius: 12, padding: 16 },
  catChip: { paddingHorizontal: 10, paddingVertical: 6, borderRadius: 14, backgroundColor: "#e5e7eb" },
  catChipActive: { backgroundColor: "#dc2626" },
});
