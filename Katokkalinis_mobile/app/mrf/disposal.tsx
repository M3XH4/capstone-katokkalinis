import { CameraView, useCameraPermissions } from "expo-camera";
import { useRouter } from "expo-router";
import React, { useEffect, useState } from "react";
import {
  Alert,
  Modal,
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  TouchableOpacity,
  View,
} from "react-native";
import { getMyDisposalRecords, submitDisposal } from "../../services/dss";

export default function MrfDisposalScreen() {
  const router = useRouter();
  const [permission, requestPermission] = useCameraPermissions();
  const [tripQr, setTripQr] = useState("");
  const [destination, setDestination] = useState("Sanitary Landfill");
  const [grossKg, setGrossKg] = useState("");
  const [tareKg, setTareKg] = useState("");
  const [records, setRecords] = useState<any[]>([]);
  const [scanning, setScanning] = useState(false);

  useEffect(() => {
    loadRecords();
  }, []);

  const loadRecords = async () => {
    try {
      const list = await getMyDisposalRecords();
      setRecords(list);
    } catch (e) {
      console.error(e);
    }
  };

  const openScanner = async () => {
    if (!permission?.granted) {
      const res = await requestPermission();
      if (!res.granted) return;
    }
    setScanning(true);
  };

  const handleSubmit = async () => {
    if (!tripQr.trim()) {
      Alert.alert("Required", "Please scan or enter the Trip QR code.");
      return;
    }
    const gross = grossKg ? parseFloat(grossKg) : undefined;
    const tare = tareKg ? parseFloat(tareKg) : undefined;
    try {
      const res = await submitDisposal({
        trip_qr_code: tripQr.trim(),
        destination_name: destination,
        gross_weight_kg: gross,
        tare_weight_kg: tare,
        status: "verified",
      });
      Alert.alert("Disposal Verified", res.message);
      setTripQr("");
      setGrossKg("");
      setTareKg("");
      loadRecords();
    } catch (e: any) {
      Alert.alert("Verification Error", e.message || "Failed to verify disposal.");
    }
  };

  return (
    <ScrollView style={styles.container} contentContainerStyle={{ padding: 16 }}>
      <View style={styles.headerRow}>
        <TouchableOpacity onPress={() => router.back()}>
          <Text style={{ color: "#15803d", fontWeight: "700" }}>← Back</Text>
        </TouchableOpacity>
        <Text style={styles.title}>MRF / Landfill Disposal</Text>
        <View style={{ width: 40 }} />
      </View>

      <View style={styles.card}>
        <Text style={styles.cardTitle}>Weighbridge &amp; Trip Verification</Text>
        <TextInput
          style={styles.input}
          placeholder="Trip QR Code (QR-TRIP-...)"
          value={tripQr}
          onChangeText={setTripQr}
        />
        <TouchableOpacity style={[styles.btn, { backgroundColor: "#2563eb", marginBottom: 10 }]} onPress={openScanner}>
          <Text style={styles.btnText}>Scan Trip QR with Camera</Text>
        </TouchableOpacity>
        <TextInput style={styles.input} placeholder="Destination" value={destination} onChangeText={setDestination} />
        <TextInput style={styles.input} placeholder="Gross Weight (kg)" keyboardType="numeric" value={grossKg} onChangeText={setGrossKg} />
        <TextInput style={styles.input} placeholder="Tare Weight (kg)" keyboardType="numeric" value={tareKg} onChangeText={setTareKg} />
        <TouchableOpacity style={[styles.btn, { backgroundColor: "#15803d" }]} onPress={handleSubmit}>
          <Text style={styles.btnText}>Confirm Disposal &amp; Complete Trip</Text>
        </TouchableOpacity>
      </View>

      <View style={styles.card}>
        <Text style={styles.cardTitle}>My Disposal Records</Text>
        {records.map((r) => (
          <View key={r.id} style={styles.recordRow}>
            <Text style={{ fontWeight: "700" }}>{r.trip?.trip_code || r.trip_qr_scanned}</Text>
            <Text style={{ fontSize: 12.5, color: "#4b5563" }}>
              Net: {r.net_weight_kg} kg | {r.destination_name} | {r.status}
            </Text>
          </View>
        ))}
      </View>

      <Modal visible={scanning} animationType="slide">
        <View style={{ flex: 1 }}>
          <CameraView
            style={{ flex: 1 }}
            barcodeScannerSettings={{ barcodeTypes: ["qr"] }}
            onBarcodeScanned={({ data }) => {
              if (data) {
                setTripQr(data);
                setScanning(false);
              }
            }}
          />
          <TouchableOpacity style={[styles.btn, { backgroundColor: "#dc2626", margin: 20 }]} onPress={() => setScanning(false)}>
            <Text style={styles.btnText}>Cancel</Text>
          </TouchableOpacity>
        </View>
      </Modal>
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1, backgroundColor: "#f3f4f6" },
  headerRow: { flexDirection: "row", justifyContent: "space-between", alignItems: "center", marginTop: 24, marginBottom: 14 },
  title: { fontSize: 18, fontWeight: "700", color: "#111827" },
  card: { backgroundColor: "#fff", borderRadius: 12, padding: 14, marginBottom: 12, borderWidth: 1, borderColor: "#e5e7eb" },
  cardTitle: { fontSize: 15, fontWeight: "700", marginBottom: 10 },
  input: { borderWidth: 1, borderColor: "#d1d5db", borderRadius: 8, padding: 10, marginBottom: 10 },
  btn: { paddingVertical: 12, borderRadius: 8, alignItems: "center" },
  btnText: { color: "#fff", fontWeight: "700" },
  recordRow: { paddingVertical: 8, borderBottomWidth: 1, borderBottomColor: "#f3f4f6" },
});
