import AsyncStorage from "@react-native-async-storage/async-storage";
import { apiRequest, getStoredAuthToken, resolveMediaUrl, setStoredAuthToken } from "./api";

export type MobileModuleRole = "resident" | "vendor" | "driver" | "inspector";

export interface ScopedProfileSnapshot {
  userId: string;
  role: MobileModuleRole;
  name: string;
  email: string;
  phone: string;
  address: string;
  barangayId: number | null;
  barangayName: string;
  avatarUri: string | null;
  employeeCode?: string | null;
  assignedZone?: string | null;
  shiftSchedule?: string | null;
  licenseNumber?: string | null;
  raw?: any;
}

export function normalizeModuleRole(role?: string | null): MobileModuleRole {
  const lower = String(role || "").toLowerCase().trim();
  if (lower === "driver") return "driver";
  if (lower === "inspector") return "inspector";
  if (lower === "vendor") return "vendor";
  return "resident";
}

function scopedAvatarKey(userId: string | number, role: MobileModuleRole): string {
  return `@kk_avatar:${String(userId)}:${role}`;
}

function scopedProfileKey(userId: string | number, role: MobileModuleRole): string {
  return `@kk_profile:${String(userId)}:${role}`;
}

/**
 * Resolve the avatar URL strictly for the given module role.
 * Never falls back to another role's avatar.
 */
export function extractRoleScopedAvatar(user: any, role: MobileModuleRole): string | null {
  if (!user || typeof user !== "object") return null;

  if (user.role_avatars && typeof user.role_avatars === "object") {
    if (Object.prototype.hasOwnProperty.call(user.role_avatars, role)) {
      const roleSpecific = user.role_avatars[role];
      return roleSpecific ? resolveMediaUrl(roleSpecific) : null;
    }
  }

  // If the backend already scoped `avatar_url`/`avatar` for this user's role, use it
  // ONLY when this role matches the payload's active/primary role (or when role_avatars is empty).
  const userPrimaryRole = String(
    user.role ||
      (Array.isArray(user.roles) && user.roles[0]
        ? typeof user.roles[0] === "string"
          ? user.roles[0]
          : user.roles[0]?.name
        : "")
  )
    .toLowerCase()
    .trim();

  const hasOtherRoleAvatars =
    user.role_avatars &&
    typeof user.role_avatars === "object" &&
    Object.keys(user.role_avatars).length > 0;

  if (!hasOtherRoleAvatars && (!userPrimaryRole || userPrimaryRole === role)) {
    const raw = user.avatar_url || user.avatar || null;
    return raw ? resolveMediaUrl(raw) : null;
  }

  return null;
}

/**
 * Save authenticated user session and role-scoped DB snapshot immediately after login.
 * Clears any un-scoped global avatar key so a previous account or role's picture can never bleed over.
 */
export async function persistSessionUser(
  user: any,
  token?: string | null,
  explicitRole?: MobileModuleRole
): Promise<ScopedProfileSnapshot | null> {
  if (!user || !user.id) return null;

  const activeRole = explicitRole || normalizeModuleRole(user.role);
  const userId = String(user.id);
  const avatarUri = extractRoleScopedAvatar(user, activeRole);
  const phone = String(user.phone || user.contact_number || "");
  const barangayName = String(
    (typeof user.barangay === "object" && user.barangay?.name) ||
      user.address ||
      ""
  );
  const address = String(user.address || barangayName || "");

  if (token) {
    await setStoredAuthToken(token).catch(() => {});
  }

  // Always remove the legacy un-scoped global avatar key so another role/account never inherits it
  await AsyncStorage.removeItem("userAvatar").catch(() => {});

  const pairs: [string, string][] = [
    ["userRole", activeRole],
    ["userId", userId],
    ["userName", String(user.name || "User")],
    ["userEmail", String(user.email || "")],
    ["katokkalinis_user", JSON.stringify(user)],
  ];

  if (phone) {
    pairs.push(["userContact", phone]);
  } else {
    await AsyncStorage.removeItem("userContact").catch(() => {});
  }

  if (address) {
    pairs.push(["userAddress", address]);
  } else {
    await AsyncStorage.removeItem("userAddress").catch(() => {});
  }

  if (barangayName) {
    pairs.push(["userBarangay", barangayName]);
  } else {
    await AsyncStorage.removeItem("userBarangay").catch(() => {});
  }

  if (user.barangay_id) {
    pairs.push(["userBarangayId", String(user.barangay_id)]);
  } else {
    await AsyncStorage.removeItem("userBarangayId").catch(() => {});
  }

  const snapshot: ScopedProfileSnapshot = {
    userId,
    role: activeRole,
    name: String(user.name || "User"),
    email: String(user.email || ""),
    phone,
    address,
    barangayId: user.barangay_id ? Number(user.barangay_id) : null,
    barangayName,
    avatarUri,
    employeeCode: user.employee_code || null,
    assignedZone: user.assigned_zone || null,
    shiftSchedule: user.shift_schedule || null,
    licenseNumber: user.license_number || user.driver?.license_number || null,
    raw: user,
  };

  pairs.push([scopedProfileKey(userId, activeRole), JSON.stringify(snapshot)]);

  if (avatarUri) {
    pairs.push([scopedAvatarKey(userId, activeRole), avatarUri]);
  } else {
    await AsyncStorage.removeItem(scopedAvatarKey(userId, activeRole)).catch(() => {});
  }

  await AsyncStorage.multiSet(pairs).catch(() => {});
  return snapshot;
}

/**
 * Read cached profile & avatar strictly for the current authenticated userId + moduleRole.
 */
export async function getCachedScopedProfile(
  role: MobileModuleRole
): Promise<ScopedProfileSnapshot | null> {
  try {
    const userId = await AsyncStorage.getItem("userId");
    if (!userId) return null;

    const [profileRaw, avatarRaw, fallbackName, fallbackEmail, fallbackPhone, fallbackAddress, fallbackBrgy] =
      await Promise.all([
        AsyncStorage.getItem(scopedProfileKey(userId, role)),
        AsyncStorage.getItem(scopedAvatarKey(userId, role)),
        AsyncStorage.getItem("userName"),
        AsyncStorage.getItem("userEmail"),
        AsyncStorage.getItem("userContact"),
        AsyncStorage.getItem("userAddress"),
        AsyncStorage.getItem("userBarangay"),
      ]);

    if (profileRaw) {
      try {
        const parsed = JSON.parse(profileRaw) as ScopedProfileSnapshot;
        return {
          ...parsed,
          avatarUri: avatarRaw ? resolveMediaUrl(avatarRaw) : parsed.avatarUri ? resolveMediaUrl(parsed.avatarUri) : null,
        };
      } catch {}
    }

    return {
      userId,
      role,
      name: fallbackName || "",
      email: fallbackEmail || "",
      phone: fallbackPhone || "",
      address: fallbackAddress || fallbackBrgy || "",
      barangayId: null,
      barangayName: fallbackBrgy || "",
      avatarUri: avatarRaw ? resolveMediaUrl(avatarRaw) : null,
    };
  } catch {
    return null;
  }
}

/**
 * Fetch the authoritative DB profile & role-scoped avatar from Laravel (`GET /api/me?role=<role>`)
 * and refresh the scoped local cache.
 */
export async function fetchScopedProfile(role: MobileModuleRole): Promise<{
  success: boolean;
  snapshot: ScopedProfileSnapshot | null;
  user?: any;
}> {
  const token = await getStoredAuthToken();
  if (!token) {
    return { success: false, snapshot: null };
  }

  try {
    const res = await apiRequest(`/me?role=${encodeURIComponent(role)}`, { method: "GET" });
    if (res && res.success && res.user) {
      const snapshot = await persistSessionUser(res.user, null, role);
      return {
        success: true,
        snapshot,
        user: res.user,
      };
    }
  } catch (err) {
    console.warn(`fetchScopedProfile(${role}) failed:`, err);
  }

  return { success: false, snapshot: null };
}

/**
 * Upload or remove a profile photo strictly for the specified module role.
 * Persists permanently in the Laravel database (`users.role_avatars[role]`) and returns the saved URL.
 */
export async function uploadScopedAvatar(
  role: MobileModuleRole,
  asset: { uri?: string; base64?: string | null; mimeType?: string | null } | "remove"
): Promise<{
  success: boolean;
  avatarUri: string | null;
  user?: any;
  message?: string;
}> {
  try {
    const payload: Record<string, any> = {
      module_role: role,
    };

    if (asset === "remove") {
      payload.avatar = "remove";
      payload.remove_avatar = true;
    } else if (asset.base64) {
      const rawMime = (asset.mimeType || "image/jpeg").toLowerCase();
      const safeMime =
        rawMime === "image/png" || rawMime === "image/webp" || rawMime === "image/jpeg"
          ? rawMime
          : "image/jpeg";
      payload.avatar = `data:${safeMime};base64,${asset.base64}`;
    } else if (asset.uri && (asset.uri.startsWith("http://") || asset.uri.startsWith("https://"))) {
      payload.avatar = asset.uri;
    } else {
      return {
        success: false,
        avatarUri: null,
        message: "Could not read image data. Please pick a JPEG, PNG, or WEBP image.",
      };
    }

    const res = await apiRequest("/profile/avatar", {
      method: "POST",
      body: JSON.stringify(payload),
    });

    if (res && res.success && res.user) {
      const snapshot = await persistSessionUser(res.user, null, role);
      return {
        success: true,
        avatarUri: snapshot?.avatarUri ?? null,
        user: res.user,
        message:
          asset === "remove"
            ? "Profile photo removed."
            : "Profile photo saved permanently to database.",
      };
    }

    return {
      success: false,
      avatarUri: null,
      message: res?.message || "Failed to save profile photo.",
    };
  } catch (err: any) {
    return {
      success: false,
      avatarUri: null,
      message: err?.message || "Unable to upload profile photo. Check your network connection.",
    };
  }
}

/**
 * Save updated profile fields (name, email, phone/contact_number, address, assigned_zone, barangay_id)
 * permanently in the Laravel database and refresh the scoped local cache.
 */
export async function updateScopedProfile(
  role: MobileModuleRole,
  updates: {
    name: string;
    email: string;
    contact_number?: string;
    phone?: string;
    address?: string;
    assigned_zone?: string;
    shift_schedule?: string;
    license_number?: string;
    barangay_id?: number | null;
  }
): Promise<{
  success: boolean;
  snapshot: ScopedProfileSnapshot | null;
  user?: any;
  message?: string;
}> {
  try {
    const phoneVal = updates.contact_number ?? updates.phone ?? "";
    const res = await apiRequest("/profile", {
      method: "PUT",
      body: JSON.stringify({
        name: updates.name.trim(),
        email: updates.email.trim(),
        contact_number: phoneVal.trim(),
        phone: phoneVal.trim(),
        address: (updates.address ?? "").trim(),
        ...(updates.assigned_zone !== undefined ? { assigned_zone: updates.assigned_zone.trim() } : {}),
        ...(updates.shift_schedule !== undefined ? { shift_schedule: updates.shift_schedule.trim() } : {}),
        ...(updates.license_number !== undefined ? { license_number: updates.license_number.trim() } : {}),
        ...(updates.barangay_id ? { barangay_id: updates.barangay_id } : {}),
        module_role: role,
      }),
    });

    if (res && res.success && res.user) {
      const snapshot = await persistSessionUser(res.user, null, role);
      return {
        success: true,
        snapshot,
        user: res.user,
        message: res.message || "Profile updated successfully.",
      };
    }

    return {
      success: false,
      snapshot: null,
      message: res?.message || "Could not update profile.",
    };
  } catch (err: any) {
    return {
      success: false,
      snapshot: null,
      message: err?.message || "Unable to save profile changes.",
    };
  }
}

export async function changeScopedPassword(payload: {
  current_password: string;
  new_password: string;
  new_password_confirmation: string;
}): Promise<{ success: boolean; message?: string }> {
  try {
    const res = await apiRequest("/change-password", {
      method: "PUT",
      body: JSON.stringify(payload),
    });
    if (res?.success) {
      return { success: true, message: res.message || "Password changed successfully." };
    }
    return { success: false, message: res?.message || "Could not change password." };
  } catch (err: any) {
    return { success: false, message: err?.message || "Could not change password." };
  }
}
