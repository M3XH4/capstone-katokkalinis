import { apiRequest, setStoredAuthToken } from "./api";

export type UserRole = "resident" | "vendor" | "driver" | "inspector";

export interface User {
  id: number;
  name: string;
  email: string;
  role: UserRole;
  roles?: { id?: number; name: string }[] | string[];
  phone?: string | null;
  contact_number?: string | null;
  avatar?: string | null;
  avatar_url?: string | null;
  role_avatars?: Record<string, string | null>;
  employee_code?: string | null;
  assigned_zone?: string | null;
  shift_schedule?: string | null;
  barangay_id?: number | null;
  barangay?: { id?: number; name?: string } | null;
  address?: string | null;
  vendor?: any;
  driver?: any;
  inspector?: any;
}

export interface AuthResponse {
  success: boolean;
  message: string;
  token?: string;
  user?: User;
}

/*
|--------------------------------------------------------------------------
| LOGIN
|--------------------------------------------------------------------------
*/

export async function loginUser(
  email: string,
  password: string,
  expectedRole?: UserRole
): Promise<AuthResponse> {
  try {
    const data = await apiRequest("/login", {
      method: "POST",
      body: JSON.stringify({
        email: email.trim(),
        password: password,
        ...(expectedRole ? { module_role: expectedRole } : {}),
      }),
    });

    if (!data || data.success === false) {
      let detailedMessage = data?.message || "Invalid email or password.";
      if (data?.errors && typeof data.errors === "object") {
        const errorList = Object.values(data.errors).flat();
        if (errorList.length > 0) {
          detailedMessage = errorList.join("\n");
        }
      }
      return {
        success: false,
        message: detailedMessage,
      };
    }

    if (!data.user) {
      return {
        success: false,
        message: "Login succeeded but no user data was returned.",
      };
    }

    const roles = Array.isArray(data.user.roles) ? data.user.roles : [];
    let roleName: UserRole = "resident";

    if (roles.length > 0) {
      const firstRole = roles[0];
      roleName = (typeof firstRole === "string" ? firstRole : firstRole?.name) as UserRole;
    } else if (data.user.role) {
      roleName = data.user.role as UserRole;
    }

    // Validate expected role if supplied
    if (expectedRole && roleName !== expectedRole) {
      return {
        success: false,
        message: `This account does not have access to the ${expectedRole} portal.`,
      };
    }

    // Persist auth token immediately so authenticated background calls (like push token registration) have a valid Bearer token
    if (data.token) {
      await setStoredAuthToken(data.token).catch(() => {});
    }

    // Register push notification device token in background
    try {
      const { registerDevicePushToken } = await import("./pushNotification");
      registerDevicePushToken(roleName, data.user?.barangay_id, data.token || null).catch(() => {});
    } catch {
      // Background push registration non-blocking
    }

    return {
      success: true,
      message: data.message || "Login successful.",
      token: data.token,
      user: {
        id: Number(data.user.id),
        name: data.user.name || "User",
        email: data.user.email || email,
        role: roleName,
        roles: roles,
        phone: data.user.phone ?? data.user.contact_number ?? null,
        contact_number: data.user.contact_number ?? data.user.phone ?? null,
        avatar: data.user.avatar || null,
        avatar_url: data.user.avatar_url || null,
        role_avatars: data.user.role_avatars || {},
        employee_code: data.user.employee_code || null,
        assigned_zone: data.user.assigned_zone || null,
        shift_schedule: data.user.shift_schedule || null,
        barangay_id: data.user.barangay_id ?? null,
        barangay: data.user.barangay ?? null,
        address: data.user.address ?? null,
        vendor: data.user.vendor ?? null,
        driver: data.user.driver ?? null,
        inspector: data.user.inspector ?? null,
      },
    };
  } catch (error: any) {
    let detailedMessage = error?.data?.message || error?.message || "Cannot connect to the server.";
    if (error?.data?.errors && typeof error.data.errors === "object") {
      const errorList = Object.values(error.data.errors).flat();
      if (errorList.length > 0) {
        detailedMessage = errorList.join("\n");
      }
    }
    return {
      success: false,
      message: detailedMessage,
    };
  }
}

/*
|--------------------------------------------------------------------------
| REGISTER (Residents / Vendors)
|--------------------------------------------------------------------------
*/

export async function registerUser(
  name: string,
  email: string,
  password: string,
  passwordConfirmation: string,
  role: UserRole = "resident",
  phone?: string,
  address?: string,
  barangayId?: number | null,
  vendorDetails?: {
    business_name?: string;
    market?: string;
    stall_number?: string;
  }
): Promise<AuthResponse> {
  try {
    const data = await apiRequest("/register", {
      method: "POST",
      body: JSON.stringify({
        name,
        email: email.trim(),
        password,
        password_confirmation: passwordConfirmation,
        role,
        phone,
        contact_number: phone,
        address,
        barangay: address,
        barangay_id: barangayId,
        ...(vendorDetails?.business_name ? { business_name: vendorDetails.business_name } : {}),
        ...(vendorDetails?.market ? { market: vendorDetails.market } : {}),
        ...(vendorDetails?.stall_number ? { stall_number: vendorDetails.stall_number } : {}),
      }),
    });

    if (!data || data.success === false) {
      let detailedMessage = data?.message || "Registration failed.";
      if (data?.errors && typeof data.errors === "object") {
        const errorList = Object.values(data.errors).flat();
        if (errorList.length > 0) {
          detailedMessage = errorList.join("\n");
        }
      }
      return {
        success: false,
        message: detailedMessage,
      };
    }

    const roles = Array.isArray(data.user?.roles) ? data.user.roles : [];
    let roleName: UserRole = role;

    if (roles.length > 0) {
      const firstRole = roles[0];
      roleName = (typeof firstRole === "string" ? firstRole : firstRole?.name) as UserRole;
    } else if (data.user?.role) {
      roleName = data.user.role as UserRole;
    }

    if (data.token) {
      await setStoredAuthToken(data.token).catch(() => {});
      try {
        const { registerDevicePushToken } = await import("./pushNotification");
        registerDevicePushToken(roleName, data.user?.barangay_id ?? barangayId ?? null, data.token).catch(() => {});
      } catch {}
    }

    return {
      success: true,
      message: data.message || "Registration successful.",
      token: data.token,
      user: {
        id: Number(data.user.id),
        name: data.user.name || name,
        email: data.user.email || email,
        role: roleName,
        roles: roles,
      },
    };
  } catch (error: any) {
    return {
      success: false,
      message: error?.message || "Registration connection failed.",
    };
  }
}

/*
|--------------------------------------------------------------------------
| FORGOT PASSWORD
|--------------------------------------------------------------------------
*/

export async function forgotPassword(
  email: string
): Promise<{
  success: boolean;
  message: string;
}> {
  try {
    const data = await apiRequest("/forgot-password", {
      method: "POST",
      body: JSON.stringify({ email: email.trim() }),
    });

    return {
      success: data?.success === true,
      message: data?.message || "Unable to process password reset.",
    };
  } catch (error: any) {
    return {
      success: false,
      message: error?.message || "Cannot connect to the server.",
    };
  }
}

/*
|--------------------------------------------------------------------------
| LOGOUT & SESSION INVALIDATION
|--------------------------------------------------------------------------
*/
export const AUTH_KEYS = [
  "katokkalinis_token",
  "katokkalinis_user",
  "authToken",
  "userRole",
  "userId",
  "userName",
  "userEmail",
  "userBarangay",
  "userBarangayId",
  "userAddress",
  "userContact",
  "userReportsCount",
  "selectedRole",
  "rememberMe",
  "userAvatar",
  "driver_is_collecting",
];

export async function logoutUser(router: any): Promise<void> {
  try {
    // 1. Unregister device push token & revoke active Sanctum token on server
    try {
      const { unregisterDevicePushToken } = await import("./pushNotification");
      await unregisterDevicePushToken();
    } catch (e) {
      console.warn("Could not unregister push token during logout:", e);
    }

    await apiRequest("/logout", { method: "POST" }).catch(() => {});

    // 2. Invalidate tokens and session keys from storage
    const { removeStoredAuthToken } = await import("./api");
    await removeStoredAuthToken();
    const AsyncStorage = (await import("@react-native-async-storage/async-storage")).default;
    await AsyncStorage.multiRemove(AUTH_KEYS);

    // 3. Clear navigation stack and redirect to Welcome/Login
    if (router) {
      if (typeof router.dismissAll === "function") {
        try {
          router.dismissAll();
        } catch {
          // Ignore if no dismissable screens
        }
      }
      router.replace("/welcome" as any);
    }
  } catch (error) {
    console.error("Logout error:", error);
    if (router) {
      router.replace("/welcome" as any);
    }
  }
}