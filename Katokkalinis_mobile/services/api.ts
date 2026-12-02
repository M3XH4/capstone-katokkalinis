import AsyncStorage from "@react-native-async-storage/async-storage";
import Constants from "expo-constants";
import * as SecureStore from "expo-secure-store";
import { Platform } from "react-native";

const TOKEN_KEYS = ["katokkalinis_token", "authToken"];

export async function getStoredAuthToken(): Promise<string | null> {
  try {
    if (Platform.OS !== "web" && typeof SecureStore.getItemAsync === "function") {
      const secure = await SecureStore.getItemAsync("katokkalinis_token");
      if (secure && secure.trim()) return secure.trim();
    }
  } catch { }
  return (
    (await AsyncStorage.getItem(TOKEN_KEYS[0])) ||
    (await AsyncStorage.getItem(TOKEN_KEYS[1]))
  );
}

export async function setStoredAuthToken(token: string): Promise<void> {
  const clean = token.trim();
  try {
    if (Platform.OS !== "web" && typeof SecureStore.setItemAsync === "function") {
      await SecureStore.setItemAsync("katokkalinis_token", clean);
    }
  } catch { }
  await AsyncStorage.setItem(TOKEN_KEYS[0], clean);
  await AsyncStorage.setItem(TOKEN_KEYS[1], clean);
}

export async function removeStoredAuthToken(): Promise<void> {
  try {
    if (Platform.OS !== "web" && typeof SecureStore.deleteItemAsync === "function") {
      await SecureStore.deleteItemAsync("katokkalinis_token");
    }
  } catch { }
  await AsyncStorage.multiRemove(TOKEN_KEYS).catch(() => { });
}

let cachedCustomUrl: string | null = null;

// Immediately initialize custom URL from storage if previously saved
AsyncStorage.getItem("@custom_backend_url").then((saved) => {
  if (saved && saved.trim()) {
    cachedCustomUrl = saved.trim();
  }
}).catch(() => { });

export function setRuntimeBackendUrl(url: string | null) {
  cachedCustomUrl = url;
}

export async function updateBackendServerUrl(newUrl: string): Promise<void> {
  cachedCustomUrl = newUrl.trim();
  await AsyncStorage.setItem("@custom_backend_url", newUrl.trim());
}

export async function resetBackendServerUrl(): Promise<void> {
  cachedCustomUrl = null;
  await AsyncStorage.removeItem("@custom_backend_url");
}

/**
 * Detects the active Expo Metro bundler host IP (e.g. 192.168.254.103) so physical
 * phones automatically reach the host PC running `php artisan serve --host=0.0.0.0 --port=8000`.
 */
export function getExpoMetroApiUrl(): string | null {
  const hostUri =
    Constants.expoConfig?.hostUri ||
    (Constants as any).expoGoConfig?.debuggerHost ||
    (Constants as any).manifest2?.extra?.expoClient?.hostUri ||
    (Constants as any).manifest?.debuggerHost ||
    (Constants as any).experienceUrl;

  if (hostUri && typeof hostUri === "string") {
    const cleanHostUri = hostUri.replace(/^https?:\/\//, "").replace(/^exp:\/\//, "");
    const host = cleanHostUri.split(":")[0];
    if (host && host !== "localhost" && host !== "127.0.0.1") {
      return `http://${host}:8000/api`;
    }
  }
  return null;
}

/*
|--------------------------------------------------------------------------
| BASE API URL RESOLUTION
|--------------------------------------------------------------------------
| Dynamically resolves the backend API URL:
| 1. Custom runtime override from AsyncStorage (@custom_backend_url)
| 2. Web browser: active window hostname (localhost or LAN IP)
| 3. Expo Metro bundler hostUri (auto-detects dev PC's IP on physical phones)
| 4. EXPO_PUBLIC_API_URL from .env
| 5. Android Emulator loopback (10.0.2.2:8000)
| 6. Active Development LAN IP fallback (192.168.254.103:8000)
|--------------------------------------------------------------------------
*/
export function getBaseApiUrl(): string {
  // 1. Check custom runtime override
  if (cachedCustomUrl && cachedCustomUrl.trim()) {
    return cachedCustomUrl.replace(/\/+$/, "");
  }

  // 2. Web browser: Always use active window hostname (localhost or LAN IP)
  if (Platform.OS === "web" && typeof window !== "undefined" && window.location?.hostname) {
    const host = window.location.hostname || "localhost";
    return `http://${host}:8000/api`;
  }

  // 3. Expo Metro bundler host (automatically detects dev PC's IP when running via Expo Go on physical device)
  const metroUrl = getExpoMetroApiUrl();
  if (metroUrl) {
    return metroUrl;
  }

  // 4. Custom env variable from .env (e.g. EXPO_PUBLIC_API_URL)
  const envUrl = process.env.EXPO_PUBLIC_API_URL;
  if (envUrl && envUrl.trim().length > 0) {
    // If running on native and envUrl is localhost/127.0.0.1, replace with active LAN IP
    if (Platform.OS !== "web" && (envUrl.includes("localhost") || envUrl.includes("127.0.0.1"))) {
      return envUrl.replace(/localhost|127\.0\.0\.1/, "192.168.254.103").replace(/\/+$/, "");
    }
    return envUrl.replace(/\/+$/, "");
  }

  // 5. Android Studio Emulator loopback (prioritized whenever running in an Android emulator)
  if (Platform.OS === "android" && !Constants.isDevice) {
    return "http://10.0.2.2:8000/api";
  }

  // 6. Default Development LAN IP (active host PC IP)
  return "http://192.168.254.103:8000/api";
}

function getFallbackBaseApiUrls(primaryUrl: string): string[] {
  const candidates: string[] = [];
  const pushUnique = (u: string | null | undefined) => {
    if (!u) return;
    const clean = u.trim().replace(/\/+$/, "");
    if (clean && clean !== primaryUrl && !candidates.includes(clean)) {
      candidates.push(clean);
    }
  };

  pushUnique(getExpoMetroApiUrl());
  const envUrl = process.env.EXPO_PUBLIC_API_URL;
  if (envUrl && !(Platform.OS !== "web" && (envUrl.includes("localhost") || envUrl.includes("127.0.0.1")))) {
    pushUnique(envUrl);
  }
  if (Platform.OS === "android" && !Constants.isDevice) {
    pushUnique("http://10.0.2.2:8000/api");
  }
  pushUnique("http://192.168.254.103:8000/api");
  return candidates;
}

async function fetchWithTimeout(url: string, options: RequestInit = {}, timeoutMs = 12000): Promise<Response> {
  if (typeof AbortController === "undefined") {
    return fetch(url, options);
  }
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);
  try {
    return await fetch(url, { ...options, signal: controller.signal });
  } finally {
    clearTimeout(timer);
  }
}

/**
 * Resolves a media path or URL to an absolute reachable URL on mobile devices.
 * Rewrites localhost/127.0.0.1 to the active LAN server IP and handles /storage paths.
 */
export function resolveMediaUrl(pathOrUrl?: string | null): string | null {
  if (!pathOrUrl) return null;
  const trimmed = String(pathOrUrl).trim();
  if (!trimmed) return null;

  // Preserve inline data URIs and native device preview URIs (camera/gallery picks before upload completes)
  if (
    trimmed.startsWith("data:image") ||
    trimmed.startsWith("file://") ||
    trimmed.startsWith("content://") ||
    trimmed.startsWith("ph://") ||
    trimmed.startsWith("assets-library://")
  ) {
    return trimmed;
  }

  const baseOrigin = getBaseApiUrl().replace(/\/api$/, "");

  if (trimmed.startsWith("http://") || trimmed.startsWith("https://")) {
    // Rewrite any local/LAN storage URL (with or without :8000, or from a previous Wi-Fi IP)
    // to the currently reachable backend origin so persisted DB photos always load.
    const storageMatch = trimmed.match(
      /^https?:\/\/(localhost|127\.0\.0\.1|10\.0\.2\.2|192\.168\.\d+\.\d+|10\.\d+\.\d+\.\d+|172\.(?:1[6-9]|2\d|3[01])\.\d+\.\d+)(?::\d+)?(\/storage\/.+)$/i
    );
    if (storageMatch) {
      return `${baseOrigin}${storageMatch[2]}`;
    }
    if (trimmed.includes("localhost:8000") || trimmed.includes("127.0.0.1:8000")) {
      return trimmed.replace(/https?:\/\/(localhost|127\.0\.0\.1):8000/i, baseOrigin);
    }
    return trimmed;
  }

  const cleanPath = trimmed.startsWith("/") ? trimmed : `/${trimmed}`;
  return `${baseOrigin}${cleanPath}`;
}

/*
|--------------------------------------------------------------------------
| HEALTH CHECK
|--------------------------------------------------------------------------
*/
export async function checkApiHealth(): Promise<{ ok: boolean; status?: string; url: string; error?: string }> {
  const primaryBase = getBaseApiUrl();
  const candidates = [primaryBase, ...getFallbackBaseApiUrls(primaryBase)];
  let lastError = "Connection failed";

  for (const baseUrl of candidates) {
    try {
      const response = await fetchWithTimeout(`${baseUrl}/health`, {
        method: "GET",
        headers: { Accept: "application/json" },
      }, 6000);
      if (response.ok) {
        const data = await response.json();
        if (baseUrl !== primaryBase && cachedCustomUrl) {
          cachedCustomUrl = baseUrl;
          AsyncStorage.setItem("@custom_backend_url", baseUrl).catch(() => { });
        }
        return { ok: true, status: data.status || "ok", url: baseUrl };
      }
      lastError = `HTTP ${response.status}`;
    } catch (err: any) {
      lastError = err?.name === "AbortError" ? "Request timed out" : (err?.message || "Connection failed");
    }
  }

  return { ok: false, url: primaryBase, error: lastError };
}

/*
|--------------------------------------------------------------------------
| API REQUEST CLIENT
|--------------------------------------------------------------------------
*/
export class ApiError extends Error {
  status: number;
  data: any;

  constructor(message: string, status: number, data: any = null) {
    super(message);
    this.name = "ApiError";
    this.status = status;
    this.data = data;
  }
}

const __mobileInFlightGets = new Map<string, Promise<any>>();
const __mobileGetCache = new Map<string, { ts: number; data: any }>();

function getMobileCacheTtlMs(endpoint: string): number {
  const path = endpoint.split("?")[0].toLowerCase();
  // Static location & barangay catalogs — 5 minutes
  if (path === "/barangays" || path === "/barangays/1-to-40" || path === "/public/barangays/1-to-40") {
    return 300000;
  }
  // Semi-static route options — 60 seconds
  if (path === "/collection-routes/options") {
    return 60000;
  }
  // Live operational reads — 4 seconds (deduplicates focus/tab transitions, cleared immediately on mutations)
  return 4000;
}

export function invalidateApiCache() {
  __mobileGetCache.clear();
}

export async function apiRequest(
  endpoint: string,
  options: RequestInit & { fresh?: boolean } = {}
) {
  const normalizedEndpoint = endpoint.startsWith("/") ? endpoint : `/${endpoint}`;
  const method = String(options.method || "GET").toUpperCase();
  const isReadMethod = method === "GET" || method === "HEAD";
  const primaryBase = getBaseApiUrl();
  const candidates = [primaryBase, ...getFallbackBaseApiUrls(primaryBase)];
  let activeUrl = `${primaryBase}${normalizedEndpoint}`;

  const token = await getStoredAuthToken();
  const cacheKey = isReadMethod
    ? `${primaryBase}|${token ? token.slice(-12) : "anon"}|${normalizedEndpoint}`
    : null;
  const ttlMs = isReadMethod ? getMobileCacheTtlMs(normalizedEndpoint) : 0;

  if (isReadMethod && !options.fresh && cacheKey) {
    const cached = __mobileGetCache.get(cacheKey);
    if (cached && Date.now() - cached.ts < ttlMs) {
      return cached.data;
    }
    const existingInFlight = __mobileInFlightGets.get(cacheKey);
    if (existingInFlight) {
      return existingInFlight;
    }
  }

  const { fresh: _fresh, ...fetchOptions } = options;

  const runRequest = (async () => {
    try {
      const requestInit: RequestInit = {
        ...fetchOptions,
        headers: {
          ...(!isReadMethod || fetchOptions.body ? { "Content-Type": "application/json" } : {}),
          Accept: "application/json",
          ...(token ? { Authorization: `Bearer ${token}` } : {}),
          ...(fetchOptions.headers || {}),
        },
      };

      let response: Response | null = null;
      let lastNetworkError: any = null;

      for (const candidateBase of candidates) {
        activeUrl = `${candidateBase}${normalizedEndpoint}`;
        try {
          response = await fetchWithTimeout(activeUrl, requestInit, 12000);
          if (candidateBase !== primaryBase && cachedCustomUrl) {
            // Self-heal stale saved custom URL when active Metro/LAN host responds
            cachedCustomUrl = candidateBase;
            AsyncStorage.setItem("@custom_backend_url", candidateBase).catch(() => { });
          }
          break;
        } catch (netErr: any) {
          lastNetworkError = netErr;
        }
      }

      if (!response) {
        throw lastNetworkError || new Error("Network request failed");
      }

      const text = await response.text();
      let data: any = null;

      if (text) {
        try {
          data = JSON.parse(text);
        } catch {
          console.warn(`[API] Non-JSON response from ${activeUrl}:`, text.slice(0, 100));
          throw new Error("Server returned an invalid non-JSON response.");
        }
      }

      if (!response.ok) {
        if (response.status === 401) {
          __mobileGetCache.clear();
          await removeStoredAuthToken();
          await AsyncStorage.multiRemove([
            ...TOKEN_KEYS,
            "katokkalinis_user",
            "userId",
            "userName",
            "userEmail",
            "userRole",
            "userContact",
            "userAddress",
            "userBarangay",
            "userBarangayId",
            "userAvatar",
            "userReportsCount",
            "driver_is_collecting",
          ]).catch(() => { });
        }
        if (data && data.success === undefined) {
          data.success = false;
        }
        const msg =
          data?.message ||
          (data?.errors && typeof data.errors === "object"
            ? Object.values(data.errors).flat().join("\n")
            : "") ||
          `API request failed with status ${response.status}`;
        throw new ApiError(msg, response.status, data);
      }

      const finalPayload = data || { success: response.ok };

      if (isReadMethod && cacheKey) {
        __mobileGetCache.set(cacheKey, { ts: Date.now(), data: finalPayload });
        if (__mobileGetCache.size > 60) {
          const oldestKey = __mobileGetCache.keys().next().value;
          if (oldestKey) __mobileGetCache.delete(oldestKey);
        }
      } else if (!isReadMethod) {
        __mobileGetCache.clear();
      }

      return finalPayload;
    } catch (error: any) {
      console.warn(`[API ERROR] ${method} ${activeUrl}:`, error?.message || error);
      throw error;
    } finally {
      if (isReadMethod && cacheKey) {
        __mobileInFlightGets.delete(cacheKey);
      }
    }
  })();

  if (isReadMethod && cacheKey) {
    __mobileInFlightGets.set(cacheKey, runRequest);
  }

  return runRequest;
}