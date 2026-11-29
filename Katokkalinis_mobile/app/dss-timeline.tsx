import { useRouter } from "expo-router";
import React, { useEffect, useState } from "react";
import { RefreshControl, ScrollView, StyleSheet, Text, TouchableOpacity, View } from "react-native";
import { getResidentTimeline } from "../services/dss";

export default function ResidentDssTimelineScreen() {
  const router = useRouter();
  const [trips, setTrips] = useState<any[]>([]);
  const [refreshing, setRefreshing] = useState(false);

  const load = async () => {
    setRefreshing(true);
    try {
      const res = await getResidentTimeline();
      setTrips(res?.trips || []);
    } catch (e) {
      console.error(e);
    } finally {
      setRefreshing(false);
    }
  };

  useEffect(() => {
    load();
  }, []);

  return (
    <ScrollView
      style={styles.container}
      contentContainerStyle={{ padding: 16 }}
      refreshControl={<RefreshControl refreshing={refreshing} onRefresh={load} />}
    >
      <View style={styles.headerRow}>
        <TouchableOpacity onPress={() => router.back()}>
          <Text style={{ color: "#15803d", fontWeight: "700" }}>← Back</Text>
        </TouchableOpacity>
        <Text style={styles.title}>Collection Progress Timeline</Text>
        <View style={{ width: 40 }} />
      </View>

      {trips.length === 0 ? (
        <Text style={{ color: "#6b7280" }}>No active collection trips for your barangay.</Text>
      ) : (
        trips.map((t) => (
          <View key={t.id} style={styles.card}>
            <Text style={styles.cardTitle}>
              {t.trip_code} — {t.status.toUpperCase()}
            </Text>
            <Text style={styles.meta}>
              Date: {t.collection_date} | Truck: {t.truck?.truck_number} ({t.truck?.plate_number})
            </Text>
            {t.is_delayed && <Text style={{ color: "#d97706", fontWeight: "700" }}>⚠ Collection Delayed</Text>}
            {(t.checkpoint_scans || []).map((s: any) => (
              <Text key={s.id} style={styles.cp}>
                ✓ {s.checkpoint?.name} ({s.status})
              </Text>
            ))}
          </View>
        ))
      )}
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1, backgroundColor: "#f3f4f6" },
  headerRow: { flexDirection: "row", justifyContent: "space-between", alignItems: "center", marginTop: 24, marginBottom: 14 },
  title: { fontSize: 18, fontWeight: "700", color: "#111827" },
  card: { backgroundColor: "#fff", borderRadius: 12, padding: 14, marginBottom: 12, borderWidth: 1, borderColor: "#e5e7eb" },
  cardTitle: { fontSize: 15, fontWeight: "700", marginBottom: 4 },
  meta: { fontSize: 12.5, color: "#4b5563", marginBottom: 4 },
  cp: { fontSize: 12.5, color: "#15803d", marginTop: 2 },
});
