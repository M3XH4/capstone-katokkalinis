/**
 * Collection Audit Screen
 * Shown after scanning a checkpoint QR — driver accepts or rejects non-compliant waste.
 */

import AsyncStorage from "@react-native-async-storage/async-storage";
import * as ImagePicker from "expo-image-picker";
import { router, useLocalSearchParams } from "expo-router";
import React, { useState } from "react";
import {
  ActivityIndicator,
  Alert,
  Image,
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  TouchableOpacity,
  View,
} from "react-native";
import { getBaseApiUrl } from "../../services/api";
import { queueAction } from "../../services/offlineQueue";

const REJECTION_REASONS = [
  { value: "mixed_waste", label: "Mixed Waste (Unsegregated)" },
  { value: "hazardous_waste", label: "Hazardous / Dangerous Waste" },
  { value: "improper_segregation", label: "Improper Segregation" },
  { value: "oversized_items", label: "Oversized / Bulky Items" },
  { value: "other", label: "Other Violation" },
];

export default function CollectionAuditScreen() {
  const { tripId, checkpointId, checkpointName, barangayName } = useLocalSearchParams<{
    tripId: string;
    checkpointId?: string;
    checkpointName?: string;
    barangayName?: string;
  }>();

  const [decision, setDecision] = useState<"accepted" | "rejected" | null>(null);
  const [rejectionReason, setRejectionReason] = useState("");
  const [description, setDescription] = useState("");
  const [photoUri, setPhotoUri] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);
  const [submitted, setSubmitted] = useState(false);

  async function getToken(): Promise<string> {
    return (
      (await AsyncStorage.getItem("katokkalinis_token")) ||
      (await AsyncStorage.getItem("authToken")) ||
      ""
    );
  }

  async function pickPhoto() {
    const result = await ImagePicker.launchCameraAsync({
      mediaTypes: ImagePicker.MediaTypeOptions.Images,
      quality: 0.7,
      allowsEditing: false,
    });
    if (!result.canceled && result.assets[0]) {
      setPhotoUri(result.assets[0].uri);
    }
  }

  async function submitAudit() {
    if (!decision) {
      Alert.alert("Select Decision", "Please accept or reject this collection.");
      return;
    }
    if (decision === "rejected" && !rejectionReason) {
      Alert.alert("Reason Required", "Please select a rejection reason.");
      return;
    }

    setLoading(true);

    if (decision === "accepted") {
      setSubmitted(true);
      setLoading(false);
      setTimeout(() => router.back(), 1200);
      return;
    }

    const token = await getToken();
    const formData = new FormData();
    if (checkpointId) {
      formData.append("checkpoint_id", checkpointId.toString());
    }
    formData.append("rejection_reason", rejectionReason);
    formData.append("description", description);
    if (photoUri) {
      const filename = photoUri.split("/").pop() || "photo.jpg";
      const match = /\.(\w+)$/.exec(filename);
      const type = match ? `image/${match[1]}` : "image/jpeg";
      formData.append("photo", { uri: photoUri, name: filename, type } as unknown as Blob);
    }

    try {
      const res = await fetch(`${getBaseApiUrl()}/dss/trips/${tripId}/rejections`, {
        method: "POST",
        headers: {
          Authorization: `Bearer ${token}`,
          Accept: "application/json",
        },
        body: formData,
      });

      if (res.ok) {
        setSubmitted(true);
        setTimeout(() => router.back(), 1500);
      } else {
        const err = await res.json().catch(() => ({}));
        if (res.status >= 500) {
          await queueAction("rejection_audit", {
            trip_id: Number(tripId),
            checkpoint_id: checkpointId ? Number(checkpointId) : null,
            rejection_reason: rejectionReason,
            description,
          });
          Alert.alert("Queued Offline", "Rejection saved offline and will sync when online.");
          router.back();
        } else {
          Alert.alert("Error", err.message || "Failed to submit rejection.");
        }
      }
    } catch {
      await queueAction("rejection_audit", {
        trip_id: Number(tripId),
        checkpoint_id: checkpointId ? Number(checkpointId) : null,
        rejection_reason: rejectionReason,
        description,
      });
      Alert.alert("Saved Offline", "No connection. Rejection queued and will sync later.");
      router.back();
    } finally {
      setLoading(false);
    }
  }

  if (submitted) {
    return (
      <View style={styles.successContainer}>
        <Text style={styles.successIcon}>{decision === "accepted" ? "✅" : "❌"}</Text>
        <Text style={styles.successTitle}>
          {decision === "accepted" ? "Collection Accepted" : "Rejection Recorded"}
        </Text>
        <Text style={styles.successSub}>Returning to trip workflow…</Text>
      </View>
    );
  }

  return (
    <ScrollView style={styles.container} contentContainerStyle={{ paddingBottom: 40 }}>
      <View style={styles.header}>
        <TouchableOpacity onPress={() => router.back()} style={styles.backBtn}>
          <Text style={styles.backBtnText}>← Back</Text>
        </TouchableOpacity>
        <Text style={styles.headerTitle}>Collection Audit</Text>
        <View style={{ width: 60 }} />
      </View>

      <View style={styles.infoCard}>
        <Text style={styles.infoLabel}>Checkpoint</Text>
        <Text style={styles.infoValue}>{checkpointName || `Checkpoint #${checkpointId || "Active"}`}</Text>
        <Text style={styles.infoSub}>{barangayName || ""}</Text>
      </View>

      <Text style={styles.sectionTitle}>Was the waste collection acceptable?</Text>
      <View style={styles.decisionRow}>
        <TouchableOpacity
          style={[styles.decisionBtn, styles.acceptBtn, decision === "accepted" && styles.acceptBtnActive]}
          onPress={() => {
            setDecision("accepted");
            setRejectionReason("");
            setDescription("");
            setPhotoUri(null);
          }}
        >
          <Text style={styles.decisionIcon}>✅</Text>
          <Text style={[styles.decisionLabel, decision === "accepted" && styles.decisionLabelActive]}>ACCEPT</Text>
          <Text style={styles.decisionSub}>Waste is properly segregated &amp; acceptable</Text>
        </TouchableOpacity>
        <TouchableOpacity
          style={[styles.decisionBtn, styles.rejectBtn, decision === "rejected" && styles.rejectBtnActive]}
          onPress={() => setDecision("rejected")}
        >
          <Text style={styles.decisionIcon}>❌</Text>
          <Text style={[styles.decisionLabel, decision === "rejected" && { color: "#dc2626" }]}>REJECT</Text>
          <Text style={styles.decisionSub}>Waste is non-compliant or improperly sorted</Text>
        </TouchableOpacity>
      </View>

      {decision === "rejected" && (
        <View style={styles.rejectionSection}>
          <Text style={styles.sectionTitle}>Rejection Reason *</Text>
          {REJECTION_REASONS.map((r) => (
            <TouchableOpacity
              key={r.value}
              style={[styles.reasonBtn, rejectionReason === r.value && styles.reasonBtnActive]}
              onPress={() => setRejectionReason(r.value)}
            >
              <Text style={[styles.reasonLabel, rejectionReason === r.value && styles.reasonLabelActive]}>
                {r.label}
              </Text>
            </TouchableOpacity>
          ))}

          <Text style={[styles.sectionTitle, { marginTop: 16, marginHorizontal: 0 }]}>Description (optional)</Text>
          <TextInput
            style={styles.textArea}
            multiline
            numberOfLines={3}
            placeholder="Describe the segregation issue…"
            value={description}
            onChangeText={setDescription}
          />

          <Text style={[styles.sectionTitle, { marginTop: 16, marginHorizontal: 0 }]}>Photo Evidence (optional)</Text>
          <TouchableOpacity style={styles.photoBtn} onPress={pickPhoto}>
            {photoUri ? (
              <Image source={{ uri: photoUri }} style={styles.photoPreview} />
            ) : (
              <View style={styles.photoPlaceholder}>
                <Text style={styles.photoPlaceholderIcon}>📷</Text>
                <Text style={styles.photoPlaceholderText}>Tap to take photo</Text>
              </View>
            )}
          </TouchableOpacity>
          {photoUri && (
            <TouchableOpacity onPress={() => setPhotoUri(null)} style={{ alignSelf: "flex-end", marginTop: 4 }}>
              <Text style={{ color: "#dc2626", fontSize: 12 }}>Remove photo</Text>
            </TouchableOpacity>
          )}
        </View>
      )}

      {decision && (
        <TouchableOpacity
          style={[styles.submitBtn, decision === "rejected" && styles.submitBtnDanger]}
          onPress={submitAudit}
          disabled={loading}
        >
          {loading ? (
            <ActivityIndicator color="#fff" />
          ) : (
            <Text style={styles.submitBtnText}>
              {decision === "accepted" ? "Confirm Acceptance" : "Submit Rejection Audit"}
            </Text>
          )}
        </TouchableOpacity>
      )}
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1, backgroundColor: "#f9fafb" },
  successContainer: { flex: 1, justifyContent: "center", alignItems: "center", backgroundColor: "#f0fdf4" },
  successIcon: { fontSize: 64, marginBottom: 16 },
  successTitle: { fontSize: 22, fontWeight: "800", color: "#15803d", marginBottom: 8 },
  successSub: { fontSize: 14, color: "#6b7280" },
  header: { flexDirection: "row", alignItems: "center", justifyContent: "space-between", backgroundColor: "#15803d", paddingTop: 48, paddingBottom: 14, paddingHorizontal: 16 },
  backBtn: { padding: 6 },
  backBtnText: { color: "#fff", fontSize: 14, fontWeight: "600" },
  headerTitle: { color: "#fff", fontSize: 18, fontWeight: "800" },
  infoCard: { margin: 16, backgroundColor: "#fff", borderRadius: 10, padding: 16, borderWidth: 1, borderColor: "#e5e7eb" },
  infoLabel: { fontSize: 11, color: "#6b7280", fontWeight: "700", textTransform: "uppercase", marginBottom: 4 },
  infoValue: { fontSize: 17, fontWeight: "800", color: "#111827" },
  infoSub: { fontSize: 13, color: "#6b7280", marginTop: 2 },
  sectionTitle: { fontSize: 14, fontWeight: "700", color: "#374151", marginHorizontal: 16, marginBottom: 8 },
  decisionRow: { flexDirection: "row", marginHorizontal: 16, gap: 12, marginBottom: 20 },
  decisionBtn: { flex: 1, borderRadius: 12, padding: 16, alignItems: "center", borderWidth: 2, backgroundColor: "#fff" },
  acceptBtn: { borderColor: "#d1d5db" },
  acceptBtnActive: { borderColor: "#15803d", backgroundColor: "#f0fdf4" },
  rejectBtn: { borderColor: "#d1d5db" },
  rejectBtnActive: { borderColor: "#dc2626", backgroundColor: "#fef2f2" },
  decisionIcon: { fontSize: 32, marginBottom: 6 },
  decisionLabel: { fontSize: 16, fontWeight: "800", color: "#374151", marginBottom: 4 },
  decisionLabelActive: { color: "#15803d" },
  decisionSub: { fontSize: 11, color: "#6b7280", textAlign: "center" },
  rejectionSection: { marginHorizontal: 16 },
  reasonBtn: { borderWidth: 1, borderColor: "#e5e7eb", borderRadius: 8, padding: 12, marginBottom: 8, backgroundColor: "#fff" },
  reasonBtnActive: { borderColor: "#dc2626", backgroundColor: "#fef2f2" },
  reasonLabel: { fontSize: 14, color: "#374151", fontWeight: "500" },
  reasonLabelActive: { color: "#dc2626", fontWeight: "700" },
  textArea: { borderWidth: 1, borderColor: "#d1d5db", borderRadius: 8, padding: 12, fontSize: 14, minHeight: 80, textAlignVertical: "top", backgroundColor: "#fff" },
  photoBtn: { borderRadius: 10, overflow: "hidden", marginTop: 4 },
  photoPreview: { width: "100%", height: 200, resizeMode: "cover" },
  photoPlaceholder: { height: 110, backgroundColor: "#f3f4f6", borderRadius: 10, borderWidth: 2, borderColor: "#d1d5db", borderStyle: "dashed", justifyContent: "center", alignItems: "center" },
  photoPlaceholderIcon: { fontSize: 28, marginBottom: 4 },
  photoPlaceholderText: { fontSize: 13, color: "#6b7280", fontWeight: "500" },
  submitBtn: { margin: 20, backgroundColor: "#15803d", borderRadius: 12, padding: 16, alignItems: "center" },
  submitBtnDanger: { backgroundColor: "#dc2626" },
  submitBtnText: { color: "#fff", fontSize: 16, fontWeight: "800" },
});
