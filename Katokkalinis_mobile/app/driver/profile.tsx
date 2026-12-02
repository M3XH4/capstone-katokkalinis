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
import DriverHotbar from "../../components/DriverHotbar";
import KatokLogo from "../../components/KatokLogo";
import LocationDropdownPicker from "../../components/LocationDropdownPicker";
import { logoutUser } from "../../services/auth";
import {
  AssignedTruckInfo,
  getDriverCollectionLogs,
  resolveMyAssignedTruck,
} from "../../services/driver";
import {
  changeScopedPassword,
  fetchScopedProfile,
  getCachedScopedProfile,
  updateScopedProfile,
  uploadScopedAvatar,
} from "../../services/profileStorage";
import { sanitizePhoneNumber, validatePhilippinePhone } from "../../utils/phoneValidation";

interface CollectionRecord {
  id: string;
  barangay: string;
  weightKg: string;
  binsCount: string;
  wasteType: string;
  timestamp: string;
}

export default function DriverProfile() {
  const router = useRouter();

  const [name, setName] = useState("John Driver");
  const [email, setEmail] = useState("driver@katokkalinis.com");
  const [contactNumber, setContactNumber] = useState("");
  const [address, setAddress] = useState("");
  const [assignedZone, setAssignedZone] = useState("");
  const [licenseNumber, setLicenseNumber] = useState("");
  const [shiftSchedule, setShiftSchedule] = useState("");
  const [avatarUri, setAvatarUri] = useState<string | null>(null);
  const [uploadingAvatar, setUploadingAvatar] = useState(false);

  // Edit Profile Modal state (persists full driver personal details & photo directly in database)
  const [editModalVisible, setEditModalVisible] = useState(false);
  const [editName, setEditName] = useState("");
  const [editEmail, setEditEmail] = useState("");
  const [editContact, setEditContact] = useState("");
  const [editAddress, setEditAddress] = useState("");
  const [editZone, setEditZone] = useState("");
  const [editLicense, setEditLicense] = useState("");
  const [editShift, setEditShift] = useState("");
  const [savingProfile, setSavingProfile] = useState(false);

  // Change Password Modal state
  const [passwordModalVisible, setPasswordModalVisible] = useState(false);
  const [currentPassword, setCurrentPassword] = useState("");
  const [newPassword, setNewPassword] = useState("");
  const [confirmPassword, setConfirmPassword] = useState("");
  const [savingPassword, setSavingPassword] = useState(false);

  const [driverId, setDriverId] = useState("DRV-2026");
  const [truckInfo, setTruckInfo] = useState<AssignedTruckInfo | null>(null);
  const truckPlate = truckInfo?.plate_number || "KAL-101";
  const assignedTruck = truckInfo
    ? `${truckInfo.truck_number || "Truck Unit"} (${truckPlate})`
    : "Assigned Truck";
  const truckTypeLabel = truckInfo?.truck_type || "Municipal Solid Waste Compactor";
  const sectorLabel = truckInfo?.operating_zone || address || "Cagayan de Oro Urban Corridor";
  const [completedStops, setCompletedStops] = useState("0");
  const [totalWeightCollected, setTotalWeightCollected] = useState("0.0 tons");

  // Collection records directly populated from real driver logs
  const [collectionHistory, setCollectionHistory] = useState<CollectionRecord[]>([]);

  const loadProfileData = useCallback(async () => {
    try {
      const storedId = await AsyncStorage.getItem("userId");
      if (storedId) setDriverId(`DRV-${storedId}`);

      const cached = await getCachedScopedProfile("driver");
      if (cached) {
        if (cached.name) {
          setName(cached.name);
          setEditName(cached.name);
        }
        if (cached.email) {
          setEmail(cached.email);
          setEditEmail(cached.email);
        }
        if (cached.phone) {
          setContactNumber(cached.phone);
          setEditContact(cached.phone);
        }
        if (cached.address) {
          setAddress(cached.address);
          setEditAddress(cached.address);
        }
        if (cached.assignedZone) {
          setAssignedZone(cached.assignedZone);
          setEditZone(cached.assignedZone);
        }
        if (cached.licenseNumber) {
          setLicenseNumber(cached.licenseNumber);
          setEditLicense(cached.licenseNumber);
        }
        if (cached.shiftSchedule) {
          setShiftSchedule(cached.shiftSchedule);
          setEditShift(cached.shiftSchedule);
        }
        if (cached.employeeCode) setDriverId(cached.employeeCode);
        setAvatarUri(cached.avatarUri ?? null);
      } else {
        setAvatarUri(null);
      }

      const [live, myTruck] = await Promise.all([
        fetchScopedProfile("driver"),
        resolveMyAssignedTruck(),
      ]);

      if (live.success && live.snapshot) {
        if (live.snapshot.name) {
          setName(live.snapshot.name);
          setEditName(live.snapshot.name);
        }
        if (live.snapshot.email) {
          setEmail(live.snapshot.email);
          setEditEmail(live.snapshot.email);
        }
        setContactNumber(live.snapshot.phone || "");
        setEditContact(live.snapshot.phone || "");
        setAddress(live.snapshot.address || "");
        setEditAddress(live.snapshot.address || "");
        setAssignedZone(live.snapshot.assignedZone || "");
        setEditZone(live.snapshot.assignedZone || "");
        setLicenseNumber(live.snapshot.licenseNumber || "");
        setEditLicense(live.snapshot.licenseNumber || "");
        setShiftSchedule(live.snapshot.shiftSchedule || "");
        setEditShift(live.snapshot.shiftSchedule || "");
        if (live.snapshot.employeeCode) setDriverId(live.snapshot.employeeCode);
        setAvatarUri(live.snapshot.avatarUri ?? null);
      }

      if (myTruck) {
        setTruckInfo(myTruck);
        if (!live.success && myTruck.driver_name && myTruck.driver_name !== "Unassigned Driver") {
          setName(myTruck.driver_name);
          setEditName(myTruck.driver_name);
        }
        if (!live.success && myTruck.driver_email) setEmail(myTruck.driver_email);
        if (myTruck.driver_employee_code) {
          setDriverId(myTruck.driver_employee_code);
        }
      }
    } catch (e) {
      console.error(e);
    }
  }, []);

  const loadCollectionHistory = useCallback(async () => {
    try {
      // 1. Fetch real collection records from the database
      const logs = await getDriverCollectionLogs({ myLogsOnly: true });
      if (Array.isArray(logs) && logs.length > 0) {
        setCompletedStops(logs.length.toString());
        const totalTons = logs.reduce((sum, item) => {
          const amt = Number(item.amount_collected) || 0;
          const u = String(item.unit || "tons").toLowerCase();
          if (u === "kg" || u === "kgs") return sum + amt / 1000;
          if (u === "volume_cu_m" || u === "m3") return sum + amt * 0.45;
          return sum + amt;
        }, 0);
        setTotalWeightCollected(`${totalTons.toFixed(1)} tons`);

        const formatted: CollectionRecord[] = logs.map((log) => {
          let timeStr = "Recent";
          if (log.created_at) {
            const d = new Date(log.created_at);
            timeStr =
              d.toLocaleDateString("en-US", { month: "short", day: "numeric" }) +
              " • " +
              d.toLocaleTimeString("en-US", { hour: "numeric", minute: "2-digit" });
          }
          return {
            id: String(log.id),
            barangay: log.barangay_name,
            weightKg: `${log.amount_collected} ${log.unit || "tons"}`,
            binsCount: log.is_finalized ? "Finalized" : "Field Log",
            wasteType: log.waste_type || "Residual Waste",
            timestamp: timeStr,
          };
        });
        setCollectionHistory(formatted);
        return;
      }

      // 2. Offline fallback
      const raw = await AsyncStorage.getItem("driver_collection_records");
      if (raw) {
        const parsed = JSON.parse(raw);
        if (Array.isArray(parsed) && parsed.length > 0) {
          setCollectionHistory(parsed);
          setCompletedStops(parsed.length.toString());
          return;
        }
      }

      setCompletedStops("0");
      setTotalWeightCollected("0.0 tons");
      setCollectionHistory([]);
    } catch (e) {
      console.error("Failed to load collection logs in profile:", e);
    }
  }, []);

  useFocusEffect(
    useCallback(() => {
      loadProfileData();
      loadCollectionHistory();
    }, [loadProfileData, loadCollectionHistory])
  );

  const uploadDriverAvatar = async (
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

      // Strictly scoped to "driver" — never modifies resident, vendor, or inspector pictures
      const res = await uploadScopedAvatar("driver", asset);
      if (res.success) {
        setAvatarUri(res.avatarUri ?? null);
        Alert.alert("Success", res.message || "Driver profile photo saved permanently to database.");
      } else {
        setAvatarUri(previousAvatar);
        Alert.alert("Upload Failed", res.message || "Could not save driver photo.");
      }
    } catch (err) {
      console.warn("Driver avatar upload error:", err);
      setAvatarUri(previousAvatar);
      Alert.alert("Upload Error", "Unable to save driver photo. Please check your connection.");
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
              await uploadDriverAvatar(result.assets[0]);
            }
          } catch (e) {
            console.error("Driver camera error:", e);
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
              await uploadDriverAvatar(result.assets[0]);
            }
          } catch (e) {
            console.error("Driver gallery error:", e);
          }
        },
      },
    ];

    if (avatarUri) {
      actions.push({
        text: "Remove Photo",
        style: "destructive",
        onPress: async () => {
          await uploadDriverAvatar("remove");
        },
      });
    }

    actions.push({ text: "Cancel", style: "cancel" });
    Alert.alert("Driver Profile Photo", "Choose photo source:", actions);
  };

  const handleSaveDriverProfile = async () => {
    if (!editName.trim()) {
      Alert.alert("Validation", "Full name cannot be empty.");
      return;
    }
    const emailTrim = editEmail.trim();
    if (!emailTrim || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailTrim)) {
      Alert.alert("Invalid Email", "Please enter a valid email address.");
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
      const res = await updateScopedProfile("driver", {
        name: editName.trim(),
        email: emailTrim,
        contact_number: editContact.trim(),
        address: editAddress.trim(),
        assigned_zone: editZone.trim(),
        license_number: editLicense.trim(),
        shift_schedule: editShift.trim(),
      });

      if (res.success) {
        setName(editName.trim());
        setEmail(emailTrim);
        setContactNumber(editContact.trim());
        setAddress(editAddress.trim());
        setAssignedZone(editZone.trim());
        setLicenseNumber(editLicense.trim());
        setShiftSchedule(editShift.trim());
        setEditModalVisible(false);
        Alert.alert("Profile Saved", "Your driver profile details have been saved permanently.");
      } else {
        Alert.alert("Update Failed", res.message || "Could not save driver profile.");
      }
    } catch (err: any) {
      Alert.alert("Error", err?.message || "An error occurred while updating profile.");
    } finally {
      setSavingProfile(false);
    }
  };

  const handleSavePassword = async () => {
    if (!currentPassword || !newPassword || !confirmPassword) {
      Alert.alert("Required Fields", "Please fill in your current and new passwords.");
      return;
    }
    if (newPassword.length < 8) {
      Alert.alert("Weak Password", "New password must be at least 8 characters long.");
      return;
    }
    if (newPassword !== confirmPassword) {
      Alert.alert("Mismatch", "New password and confirmation do not match.");
      return;
    }
    try {
      setSavingPassword(true);
      const res = await changeScopedPassword({
        current_password: currentPassword,
        new_password: newPassword,
        new_password_confirmation: confirmPassword,
      });
      if (res.success) {
        setPasswordModalVisible(false);
        setCurrentPassword("");
        setNewPassword("");
        setConfirmPassword("");
        Alert.alert("Password Updated", res.message || "Your driver password has been updated.");
      } else {
        Alert.alert("Update Failed", res.message || "Could not change password.");
      }
    } finally {
      setSavingPassword(false);
    }
  };

  const handleLogout = () => {
    Alert.alert(
      "Confirm Logout",
      "Are you sure you want to log out of your driver account?",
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
        {/* 2. DRIVER PROFILE HERO CARD (Dashboard Aesthetic) */}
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

          <Text style={styles.driverName}>{name}</Text>
          <Text style={styles.driverEmail}>{email}</Text>
          {contactNumber ? (
            <Text style={styles.driverMetaText}>{contactNumber}</Text>
          ) : null}

          <View style={styles.tagRow}>
            <View style={styles.roleTag}>
              <MaterialCommunityIcons name="truck-fast" size={14} color="#2E7D32" />
              <Text style={styles.roleTagText}>Official Collection Driver</Text>
            </View>
            <View style={styles.idTag}>
              <Text style={styles.idTagText}>{driverId}</Text>
            </View>
          </View>

          <View style={styles.profileActionRow}>
            <TouchableOpacity
              style={styles.editProfileBtn}
              activeOpacity={0.85}
              onPress={() => {
                setEditName(name);
                setEditEmail(email);
                setEditContact(contactNumber);
                setEditAddress(address);
                setEditZone(assignedZone || truckInfo?.operating_zone || "");
                setEditLicense(licenseNumber);
                setEditShift(shiftSchedule);
                setEditModalVisible(true);
              }}
            >
              <MaterialCommunityIcons name="account-edit-outline" size={16} color="#2E7D32" />
              <Text style={styles.editProfileBtnText}>Edit Profile &amp; Details</Text>
            </TouchableOpacity>

            <TouchableOpacity
              style={styles.passwordProfileBtn}
              activeOpacity={0.85}
              onPress={() => setPasswordModalVisible(true)}
            >
              <MaterialCommunityIcons name="lock-reset" size={16} color="#1E3A8A" />
              <Text style={styles.passwordProfileBtnText}>Password</Text>
            </TouchableOpacity>
          </View>

          {/* Stats Bar */}
          <View style={styles.statsRow}>
            <View style={styles.statBox}>
              <Text style={styles.statValue}>{completedStops}</Text>
              <Text style={styles.statLabel}>Completed Runs</Text>
            </View>
            <View style={styles.statDivider} />
            <View style={styles.statBox}>
              <Text style={[styles.statValue, { color: "#2E7D32" }]}>{totalWeightCollected}</Text>
              <Text style={styles.statLabel}>Waste Logged</Text>
            </View>
            <View style={styles.statDivider} />
            <View style={styles.statBox}>
              <Text style={[styles.statValue, { color: "#D97706" }]}>{truckPlate}</Text>
              <Text style={styles.statLabel}>Assigned Truck</Text>
            </View>
          </View>
        </View>

        {/* 2B. PERSONAL DETAILS CARD */}
        <View style={styles.card}>
          <View style={styles.cardHeaderInline}>
            <Text style={[styles.cardTitle, { marginBottom: 0 }]}>Personal &amp; Driver Details</Text>
            <TouchableOpacity
              onPress={() => {
                setEditName(name);
                setEditEmail(email);
                setEditContact(contactNumber);
                setEditAddress(address);
                setEditZone(assignedZone || truckInfo?.operating_zone || "");
                setEditLicense(licenseNumber);
                setEditShift(shiftSchedule);
                setEditModalVisible(true);
              }}
            >
              <Text style={styles.inlineEditLink}>Edit</Text>
            </TouchableOpacity>
          </View>

          <View style={styles.detailGrid}>
            <View style={styles.detailRow}>
              <Text style={styles.detailLabel}>Email Address</Text>
              <Text style={styles.detailValue}>{email || "Not set"}</Text>
            </View>
            <View style={styles.detailRow}>
              <Text style={styles.detailLabel}>Contact Number</Text>
              <Text style={styles.detailValue}>{contactNumber || "Not set"}</Text>
            </View>
            <View style={styles.detailRow}>
              <Text style={styles.detailLabel}>Home Address / Barangay</Text>
              <Text style={styles.detailValue}>{address || "Not set"}</Text>
            </View>
            <View style={styles.detailRow}>
              <Text style={styles.detailLabel}>Driver&apos;s License No.</Text>
              <Text style={styles.detailValue}>{licenseNumber || "Not set"}</Text>
            </View>
            <View style={styles.detailRow}>
              <Text style={styles.detailLabel}>Assigned Zone / District</Text>
              <Text style={styles.detailValue}>{assignedZone || sectorLabel}</Text>
            </View>
            <View style={[styles.detailRow, { borderBottomWidth: 0, paddingBottom: 0 }]}>
              <Text style={styles.detailLabel}>Duty Shift Schedule</Text>
              <Text style={styles.detailValue}>{shiftSchedule || "Standard Daytime Roster"}</Text>
            </View>
          </View>
        </View>

        {/* 3. ASSIGNED EQUIPMENT CARD */}
        <View style={styles.card}>
          <Text style={styles.cardTitle}>Assigned Vehicle & Duty</Text>

          <View style={styles.dutyRow}>
            <View style={[styles.dutyIconCircle, { backgroundColor: "#E8F8EE" }]}>
              <MaterialCommunityIcons name="dump-truck" size={22} color="#2E7D32" />
            </View>
            <View style={{ flex: 1, marginLeft: 12 }}>
              <Text style={styles.dutyMainText}>{assignedTruck}</Text>
              <Text style={styles.dutySubText}>{truckTypeLabel}</Text>
            </View>
          </View>

          <View style={[styles.dutyRow, { borderBottomWidth: 0, paddingBottom: 0 }]}>
            <View style={[styles.dutyIconCircle, { backgroundColor: "#E3F2FD" }]}>
              <MaterialCommunityIcons name="map-marker-path" size={22} color="#1976D2" />
            </View>
            <View style={{ flex: 1, marginLeft: 12 }}>
              <Text style={styles.dutyMainText}>{sectorLabel}</Text>
              <Text style={styles.dutySubText}>
                {truckInfo?.contractor_name || "CLENRO Monitor Truck Dispatch"} • {truckInfo?.capacity || "Standard Payload"}
              </Text>
            </View>
          </View>
        </View>

        {/* 4. COLLECTION HISTORY (Populated from live driver collection records) */}
        <View style={styles.sectionHeaderRow}>
          <Text style={styles.sectionTitle}>Collection History</Text>
          <Text style={styles.sectionSub}>{collectionHistory.length} Recorded Runs</Text>
        </View>

        <View style={styles.historyList}>
          {collectionHistory.length === 0 ? (
            <View style={styles.emptyHistoryCard}>
              <MaterialCommunityIcons name="clipboard-text-outline" size={32} color="#8DA78B" />
              <Text style={styles.emptyHistoryText}>No collection logs recorded yet.</Text>
            </View>
          ) : (
            collectionHistory.map((item, index) => (
              <View
                key={item.id || index}
                style={[
                  styles.historyCard,
                  index === collectionHistory.length - 1 && { marginBottom: 0 },
                ]}
              >
                <View style={styles.historyTopRow}>
                  <View style={styles.historyBarangayTag}>
                    <MaterialCommunityIcons name="map-marker" size={13} color="#2E7D32" />
                    <Text style={styles.historyBarangayText}>{item.barangay}</Text>
                  </View>

                  <Text style={styles.historyTimestamp}>{item.timestamp}</Text>
                </View>

                <View style={styles.historyMetricsRow}>
                  <View style={styles.metricItem}>
                    <Text style={styles.metricLabel}>STATUS</Text>
                    <Text style={styles.metricValue}>{item.binsCount}</Text>
                  </View>

                  <View style={styles.metricItem}>
                    <Text style={styles.metricLabel}>DISPOSAL WEIGHT</Text>
                    <Text style={[styles.metricValue, { color: "#2E7D32" }]}>{item.weightKg}</Text>
                  </View>

                  <View style={styles.metricItem}>
                    <Text style={styles.metricLabel}>CATEGORY</Text>
                    <Text style={styles.metricValue}>{item.wasteType}</Text>
                  </View>
                </View>
              </View>
            ))
          )}
        </View>

        {/* 5. LOGOUT BUTTON (Navigation Guarded) */}
        <TouchableOpacity
          style={styles.logoutButton}
          onPress={handleLogout}
          activeOpacity={0.85}
        >
          <MaterialCommunityIcons name="logout" size={20} color="#C62828" />
          <Text style={styles.logoutButtonText}>Log Out of Driver Account</Text>
        </TouchableOpacity>
      </ScrollView>

      {/* EDIT DRIVER PROFILE MODAL (Full Personal Details + Scoped Driver Photo) */}
      <Modal
        visible={editModalVisible}
        transparent
        animationType="slide"
        onRequestClose={() => setEditModalVisible(false)}
      >
        <View style={styles.modalBackdrop}>
          <View style={[styles.modalSheet, { maxHeight: "88%" }]}>
            <View style={styles.modalHeaderRow}>
              <Text style={styles.modalTitle}>Edit Driver Profile</Text>
              <TouchableOpacity onPress={() => setEditModalVisible(false)}>
                <MaterialCommunityIcons name="close" size={22} color="#4F634D" />
              </TouchableOpacity>
            </View>

            <ScrollView showsVerticalScrollIndicator={false} keyboardShouldPersistTaps="handled">
              {/* Profile Picture Quick Picker inside Edit Modal */}
              <View style={styles.editAvatarBanner}>
                <InitialsAvatar
                  name={editName || name}
                  avatarUri={avatarUri}
                  size={54}
                  style={{ borderRadius: 27 }}
                />
                <View style={{ flex: 1 }}>
                  <Text style={styles.editAvatarTitle}>Driver Profile Picture</Text>
                  <Text style={styles.editAvatarSub}>
                    Saved to database &amp; synced to website (driver role only)
                  </Text>
                </View>
                <TouchableOpacity
                  style={styles.changePhotoSmallBtn}
                  onPress={handlePickAvatar}
                  disabled={uploadingAvatar}
                >
                  <Text style={styles.changePhotoSmallBtnText}>
                    {uploadingAvatar ? "Saving..." : "Change"}
                  </Text>
                </TouchableOpacity>
              </View>

              <Text style={styles.inputLabel}>Full Name *</Text>
              <TextInput
                style={styles.modalInput}
                value={editName}
                onChangeText={setEditName}
                placeholder="Enter full name"
                placeholderTextColor="#9AA998"
              />

              <Text style={styles.inputLabel}>Email Address *</Text>
              <TextInput
                style={styles.modalInput}
                value={editEmail}
                onChangeText={setEditEmail}
                placeholder="driver@katokkalinis.com"
                placeholderTextColor="#9AA998"
                keyboardType="email-address"
                autoCapitalize="none"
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

              <Text style={styles.inputLabel}>Address / Home Barangay</Text>
              <LocationDropdownPicker
                value={editAddress}
                onChange={(val) => setEditAddress(val)}
                placeholder="Search Barangay 1–40 or type address..."
              />

              <Text style={styles.inputLabel}>Driver&apos;s License Number</Text>
              <TextInput
                style={styles.modalInput}
                value={editLicense}
                onChangeText={setEditLicense}
                placeholder="e.g. K01-24-019283"
                placeholderTextColor="#9AA998"
                autoCapitalize="characters"
              />

              <Text style={styles.inputLabel}>Assigned Zone / Sector</Text>
              <TextInput
                style={styles.modalInput}
                value={editZone}
                onChangeText={setEditZone}
                placeholder="e.g. Sector North • Barangay 1–10"
                placeholderTextColor="#9AA998"
              />

              <Text style={styles.inputLabel}>Duty Shift Schedule</Text>
              <TextInput
                style={styles.modalInput}
                value={editShift}
                onChangeText={setEditShift}
                placeholder="e.g. Regular Shift (08:00 AM – 05:00 PM)"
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
                  onPress={handleSaveDriverProfile}
                  disabled={savingProfile}
                >
                  {savingProfile ? (
                    <ActivityIndicator size="small" color="#FFFFFF" />
                  ) : (
                    <Text style={styles.modalSaveText}>Save Changes</Text>
                  )}
                </TouchableOpacity>
              </View>
            </ScrollView>
          </View>
        </View>
      </Modal>

      {/* CHANGE PASSWORD MODAL */}
      <Modal
        visible={passwordModalVisible}
        transparent
        animationType="slide"
        onRequestClose={() => setPasswordModalVisible(false)}
      >
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            <View style={styles.modalHeaderRow}>
              <Text style={styles.modalTitle}>Change Account Password</Text>
              <TouchableOpacity onPress={() => setPasswordModalVisible(false)}>
                <MaterialCommunityIcons name="close" size={22} color="#4F634D" />
              </TouchableOpacity>
            </View>

            <Text style={styles.inputLabel}>Current Password</Text>
            <TextInput
              style={styles.modalInput}
              value={currentPassword}
              onChangeText={setCurrentPassword}
              placeholder="Enter current password"
              placeholderTextColor="#9AA998"
              secureTextEntry
            />

            <Text style={styles.inputLabel}>New Password (min. 8 characters)</Text>
            <TextInput
              style={styles.modalInput}
              value={newPassword}
              onChangeText={setNewPassword}
              placeholder="Enter new password"
              placeholderTextColor="#9AA998"
              secureTextEntry
            />

            <Text style={styles.inputLabel}>Confirm New Password</Text>
            <TextInput
              style={styles.modalInput}
              value={confirmPassword}
              onChangeText={setConfirmPassword}
              placeholder="Re-enter new password"
              placeholderTextColor="#9AA998"
              secureTextEntry
            />

            <View style={styles.modalBtnRow}>
              <TouchableOpacity
                style={styles.modalCancelBtn}
                onPress={() => setPasswordModalVisible(false)}
              >
                <Text style={styles.modalCancelText}>Cancel</Text>
              </TouchableOpacity>
              <TouchableOpacity
                style={styles.modalSaveBtn}
                onPress={handleSavePassword}
                disabled={savingPassword}
              >
                {savingPassword ? (
                  <ActivityIndicator size="small" color="#FFFFFF" />
                ) : (
                  <Text style={styles.modalSaveText}>Update Password</Text>
                )}
              </TouchableOpacity>
            </View>
          </View>
        </View>
      </Modal>

      {/* 6. BOTTOM NAVIGATION */}
      <DriverHotbar activeTab="profile" />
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
  driverMetaText: {
    fontSize: 12,
    color: "#4F634D",
    marginTop: 2,
    fontWeight: "600",
  },
  editProfileBtn: {
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
    backgroundColor: "#F2F9F3",
    borderWidth: 1,
    borderColor: "#C5E6CE",
    paddingHorizontal: 14,
    paddingVertical: 8,
    borderRadius: 12,
  },
  editProfileBtnText: {
    fontSize: 12,
    fontWeight: "700",
    color: "#2E7D32",
  },
  profileActionRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
    marginTop: 12,
  },
  passwordProfileBtn: {
    flexDirection: "row",
    alignItems: "center",
    gap: 5,
    backgroundColor: "#EFF6FF",
    borderWidth: 1,
    borderColor: "#BFDBFE",
    paddingHorizontal: 12,
    paddingVertical: 8,
    borderRadius: 12,
  },
  passwordProfileBtnText: {
    fontSize: 12,
    fontWeight: "700",
    color: "#1E3A8A",
  },
  cardHeaderInline: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    marginBottom: 10,
  },
  inlineEditLink: {
    fontSize: 12,
    fontWeight: "800",
    color: "#15803D",
  },
  detailGrid: {
    gap: 8,
  },
  detailRow: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    paddingBottom: 8,
    borderBottomWidth: 1,
    borderBottomColor: "#F2F7F1",
    gap: 10,
  },
  detailLabel: {
    fontSize: 11.5,
    fontWeight: "600",
    color: "#6B8468",
  },
  detailValue: {
    fontSize: 12,
    fontWeight: "800",
    color: "#1E331B",
    flexShrink: 1,
    textAlign: "right",
  },
  editAvatarBanner: {
    flexDirection: "row",
    alignItems: "center",
    gap: 12,
    backgroundColor: "#F4FBF6",
    borderWidth: 1,
    borderColor: "#CBE8D2",
    borderRadius: 12,
    padding: 10,
    marginBottom: 10,
  },
  editAvatarTitle: {
    fontSize: 13,
    fontWeight: "800",
    color: "#1E331B",
  },
  editAvatarSub: {
    fontSize: 10.5,
    color: "#52796F",
    marginTop: 1,
  },
  changePhotoSmallBtn: {
    backgroundColor: "#15803D",
    paddingHorizontal: 11,
    paddingVertical: 7,
    borderRadius: 8,
  },
  changePhotoSmallBtnText: {
    fontSize: 11.5,
    fontWeight: "800",
    color: "#FFFFFF",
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
  driverName: {
    fontSize: 20,
    fontWeight: "900",
    color: "#1E331B",
  },
  driverEmail: {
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
  dutyRow: {
    flexDirection: "row",
    alignItems: "center",
    paddingBottom: 12,
    marginBottom: 12,
    borderBottomWidth: 1,
    borderBottomColor: "#F2F7F1",
  },
  dutyIconCircle: {
    width: 42,
    height: 42,
    borderRadius: 21,
    alignItems: "center",
    justifyContent: "center",
  },
  dutyMainText: {
    fontSize: 13,
    fontWeight: "800",
    color: "#1E331B",
  },
  dutySubText: {
    fontSize: 11,
    color: "#6B8468",
    marginTop: 2,
  },
  sectionHeaderRow: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    marginBottom: 10,
    paddingHorizontal: 2,
  },
  sectionTitle: {
    fontSize: 15,
    fontWeight: "800",
    color: "#1E331B",
  },
  sectionSub: {
    fontSize: 11,
    fontWeight: "700",
    color: "#2E7D32",
  },
  historyList: {
    gap: 10,
    marginBottom: 20,
  },
  historyCard: {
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
  historyTopRow: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    marginBottom: 10,
  },
  historyBarangayTag: {
    flexDirection: "row",
    alignItems: "center",
    backgroundColor: "#E8F8EE",
    paddingHorizontal: 8,
    paddingVertical: 3,
    borderRadius: 8,
    gap: 4,
  },
  historyBarangayText: {
    fontSize: 11,
    fontWeight: "800",
    color: "#2E7D32",
  },
  historyTimestamp: {
    fontSize: 11,
    color: "#8DA78B",
  },
  historyMetricsRow: {
    flexDirection: "row",
    justifyContent: "space-between",
    paddingTop: 8,
    borderTopWidth: 1,
    borderTopColor: "#F4F8F3",
  },
  metricItem: {
    flex: 1,
  },
  metricLabel: {
    fontSize: 9,
    fontWeight: "800",
    color: "#8DA78B",
    letterSpacing: 0.4,
  },
  metricValue: {
    fontSize: 12,
    fontWeight: "800",
    color: "#1E331B",
    marginTop: 2,
  },
  emptyHistoryCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 14,
    padding: 24,
    alignItems: "center",
    justifyContent: "center",
    borderWidth: 1,
    borderColor: "#E2EFE1",
    marginBottom: 16,
    gap: 8,
  },
  emptyHistoryText: {
    fontSize: 13,
    color: "#7A8D78",
    fontWeight: "600",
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
});
