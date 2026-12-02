import AsyncStorage from "@react-native-async-storage/async-storage";
import { LinearGradient } from "expo-linear-gradient";
import { useRouter } from "expo-router";
import React, { useEffect } from "react";
import {
  ActivityIndicator,
  Dimensions,
  Image,
  StatusBar,
  StyleSheet,
  Text,
  View,
} from "react-native";
import KatokLogo from "../components/KatokLogo";
import { getStoredAuthToken } from "../services/api";

const { width: SCREEN_WIDTH, height: SCREEN_HEIGHT } = Dimensions.get("window");

export default function SplashScreen() {
  const router = useRouter();

  useEffect(() => {
    let isMounted = true;

    const checkSessionAndNavigate = async () => {
      let timerId;
      const startTime = Date.now();
      let targetRoute = "/welcome";

      try {
        const [token, role, rememberMe] = await Promise.all([
          getStoredAuthToken(),
          AsyncStorage.getItem("userRole"),
          AsyncStorage.getItem("rememberMe"),
        ]);

        if (token && role && rememberMe === "true") {
          let tokenValid = true;
          try {
            const { apiRequest } = await import("../services/api");
            const meRes = await apiRequest("/me", { method: "GET" });
            if (meRes && meRes.success === false) {
              tokenValid = false;
            }
          } catch (err) {
            if (err?.status === 401 || err?.status === 403) {
              tokenValid = false;
            }
          }

          if (!tokenValid) {
            targetRoute = "/login";
          } else {
            switch (role) {
              case "driver":
                targetRoute = "/driver/dashboard";
                break;
              case "inspector":
                targetRoute = "/inspector/dashboard";
                break;
              case "vendor":
                targetRoute = "/vendor";
                break;
              case "resident":
              default:
                targetRoute = "/dashboard";
                break;
            }
          }
        }
      } catch (err) {
        console.warn("Session check error:", err);
      }

      // Preserve branded splash animation duration (minimum 1800ms)
      const elapsed = Date.now() - startTime;
      const remaining = Math.max(0, 1800 - elapsed);

      timerId = setTimeout(() => {
        if (isMounted) {
          router.replace(targetRoute);
        }
      }, remaining);

      return timerId;
    };

    let activeTimer;
    checkSessionAndNavigate().then((id) => {
      activeTimer = id;
    });

    return () => {
      isMounted = false;
      if (activeTimer) clearTimeout(activeTimer);
    };

    return () => {
      isMounted = false;
    };
  }, [router]);

  return (
    <View style={styles.container}>
      <StatusBar barStyle="dark-content" backgroundColor="transparent" translucent />

      {/* Subtle clean vertical gradient matching reference mockup */}
      <LinearGradient
        colors={["#FFFFFF", "#FFFFFF", "#F6FAF5", "#EAF5E8"]}
        locations={[0, 0.45, 0.75, 1.0]}
        style={StyleSheet.absoluteFillObject}
      />

      {/* Main Brand Header with Two-Tone Wordmark & Subtitle */}
      <View style={styles.brandSection}>
        <KatokLogo
          variant="splash"
          showTagline={true}
          tagline="Kalinis na Barangay, Mas Maayong Cagayan"
        />
      </View>

      {/* Bottom Scenic Illustration & Loading Indicator */}
      <View style={styles.bottomSection}>
        {/* Forest / Landscape Hills */}
        <Image
          source={require("../assets/images/forest_hills.png")}
          style={styles.forestGraphic}
          resizeMode="cover"
        />

        {/* Garbage Compactor Truck driving across the scenic path */}
        <View style={styles.truckWrapper}>
          <Image
            source={require("../assets/images/compactor_truck.png")}
            style={styles.truckGraphic}
            resizeMode="contain"
          />
        </View>

        {/* Circular Loading Spinner with 'Loading...' text */}
        <View style={styles.loadingContainer}>
          <ActivityIndicator size="small" color="#2E7D32" />
          <Text style={styles.loadingText}>Loading...</Text>
        </View>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: "#FFFFFF",
    justifyContent: "space-between",
  },
  brandSection: {
    flex: 1,
    justifyContent: "center",
    alignItems: "center",
    paddingTop: SCREEN_HEIGHT * 0.08,
  },
  bottomSection: {
    width: "100%",
    position: "relative",
    alignItems: "center",
    justifyContent: "flex-end",
    paddingBottom: 26,
  },
  forestGraphic: {
    width: SCREEN_WIDTH,
    height: SCREEN_HEIGHT * 0.26,
    opacity: 0.9,
  },
  truckWrapper: {
    position: "absolute",
    left: SCREEN_WIDTH * 0.1,
    bottom: 60,
    zIndex: 5,
  },
  truckGraphic: {
    width: 130,
    height: 65,
  },
  loadingContainer: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    marginTop: 8,
    zIndex: 10,
  },
  loadingText: {
    marginLeft: 8,
    fontSize: 13,
    fontWeight: "700",
    color: "#2E7D32",
    letterSpacing: 0.5,
  },
});