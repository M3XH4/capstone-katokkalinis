import AsyncStorage from "@react-native-async-storage/async-storage";
import { isRunningInExpoGo } from "expo";
import Constants, { ExecutionEnvironment } from "expo-constants";
import * as Haptics from "expo-haptics";
import { AppState, Platform } from "react-native";
import { apiRequest, getStoredAuthToken } from "./api";

const PUSH_TOKEN_KEY = "@device_push_token";
const LAST_SEEN_BROADCAST_KEY = "@last_seen_broadcast_id";

/**
 * Returns true when running inside Expo Go, where `expo-notifications` remote
 * Android push functionality was removed in SDK 53+ and importing the module
 * emits an ERROR and WARN banner on startup.
 */
function isExpoGoRuntime(): boolean {
  try {
    if (typeof isRunningInExpoGo === "function" && isRunningInExpoGo()) {
      return true;
    }
  } catch {}
  return (
    Constants.executionEnvironment === ExecutionEnvironment.StoreClient ||
    Constants.appOwnership === "expo"
  );
}

type NotificationCallback = (notification: {
  id: string | number;
  title: string;
  message: string;
  type: string;
  targetRoute?: string;
}) => void;

let activeListeners: Set<NotificationCallback> = new Set();

/**
 * Register push notification device token with the KatokKalinis backend.
 */
export async function registerDevicePushToken(
  role?: string,
  barangayId?: number | null,
  explicitAuthToken?: string | null
): Promise<string | null> {
  try {
    const authToken = explicitAuthToken?.trim() || (await getStoredAuthToken());
    if (!authToken) {
      return null;
    }

    let token: string | null = null;

    // Only load expo-notifications in native development/production builds.
    // Importing expo-notifications inside Expo Go (SDK 53+) logs an Android push ERROR & WARN.
    if (Platform.OS !== "web" && !isExpoGoRuntime()) {
      try {
        const Notifications = await import("expo-notifications").catch(() => null);
        if (Notifications && typeof Notifications.getPermissionsAsync === "function") {
          const { status: existingStatus } = await Notifications.getPermissionsAsync();
          let finalStatus = existingStatus;
          if (existingStatus !== "granted" && typeof Notifications.requestPermissionsAsync === "function") {
            const { status } = await Notifications.requestPermissionsAsync();
            finalStatus = status;
          }
          if (finalStatus === "granted" && typeof Notifications.getExpoPushTokenAsync === "function") {
            const expoTokenData = await Notifications.getExpoPushTokenAsync();
            token = expoTokenData?.data || null;
          }
        }
      } catch {
        // Fall back to persistent client token if native push registration is unavailable
      }
    }

    if (!token) {
      let cached = await AsyncStorage.getItem(PUSH_TOKEN_KEY);
      if (!cached) {
        cached = `ExponentPushToken[local-${Platform.OS}-${Math.random().toString(36).substring(2, 10)}]`;
        await AsyncStorage.setItem(PUSH_TOKEN_KEY, cached);
      }
      token = cached;
    }

    // Register token with backend central registry (authenticated)
    await apiRequest("/notifications/device-token", {
      method: "POST",
      headers: {
        Authorization: `Bearer ${authToken}`,
      },
      body: JSON.stringify({
        token,
        role: role || "resident",
        barangay_id: barangayId || null,
      }),
    }).catch(() => {});

    await AsyncStorage.setItem(PUSH_TOKEN_KEY, token);
    return token;
  } catch (error) {
    console.warn("Push token registration error:", error);
    return null;
  }
}

/**
 * Unregister device token from backend upon user logout.
 */
export async function unregisterDevicePushToken(): Promise<void> {
  try {
    const [token, authToken] = await Promise.all([
      AsyncStorage.getItem(PUSH_TOKEN_KEY),
      getStoredAuthToken(),
    ]);
    if (token) {
      if (authToken) {
        await apiRequest("/notifications/device-token", {
          method: "DELETE",
          headers: { Authorization: `Bearer ${authToken}` },
          body: JSON.stringify({ token }),
        }).catch(() => {});
      }
      await AsyncStorage.removeItem(PUSH_TOKEN_KEY);
    }
  } catch (e) {
    console.warn("Could not unregister push token on logout:", e);
  }
}

/**
 * Trigger an immediate notification banner and haptic feedback.
 */
export async function triggerLocalNotification(
  title: string,
  message: string,
  data: Record<string, any> = {}
): Promise<void> {
  try {
    Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {});
  } catch {}

  const currentRole = await AsyncStorage.getItem("userRole").catch(() => null);
  const notification = {
    id: Date.now(),
    title,
    message,
    type: (data?.type as string) || "advisory",
    targetRoute: data?.target_route || getRouteForNotificationType(data?.type || "advisory", currentRole),
  };

  // Broadcast to all active listeners (e.g. RootLayout banner)
  activeListeners.forEach((listener) => {
    try {
      listener(notification);
    } catch (err) {
      console.warn("Error notifying listener:", err);
    }
  });
}

/**
 * Fetch the latest broadcast from the backend.
 */
export async function fetchLatestBroadcast(): Promise<any> {
  try {
    const authToken = await getStoredAuthToken();
    if (!authToken) {
      return null;
    }
    const res = await apiRequest("/notifications/latest", { method: "GET" });
    if (res && res.success) {
      return res.latest_broadcast || res.latest_notification || null;
    }
  } catch {
    // offline or unauthenticated
  }
  return null;
}

/**
 * Handle notification tap and return deep-link route matching approved scope.
 */
export function getRouteForNotificationType(type: string, userRole?: string | null): string {
  const role = String(userRole || "").toLowerCase();
  switch (type) {
    case "schedule":
      if (role === "driver") return "/driver/map";
      if (role === "resident" || role === "") return "/schedule";
      return "/notifications";
    case "advisory":
      return "/notifications";
    case "inspection":
      if (role === "inspector") return "/inspector/scan";
      if (role === "vendor") return "/vendor/status";
      return "/notifications";
    case "announcement":
      return "/notifications";
    case "report_update":
      return role === "resident" || role === "" ? "/report" : "/notifications";
    case "feedback_update":
      return role === "resident" || role === "vendor" || role === "" ? "/feedback" : "/notifications";
    default:
      return "/notifications";
  }
}

/**
 * Start listening for broadcasts from backend in real time.
 * Automatically presents the TopNotificationBanner with haptics when admin pushes from web.
 */
export function startPushNotificationListener(
  onNotificationReceived: NotificationCallback
): () => void {
  let isMounted = true;
  let lastRegisteredAuthToken: string | null = null;
  activeListeners.add(onNotificationReceived);

  const ensureDeviceRegisteredForSession = async (authToken: string) => {
    if (lastRegisteredAuthToken === authToken) return;
    lastRegisteredAuthToken = authToken;
    try {
      const [role, brgy] = await Promise.all([
        AsyncStorage.getItem("userRole"),
        AsyncStorage.getItem("userBarangay"),
      ]);
      let bId: number | null = null;
      if (brgy) {
        const m = brgy.match(/(\d+)/);
        if (m) bId = parseInt(m[1], 10);
      }
      await registerDevicePushToken(role || "resident", bId, authToken);
    } catch {
      lastRegisteredAuthToken = null;
    }
  };

  // Foreground-only non-overlapping poll for broadcasts dispatched from web (authenticated sessions only)
  let pollInFlight = false;
  let pollTimer: ReturnType<typeof setTimeout> | null = null;

  const scheduleNextPoll = () => {
    if (!isMounted) return;
    if (pollTimer) clearTimeout(pollTimer);
    pollTimer = setTimeout(pollBroadcasts, 20000);
  };

  const pollBroadcasts = async () => {
    if (!isMounted) return;
    if (pollInFlight || AppState.currentState !== "active") {
      scheduleNextPoll();
      return;
    }
    pollInFlight = true;
    try {
      const authToken = await getStoredAuthToken();
      if (!authToken) {
        lastRegisteredAuthToken = null;
        return;
      }

      await ensureDeviceRegisteredForSession(authToken);

      const latest = await fetchLatestBroadcast();
      if (!latest || !latest.id) return;

      const lastSeen = await AsyncStorage.getItem(LAST_SEEN_BROADCAST_KEY);
      const currentIdStr = String(latest.id);

      if (lastSeen !== currentIdStr) {
        await AsyncStorage.setItem(LAST_SEEN_BROADCAST_KEY, currentIdStr);

        // When a new broadcast arrives, notify the active in-app banner with haptics
        if (lastSeen !== null) {
          try {
            Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {});
          } catch {}

          const currentRole = await AsyncStorage.getItem("userRole").catch(() => null);
          onNotificationReceived({
            id: latest.id,
            title: latest.title || "KatokKalinis Advisory",
            message: latest.message || "",
            type: latest.type || "advisory",
            targetRoute: getRouteForNotificationType(latest.type, currentRole),
          });
        }
      }
    } catch {
      // Polling network fallback
    } finally {
      pollInFlight = false;
      scheduleNextPoll();
    }
  };

  // Run initial poll check after primary screen mounts, then non-overlapping every 20s
  pollTimer = setTimeout(pollBroadcasts, 1200);

  return () => {
    isMounted = false;
    activeListeners.delete(onNotificationReceived);
    if (pollTimer) clearTimeout(pollTimer);
  };
}
