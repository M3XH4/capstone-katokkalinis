import React from "react";
import { StyleSheet, Text, TouchableOpacity, View } from "react-native";
import { MaterialCommunityIcons } from "@expo/vector-icons";
import { usePathname, useRouter } from "expo-router";

export type DriverTabKey = "route" | "collection" | "profile";

interface DriverHotbarProps {
  activeTab?: DriverTabKey;
}

export default function DriverHotbar({ activeTab }: DriverHotbarProps) {
  const router = useRouter();
  const pathname = usePathname() || "";

  let currentTab: DriverTabKey = "collection";
  if (activeTab) {
    currentTab = activeTab;
  } else if (pathname.includes("/driver/map") || pathname.endsWith("/map")) {
    currentTab = "route";
  } else if (pathname.includes("/driver/profile") || pathname.endsWith("/profile")) {
    currentTab = "profile";
  } else {
    currentTab = "collection";
  }

  const navigateTo = (tab: DriverTabKey, route: string) => {
    if (tab === "collection") {
      if (pathname.includes("/driver/collection")) {
        router.replace("/driver/dashboard" as any);
        return;
      }
      if (currentTab === tab) return;
      router.replace("/driver/dashboard" as any);
    } else {
      if (currentTab === tab) return;
      router.push(route as any);
    }
  };

  return (
    <View style={styles.bottomNav}>
      <TouchableOpacity
        style={styles.navItem}
        activeOpacity={0.8}
        onPress={() => navigateTo("route", "/driver/map")}
        accessibilityRole="button"
        accessibilityLabel="Navigate to Assigned Routes"
      >
        <MaterialCommunityIcons
          name="map-marker-distance"
          size={24}
          color={currentTab === "route" ? "#2E7D32" : "#7A8D78"}
        />
        <Text style={[styles.navItemText, currentTab === "route" && styles.navItemTextActive]}>
          Route
        </Text>
      </TouchableOpacity>

      <TouchableOpacity
        style={styles.navItem}
        activeOpacity={0.8}
        onPress={() => navigateTo("collection", "/driver/dashboard")}
        accessibilityRole="button"
        accessibilityLabel="Navigate to Monitor Truck & Collection"
      >
        <MaterialCommunityIcons
          name="truck-fast"
          size={24}
          color={currentTab === "collection" ? "#2E7D32" : "#7A8D78"}
        />
        <Text style={[styles.navItemText, currentTab === "collection" && styles.navItemTextActive]}>
          Collection
        </Text>
      </TouchableOpacity>

      <TouchableOpacity
        style={styles.navItem}
        activeOpacity={0.8}
        onPress={() => navigateTo("profile", "/driver/profile")}
        accessibilityRole="button"
        accessibilityLabel="Navigate to Driver Profile"
      >
        <MaterialCommunityIcons
          name={currentTab === "profile" ? "account" : "account-outline"}
          size={24}
          color={currentTab === "profile" ? "#2E7D32" : "#7A8D78"}
        />
        <Text style={[styles.navItemText, currentTab === "profile" && styles.navItemTextActive]}>
          Profile
        </Text>
      </TouchableOpacity>
    </View>
  );
}

const styles = StyleSheet.create({
  bottomNav: {
    position: "absolute",
    bottom: 0,
    left: 0,
    right: 0,
    height: 65,
    backgroundColor: "#FFFFFF",
    flexDirection: "row",
    justifyContent: "space-around",
    alignItems: "center",
    borderTopWidth: 1,
    borderTopColor: "#EEF5ED",
    paddingBottom: 4,
    zIndex: 99,
  },
  navItem: {
    alignItems: "center",
    justifyContent: "center",
    flex: 1,
    paddingVertical: 4,
  },
  navItemText: {
    fontSize: 11,
    fontWeight: "600",
    color: "#7A8D78",
    marginTop: 2,
  },
  navItemTextActive: {
    color: "#2E7D32",
    fontWeight: "800",
  },
});
