import AsyncStorage from "@react-native-async-storage/async-storage";
import { MaterialCommunityIcons } from "@expo/vector-icons";
import * as ImagePicker from "expo-image-picker";
import { useFocusEffect, useRouter } from "expo-router";
import React, { useCallback, useState } from "react";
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
import InitialsAvatar from "../../components/InitialsAvatar";
import KatokLogo from "../../components/KatokLogo";
import { logoutUser } from "../../services/auth";
import { fetchInspectorStats, InspectorStats } from "../../services/inspector";
import {
  fetchScopedProfile,
  getCachedScopedProfile,
  updateScopedProfile,
  uploadScopedAvatar,
} from "../../services/profileStorage";
import { sanitizePhoneNumber, validatePhilippinePhone } from "../../utils/phoneValidation";

export default function InspectorProfile() {
  const router = useRouter();

  const [name, setName] = useState("John Inspector");
  const [email, setEmail] = useState("inspector@katokkalinis.com");
  const [contactNumber, setContactNumber] = useState("");
  const [address, setAddress] = useState("");
  const [avatarUri, setAvatarUri] = useState<string | null>(null);
  const [uploadingAvatar, setUploadingAvatar] = useState(false);

  // Edit Profile Modal state (persists inspector profile data directly in database)
  const [editModalVisible, setEditModalVisible] = useState(false);
  const [editName, setEditName] = useState("");
  const [editContact, setEditContact] = useState("");
  const [editAddress, setEditAddress] = useState("");
  const [savingProfile, setSavingProfile] = useState(false);

  const [inspectorId, setInspectorId] = useState("INS-2026");
  const assignedArea = address || "Cogon & Carmen Public Markets";

  // Real stats from database (Requirement 3: Stalls Certified, Total Inspections, Pending Reviews)
  const [stats, setStats] = useState<InspectorStats>({
    stalls_certified: 0,
    total_inspections: 0,
    pending_reviews: 0,
    completed_today: 0,
    recent_stalls: [],
  });

  const loadProfileData = useCallback(async () => {
    try {
      const storedId = await AsyncStorage.getItem("userId");
      if (storedId) setInspectorId(`INS-${storedId}`);

      const cached = await getCachedScopedProfile("inspector");
      if (cached) {
        if (cached.name) {
          setName(cached.name);
          setEditName(cached.name);
        }
        if (cached.email) setEmail(cached.email);
        if (cached.phone) {
          setContactNumber(cached.phone);
          setEditContact(cached.phone);
        }
        if (cached.address) {
          setAddress(cached.address);
          setEditAddress(cached.address);
        }
        if (cached.employeeCode) setInspectorId(cached.employeeCode);
        setAvatarUri(cached.avatarUri ?? null);
      } else {
        setAvatarUri(null);
      }

      const [live, statsRes] = await Promise.all([
        fetchScopedProfile("inspector"),
        fetchInspectorStats(),
      ]);

      if (live.success && live.snapshot) {
        if (live.snapshot.name) {
          setName(live.snapshot.name);
          setEditName(live.snapshot.name);
        }
        if (live.snapshot.email) setEmail(live.snapshot.email);
        setContactNumber(live.snapshot.phone || "");
        setEditContact(live.snapshot.phone || "");
        setAddress(live.snapshot.address || "");
        setEditAddress(live.snapshot.address || "");
        if (live.snapshot.employeeCode) setInspectorId(live.snapshot.employeeCode);
        setAvatarUri(live.snapshot.avatarUri ?? null);
      }

      if (statsRes.success && statsRes.stats) {
        setStats(statsRes.stats);
      }
    } catch (e) {
      console.error(e);
    }
  }, []);

  useFocusEffect(
    useCallback(() => {
      loadProfileData();
    }, [loadProfileData])
  );

  const uploadInspectorAvatar = async (
    asset: { uri?: string; base64?: string | null; mimeType?: string | null } | "remove"
  ) => {
    const previousAvatar = avatarUri;
    try {
      setUploadingAvatar(true);
      if (asset === "remove") {
        setAvatarUri(null);
      } else if (asset.uri) {
        setAvatarUri(asset.uri);
      }

      // Strictly scoped to "inspector" — never modifies resident, vendor, or driver pictures
      const res = await uploadScopedAvatar("inspector", asset);
      if (res.success) {
        setAvatarUri(res.avatarUri ?? null);
        Alert.alert("Success", res.message || "Inspector profile photo saved permanently to database.");
      } else {
        setAvatarUri(previousAvatar);
        Alert.alert("Upload Failed", res.message || "Could not save inspector photo.");
      }
    } catch (err) {
      console.warn("Inspector avatar upload error:", err);
      setAvatarUri(previousAvatar);
      Alert.alert("Upload Error", "Unable to save inspector photo. Please check your connection.");
    } finally {
      setUploadingAvatar(false);
    }
  };

  const handlePickAvatar = () => {
    const actions: { text: string; style?: "default" | "cancel" | "destructive"; onPress?: () => void }[] = [
      {
        text: "Take Photo",
        onPress: async () => {
          try {
            const { status } = await ImagePicker.requestCameraPermissionsAsync();
            if (status !== "granted") {
              Alert.alert("Permission Needed", "Camera permission is required.");
              return;
            }
            const result = await ImagePicker.launchCameraAsync({
              allowsEditing: true,
              aspect: [1, 1],
              quality: 0.7,
              base64: true,
            });
            if (!result.canceled && result.assets?.[0]?.uri) {
              await uploadInspectorAvatar(result.assets[0]);
            }
          } catch (e) {
            console.error("Inspector camera error:", e);
          }
        },
      },
      {
        text: "Choose from Gallery",
        onPress: async () => {
          try {
            const { status } = await ImagePicker.requestMediaLibraryPermissionsAsync();
            if (status !== "granted") {
              Alert.alert("Permission Needed", "Gallery permission is required.");
              return;
            }
            const result = await ImagePicker.launchImageLibraryAsync({
              mediaTypes: ["images"],
              allowsEditing: true,
              aspect: [1, 1],
              quality: 0.7,
              base64: true,
            });
            if (!result.canceled && result.assets?.[0]?.uri) {
              await uploadInspectorAvatar(result.assets[0]);
            }
          } catch (e) {
            console.error("Inspector gallery error:", e);
          }
        },
      },
    ];

    if (avatarUri) {
      actions.push({
        text: "Remove Photo",
        style: "destructive",
        onPress: async () => {
          await uploadInspectorAvatar("remove");
        },
      });
    }

    actions.push({ text: "Cancel", style: "cancel" });
    Alert.alert("Inspector Profile Photo", "Choose photo source:", actions);
  };

  const handleSaveInspectorProfile = async () => {
    if (!editName.trim()) {
      Alert.alert("Validation", "Full name cannot be empty.");
      return;
    }
    if (editContact.trim()) {
      const phoneVal = validatePhilippinePhone(editContact);
      if (!phoneVal.isValid) {
        Alert.alert(
          "Invalid Contact Number",
          phoneVal.error || "Please enter a valid 11-digit mobile number starting with 09."
        );
        return;
      }
    }

    try {
      setSavingProfile(true);
      const res = await updateScopedProfile("inspector", {
        name: editName.trim(),
        email: email.trim(),
        contact_number: editContact.trim(),
        address: editAddress.trim(),
      });

      if (res.success) {
        setName(editName.trim());
        setContactNumber(editContact.trim());
        setAddress(editAddress.trim());
        setEditModalVisible(false);
        Alert.alert("Success", "Inspector profile updated and saved to the database.");
      } else {
        Alert.alert("Update Failed", res.message || "Could not save inspector profile.");
      }
    } catch (err: any) {
      Alert.alert("Error", err?.message || "An error occurred while updating profile.");
    } finally {
      setSavingProfile(false);
    }
  };

  const handleLogout = () => {
    Alert.alert(
      "Confirm Logout",
      "Are you sure you want to log out of your inspector account?",
      [
        { text: "Cancel", style: "cancel" },
        {
          text: "Logout",
          style: "destructive",
          onPress: async () => {
            await logoutUser(router);
          },
        },
      ]
    );
  };

  return (
    <View style={styles.container}>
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
          style={styles.logoutTopBtn}
          onPress={handleLogout}
          hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }}
        >
          <MaterialCommunityIcons name="logout" size={20} color="#C62828" />
        </TouchableOpacity>
      </View>

      <ScrollView
        contentContainerStyle={styles.scrollContent}
        showsVerticalScrollIndicator={false}
      >
        {/* 2. INSPECTOR HERO CARD */}
        <View style={styles.profileHeroCard}>
          <View style={styles.avatarWrapper}>
            <InitialsAvatar
              name={name}
              avatarUri={avatarUri}
              size={82}
              style={styles.avatarCircle}
            />
            <TouchableOpacity
              style={styles.cameraBadge}
              onPress={handlePickAvatar}
              activeOpacity={0.85}
              disabled={uploadingAvatar}
            >
              {uploadingAvatar ? (
                <ActivityIndicator size="small" color="#FFFFFF" />
              ) : (
                <MaterialCommunityIcons name="camera" size={16} color="#FFFFFF" />
              )}
            </TouchableOpacity>
          </View>

          <Text style={styles.inspectorName}>{name}</Text>
          <Text style={styles.inspectorEmail}>{email}</Text>
          {contactNumber ? (
            <Text style={styles.inspectorMetaText}>{contactNumber}</Text>
          ) : null}

          <View style={styles.tagRow}>
            <View style={styles.roleTag}>
              <MaterialCommunityIcons name="shield-check" size={14} color="#2E7D32" />
              <Text style={styles.roleTagText}>Sanitation & Waste Inspector</Text>
            </View>
            <View style={styles.idTag}>
              <Text style={styles.idTagText}>{inspectorId}</Text>
            </View>
          </View>

          <TouchableOpacity
            style={styles.editProfileBtn}
            activeOpacity={0.85}
            onPress={() => {
              setEditName(name);
              setEditContact(contactNumber);
              setEditAddress(address);
              setEditModalVisible(true);
            }}
          >
            <MaterialCommunityIcons name="account-edit-outline" size={16} color="#2E7D32" />
            <Text style={styles.editProfileBtnText}>Edit Inspector Info</Text>
          </TouchableOpacity>

          {/* Stats Bar - Balanced 3-column government aesthetic (Requirement 3) */}
          <View style={styles.statsRow}>
            <View style={styles.statBox}>
              <Text style={styles.statValue}>{stats.stalls_certified}</Text>
              <Text style={styles.statLabel}>Stalls Certified</Text>
            </View>
            <View style={styles.statDivider} />
            <View style={styles.statBox}>
              <Text style={styles.statValue}>{stats.total_inspections}</Text>
              <Text style={styles.statLabel}>Total Inspections</Text>
            </View>
            <View style={styles.statDivider} />
            <View style={styles.statBox}>
              <Text style={[styles.statValue, { color: stats.pending_reviews > 0 ? "#D97706" : "#2E7D32" }]}>
                {stats.pending_reviews}
              </Text>
              <Text style={styles.statLabel}>Pending Reviews</Text>
            </View>
          </View>
        </View>

        {/* 3. ASSIGNED JURISDICTION */}
        <View style={styles.card}>
          <Text style={styles.cardTitle}>Assigned Markets & Zone</Text>

          <View style={[styles.detailRow, { borderBottomWidth: 0, paddingBottom: 0, marginBottom: 0 }]}>
            <View style={[styles.detailIconCircle, { backgroundColor: "#E8F8EE" }]}>
              <MaterialCommunityIcons name="map-marker-radius" size={22} color="#2E7D32" />
            </View>
            <View style={{ flex: 1, marginLeft: 12 }}>
              <Text style={styles.detailMainText}>{assignedArea}</Text>
              <Text style={styles.detailSubText}>Cagayan de Oro City Market Administration</Text>
            </View>
          </View>
        </View>

        {/* 4. RECENT ACTIVITIES / AUDITS */}
        <View style={styles.sectionHeaderRow}>
          <Text style={styles.sectionTitle}>Recent Certified Stalls</Text>
          <TouchableOpacity onPress={() => router.push("/inspector/history" as any)}>
            <Text style={styles.sectionLink}>View History</Text>
          </TouchableOpacity>
        </View>

        <View style={styles.cardList}>
          {stats.recent_stalls && stats.recent_stalls.length > 0 ? (
            stats.recent_stalls.slice(0, 5).map((stall) => (
              <View key={`stall-${stall.id}`} style={styles.recordItem}>
                <View style={styles.recordIconCircle}>
                  <MaterialCommunityIcons name="store" size={20} color="#2E7D32" />
                </View>
                <View style={{ flex: 1, marginLeft: 10 }}>
                  <Text style={styles.recordName}>{stall.business_name}</Text>
                  <Text style={styles.recordSub}>
                    {stall.stall_number} • Score: {stall.score}% (Grade {stall.grade})
                  </Text>
                </View>
                <View style={styles.passedBadge}>
                  <Text style={styles.passedBadgeText}>{stall.status}</Text>
                </View>
              </View>
            ))
          ) : (
            <View style={styles.emptyStallsCard}>
              <MaterialCommunityIcons name="clipboard-text-outline" size={26} color="#9AA998" />
              <Text style={styles.emptyStallsText}>No certified stalls recorded yet.</Text>
            </View>
          )}
        </View>

        {/* 5. LOGOUT BUTTON (Guarded) */}
        <TouchableOpacity
          style={styles.logoutButton}
          onPress={handleLogout}
          activeOpacity={0.85}
        >
          <MaterialCommunityIcons name="logout" size={20} color="#C62828" />
          <Text style={styles.logoutButtonText}>Log Out of Inspector Account</Text>
        </TouchableOpacity>
      </ScrollView>

      {/* EDIT INSPECTOR PROFILE MODAL */}
      <Modal
        visible={editModalVisible}
        transparent
        animationType="slide"
        onRequestClose={() => setEditModalVisible(false)}
      >
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            <View style={styles.modalHeaderRow}>
              <Text style={styles.modalTitle}>Update Inspector Profile</Text>
              <TouchableOpacity onPress={() => setEditModalVisible(false)}>
                <MaterialCommunityIcons name="close" size={22} color="#4F634D" />
              </TouchableOpacity>
            </View>

            <Text style={styles.inputLabel}>Full Name</Text>
            <TextInput
              style={styles.modalInput}
              value={editName}
              onChangeText={setEditName}
              placeholder="Enter full name"
              placeholderTextColor="#9AA998"
            />

            <Text style={styles.inputLabel}>Contact Number</Text>
            <TextInput
              style={styles.modalInput}
              value={editContact}
              onChangeText={(t) => setEditContact(sanitizePhoneNumber(t))}
              placeholder="09XXXXXXXXX"
              placeholderTextColor="#9AA998"
              keyboardType="phone-pad"
              maxLength={11}
            />

            <Text style={styles.inputLabel}>Assigned Area / Address</Text>
            <TextInput
              style={styles.modalInput}
              value={editAddress}
              onChangeText={setEditAddress}
              placeholder="Cogon & Carmen Public Markets"
              placeholderTextColor="#9AA998"
            />

            <View style={styles.modalBtnRow}>
              <TouchableOpacity
                style={styles.modalCancelBtn}
                onPress={() => setEditModalVisible(false)}
              >
                <Text style={styles.modalCancelText}>Cancel</Text>
              </TouchableOpacity>
              <TouchableOpacity
                style={styles.modalSaveBtn}
                onPress={handleSaveInspectorProfile}
                disabled={savingProfile}
              >
                {savingProfile ? (
                  <ActivityIndicator size="small" color="#FFFFFF" />
                ) : (
                  <Text style={styles.modalSaveText}>Save Changes</Text>
                )}
              </TouchableOpacity>
            </View>
          </View>
        </View>
      </Modal>

      {/* 6. BOTTOM NAVIGATION (Requirement 16: Home, Inspections, History, Profile) */}
      <View style={styles.bottomNav}>
        <TouchableOpacity
          style={styles.navItem}
          activeOpacity={0.8}
          onPress={() => router.push("/inspector/dashboard" as any)}
        >
          <MaterialCommunityIcons name="home-outline" size={24} color="#7A8D78" />
          <Text style={styles.navItemText}>Home</Text>
        </TouchableOpacity>

        <TouchableOpacity
          style={styles.navItem}
          activeOpacity={0.8}
          onPress={() => router.push("/inspector/inspections" as any)}
        >
          <MaterialCommunityIcons name="clipboard-check-outline" size={24} color="#7A8D78" />
          <Text style={styles.navItemText}>Inspections</Text>
        </TouchableOpacity>

        <TouchableOpacity
          style={styles.navItem}
          activeOpacity={0.8}
          onPress={() => router.push("/inspector/history" as any)}
        >
          <MaterialCommunityIcons name="history" size={24} color="#7A8D78" />
          <Text style={styles.navItemText}>History</Text>
        </TouchableOpacity>

        <TouchableOpacity
          style={styles.navItem}
          activeOpacity={0.8}
          onPress={() => {}}
        >
          <MaterialCommunityIcons name="account" size={24} color="#2E7D32" />
          <Text style={[styles.navItemText, styles.navItemTextActive]}>Profile</Text>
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
  logoutTopBtn: {
    width: 36,
    height: 36,
    borderRadius: 18,
    backgroundColor: "#FFEBEE",
    alignItems: "center",
    justifyContent: "center",
  },
  scrollContent: {
    paddingHorizontal: 18,
    paddingTop: 16,
    paddingBottom: 95,
  },
  profileHeroCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 22,
    padding: 20,
    alignItems: "center",
    borderWidth: 1,
    borderColor: "#EDF4EC",
    elevation: 3,
    shadowColor: "#1A3816",
    shadowOffset: { width: 0, height: 3 },
    shadowOpacity: 0.06,
    shadowRadius: 8,
    marginBottom: 16,
  },
  avatarWrapper: {
    position: "relative",
    marginBottom: 10,
  },
  avatarCircle: {
    width: 80,
    height: 80,
    borderRadius: 40,
    backgroundColor: "#E8F8EE",
    alignItems: "center",
    justifyContent: "center",
    borderWidth: 2,
    borderColor: "#C5E6CE",
  },
  cameraBadge: {
    position: "absolute",
    bottom: 0,
    right: 0,
    width: 28,
    height: 28,
    borderRadius: 14,
    backgroundColor: "#2E7D32",
    alignItems: "center",
    justifyContent: "center",
    borderWidth: 2,
    borderColor: "#FFFFFF",
  },
  inspectorMetaText: {
    fontSize: 12,
    color: "#4F634D",
    marginTop: 2,
    fontWeight: "600",
  },
  editProfileBtn: {
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
    marginTop: 12,
    backgroundColor: "#F2F9F3",
    borderWidth: 1,
    borderColor: "#C5E6CE",
    paddingHorizontal: 14,
    paddingVertical: 7,
    borderRadius: 12,
  },
  editProfileBtnText: {
    fontSize: 12,
    fontWeight: "700",
    color: "#2E7D32",
  },
  modalBackdrop: {
    flex: 1,
    backgroundColor: "rgba(18, 38, 16, 0.45)",
    justifyContent: "flex-end",
  },
  modalSheet: {
    backgroundColor: "#FFFFFF",
    borderTopLeftRadius: 22,
    borderTopRightRadius: 22,
    padding: 20,
    paddingBottom: 28,
  },
  modalHeaderRow: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    marginBottom: 14,
  },
  modalTitle: {
    fontSize: 17,
    fontWeight: "800",
    color: "#1E331B",
  },
  inputLabel: {
    fontSize: 12,
    fontWeight: "700",
    color: "#4F634D",
    marginBottom: 5,
    marginTop: 8,
  },
  modalInput: {
    borderWidth: 1,
    borderColor: "#D6E4D4",
    borderRadius: 12,
    paddingHorizontal: 12,
    paddingVertical: 10,
    fontSize: 14,
    color: "#1E331B",
    backgroundColor: "#F9FCF8",
  },
  modalBtnRow: {
    flexDirection: "row",
    gap: 10,
    marginTop: 18,
  },
  modalCancelBtn: {
    flex: 1,
    paddingVertical: 12,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: "#D6E4D4",
    alignItems: "center",
  },
  modalCancelText: {
    fontSize: 14,
    fontWeight: "700",
    color: "#5C7558",
  },
  modalSaveBtn: {
    flex: 1,
    paddingVertical: 12,
    borderRadius: 12,
    backgroundColor: "#2E7D32",
    alignItems: "center",
  },
  modalSaveText: {
    fontSize: 14,
    fontWeight: "800",
    color: "#FFFFFF",
  },
  inspectorName: {
    fontSize: 20,
    fontWeight: "900",
    color: "#1E331B",
  },
  inspectorEmail: {
    fontSize: 12,
    color: "#688264",
    marginTop: 2,
  },
  tagRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
    marginTop: 10,
  },
  roleTag: {
    flexDirection: "row",
    alignItems: "center",
    backgroundColor: "#E8F8EE",
    paddingVertical: 4,
    paddingHorizontal: 10,
    borderRadius: 12,
    gap: 4,
  },
  roleTagText: {
    fontSize: 11,
    fontWeight: "800",
    color: "#2E7D32",
  },
  idTag: {
    backgroundColor: "#F2F7F1",
    paddingVertical: 4,
    paddingHorizontal: 10,
    borderRadius: 12,
  },
  idTagText: {
    fontSize: 11,
    fontWeight: "800",
    color: "#4F634D",
  },
  statsRow: {
    flexDirection: "row",
    width: "100%",
    justifyContent: "space-around",
    alignItems: "center",
    marginTop: 18,
    paddingTop: 16,
    borderTopWidth: 1,
    borderTopColor: "#EEF4ED",
  },
  statBox: {
    alignItems: "center",
    flex: 1,
  },
  statValue: {
    fontSize: 16,
    fontWeight: "900",
    color: "#1E331B",
  },
  statLabel: {
    fontSize: 10,
    color: "#7A8D78",
    marginTop: 2,
    fontWeight: "600",
  },
  statDivider: {
    width: 1,
    height: 28,
    backgroundColor: "#EEF4ED",
  },
  card: {
    backgroundColor: "#FFFFFF",
    borderRadius: 18,
    padding: 16,
    borderWidth: 1,
    borderColor: "#EDF4EC",
    marginBottom: 16,
    elevation: 2,
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.04,
    shadowRadius: 4,
  },
  cardTitle: {
    fontSize: 14,
    fontWeight: "800",
    color: "#1E331B",
    marginBottom: 12,
  },
  detailRow: {
    flexDirection: "row",
    alignItems: "center",
    paddingBottom: 12,
    marginBottom: 12,
    borderBottomWidth: 1,
    borderBottomColor: "#F2F7F1",
  },
  detailIconCircle: {
    width: 42,
    height: 42,
    borderRadius: 21,
    alignItems: "center",
    justifyContent: "center",
  },
  detailMainText: {
    fontSize: 13,
    fontWeight: "800",
    color: "#1E331B",
  },
  detailSubText: {
    fontSize: 11,
    color: "#6B8468",
    marginTop: 2,
  },
  sectionHeaderRow: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    marginBottom: 10,
  },
  sectionTitle: {
    fontSize: 15,
    fontWeight: "800",
    color: "#1E331B",
  },
  sectionLink: {
    fontSize: 12,
    fontWeight: "700",
    color: "#2E7D32",
  },
  cardList: {
    gap: 10,
    marginBottom: 20,
  },
  recordItem: {
    flexDirection: "row",
    alignItems: "center",
    backgroundColor: "#FFFFFF",
    borderRadius: 16,
    padding: 14,
    borderWidth: 1,
    borderColor: "#EDF4EC",
    elevation: 2,
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.04,
    shadowRadius: 4,
  },
  recordIconCircle: {
    width: 38,
    height: 38,
    borderRadius: 19,
    backgroundColor: "#E8F8EE",
    alignItems: "center",
    justifyContent: "center",
  },
  recordName: {
    fontSize: 13,
    fontWeight: "800",
    color: "#1E331B",
  },
  recordSub: {
    fontSize: 11,
    color: "#6B8468",
    marginTop: 2,
  },
  passedBadge: {
    backgroundColor: "#E8F8EE",
    paddingHorizontal: 9,
    paddingVertical: 4,
    borderRadius: 10,
  },
  passedBadgeText: {
    fontSize: 10,
    fontWeight: "800",
    color: "#2E7D32",
  },
  logoutButton: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    backgroundColor: "#FFEBEE",
    borderRadius: 14,
    paddingVertical: 14,
    borderWidth: 1,
    borderColor: "#FFCDD2",
    gap: 8,
    marginBottom: 10,
  },
  logoutButtonText: {
    color: "#C62828",
    fontSize: 14,
    fontWeight: "800",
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
  emptyStallsCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 14,
    padding: 20,
    alignItems: "center",
    justifyContent: "center",
    borderWidth: 1,
    borderColor: "#EDF4EC",
    marginBottom: 8,
  },
  emptyStallsText: {
    fontSize: 12,
    color: "#7A8D78",
    marginTop: 6,
    fontWeight: "500",
  },
});
