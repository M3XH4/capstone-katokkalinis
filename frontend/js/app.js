// Dynamic backend URL so this works across localhost, 127.0.0.1, LAN IP (e.g. mobile testing),
// Live Server, or when served via npm run dev.
const API_BASE_URL = window.API_BASE_URL || (
    typeof window !== 'undefined' && window.location && window.location.hostname && window.location.protocol.startsWith('http')
        ? `${window.location.protocol}//${window.location.hostname}:8000/api`
        : 'http://localhost:8000/api'
);

(function purgeLegacyPosterScheduleStorage() {
    try {
        localStorage.removeItem('cdo_automated_schedule_assignments_v1');
        localStorage.removeItem('cdo_deployed_trucks_sync_v1');

        const POSTER_RX = /automated_schedule|auto-schedule|official schedule|tencil|0936\s*2567|0906\s*1671|0936\s*1856|tuesday\s*&\s*friday|wednesday\s*&\s*saturday|1st\s*&\s*3rd\s*sunday|2nd\s*&\s*4th\s*sunday|nightly\s*collection|highway\s*&\s*main\s*road|tue\s*&\s*fri|wed\s*&\s*sat|kauswagan|bayabas|macasandig|cugman|tablon|balubal|puntod|macabalan|iponan|canitoan|bugo|puerto|agusan|gusa|lapasan|bayanga|mambuaya|dansolihon|tignapoloan|besigan|baikingon|san\s*simon|tagpangi|taglimao|tuburan|pigsag-an|tumpagon|around\s*agora|calamansi|coastal\s*road|kinasanghan|masterson|bonbon|macanhan|balulang|borja\s*extension/i;

        ['clenro_collection_routes_custom', 'clenro_dss_schedules', 'clenro_expired_schedules_archive'].forEach((k) => {
            const raw = localStorage.getItem(k);
            if (!raw) return;
            const parsed = JSON.parse(raw);
            if (Array.isArray(parsed)) {
                const cleaned = parsed.filter((item) => !POSTER_RX.test(JSON.stringify(item || {})));
                if (cleaned.length !== parsed.length) {
                    localStorage.setItem(k, JSON.stringify(cleaned));
                }
            }
        });

        const rawTrucks = localStorage.getItem('clenro_trucks_roster');
        if (rawTrucks) {
            const parsedTrucks = JSON.parse(rawTrucks);
            if (Array.isArray(parsedTrucks)) {
                let changed = false;
                const cleanedTrucks = parsedTrucks.map((t) => {
                    if (t && t.operating_zone && POSTER_RX.test(String(t.operating_zone))) {
                        changed = true;
                        return { ...t, operating_zone: 'Poblacion Core' };
                    }
                    return t;
                });
                if (changed) localStorage.setItem('clenro_trucks_roster', JSON.stringify(cleanedTrucks));
            }
        }

        if (sessionStorage.getItem('kk_poster_purge_v3') !== '1') {
            sessionStorage.removeItem('kk_schedule_page_cache_v2');
            sessionStorage.removeItem('katok_analytics_snapshot_v3');
            Object.keys(sessionStorage).forEach((sk) => {
                if (sk.startsWith('katok_api_cache::')) sessionStorage.removeItem(sk);
            });
            sessionStorage.setItem('kk_poster_purge_v3', '1');
        }
    } catch (e) {}
})();

/**
 * Resolves a media / storage URL to an absolute web-accessible URL.
 * Handles Laravel /storage paths, base64 data URLs, external HTTP(S) links,
 * and handles mobile local paths gracefully.
 */
function resolveMediaUrl(path) {
    if (!path || typeof path !== 'string') return null;
    const trimmed = path.trim();
    if (!trimmed || trimmed.startsWith('file://') || trimmed.startsWith('content://')) return null;
    if (trimmed.startsWith('data:image')) {
        return trimmed;
    }
    const host = (window.API_BASE_URL || API_BASE_URL).replace(/\/api\/?$/, '');
    if (trimmed.startsWith('http://') || trimmed.startsWith('https://')) {
        const storageMatch = trimmed.match(
            /^https?:\/\/(localhost|127\.0\.0\.1|10\.0\.2\.2|192\.168\.\d+\.\d+|10\.\d+\.\d+\.\d+|172\.(?:1[6-9]|2\d|3[01])\.\d+\.\d+)(?::\d+)?(\/storage\/.+)$/i
        );
        if (storageMatch) {
            return `${host}${storageMatch[2]}`;
        }
        return trimmed;
    }
    return `${host}${trimmed.startsWith('/') ? '' : '/'}${trimmed}`;
}
window.resolveMediaUrl = resolveMediaUrl;

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}
window.escapeHtml = escapeHtml;

function escapeJsAttr(str) {
    if (str === null || str === undefined) return '';
    const jsEscaped = String(str)
        .replace(/\\/g, '\\\\')
        .replace(/'/g, "\\'")
        .replace(/\r/g, '\\r')
        .replace(/\n/g, '\\n');
    return escapeHtml(jsEscaped);
}
window.escapeJsAttr = escapeJsAttr;

/*
|--------------------------------------------------------------------------
| ROLE & ACCOUNT SCOPED STORAGE ENGINE (SUPER ADMIN vs BARANGAY ADMIN)
|--------------------------------------------------------------------------
| Ensures profile pictures, officer identity edits, preferences, and actions
| performed on the Super Admin side stay strictly in Super Admin without
| touching Barangay Admin, and vice versa.
*/

function extractUserRoleFromObj(u) {
    if (!u || typeof u !== 'object') return null;
    if (Array.isArray(u.roles) && u.roles.length > 0) {
        const first = u.roles[0];
        return (typeof first === 'string' ? first : (first && first.name)) || null;
    }
    return u.role || null;
}

function getCurrentStoredUser() {
    try {
        const raw = localStorage.getItem('user');
        return raw ? JSON.parse(raw) : null;
    } catch (e) {
        return null;
    }
}

// Returns 'super_admin' or 'barangay_admin' (or specific role slug for other roles), or '' if unknown
function getUserSideKey(u) {
    const target = u || getCurrentStoredUser() || {};
    const rawRole = String(extractUserRoleFromObj(target) || '').trim().toLowerCase();
    if (!rawRole) return '';
    if (rawRole === 'super_admin') return 'super_admin';
    if (rawRole === 'admin' || rawRole === 'barangay_admin') return 'barangay_admin';
    return rawRole;
}
window.getUserSideKey = getUserSideKey;

// Returns a deterministic per-account + per-role storage key, e.g.
// "super_admin__superadmin@katokkalinis.com" vs "barangay_admin__admin@katokkalinis.com"
function getUserAccountScopeKey(u) {
    const target = u || getCurrentStoredUser() || {};
    const side = getUserSideKey(target);
    const email = String(target.email || '').trim().toLowerCase();
    const id = target.id !== undefined && target.id !== null ? String(target.id).trim() : '';
    if (email) return `${side}__${email}`;
    if (id) return `${side}__id_${id}`;
    return side;
}
window.getUserAccountScopeKey = getUserAccountScopeKey;

function getScopedStorageKey(baseKey, u) {
    return `${baseKey}__${getUserAccountScopeKey(u)}`;
}
window.getScopedStorageKey = getScopedStorageKey;

function getSideStorageKey(baseKey, u) {
    return `${baseKey}__${getUserSideKey(u)}`;
}
window.getSideStorageKey = getSideStorageKey;

// Migrate and purge legacy unscoped 'user_avatar' key so it never bleeds between Super Admin and Barangay Admin
(function migrateAndCleanLegacyAvatarKey() {
    try {
        const saUser = { id: 1, name: 'Super Administrator', email: 'superadmin@katokkalinis.com', role: 'super_admin' };
        const saAvatarKey = getScopedStorageKey('user_avatar', saUser);
        const saExplicitKey = getScopedStorageKey('user_avatar_explicit', saUser);

        const legacyAvatar = localStorage.getItem('user_avatar');
        if (legacyAvatar !== null) {
            if (legacyAvatar !== 'null' && legacyAvatar !== 'undefined' && legacyAvatar !== '__REMOVED__') {
                if (!localStorage.getItem(saAvatarKey)) {
                    localStorage.setItem(saAvatarKey, legacyAvatar);
                    localStorage.setItem(saExplicitKey, '1');
                }
            }
            localStorage.removeItem('user_avatar');
        }

        // One-time cleanup of any avatar that accidentally bled into Barangay Admin before role-isolation was enabled
        if (!localStorage.getItem('katok_role_avatar_isolation_v2')) {
            const baEmails = ['admin@katokkalinis.com', 'brgy1.admin@katokkalinis.com', 'brgy2.admin@katokkalinis.com'];
            const saStored = localStorage.getItem(saAvatarKey);
            baEmails.forEach(email => {
                const baObj = { email, role: 'admin' };
                const baAvKey = getScopedStorageKey('user_avatar', baObj);
                const baExpKey = getScopedStorageKey('user_avatar_explicit', baObj);
                const baOvrKey = getScopedStorageKey('clenro_profile_overrides_v1', baObj);
                const baVal = localStorage.getItem(baAvKey);
                // If Barangay Admin doesn't have an explicit independent upload (or if it matched Super Admin's leaked avatar), clean it
                if (!localStorage.getItem(baExpKey) || (saStored && baVal === saStored)) {
                    if (baVal && !localStorage.getItem(saAvatarKey)) {
                        // Rescue the photo to Super Admin where it was originally uploaded
                        localStorage.setItem(saAvatarKey, baVal);
                        localStorage.setItem(saExplicitKey, '1');
                    }
                    localStorage.removeItem(baAvKey);
                    localStorage.removeItem(baOvrKey);
                }
            });

            // Also clean current 'user' object if currently logged into Barangay Admin with leaked avatar
            const cur = getCurrentStoredUser();
            if (cur && getUserSideKey(cur) === 'barangay_admin') {
                const curExp = localStorage.getItem(getScopedStorageKey('user_avatar_explicit', cur));
                if (!curExp) {
                    if ((cur.avatar || cur.avatar_url) && !localStorage.getItem(saAvatarKey)) {
                        localStorage.setItem(saAvatarKey, cur.avatar_url || cur.avatar);
                        localStorage.setItem(saExplicitKey, '1');
                    }
                    delete cur.avatar;
                    delete cur.avatar_url;
                    localStorage.setItem('user', JSON.stringify(cur));
                }
            }
            localStorage.setItem('katok_role_avatar_isolation_v2', '1');
        }
    } catch (e) {}
})();

function getScopedProfileOverrides(u) {
    try {
        const target = u || getCurrentStoredUser();
        if (!target) return null;
        const raw = localStorage.getItem(getScopedStorageKey('clenro_profile_overrides_v1', target));
        return raw ? JSON.parse(raw) : null;
    } catch (e) {
        return null;
    }
}
window.getScopedProfileOverrides = getScopedProfileOverrides;

function setScopedProfileOverrides(overrides, u) {
    try {
        const target = u || getCurrentStoredUser();
        if (!target) return;
        const key = getScopedStorageKey('clenro_profile_overrides_v1', target);
        const existing = getScopedProfileOverrides(target) || {};
        const merged = Object.assign({}, existing, overrides || {});
        localStorage.setItem(key, JSON.stringify(merged));
    } catch (e) {}
}
window.setScopedProfileOverrides = setScopedProfileOverrides;

// Helper to retrieve effective user avatar strictly isolated per account & role
function getEffectiveUserAvatar(u, preferredRole) {
    const isExplicitTarget = Boolean(u && typeof u === 'object');
    const currentUser = getCurrentStoredUser();
    const target = isExplicitTarget ? u : (currentUser || {});
    if (!target || typeof target !== 'object') return null;

    const normalizedPrefRole = preferredRole ? String(preferredRole).trim().toLowerCase() : null;

    // 1. If a specific module role is requested (e.g. 'driver', 'vendor', 'resident', 'inspector'),
    // strictly inspect role-scoped avatars from the database first so changing a driver's photo
    // never affects resident or vendor views.
    if (normalizedPrefRole) {
        const roleMap =
            (target.role_avatars_urls && typeof target.role_avatars_urls === 'object' ? target.role_avatars_urls : null) ||
            (target.role_avatars && typeof target.role_avatars === 'object' ? target.role_avatars : null);

        if (roleMap && Object.prototype.hasOwnProperty.call(roleMap, normalizedPrefRole)) {
            const scopedVal = roleMap[normalizedPrefRole];
            if (!scopedVal || scopedVal === 'null' || scopedVal === 'undefined') return null;
            return resolveMediaUrl(scopedVal) || scopedVal;
        }

        // If the account explicitly stores role avatars for other roles only, do not leak them across roles
        if (roleMap && Object.keys(roleMap).length > 0) {
            const targetPrimaryRole = String(extractUserRoleFromObj(target) || '').trim().toLowerCase();
            if (targetPrimaryRole && targetPrimaryRole !== normalizedPrefRole) {
                return null;
            }
        }
    }

    // Determine whether we are resolving the currently logged-in web admin's own avatar
    const isCurrentSessionUser = !isExplicitTarget || Boolean(
        currentUser &&
        (
            (target.id !== undefined && target.id !== null && currentUser.id !== undefined && String(target.id) === String(currentUser.id)) ||
            (target.email && currentUser.email && String(target.email).toLowerCase() === String(currentUser.email).toLowerCase())
        ) &&
        (!normalizedPrefRole || normalizedPrefRole === getUserSideKey(currentUser))
    );

    if (isCurrentSessionUser) {
        const scopedKey = getScopedStorageKey('user_avatar', target);
        const explicitKey = getScopedStorageKey('user_avatar_explicit', target);
        const stored = localStorage.getItem(scopedKey);
        if (stored === '__REMOVED__') {
            return null;
        }
        if (stored && stored !== 'null' && stored !== 'undefined') {
            return resolveMediaUrl(stored) || stored;
        }

        const overrides = getScopedProfileOverrides(target);
        if (overrides && overrides.avatar === '__REMOVED__') {
            return null;
        }
        if (overrides && overrides.avatar && overrides.avatar !== 'null' && overrides.avatar !== 'undefined') {
            return resolveMediaUrl(overrides.avatar) || overrides.avatar;
        }

        const candidate = (target.avatar_url && target.avatar_url !== 'null' && target.avatar_url !== 'undefined')
            ? target.avatar_url
            : ((target.avatar && target.avatar !== 'null' && target.avatar !== 'undefined') ? target.avatar : null);

        if (candidate) {
            if (getUserSideKey(target) === 'barangay_admin' && !localStorage.getItem(explicitKey)) {
                const saAv = localStorage.getItem('user_avatar__super_admin__superadmin@katokkalinis.com');
                if (saAv && candidate === saAv) {
                    return null;
                }
            }
            return resolveMediaUrl(candidate) || candidate;
        }
        return null;
    }

    // 2. For any other user displayed in web admin modules (Drivers, Inspectors, Vendors, Residents),
    // always trust the live database avatar returned by the API.
    const dbCandidate = (target.avatar_url && target.avatar_url !== 'null' && target.avatar_url !== 'undefined')
        ? target.avatar_url
        : ((target.avatar && target.avatar !== 'null' && target.avatar !== 'undefined') ? target.avatar : null);

    if (dbCandidate) {
        return resolveMediaUrl(dbCandidate) || dbCandidate;
    }

    // Fallback to primary role entry in role_avatars_urls if base avatar column is empty
    const anyRoleMap = target.role_avatars_urls || target.role_avatars;
    if (anyRoleMap && typeof anyRoleMap === 'object') {
        const primaryRole = String(extractUserRoleFromObj(target) || '').trim().toLowerCase();
        if (primaryRole && anyRoleMap[primaryRole]) {
            return resolveMediaUrl(anyRoleMap[primaryRole]) || anyRoleMap[primaryRole];
        }
        const firstVal = Object.values(anyRoleMap).find(v => v && v !== 'null' && v !== 'undefined');
        if (firstVal) {
            return resolveMediaUrl(firstVal) || firstVal;
        }
    }

    return null;
}
window.getEffectiveUserAvatar = getEffectiveUserAvatar;

// Reusable circular avatar HTML generator for all website modules (synced live with mobile DB uploads)
function renderUserAvatarHtml(userObj, fallbackName, opts) {
    const options = opts || {};
    const size = Number(options.size) || 32;
    const role = options.role || null;
    const displayName = String(fallbackName || (userObj && userObj.name) || 'User').trim() || 'User';
    const initials = displayName
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map(p => p[0].toUpperCase())
        .join('') || 'U';

    const avatarUrl = userObj ? getEffectiveUserAvatar(userObj, role) : null;
    const palette = {
        driver: { bg: '#e8f5e9', fg: '#1b5e20', border: '#c8e6c9' },
        inspector: { bg: '#e3f2fd', fg: '#1565c0', border: '#bbdefb' },
        vendor: { bg: '#fff3e0', fg: '#e65100', border: '#ffe0b2' },
        resident: { bg: '#f1f8e9', fg: '#2e7d32', border: '#dcedc8' },
        super_admin: { bg: '#dcfce7', fg: '#15803d', border: '#bbf7d0' },
        admin: { bg: '#e0f2fe', fg: '#0369a1', border: '#bae6fd' },
    };
    const roleKey = String(role || (userObj ? extractUserRoleFromObj(userObj) : '') || 'resident').toLowerCase();
    const colors = palette[roleKey] || palette.resident;
    const fontSize = Math.max(10, Math.round(size * 0.37));
    const safeName = escapeHtml(displayName);
    const safeInitials = escapeHtml(initials);

    const inner = avatarUrl
        ? `<img src="${escapeHtml(avatarUrl)}" alt="${safeName}" style="width:100%;height:100%;object-fit:cover;display:block;border-radius:50%;" onerror="const p=this.parentElement;this.remove();if(p)p.textContent='${safeInitials}';">`
        : safeInitials;

    return `<span title="${safeName}" style="width:${size}px;height:${size}px;min-width:${size}px;border-radius:50%;overflow:hidden;display:inline-flex;align-items:center;justify-content:center;background:${colors.bg};color:${colors.fg};border:1.5px solid ${colors.border};font-size:${fontSize}px;font-weight:800;letter-spacing:0.3px;flex-shrink:0;vertical-align:middle;">${inner}</span>`;
}
window.renderUserAvatarHtml = renderUserAvatarHtml;

function setEffectiveUserAvatar(avatarVal, u) {
    const target = u || getCurrentStoredUser();
    if (!target) return;
    const scopedKey = getScopedStorageKey('user_avatar', target);
    const explicitKey = getScopedStorageKey('user_avatar_explicit', target);
    // Always ensure the legacy unscoped key is removed
    try { localStorage.removeItem('user_avatar'); } catch (e) {}

    if (!avatarVal || avatarVal === 'remove' || avatarVal === '__REMOVED__' || avatarVal === 'null') {
        localStorage.setItem(scopedKey, '__REMOVED__');
        localStorage.removeItem(explicitKey);
        setScopedProfileOverrides({ avatar: '__REMOVED__' }, target);
    } else {
        localStorage.setItem(scopedKey, avatarVal);
        localStorage.setItem(explicitKey, '1');
        setScopedProfileOverrides({ avatar: avatarVal }, target);
    }
}
window.setEffectiveUserAvatar = setEffectiveUserAvatar;

/*
|--------------------------------------------------------------------------
| ROLE & ACCOUNT SCOPED STORAGE ENGINE (SUPER ADMIN vs BARANGAY ADMIN)
|--------------------------------------------------------------------------
| Ensures profile pictures, officer identity edits, preferences, and actions
| performed on the Super Admin side stay strictly in Super Admin without
| touching Barangay Admin, and vice versa.
*/

function extractUserRoleFromObj(u) {
    if (!u || typeof u !== 'object') return null;
    if (Array.isArray(u.roles) && u.roles.length > 0) {
        const first = u.roles[0];
        return (typeof first === 'string' ? first : (first && first.name)) || null;
    }
    return u.role || null;
}

function getCurrentStoredUser() {
    try {
        const raw = localStorage.getItem('user');
        return raw ? JSON.parse(raw) : null;
    } catch (e) {
        return null;
    }
}

// Returns 'super_admin' or 'barangay_admin' (or specific role slug for other roles), or '' if unknown
function getUserSideKey(u) {
    const target = u || getCurrentStoredUser() || {};
    const rawRole = String(extractUserRoleFromObj(target) || '').trim().toLowerCase();
    if (!rawRole) return '';
    if (rawRole === 'super_admin') return 'super_admin';
    if (rawRole === 'admin' || rawRole === 'barangay_admin') return 'barangay_admin';
    return rawRole;
}
window.getUserSideKey = getUserSideKey;

// Returns a deterministic per-account + per-role storage key, e.g.
// "super_admin__superadmin@katokkalinis.com" vs "barangay_admin__admin@katokkalinis.com"
function getUserAccountScopeKey(u) {
    const target = u || getCurrentStoredUser() || {};
    const side = getUserSideKey(target);
    const email = String(target.email || '').trim().toLowerCase();
    const id = target.id !== undefined && target.id !== null ? String(target.id).trim() : '';
    if (email) return `${side}__${email}`;
    if (id) return `${side}__id_${id}`;
    return side;
}
window.getUserAccountScopeKey = getUserAccountScopeKey;

function getScopedStorageKey(baseKey, u) {
    return `${baseKey}__${getUserAccountScopeKey(u)}`;
}
window.getScopedStorageKey = getScopedStorageKey;

function getSideStorageKey(baseKey, u) {
    return `${baseKey}__${getUserSideKey(u)}`;
}
window.getSideStorageKey = getSideStorageKey;

// Migrate and purge legacy unscoped 'user_avatar' key so it never bleeds between Super Admin and Barangay Admin
(function migrateAndCleanLegacyAvatarKey() {
    try {
        const saUser = { id: 1, name: 'Super Administrator', email: 'superadmin@katokkalinis.com', role: 'super_admin' };
        const saAvatarKey = getScopedStorageKey('user_avatar', saUser);
        const saExplicitKey = getScopedStorageKey('user_avatar_explicit', saUser);

        const legacyAvatar = localStorage.getItem('user_avatar');
        if (legacyAvatar !== null) {
            if (legacyAvatar !== 'null' && legacyAvatar !== 'undefined' && legacyAvatar !== '__REMOVED__') {
                if (!localStorage.getItem(saAvatarKey)) {
                    localStorage.setItem(saAvatarKey, legacyAvatar);
                    localStorage.setItem(saExplicitKey, '1');
                }
            }
            localStorage.removeItem('user_avatar');
        }

        // One-time cleanup of any avatar that accidentally bled into Barangay Admin before role-isolation was enabled
        if (!localStorage.getItem('katok_role_avatar_isolation_v2')) {
            const baEmails = ['admin@katokkalinis.com', 'brgy1.admin@katokkalinis.com', 'brgy2.admin@katokkalinis.com'];
            const saStored = localStorage.getItem(saAvatarKey);
            baEmails.forEach(email => {
                const baObj = { email, role: 'admin' };
                const baAvKey = getScopedStorageKey('user_avatar', baObj);
                const baExpKey = getScopedStorageKey('user_avatar_explicit', baObj);
                const baOvrKey = getScopedStorageKey('clenro_profile_overrides_v1', baObj);
                const baVal = localStorage.getItem(baAvKey);
                // If Barangay Admin doesn't have an explicit independent upload (or if it matched Super Admin's leaked avatar), clean it
                if (!localStorage.getItem(baExpKey) || (saStored && baVal === saStored)) {
                    if (baVal && !localStorage.getItem(saAvatarKey)) {
                        // Rescue the photo to Super Admin where it was originally uploaded
                        localStorage.setItem(saAvatarKey, baVal);
                        localStorage.setItem(saExplicitKey, '1');
                    }
                    localStorage.removeItem(baAvKey);
                    localStorage.removeItem(baOvrKey);
                }
            });

            // Also clean current 'user' object if currently logged into Barangay Admin with leaked avatar
            const cur = getCurrentStoredUser();
            if (cur && getUserSideKey(cur) === 'barangay_admin') {
                const curExp = localStorage.getItem(getScopedStorageKey('user_avatar_explicit', cur));
                if (!curExp) {
                    if ((cur.avatar || cur.avatar_url) && !localStorage.getItem(saAvatarKey)) {
                        localStorage.setItem(saAvatarKey, cur.avatar_url || cur.avatar);
                        localStorage.setItem(saExplicitKey, '1');
                    }
                    delete cur.avatar;
                    delete cur.avatar_url;
                    localStorage.setItem('user', JSON.stringify(cur));
                }
            }
            localStorage.setItem('katok_role_avatar_isolation_v2', '1');
        }
    } catch (e) {}
})();

function getScopedProfileOverrides(u) {
    try {
        const target = u || getCurrentStoredUser();
        if (!target) return null;
        const raw = localStorage.getItem(getScopedStorageKey('clenro_profile_overrides_v1', target));
        return raw ? JSON.parse(raw) : null;
    } catch (e) {
        return null;
    }
}
window.getScopedProfileOverrides = getScopedProfileOverrides;

function setScopedProfileOverrides(overrides, u) {
    try {
        const target = u || getCurrentStoredUser();
        if (!target) return;
        const key = getScopedStorageKey('clenro_profile_overrides_v1', target);
        const existing = getScopedProfileOverrides(target) || {};
        const merged = Object.assign({}, existing, overrides || {});
        localStorage.setItem(key, JSON.stringify(merged));
    } catch (e) {}
}
window.setScopedProfileOverrides = setScopedProfileOverrides;

// Helper to retrieve effective user avatar strictly isolated per account & role
function getEffectiveUserAvatar(u, preferredRole) {
    const isExplicitTarget = Boolean(u && typeof u === 'object');
    const currentUser = getCurrentStoredUser();
    const target = isExplicitTarget ? u : (currentUser || {});
    if (!target || typeof target !== 'object') return null;

    const normalizedPrefRole = preferredRole ? String(preferredRole).trim().toLowerCase() : null;

    // 1. If a specific module role is requested (e.g. 'driver', 'vendor', 'resident', 'inspector'),
    // strictly inspect role-scoped avatars from the database first so changing a driver's photo
    // never affects resident or vendor views.
    if (normalizedPrefRole) {
        const roleMap =
            (target.role_avatars_urls && typeof target.role_avatars_urls === 'object' ? target.role_avatars_urls : null) ||
            (target.role_avatars && typeof target.role_avatars === 'object' ? target.role_avatars : null);

        if (roleMap && Object.prototype.hasOwnProperty.call(roleMap, normalizedPrefRole)) {
            const scopedVal = roleMap[normalizedPrefRole];
            if (!scopedVal || scopedVal === 'null' || scopedVal === 'undefined') return null;
            return resolveMediaUrl(scopedVal) || scopedVal;
        }

        // If the account explicitly stores role avatars for other roles only, do not leak them across roles
        if (roleMap && Object.keys(roleMap).length > 0) {
            const targetPrimaryRole = String(extractUserRoleFromObj(target) || '').trim().toLowerCase();
            if (targetPrimaryRole && targetPrimaryRole !== normalizedPrefRole) {
                return null;
            }
        }
    }

    // Determine whether we are resolving the currently logged-in web admin's own avatar
    const isCurrentSessionUser = !isExplicitTarget || Boolean(
        currentUser &&
        (
            (target.id !== undefined && target.id !== null && currentUser.id !== undefined && String(target.id) === String(currentUser.id)) ||
            (target.email && currentUser.email && String(target.email).toLowerCase() === String(currentUser.email).toLowerCase())
        ) &&
        (!normalizedPrefRole || normalizedPrefRole === getUserSideKey(currentUser))
    );

    if (isCurrentSessionUser) {
        const scopedKey = getScopedStorageKey('user_avatar', target);
        const explicitKey = getScopedStorageKey('user_avatar_explicit', target);
        const stored = localStorage.getItem(scopedKey);
        if (stored === '__REMOVED__') {
            return null;
        }
        if (stored && stored !== 'null' && stored !== 'undefined') {
            return resolveMediaUrl(stored) || stored;
        }

        const overrides = getScopedProfileOverrides(target);
        if (overrides && overrides.avatar === '__REMOVED__') {
            return null;
        }
        if (overrides && overrides.avatar && overrides.avatar !== 'null' && overrides.avatar !== 'undefined') {
            return resolveMediaUrl(overrides.avatar) || overrides.avatar;
        }

        const candidate = (target.avatar_url && target.avatar_url !== 'null' && target.avatar_url !== 'undefined')
            ? target.avatar_url
            : ((target.avatar && target.avatar !== 'null' && target.avatar !== 'undefined') ? target.avatar : null);

        if (candidate) {
            if (getUserSideKey(target) === 'barangay_admin' && !localStorage.getItem(explicitKey)) {
                const saAv = localStorage.getItem('user_avatar__super_admin__superadmin@katokkalinis.com');
                if (saAv && candidate === saAv) {
                    return null;
                }
            }
            return resolveMediaUrl(candidate) || candidate;
        }
        return null;
    }

    // 2. For any other user displayed in web admin modules (Drivers, Inspectors, Vendors, Residents),
    // always trust the live database avatar returned by the API.
    const dbCandidate = (target.avatar_url && target.avatar_url !== 'null' && target.avatar_url !== 'undefined')
        ? target.avatar_url
        : ((target.avatar && target.avatar !== 'null' && target.avatar !== 'undefined') ? target.avatar : null);

    if (dbCandidate) {
        return resolveMediaUrl(dbCandidate) || dbCandidate;
    }

    // Fallback to primary role entry in role_avatars_urls if base avatar column is empty
    const anyRoleMap = target.role_avatars_urls || target.role_avatars;
    if (anyRoleMap && typeof anyRoleMap === 'object') {
        const primaryRole = String(extractUserRoleFromObj(target) || '').trim().toLowerCase();
        if (primaryRole && anyRoleMap[primaryRole]) {
            return resolveMediaUrl(anyRoleMap[primaryRole]) || anyRoleMap[primaryRole];
        }
        const firstVal = Object.values(anyRoleMap).find(v => v && v !== 'null' && v !== 'undefined');
        if (firstVal) {
            return resolveMediaUrl(firstVal) || firstVal;
        }
    }

    return null;
}
window.getEffectiveUserAvatar = getEffectiveUserAvatar;

// Reusable circular avatar HTML generator for all website modules (synced live with mobile DB uploads)
function renderUserAvatarHtml(userObj, fallbackName, opts) {
    const options = opts || {};
    const size = Number(options.size) || 32;
    const role = options.role || null;
    const displayName = String(fallbackName || (userObj && userObj.name) || 'User').trim() || 'User';
    const initials = displayName
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map(p => p[0].toUpperCase())
        .join('') || 'U';

    const avatarUrl = userObj ? getEffectiveUserAvatar(userObj, role) : null;
    const palette = {
        driver: { bg: '#e8f5e9', fg: '#1b5e20', border: '#c8e6c9' },
        inspector: { bg: '#e3f2fd', fg: '#1565c0', border: '#bbdefb' },
        vendor: { bg: '#fff3e0', fg: '#e65100', border: '#ffe0b2' },
        resident: { bg: '#f1f8e9', fg: '#2e7d32', border: '#dcedc8' },
        super_admin: { bg: '#dcfce7', fg: '#15803d', border: '#bbf7d0' },
        admin: { bg: '#e0f2fe', fg: '#0369a1', border: '#bae6fd' },
    };
    const roleKey = String(role || (userObj ? extractUserRoleFromObj(userObj) : '') || 'resident').toLowerCase();
    const colors = palette[roleKey] || palette.resident;
    const fontSize = Math.max(10, Math.round(size * 0.37));
    const safeName = escapeHtml(displayName);
    const safeInitials = escapeHtml(initials);

    const inner = avatarUrl
        ? `<img src="${escapeHtml(avatarUrl)}" alt="${safeName}" style="width:100%;height:100%;object-fit:cover;display:block;border-radius:50%;" onerror="const p=this.parentElement;this.remove();if(p)p.textContent='${safeInitials}';">`
        : safeInitials;

    return `<span title="${safeName}" style="width:${size}px;height:${size}px;min-width:${size}px;border-radius:50%;overflow:hidden;display:inline-flex;align-items:center;justify-content:center;background:${colors.bg};color:${colors.fg};border:1.5px solid ${colors.border};font-size:${fontSize}px;font-weight:800;letter-spacing:0.3px;flex-shrink:0;vertical-align:middle;">${inner}</span>`;
}
window.renderUserAvatarHtml = renderUserAvatarHtml;

function setEffectiveUserAvatar(avatarVal, u) {
    const target = u || getCurrentStoredUser();
    if (!target) return;
    const scopedKey = getScopedStorageKey('user_avatar', target);
    const explicitKey = getScopedStorageKey('user_avatar_explicit', target);
    // Always ensure the legacy unscoped key is removed
    try { localStorage.removeItem('user_avatar'); } catch (e) {}

    if (!avatarVal || avatarVal === 'remove' || avatarVal === '__REMOVED__' || avatarVal === 'null') {
        localStorage.setItem(scopedKey, '__REMOVED__');
        localStorage.removeItem(explicitKey);
        setScopedProfileOverrides({ avatar: '__REMOVED__' }, target);
    } else {
        localStorage.setItem(scopedKey, avatarVal);
        localStorage.setItem(explicitKey, '1');
        setScopedProfileOverrides({ avatar: avatarVal }, target);
    }
}
window.setEffectiveUserAvatar = setEffectiveUserAvatar;

/*
|--------------------------------------------------------------------------
| THEME (LIGHT / DARK MODE)
|--------------------------------------------------------------------------
| Applied as early as possible (before DOMContentLoaded) to avoid a flash
| of the wrong theme. Scoped per admin side so Super Admin and Barangay Admin
| preferences stay independent.
*/

function getStoredThemeMode() {
    const sideKey = getSideStorageKey('theme');
    return localStorage.getItem(sideKey) || localStorage.getItem('theme') || 'light';
}
window.getStoredThemeMode = getStoredThemeMode;

function syncGlobalThemeControls(forcedTheme) {
    const theme = forcedTheme || getStoredThemeMode();
    const isDark = theme === 'dark';
    const toggleBtn = document.getElementById('account-theme-toggle');
    if (toggleBtn) {
        toggleBtn.setAttribute('aria-checked', isDark ? 'true' : 'false');
    }
    const statusEl = document.getElementById('account-theme-status');
    if (statusEl) {
        statusEl.textContent = isDark ? 'On' : 'Off';
    }
}
window.syncGlobalThemeControls = syncGlobalThemeControls;

function applyStoredTheme() {
    const theme = getStoredThemeMode();
    document.documentElement.setAttribute('data-theme', theme);
    document.documentElement.style.colorScheme = theme === 'dark' ? 'dark' : 'light';
    syncGlobalThemeControls(theme);
}

function setTheme(theme) {
    const normalized = theme === 'dark' ? 'dark' : 'light';
    const sideKey = getSideStorageKey('theme');
    localStorage.setItem(sideKey, normalized);
    document.documentElement.setAttribute('data-theme', normalized);
    document.documentElement.style.colorScheme = normalized;
    syncGlobalThemeControls(normalized);
    window.dispatchEvent(new CustomEvent('kk-theme-change', { detail: { theme: normalized } }));
}

function toggleTheme() {
    const current = getStoredThemeMode();
    setTheme(current === 'dark' ? 'light' : 'dark');
}

applyStoredTheme();

function getCurrentPageSlug() {
    const raw = (window.location.pathname || '').split('/').pop() || '';
    return raw.toLowerCase().replace(/\.html$/, '');
}

function isAuthPage() {
    const slug = getCurrentPageSlug();
    return slug === 'login' || slug === 'index' || slug === '';
}

const SUPER_ADMIN_ONLY_PAGES = new Set([
    'analytics',
    'employees',
    'contractors',
    'vendors',
    'activity-logs',
    'inspections',
    'clenro-reports'
]);

function requireRole(allowedRoles) {
    if (isAuthPage()) return true;
    const role = getUserRole();
    if (!role || !allowedRoles.includes(role)) {
        window.location.href = role ? getHomePage(role) : 'login.html';
        return false;
    }
    return true;
}
window.requireRole = requireRole;

// Check if user is logged in and authorized for the current dashboard module
function checkAuth() {
    const token = localStorage.getItem('auth_token');
    if (isAuthPage()) return;

    if (!token || token.startsWith('katok_workstation_token_')) {
        localStorage.removeItem('auth_token');
        localStorage.removeItem('user');
        window.location.href = 'login.html';
        return;
    }

    const role = getUserRole();
    if (!role || !['super_admin', 'admin', 'barangay_admin'].includes(role)) {
        localStorage.removeItem('auth_token');
        localStorage.removeItem('user');
        window.location.href = 'login.html';
        return;
    }

    const slug = getCurrentPageSlug();
    if (SUPER_ADMIN_ONLY_PAGES.has(slug) && role !== 'super_admin') {
        window.location.href = getHomePage(role);
    }
}


// In-flight GET deduplication & tiered in-memory + sessionStorage cache (applies to ALL web modules)
const __apiInFlightGets = new Map();
const __apiGetCache = new Map();
const API_SESSION_CACHE_PREFIX = 'katok_api_cache::';

function getApiCacheTtlMs(endpoint) {
    const ep = String(endpoint || '').split('?')[0].toLowerCase();
    // Static lookup catalogs (barangays, roles) — 5 minutes across all pages
    if (ep === '/barangays' || ep === '/roles' || ep === '/public/barangays/1-to-40') {
        return 300000;
    }
    // Semi-static dropdown option feeds — 60 seconds
    if (ep === '/collection-routes/options') {
        return 60000;
    }
    // Historical archive reports — 45 seconds
    if (ep === '/clenro/pileup-reports' || ep === '/clenro/pileup-reports-analytics') {
        return 45000;
    }
    // Live operational lists & dashboards — 8 seconds (instant tab/page navigation, fresh on mutations)
    return 8000;
}

function readSessionApiCache(cacheKey, ttlMs) {
    try {
        const raw = sessionStorage.getItem(API_SESSION_CACHE_PREFIX + cacheKey);
        if (!raw) return null;
        const parsed = JSON.parse(raw);
        if (parsed && typeof parsed.ts === 'number' && (Date.now() - parsed.ts) < ttlMs) {
            return parsed.data;
        }
        sessionStorage.removeItem(API_SESSION_CACHE_PREFIX + cacheKey);
    } catch (e) {}
    return null;
}

function writeSessionApiCache(cacheKey, data) {
    try {
        const serialized = JSON.stringify({ ts: Date.now(), data });
        // Skip storing huge payloads (>350KB) in sessionStorage to avoid quota pressure
        if (serialized.length <= 350000) {
            sessionStorage.setItem(API_SESSION_CACHE_PREFIX + cacheKey, serialized);
        }
    } catch (e) {
        // If quota exceeded, evict old API cache entries quietly
        try { clearSessionApiCache(); } catch (_) {}
    }
}

function clearSessionApiCache() {
    try {
        const keysToRemove = [];
        for (let i = 0; i < sessionStorage.length; i++) {
            const k = sessionStorage.key(i);
            if (k && k.startsWith(API_SESSION_CACHE_PREFIX)) {
                keysToRemove.push(k);
            }
        }
        keysToRemove.forEach(k => sessionStorage.removeItem(k));
    } catch (e) {}
}

function invalidateApiCache() {
    __apiGetCache.clear();
    clearSessionApiCache();
}
window.invalidateApiCache = invalidateApiCache;

function invalidateBarangaysCache() {
    for (const k of Array.from(__apiGetCache.keys())) {
        if (k.includes('/barangays')) __apiGetCache.delete(k);
    }
    try {
        for (let i = sessionStorage.length - 1; i >= 0; i--) {
            const k = sessionStorage.key(i);
            if (k && k.startsWith(API_SESSION_CACHE_PREFIX) && k.includes('/barangays')) {
                sessionStorage.removeItem(k);
            }
        }
    } catch (e) {}
}
window.invalidateBarangaysCache = invalidateBarangaysCache;

async function fetchBarangaysCatalog(forceFresh = false) {
    if (forceFresh) invalidateBarangaysCache();
    const res = await apiRequest('/barangays', 'GET', null, forceFresh ? { fresh: true } : undefined);
    const list = (res && (res.barangays || res.data || (Array.isArray(res) ? res : []))) || [];
    return list.filter(b => b && b.id && b.name);
}
window.fetchBarangaysCatalog = fetchBarangaysCatalog;

function openQuickAddBarangayModal(options = {}) {
    const initialName = String(options.initialName || '').trim();
    const onCreated = typeof options.onCreated === 'function' ? options.onCreated : null;

    let modal = document.getElementById('kk-quick-barangay-modal');
    if (!modal) {
        modal = document.createElement('div');
        modal.id = 'kk-quick-barangay-modal';
        modal.className = 'modal';
        modal.innerHTML = `
            <div class="modal-content" style="max-width: 480px;">
                <div class="modal-header">
                    <h3 style="margin:0;">Add New Barangay</h3>
                    <span class="close-btn" id="kk-qb-close">&times;</span>
                </div>
                <form id="kk-qb-form">
                    <div class="form-group">
                        <label>Barangay Name *</label>
                        <input type="text" id="kk-qb-name" class="form-control" placeholder="e.g. Carmen, Lapasan, Gusa, Macasandig" required>
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                        <div class="form-group">
                            <label>Barangay Code</label>
                            <input type="text" id="kk-qb-code" class="form-control" placeholder="Auto-generated if blank">
                        </div>
                        <div class="form-group">
                            <label>City / Municipality</label>
                            <input type="text" id="kk-qb-city" class="form-control" value="Cagayan de Oro City">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Corridor / Zone Description</label>
                        <input type="text" id="kk-qb-desc" class="form-control" placeholder="e.g. District 1 / Expanded Urban Barangay">
                    </div>
                    <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:14px;">
                        <button type="button" class="btn" id="kk-qb-cancel" style="width:auto; background:var(--surface-alt); color:var(--text); border:1px solid var(--border); padding:8px 16px;">Cancel</button>
                        <button type="submit" class="btn" id="kk-qb-submit" style="width:auto; padding:8px 18px;">Save Barangay</button>
                    </div>
                </form>
            </div>
        `;
        document.body.appendChild(modal);

        const closeQuickModal = () => modal.classList.remove('active');
        modal.querySelector('#kk-qb-close').onclick = closeQuickModal;
        modal.querySelector('#kk-qb-cancel').onclick = closeQuickModal;
        modal.addEventListener('click', (ev) => {
            if (ev.target === modal) closeQuickModal();
        });
    }

    const form = modal.querySelector('#kk-qb-form');
    form.reset();
    modal.querySelector('#kk-qb-name').value = initialName;
    modal.querySelector('#kk-qb-city').value = 'Cagayan de Oro City';
    modal.classList.add('active');
    setTimeout(() => modal.querySelector('#kk-qb-name')?.focus(), 50);

    form.onsubmit = async (e) => {
        e.preventDefault();
        const btn = modal.querySelector('#kk-qb-submit');
        const payload = {
            name: modal.querySelector('#kk-qb-name').value.trim(),
            code: modal.querySelector('#kk-qb-code').value.trim() || null,
            city: modal.querySelector('#kk-qb-city').value.trim() || 'Cagayan de Oro City',
            description: modal.querySelector('#kk-qb-desc').value.trim() || null,
            is_active: true,
        };
        if (!payload.name) return;

        btn.disabled = true;
        btn.textContent = 'Saving...';
        try {
            const res = await apiRequest('/barangays', 'POST', payload);
            invalidateBarangaysCache();
            modal.classList.remove('active');
            const created = res && (res.barangay || res.data);
            if (typeof showToast === 'function') {
                showToast((res && res.message) || `Barangay "${payload.name}" added.`, 'success');
            }
            if (onCreated && created) {
                await onCreated(created);
            }
        } catch (err) {
            if (typeof showToast === 'function') {
                showToast(err.message || 'Failed to add barangay.', 'error');
            }
        } finally {
            btn.disabled = false;
            btn.textContent = 'Save Barangay';
        }
    };
}
window.openQuickAddBarangayModal = openQuickAddBarangayModal;

/**
 * Non-overlapping, visibility-aware smart poller.
 * - Never stacks concurrent requests (schedules next tick only after previous finishes)
 * - Automatically pauses while tab is hidden (document.hidden)
 * - Syncs once when returning to the tab if data is stale
 */
function createSmartPoller(asyncFn, intervalMs, options = {}) {
    let timerId = null;
    let running = false;
    let stopped = false;
    let lastRunAt = Date.now();

    const getEffectiveIntervalMs = () => {
        try {
            const raw = localStorage.getItem(getScopedStorageKey('clenro_personal_preferences_v1'));
            if (raw) {
                const prefs = JSON.parse(raw);
                const rateSec = Number(prefs && prefs.refreshRate);
                if (rateSec >= 5 && rateSec <= 120) {
                    return Math.max(5000, Math.round(intervalMs * (rateSec / 20)));
                }
            }
        } catch (e) {}
        return intervalMs;
    };

    const minResumeGapMs = options.minResumeGapMs ?? Math.min(intervalMs, 6000);

    const scheduleNext = () => {
        if (stopped) return;
        if (timerId) clearTimeout(timerId);
        timerId = setTimeout(runTick, getEffectiveIntervalMs());
    };

    const runTick = async () => {
        if (stopped) return;
        if (document.hidden || running) {
            scheduleNext();
            return;
        }
        running = true;
        try {
            await asyncFn();
            lastRunAt = Date.now();
        } catch (e) {
            // Keep poller resilient across transient failures
        } finally {
            running = false;
            scheduleNext();
        }
    };

    const onVisibilityChange = () => {
        if (stopped || document.hidden) return;
        if (!running && (Date.now() - lastRunAt) >= minResumeGapMs) {
            if (timerId) clearTimeout(timerId);
            runTick();
        }
    };

    document.addEventListener('visibilitychange', onVisibilityChange);
    scheduleNext();

    return {
        stop() {
            stopped = true;
            if (timerId) clearTimeout(timerId);
            document.removeEventListener('visibilitychange', onVisibilityChange);
        },
        triggerNow() {
            if (stopped || running) return;
            if (timerId) clearTimeout(timerId);
            runTick();
        }
    };
}
window.createSmartPoller = createSmartPoller;

// Perform API request
async function apiRequest(endpoint, method = 'GET', data = null, requestOptions = {}) {
    const upperMethod = String(method || 'GET').toUpperCase();
    const isReadMethod = upperMethod === 'GET' || upperMethod === 'HEAD';
    const token = localStorage.getItem('auth_token');
    const cacheKey = isReadMethod ? `${token ? token.slice(-12) : 'anon'}::${endpoint}` : null;
    const ttlMs = isReadMethod ? getApiCacheTtlMs(endpoint) : 0;

    // Serve fresh tiered-cached GET responses instantaneously across all modules unless bypassed
    if (isReadMethod && !requestOptions.fresh && cacheKey) {
        const cached = __apiGetCache.get(cacheKey);
        if (cached && (Date.now() - cached.ts) < ttlMs) {
            if (typeof window.releaseInitialKpiSkeletons === 'function') {
                setTimeout(() => window.releaseInitialKpiSkeletons(), 90);
            }
            return cached.data;
        }
        const sessionCached = readSessionApiCache(cacheKey, ttlMs);
        if (sessionCached !== null) {
            __apiGetCache.set(cacheKey, { ts: Date.now(), data: sessionCached });
            if (typeof window.releaseInitialKpiSkeletons === 'function') {
                setTimeout(() => window.releaseInitialKpiSkeletons(), 90);
            }
            return sessionCached;
        }
        // Deduplicate concurrent identical in-flight GET calls
        if (__apiInFlightGets.has(cacheKey)) {
            return __apiInFlightGets.get(cacheKey);
        }
    }

    const headers = {
        'Accept': 'application/json'
    };

    // Omit Content-Type on GET/HEAD requests to avoid unnecessary CORS preflight overhead
    if (!isReadMethod || data !== null) {
        headers['Content-Type'] = 'application/json';
    }

    if (token) {
        headers['Authorization'] = `Bearer ${token}`;
    }

    const options = {
        method: upperMethod,
        headers
    };

    if (data && !isReadMethod) {
        options.body = JSON.stringify(data);
    }

    if (typeof window.startGlobalLazyProgress === 'function') {
        try { window.startGlobalLazyProgress(); } catch (e) {}
    }

    const executeRequest = (async () => {
        const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const timeoutMs = Number(requestOptions.timeoutMs) > 0 ? Number(requestOptions.timeoutMs) : 20000;
        const timeoutId = controller ? setTimeout(() => controller.abort(), timeoutMs) : null;
        if (controller) {
            options.signal = controller.signal;
        }
        try {
            const response = await fetch(`${API_BASE_URL}${endpoint}`, options);

            // Handle unauthorized
            if (response.status === 401 && !isAuthPage()) {
                invalidateApiCache();
                localStorage.removeItem('auth_token');
                localStorage.removeItem('user');
                window.location.href = 'login.html';
                return null;
            }

            const contentType = response.headers.get('content-type') || '';
            const result = contentType.includes('application/json')
                ? await response.json()
                : { success: response.ok, message: await response.text() };

            if (!response.ok) {
                throw new Error((result && result.message) || `API request failed (${response.status})`);
            }

            if (isReadMethod && cacheKey) {
                __apiGetCache.set(cacheKey, { ts: Date.now(), data: result });
                writeSessionApiCache(cacheKey, result);
                if (__apiGetCache.size > 80) {
                    const firstKey = __apiGetCache.keys().next().value;
                    __apiGetCache.delete(firstKey);
                }
            } else if (!isReadMethod) {
                // Any mutation invalidates cached GET responses across all pages so UI stays live
                invalidateApiCache();
                if (typeof window.recordApiMutationNotification === 'function') {
                    try { window.recordApiMutationNotification(endpoint, upperMethod, data, result); } catch (e) {}
                }
            }

            return result;
        } catch (error) {
            if (error && error.name === 'AbortError') {
                throw new Error('Request timed out. Please check your connection and try again.');
            }
            console.error('API Error:', error);
            throw error;
        } finally {
            if (timeoutId) clearTimeout(timeoutId);
            if (isReadMethod && cacheKey) {
                __apiInFlightGets.delete(cacheKey);
            }
            if (typeof window.finishGlobalLazyProgress === 'function') {
                try { window.finishGlobalLazyProgress(); } catch (e) {}
            }
        }
    })();

    if (isReadMethod && cacheKey) {
        __apiInFlightGets.set(cacheKey, executeRequest);
    }

    return executeRequest;
}

// Logout (revokes active Sanctum token on server before clearing local state)
async function logout() {
    const token = localStorage.getItem('auth_token');
    if (token && !token.startsWith('katok_workstation_token_')) {
        try {
            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), 1500);
            await fetch(`${API_BASE_URL}/logout`, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Authorization': `Bearer ${token}`
                },
                signal: controller.signal,
                keepalive: true
            });
            clearTimeout(timer);
        } catch (e) {
            // Proceed with local logout even if network is unreachable
        }
    }
    invalidateApiCache();
    localStorage.removeItem('auth_token');
    localStorage.removeItem('user');
    window.location.href = 'login.html';
}

// Get the current user's role slug, e.g. "super_admin" or "admin".
function getUserRole() {
    const userStr = localStorage.getItem('user');
    if (!userStr) return null;
    try {
        const user = JSON.parse(userStr);
        if (Array.isArray(user.roles) && user.roles.length > 0) {
            const first = user.roles[0];
            return typeof first === 'string' ? first : (first && first.name) || null;
        }
        return user.role || null;
    } catch (e) {
        return null;
    }
}

// There are 2 roles on the web dashboard: Super Admin (CLENRO Central)
// and Admin (Barangay Admin — Field Operations).
function getRoleDisplayName(role) {
    if (role === 'super_admin') return 'Super Admin';
    if (role === 'admin' || role === 'barangay_admin') return 'Barangay Admin';
    return role || 'User';
}

// Where each role should land after logging in / when visiting "home".
function getHomePage(role) {
    const resolvedRole = role || getUserRole();
    const isSuper = resolvedRole === 'super_admin';
    try {
        const raw = localStorage.getItem(getScopedStorageKey('clenro_personal_preferences_v1'));
        if (raw) {
            const prefs = JSON.parse(raw);
            const candidate = String((prefs && prefs.defaultModule) || '').trim();
            if (candidate && candidate.endsWith('.html')) {
                const slug = candidate.replace(/\.html$/i, '').toLowerCase();
                if (isSuper || !SUPER_ADMIN_ONLY_PAGES.has(slug)) {
                    return candidate;
                }
            }
        }
    } catch (e) {}
    return isSuper ? 'analytics.html' : 'barangay-overview.html';
}

function loadSidebar() {
    const token = localStorage.getItem('auth_token');
    const userStr = localStorage.getItem('user');
    let user = null;
    if (userStr) {
        try { user = JSON.parse(userStr); } catch (e) { user = null; }
    }
    if (!token || !user) {
        if (!isAuthPage()) {
            window.location.href = 'login.html';
        }
        return;
    }
    // Apply only the current user/role's scoped profile overrides (never cross-contaminating roles)
    const scopedOverrides = getScopedProfileOverrides(user);
    if (scopedOverrides) {
        if (scopedOverrides.name) user.name = scopedOverrides.name;
        if (scopedOverrides.email) user.email = scopedOverrides.email;
        if (scopedOverrides.department) user.department = scopedOverrides.department;
    }
    const role = getUserRole() || user.role;
    const isSuperAdmin = role === 'super_admin';
    const roleLabel = getRoleDisplayName(role);
    applyStoredTheme();

    // SVG icon helper
    const icon = (path, extra = '') => `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;" ${extra}>${path}</svg>`;

    // Unified Flat Sidebar Navigation (Super Admin vs Barangay Admin)
    let links = '';

    if (isSuperAdmin) {
        links = `
            <a href="analytics.html" class="nav-link" id="nav-analytics">${icon('<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>')}Dashboard Analytics</a>
            <a href="trucks.html" class="nav-link" id="nav-trucks">${icon('<rect x="1" y="3" width="15" height="13" rx="2"/><path d="M16 8h4l3 3v5h-7V8z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/>')}Monitor Truck</a>
            <a href="schedule.html" class="nav-link" id="nav-schedule">${icon('<rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>')}Collection Schedule</a>
            <a href="barangays.html" class="nav-link" id="nav-barangays">${icon('<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>')}Barangays &amp; Zones</a>
            <a href="contractors.html" class="nav-link" id="nav-contractors">${icon('<path d="M20 7H4a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2z"/><path d="M16 3H8a2 2 0 0 0-2 2v2h12V5a2 2 0 0 0-2-2z"/>')}Contractor Fleets</a>
            <a href="vendors.html" class="nav-link" id="nav-vendors">${icon('<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>')}Vendors &amp; Stalls</a>
            <a href="inspections.html" class="nav-link" id="nav-inspections">${icon('<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>')}Market Compliance</a>
            <a href="reports.html" class="nav-link" id="nav-reports">${icon('<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/>')}Reports &amp; Issues</a>
            <a href="clenro-reports.html" class="nav-link" id="nav-clenro">${icon('<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>')}CLENRO Historical Data</a>
            <a href="users.html" class="nav-link" id="nav-users">${icon('<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>')}User Management</a>
            <a href="archives.html" class="nav-link" id="nav-archives">${icon('<path d="M21 8v13H3V8"/><path d="M1 3h22v5H1z"/><path d="M10 12h4"/>')}Records &amp; Archives</a>
            <a href="activity-logs.html" class="nav-link" id="nav-activity-logs">${icon('<path d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>')}Activity Logs</a>
        `;
    } else {
        links = `
            <a href="barangay-overview.html" class="nav-link" id="nav-overview">${icon('<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>')}Barangay Overview</a>
            <a href="trucks.html" class="nav-link" id="nav-trucks">${icon('<rect x="1" y="3" width="15" height="13" rx="2"/><path d="M16 8h4l3 3v5h-7V8z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/>')}Monitor Truck</a>
            <a href="schedule.html" class="nav-link" id="nav-schedule">${icon('<rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>')}Collection Schedule</a>
            <a href="barangays.html" class="nav-link" id="nav-barangays">${icon('<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>')}Barangays &amp; Zones</a>
            <a href="residents.html" class="nav-link" id="nav-residents">${icon('<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>')}Resident Accounts</a>
            <a href="reports.html" class="nav-link" id="nav-reports">${icon('<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/>')}Reports &amp; Issues</a>
            <a href="attendance.html" class="nav-link" id="nav-attendance">${icon('<polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>')}Attendance Roster</a>
            <a href="users.html" class="nav-link" id="nav-users">${icon('<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>')}User Management</a>
            <a href="archives.html" class="nav-link" id="nav-archives">${icon('<path d="M21 8v13H3V8"/><path d="M1 3h22v5H1z"/><path d="M10 12h4"/>')}Records &amp; Archives</a>
        `;
    }

    const navContainer = document.getElementById('sidebar-nav');
    if (navContainer) {
        navContainer.innerHTML = links;
        
        // Highlight active link (match nested sub-module links first so Market Vendors opens only on its own pages)
        const pageName = window.location.pathname.split('/').pop() || 'index.html';
        const pageWithExt = pageName.endsWith('.html') ? pageName : (pageName ? `${pageName}.html` : 'index.html');
        const pageWithoutExt = pageName.replace(/\.html$/, '');
        const activeSublink = navContainer.querySelector(
            `.nav-sublink[href="${pageWithExt}"], .nav-sublink[href="${pageWithoutExt}"], .nav-sublink[href="${pageName}"]`
        );
        const activeLink = activeSublink || navContainer.querySelector(
            `.nav-link[href="${pageWithExt}"], .nav-link[href="${pageWithoutExt}"], .nav-link[href="${pageName}"]`
        );

        if (activeLink) {
            activeLink.classList.add('active');
        }
    }

    // Header branding with integrated navigation toggle button (3-bar Hamburger Logo)
    const HAMBURGER_ICON_SVG = `
        <svg class="sidebar-toggle-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">
            <line x1="4.5" y1="6.75" x2="19.5" y2="6.75"></line>
            <line x1="4.5" y1="12" x2="19.5" y2="12"></line>
            <line x1="4.5" y1="17.25" x2="19.5" y2="17.25"></line>
        </svg>
    `;

    const sidebarHeader = document.querySelector('.sidebar-header');
    if (sidebarHeader) {
        sidebarHeader.innerHTML = `
            <div class="sidebar-header-row">
                <div class="sidebar-brand-group">
                    <div class="brand-wordmark">
                        <span class="brand-katok">Katok</span><span class="brand-kalinisan">Kalinis</span>
                    </div>
                    <div class="brand-tagline">Katok. Linis. Gaan ang Buhay.</div>
                </div>
                <button type="button" class="sidebar-toggle-btn-inside" id="sidebar-toggle-btn-inside" title="Toggle navigation menu (Ctrl+B)" aria-label="Toggle navigation">
                    ${HAMBURGER_ICON_SVG}
                </button>
            </div>
        `;
    }

    // Keep administrator role in one place only (the top bar account button)
    const roleContainer = document.getElementById('sidebar-role');
    if (roleContainer) {
        roleContainer.innerHTML = '';
        roleContainer.hidden = true;
    }

    // Single Top Bar Account Button & Popup Menu (Profile + Role in one place)
    const userNameEl = document.getElementById('topbar-user');
    if (userNameEl) {
        const initials = (user.name || 'Admin')
            .split(' ')
            .filter(Boolean)
            .slice(0, 2)
            .map(n => n[0].toUpperCase())
            .join('') || 'CL';
        const effectiveAvatar = getEffectiveUserAvatar(user);
        const avatarImg = effectiveAvatar
            ? `<img src="${escapeHtml(effectiveAvatar)}" class="profile-avatar-img" alt="" data-fallback="${escapeHtml(initials)}" onerror="this.onerror=null; var fb=this.getAttribute('data-fallback')||'CL'; this.parentElement.textContent=fb;">`
            : escapeHtml(initials);
        const isDark = getStoredThemeMode() === 'dark';

        userNameEl.innerHTML = `
            <div class="account-menu-wrap" id="account-menu-wrap">
                <button
                    type="button"
                    id="account-menu-trigger"
                    class="topbar-user-cluster"
                    aria-haspopup="menu"
                    aria-expanded="false"
                    commandfor="account-menu-popover"
                    command="toggle-popover"
                >
                    <span class="topbar-avatar-small" aria-hidden="true">${avatarImg}</span>
                    <span class="topbar-user-text">
                        <span class="topbar-greeting-name">${escapeHtml(user.name || 'CLENRO Officer')}</span>
                        <span class="topbar-greeting-role">${escapeHtml(roleLabel)}</span>
                    </span>
                    <svg class="account-menu-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m6 9 6 6 6-6"/>
                    </svg>
                </button>
                <div id="account-menu-popover" class="account-menu-popover" popover="auto">
                    <div class="account-menu-list" id="account-menu-list" focusgroup="menu nomemory" aria-labelledby="account-menu-trigger">
                        <a href="settings.html" class="account-menu-item">
                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                            <span>Settings</span>
                        </a>
                        <button type="button" id="account-theme-toggle" class="account-menu-item account-menu-checkbox" role="menuitemcheckbox" aria-checked="${isDark ? 'true' : 'false'}">
                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>
                            <span>Dark Mode</span>
                            <span class="account-menu-hint" id="account-theme-status" aria-hidden="true">${isDark ? 'On' : 'Off'}</span>
                        </button>
                        <button type="button" class="account-menu-item" data-account-action="help-safety">
                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
                            <span>Help and Safety</span>
                        </button>
                        <button type="button" class="account-menu-item" data-account-action="switch-accounts">
                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
                            <span>Switch Accounts</span>
                        </button>
                        <hr class="account-menu-separator">
                        <button type="button" class="account-menu-item account-menu-item-logout" data-account-action="logout">
                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg>
                            <span>Logout</span>
                        </button>
                    </div>
                </div>
            </div>
        `;
        initAccountMenu();
    }

    // Initialize Global Topbar Notification Bell connected to all modules
    if (typeof initGlobalNotificationBell === 'function') {
        initGlobalNotificationBell();
    }

    // Remove sidebar decorative tree motif and duplicate sidebar profile card/popup
    const existingMotif = document.getElementById('sidebar-tree-motif');
    if (existingMotif) existingMotif.remove();
    const footerContainer = document.querySelector('.sidebar-footer');
    if (footerContainer) {
        footerContainer.innerHTML = '';
        footerContainer.hidden = true;
    }

    // Initialize Mobile Responsive Navigation Drawer & Table Wrappers
    initResponsiveLayout();
}

function initResponsiveLayout() {
    const layout = document.querySelector('.dashboard-layout');
    const sidebar = document.querySelector('.sidebar');
    const topbar = document.querySelector('.topbar');
    if (!layout || !sidebar || !topbar) return;

    const RESPONSIVE_BREAKPOINT = 1200;
    const HAMBURGER_SVG = `
        <svg class="sidebar-toggle-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">
            <line x1="4.5" y1="6.75" x2="19.5" y2="6.75"></line>
            <line x1="4.5" y1="12" x2="19.5" y2="12"></line>
            <line x1="4.5" y1="17.25" x2="19.5" y2="17.25"></line>
        </svg>
    `;

    // 1. Off-canvas Backdrop Overlay
    let backdrop = document.getElementById('sidebar-backdrop');
    if (!backdrop) {
        backdrop = document.createElement('div');
        backdrop.id = 'sidebar-backdrop';
        backdrop.className = 'sidebar-backdrop';
        backdrop.setAttribute('aria-hidden', 'true');
        layout.appendChild(backdrop);
    }

    // 2. Navigation Toggle Button INSIDE Sidebar Header
    const insideToggleBtn = document.getElementById('sidebar-toggle-btn-inside');

    // Remove legacy floating button & legacy duplicate close button if present
    const oldFloatBtn = document.getElementById('sidebar-expand-float-btn');
    if (oldFloatBtn) oldFloatBtn.remove();
    const oldCloseBtn = document.getElementById('sidebar-close-btn');
    if (oldCloseBtn) oldCloseBtn.remove();

    // 3. Universal Topbar Left Hamburger Button (Always present in DOM so live resizing / DevTools works seamlessly)
    let mobileToggleBtn = document.getElementById('mobile-nav-toggle');
    if (!mobileToggleBtn) {
        mobileToggleBtn = document.createElement('button');
        mobileToggleBtn.id = 'mobile-nav-toggle';
        mobileToggleBtn.className = 'mobile-nav-toggle nav-toggle-btn';
        mobileToggleBtn.type = 'button';
        mobileToggleBtn.setAttribute('aria-label', 'Toggle navigation menu');
        mobileToggleBtn.setAttribute('title', 'Toggle navigation menu (Ctrl+B)');
        mobileToggleBtn.innerHTML = HAMBURGER_SVG;

        let leftGroup = topbar.querySelector('.topbar-left');
        const heading = topbar.querySelector('h2, .topbar-title');
        if (!leftGroup) {
            leftGroup = document.createElement('div');
            leftGroup.className = 'topbar-left';
            leftGroup.style.display = 'flex';
            leftGroup.style.alignItems = 'center';
            leftGroup.style.gap = '12px';
            if (heading) {
                topbar.insertBefore(leftGroup, heading);
                leftGroup.appendChild(mobileToggleBtn);
                leftGroup.appendChild(heading);
            } else {
                topbar.insertBefore(leftGroup, topbar.firstChild);
                leftGroup.appendChild(mobileToggleBtn);
            }
        } else if (!leftGroup.contains(mobileToggleBtn)) {
            leftGroup.insertBefore(mobileToggleBtn, leftGroup.firstChild);
        }
    } else {
        mobileToggleBtn.innerHTML = HAMBURGER_SVG;
    }

    function updateToggleUI(isCollapsed) {
        const isResponsive = window.innerWidth <= RESPONSIVE_BREAKPOINT;
        const isOpen = isResponsive ? sidebar.classList.contains('open') : !isCollapsed;

        if (insideToggleBtn) {
            insideToggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            insideToggleBtn.setAttribute('title', isOpen ? 'Hide Navigation (Ctrl+B)' : 'Show Navigation (Ctrl+B)');
        }
        if (mobileToggleBtn) {
            mobileToggleBtn.classList.toggle('active', isOpen);
            mobileToggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            mobileToggleBtn.setAttribute('title', isOpen ? 'Hide Navigation (Ctrl+B)' : 'Show Navigation (Ctrl+B)');
        }
    }

    function openDrawer() {
        sidebar.classList.add('open');
        backdrop.classList.add('active');
        document.body.classList.add('sidebar-open');
        updateToggleUI(false);
    }

    function closeDrawer() {
        sidebar.classList.remove('open');
        backdrop.classList.remove('active');
        document.body.classList.remove('sidebar-open');
        updateToggleUI(true);
    }

    function syncResponsiveMode() {
        if (window.innerWidth > RESPONSIVE_BREAKPOINT) {
            if (sidebar.classList.contains('open')) {
                sidebar.classList.remove('open');
                backdrop.classList.remove('active');
                document.body.classList.remove('sidebar-open');
            }
            const savedCollapsed = localStorage.getItem(getSideStorageKey('katok_sidebar_collapsed')) === 'true';
            layout.classList.toggle('sidebar-collapsed', savedCollapsed);
            updateToggleUI(savedCollapsed);
        } else {
            layout.classList.remove('sidebar-collapsed');
            updateToggleUI(!sidebar.classList.contains('open'));
        }
    }

    syncResponsiveMode();

    function toggleSidebarAction(e) {
        if (e) e.stopPropagation();
        if (window.innerWidth <= RESPONSIVE_BREAKPOINT) {
            // Responsive / DevTools / Tablet / Mobile drawer behavior (Pictures 2 & 3)
            if (sidebar.classList.contains('open')) {
                closeDrawer();
            } else {
                openDrawer();
            }
        } else {
            // Desktop collapse / expand behavior (Pictures 2 & 3)
            const isCollapsed = layout.classList.toggle('sidebar-collapsed');
            localStorage.setItem(getSideStorageKey('katok_sidebar_collapsed'), isCollapsed ? 'true' : 'false');
            updateToggleUI(isCollapsed);
        }
        // Trigger resize event so charts, maps, and canvas elements re-fit immediately
        window.dispatchEvent(new Event('resize'));
        setTimeout(() => {
            window.dispatchEvent(new Event('resize'));
        }, 300);
    }

    if (insideToggleBtn) {
        insideToggleBtn.onclick = toggleSidebarAction;
    }
    if (mobileToggleBtn) {
        mobileToggleBtn.onclick = toggleSidebarAction;
    }
    backdrop.onclick = closeDrawer;

    // Bind global keyboard & resize listeners only once
    if (!window._katokSidebarListenersBound) {
        window._katokSidebarListenersBound = true;

        document.addEventListener('keydown', (e) => {
            const currentSidebar = document.querySelector('.sidebar');
            if (!currentSidebar) return;
            if (e.key === 'Escape' && currentSidebar.classList.contains('open')) {
                closeDrawer();
            } else if ((e.key === '[' || e.key === 'b') && e.ctrlKey && !e.target.matches('input, textarea, select')) {
                e.preventDefault();
                toggleSidebarAction();
            }
        });

        window.addEventListener('resize', () => {
            syncResponsiveMode();
        });
    }

    // Close drawer when clicking a nav link on responsive viewports
    sidebar.querySelectorAll('.nav-link').forEach(link => {
        link.addEventListener('click', () => {
            if (window.innerWidth <= RESPONSIVE_BREAKPOINT) {
                closeDrawer();
            }
        });
    });

    // Auto-wrap tables in responsive scrollable container
    document.querySelectorAll('table').forEach(tbl => {
        if (!tbl.closest('.table-responsive') && !tbl.closest('.table-container')) {
            const wrap = document.createElement('div');
            wrap.className = 'table-responsive';
            tbl.parentNode.insertBefore(wrap, tbl);
            wrap.appendChild(tbl);
        }
    });
}

// Unified Topbar Account Menu (Popover + Focusgroup + Keyboard/Anchor Fallbacks)
let __accountMenuGlobalBound = false;
let __accountMenuPointerTrigger = false;
let __accountMenuEnterOnOpen = false;

function isAccountMenuOpen(menu) {
    if (!menu) return false;
    if (typeof menu.matches === 'function') {
        try {
            if (menu.matches(':popover-open')) return true;
        } catch (e) {}
    }
    return menu.classList.contains('is-open');
}

function positionAccountMenuFallback(trigger, menu) {
    if (!trigger || !menu) return;
    if (typeof CSS !== 'undefined' && typeof CSS.supports === 'function' && CSS.supports('position-area', 'block-end')) {
        menu.style.left = '';
        menu.style.top = '';
        return;
    }
    const rect = trigger.getBoundingClientRect();
    const menuRect = menu.getBoundingClientRect();
    const vw = window.innerWidth;
    const vh = window.innerHeight;
    const pad = 8;
    let left = rect.right - menuRect.width;
    if (left < pad) left = Math.max(pad, rect.left);
    if (left + menuRect.width > vw - pad) left = Math.max(pad, vw - menuRect.width - pad);
    let top = rect.bottom + 6;
    if (top + menuRect.height > vh - pad) {
        top = Math.max(pad, rect.top - menuRect.height - 6);
    }
    menu.style.left = `${Math.round(left)}px`;
    menu.style.top = `${Math.round(top)}px`;
}

function getAccountMenuItems(list) {
    if (!list) return [];
    return Array.from(list.querySelectorAll('a[href], button')).filter(
        el => !el.disabled && el.getAttribute('aria-disabled') !== 'true'
    );
}

function closeAccountMenu(restoreFocus = false) {
    const trigger = document.getElementById('account-menu-trigger');
    const menu = document.getElementById('account-menu-popover');
    if (!menu) return;
    const wasOpen = isAccountMenuOpen(menu);
    if (typeof menu.hidePopover === 'function') {
        try {
            if (menu.matches(':popover-open')) menu.hidePopover();
        } catch (e) {}
    }
    menu.classList.remove('is-open');
    if (trigger) {
        trigger.setAttribute('aria-expanded', 'false');
        if (restoreFocus && wasOpen) {
            trigger.focus({ preventScroll: true });
        }
    }
}
window.closeAccountMenu = closeAccountMenu;

function openAccountMenuFallback(trigger, menu) {
    if (!menu) return;
    const notifDropdown = document.getElementById('global-notif-dropdown');
    const bellBtn = document.getElementById('global-notif-bell-btn');
    if (notifDropdown) notifDropdown.classList.remove('open');
    if (bellBtn) {
        bellBtn.classList.remove('active');
        bellBtn.setAttribute('aria-expanded', 'false');
    }
    menu.classList.add('is-open');
    if (trigger) trigger.setAttribute('aria-expanded', 'true');
    positionAccountMenuFallback(trigger, menu);
    if (__accountMenuEnterOnOpen) {
        __accountMenuEnterOnOpen = false;
        const items = getAccountMenuItems(document.getElementById('account-menu-list'));
        if (items[0]) items[0].focus({ preventScroll: true });
    }
}

function initAccountMenu() {
    const trigger = document.getElementById('account-menu-trigger');
    const menu = document.getElementById('account-menu-popover');
    const list = document.getElementById('account-menu-list');
    if (!trigger || !menu || !list) return;

    const supportsPopover = Object.hasOwn(HTMLElement.prototype, 'popover');
    const supportsCommand = 'commandForElement' in HTMLButtonElement.prototype;
    const supportsFocusgroup = 'focusGroup' in HTMLElement.prototype;

    if (supportsPopover && !supportsCommand) {
        trigger.setAttribute('popovertarget', 'account-menu-popover');
        trigger.setAttribute('popovertargetaction', 'toggle');
    }

    // Only set explicit ARIA menu roles and arrow-key fallback when native focusgroup is unavailable
    if (!supportsFocusgroup) {
        list.setAttribute('role', 'menu');
        list.querySelectorAll('a[href]:not([role]), button:not([role])').forEach(item => {
            item.setAttribute('role', 'menuitem');
        });
        list.addEventListener('keydown', (event) => {
            if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
            const items = getAccountMenuItems(list);
            if (!items.length) return;
            const current = items.indexOf(document.activeElement);
            let next = 0;
            if (event.key === 'Home') next = 0;
            else if (event.key === 'End') next = items.length - 1;
            else if (current < 0) next = event.key === 'ArrowUp' ? items.length - 1 : 0;
            else next = (current + (event.key === 'ArrowUp' ? -1 : 1) + items.length) % items.length;
            event.preventDefault();
            event.stopImmediatePropagation();
            items[next].focus({ preventScroll: true });
        }, true);
    }

    // Track pointer vs keyboard trigger activation
    trigger.addEventListener('pointerdown', () => {
        __accountMenuPointerTrigger = true;
    });

    trigger.addEventListener('click', () => {
        const fromPointer = __accountMenuPointerTrigger;
        __accountMenuPointerTrigger = false;
        if (!fromPointer && !isAccountMenuOpen(menu)) {
            __accountMenuEnterOnOpen = true;
        }
        if (!supportsPopover) {
            if (isAccountMenuOpen(menu)) {
                closeAccountMenu(false);
            } else {
                openAccountMenuFallback(trigger, menu);
            }
        }
    });

    trigger.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            const items = getAccountMenuItems(list);
            if (isAccountMenuOpen(menu)) {
                const targetItem = e.key === 'ArrowUp' ? items[items.length - 1] : items[0];
                if (targetItem) targetItem.focus({ preventScroll: true });
            } else {
                __accountMenuEnterOnOpen = true;
                __accountMenuPointerTrigger = false;
                trigger.click();
            }
        }
    });

    if (supportsPopover) {
        menu.addEventListener('toggle', (e) => {
            const opened = e.newState === 'open';
            trigger.setAttribute('aria-expanded', opened ? 'true' : 'false');
            if (opened) {
                const notifDropdown = document.getElementById('global-notif-dropdown');
                const bellBtn = document.getElementById('global-notif-bell-btn');
                if (notifDropdown) notifDropdown.classList.remove('open');
                if (bellBtn) {
                    bellBtn.classList.remove('active');
                    bellBtn.setAttribute('aria-expanded', 'false');
                }
                positionAccountMenuFallback(trigger, menu);
                if (__accountMenuEnterOnOpen) {
                    __accountMenuEnterOnOpen = false;
                    const items = getAccountMenuItems(list);
                    if (items[0]) items[0].focus({ preventScroll: true });
                }
            } else {
                __accountMenuEnterOnOpen = false;
            }
        });
    }

    // Keyboard inside menu: Escape restores focus to trigger; Tab closes menu and lets focus leave; Space on checkbox keeps open
    menu.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            closeAccountMenu(true);
            return;
        }
        if (e.key === 'Tab') {
            closeAccountMenu(false);
            return;
        }
        const themeBtn = document.getElementById('account-theme-toggle');
        if (e.target === themeBtn && e.key === ' ') {
            e.preventDefault();
            toggleTheme();
            return;
        }
        if (e.target === themeBtn && e.key === 'Enter') {
            e.preventDefault();
            toggleTheme();
            setTimeout(() => closeAccountMenu(true), 180);
        }
    });

    // Item click actions
    list.addEventListener('click', (e) => {
        const themeBtn = e.target.closest('#account-theme-toggle');
        if (themeBtn) {
            toggleTheme();
            setTimeout(() => closeAccountMenu(false), 220);
            return;
        }
        const actionBtn = e.target.closest('[data-account-action]');
        if (!actionBtn) return;
        const action = actionBtn.getAttribute('data-account-action');
        closeAccountMenu(false);
        if (action === 'help-safety') {
            openGearModuleModal('help-safety', e);
        } else if (action === 'switch-accounts') {
            openGearModuleModal('switch-accounts', e);
        } else if (action === 'logout') {
            logout();
        }
    });

    // Global dismissal handlers bound once
    if (!__accountMenuGlobalBound) {
        __accountMenuGlobalBound = true;
        document.addEventListener('click', (e) => {
            const curWrap = document.getElementById('account-menu-wrap');
            const curMenu = document.getElementById('account-menu-popover');
            if (curMenu && isAccountMenuOpen(curMenu) && curWrap && !curWrap.contains(e.target)) {
                closeAccountMenu(false);
            }
        });
        document.addEventListener('focusin', (e) => {
            const curWrap = document.getElementById('account-menu-wrap');
            const curMenu = document.getElementById('account-menu-popover');
            if (curMenu && isAccountMenuOpen(curMenu) && curWrap && !curWrap.contains(e.target)) {
                closeAccountMenu(false);
            }
        });
        window.addEventListener('resize', () => {
            const curTrigger = document.getElementById('account-menu-trigger');
            const curMenu = document.getElementById('account-menu-popover');
            if (curTrigger && curMenu && isAccountMenuOpen(curMenu)) {
                positionAccountMenuFallback(curTrigger, curMenu);
            }
        });
    }
}

function toggleProfileMenu(event) {
    if (event) event.stopPropagation();
    const trigger = document.getElementById('account-menu-trigger');
    if (trigger) trigger.click();
}

function closeProfileMenu() {
    closeAccountMenu(false);
}

// Automatic Code Generator for Government/CLENRO entities
function generateAutoCode(prefix = 'EMP') {
    const year = new Date().getFullYear();
    const randNum = String(Math.floor(1000 + Math.random() * 9000));
    return `CLENRO-${prefix}-${year}-${randNum}`;
}

/*
|--------------------------------------------------------------------------
| REUSABLE PAGINATION CONTROLS
|--------------------------------------------------------------------------
*/
class PaginationControls {
    constructor(options = {}) {
        this.containerId = options.containerId || 'pagination-container';
        this.currentPage = options.currentPage || 1;
        this.rowsPerPage = options.rowsPerPage || 10;
        this.rowsPerPageOptions = options.rowsPerPageOptions || [10, 20, 50, 100];
        this.totalItems = options.totalItems || 0;
        this.itemLabel = options.itemLabel || 'users';
        this.onPageChange = options.onPageChange || (() => {});
        this.onRowsPerPageChange = options.onRowsPerPageChange || (() => {});
        this.render();
    }

    update({ currentPage, totalItems, rowsPerPage }) {
        if (currentPage !== undefined) this.currentPage = currentPage;
        if (totalItems !== undefined) this.totalItems = totalItems;
        if (rowsPerPage !== undefined) this.rowsPerPage = rowsPerPage;
        this.render();
    }

    getTotalPages() {
        return Math.max(1, Math.ceil(this.totalItems / this.rowsPerPage));
    }

    render() {
        const container = document.getElementById(this.containerId);
        if (!container) return;

        const totalPages = this.getTotalPages();
        if (this.currentPage > totalPages) this.currentPage = totalPages;

        const startItem = this.totalItems === 0 ? 0 : (this.currentPage - 1) * this.rowsPerPage + 1;
        const endItem = Math.min(this.currentPage * this.rowsPerPage, this.totalItems);

        // Build numeric page range (e.g. 1, 2, ..., 10)
        const pages = [];
        if (totalPages <= 7) {
            for (let i = 1; i <= totalPages; i++) pages.push(i);
        } else {
            pages.push(1);
            if (this.currentPage > 3) pages.push('...');
            const start = Math.max(2, this.currentPage - 1);
            const end = Math.min(totalPages - 1, this.currentPage + 1);
            for (let i = start; i <= end; i++) {
                if (!pages.includes(i)) pages.push(i);
            }
            if (this.currentPage < totalPages - 2) pages.push('...');
            if (!pages.includes(totalPages)) pages.push(totalPages);
        }

        const optionsHtml = this.rowsPerPageOptions.map(opt =>
            `<option value="${opt}" ${opt === this.rowsPerPage ? 'selected' : ''}>${opt}</option>`
        ).join('');

        const desktopButtonsHtml = pages.map(p => {
            if (p === '...') return `<span class="page-ellipsis">&hellip;</span>`;
            return `<button type="button" class="page-btn ${p === this.currentPage ? 'active' : ''}" data-page="${p}">${p}</button>`;
        }).join('');

        container.innerHTML = `
            <div class="pagination-left">
                <span class="pagination-summary">
                    ${this.totalItems > 0 ? `Showing <strong>${startItem}–${endItem}</strong> of <strong>${this.totalItems}</strong> ${this.itemLabel}` : `No ${this.itemLabel} to display`}
                </span>
                <div class="rows-per-page-wrap">
                    <label for="rows-per-page-select">Rows per page:</label>
                    <select id="rows-per-page-select" class="rows-per-page-select">
                        ${optionsHtml}
                    </select>
                </div>
            </div>
            <div class="pagination-controls">
                <button type="button" class="page-btn prev-btn" ${this.currentPage <= 1 ? 'disabled' : ''} title="Previous Page" aria-label="Previous Page">&laquo; Prev</button>
                <div class="pagination-pages-desktop">
                    ${desktopButtonsHtml}
                </div>
                <div class="pagination-pages-mobile">
                    Page ${this.currentPage} of ${totalPages}
                </div>
                <button type="button" class="page-btn next-btn" ${this.currentPage >= totalPages ? 'disabled' : ''} title="Next Page" aria-label="Next Page">Next &raquo;</button>
            </div>
        `;

        // Event listeners
        const prevBtn = container.querySelector('.prev-btn');
        if (prevBtn) {
            prevBtn.onclick = () => {
                if (this.currentPage > 1) {
                    this.currentPage--;
                    this.onPageChange(this.currentPage);
                }
            };
        }

        const nextBtn = container.querySelector('.next-btn');
        if (nextBtn) {
            nextBtn.onclick = () => {
                if (this.currentPage < totalPages) {
                    this.currentPage++;
                    this.onPageChange(this.currentPage);
                }
            };
        }

        container.querySelectorAll('.pagination-pages-desktop button[data-page]').forEach(btn => {
            btn.onclick = () => {
                const targetPage = parseInt(btn.getAttribute('data-page'), 10);
                if (targetPage !== this.currentPage) {
                    this.currentPage = targetPage;
                    this.onPageChange(this.currentPage);
                }
            };
        });

        const rowsSelect = container.querySelector('#rows-per-page-select');
        if (rowsSelect) {
            rowsSelect.onchange = (e) => {
                const newRows = parseInt(e.target.value, 10);
                this.rowsPerPage = newRows;
                this.currentPage = 1;
                this.onRowsPerPageChange(newRows);
            };
        }
    }
}
window.PaginationControls = PaginationControls;

/*
|--------------------------------------------------------------------------
| STANDARD REAL-TIME & NORMAL TIME FORMATTERS (12-Hour AM/PM)
|--------------------------------------------------------------------------
*/
function formatStandardTime(timeStr) {
    if (!timeStr || timeStr === '-' || timeStr === 'null') return '-';
    // Handle ISO date strings (e.g. 2026-10-21T03:55:26.000000Z)
    if (typeof timeStr === 'string' && timeStr.includes('T')) {
        const d = new Date(timeStr);
        if (!isNaN(d.getTime())) {
            return d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', hour12: true });
        }
    }
    // Handle time strings (e.g. "17:02:05", "17:02", "09:16")
    const parts = String(timeStr).trim().split(':');
    if (parts.length >= 2) {
        let hour = parseInt(parts[0], 10);
        const minute = parts[1].substring(0, 2);
        if (isNaN(hour)) return timeStr;
        const ampm = hour >= 12 ? 'PM' : 'AM';
        hour = hour % 12 || 12;
        return `${hour}:${minute} ${ampm}`;
    }
    return timeStr;
}
window.formatStandardTime = formatStandardTime;

function formatStandardDate(dateStr) {
    if (!dateStr || dateStr === '-' || dateStr === 'null') return '-';
    const cleanStr = String(dateStr).trim().substring(0, 10);
    const parts = cleanStr.split('-');
    if (parts.length === 3) {
        const year = parseInt(parts[0], 10);
        const month = parseInt(parts[1], 10) - 1;
        const day = parseInt(parts[2], 10);
        const d = new Date(year, month, day);
        if (!isNaN(d.getTime())) {
            return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
        }
    }
    const d = new Date(dateStr);
    if (!isNaN(d.getTime())) {
        return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    }
    return dateStr;
}
window.formatStandardDate = formatStandardDate;

function initRealtimeClock(elementId) {
    const el = document.getElementById(elementId);
    if (!el) return;
    function tick() {
        const now = new Date();
        const datePart = now.toLocaleDateString('en-US', {
            weekday: 'short',
            month: 'short',
            day: 'numeric',
            year: 'numeric'
        });
        const timePart = now.toLocaleTimeString('en-US', {
            hour: 'numeric',
            minute: '2-digit',
            second: '2-digit',
            hour12: true
        });
        el.textContent = `${datePart} • ${timePart}`;
    }
    tick();
    setInterval(tick, 1000);
}
window.initRealtimeClock = initRealtimeClock;

// Global capture-phase double-submit guard across all web forms
document.addEventListener('submit', (e) => {
    const form = e.target;
    if (!form || form.tagName !== 'FORM') return;
    if (form.dataset.submitting === 'true') {
        e.preventDefault();
        e.stopImmediatePropagation();
        return;
    }
    form.dataset.submitting = 'true';
    const submitBtns = Array.from(form.querySelectorAll('button[type="submit"], input[type="submit"]'));
    submitBtns.forEach((btn) => { btn.disabled = true; });
    setTimeout(() => {
        delete form.dataset.submitting;
        submitBtns.forEach((btn) => { btn.disabled = false; });
    }, 2000);
}, true);

// ==============================================================================
// GLOBAL TOAST NOTIFICATION COMPONENT & WINDOW.ALERT DEPRECATION
// ==============================================================================
function showToast(message, type = 'success', duration = 4000) {
    let container = document.getElementById('toast-container');
    if (!container) {
        container = document.createElement('div');
        container.id = 'toast-container';
        container.className = 'toast-container';
        container.setAttribute('aria-live', 'polite');
        container.setAttribute('aria-atomic', 'true');
        document.body.appendChild(container);
    }

    const toast = document.createElement('div');
    toast.className = `toast toast-${type}`;
    toast.setAttribute('role', type === 'error' ? 'alert' : 'status');

    let iconSvg = '';
    if (type === 'success') {
        iconSvg = `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>`;
    } else if (type === 'error') {
        iconSvg = `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>`;
    } else {
        iconSvg = `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>`;
    }

    toast.innerHTML = `
        <span class="toast-icon">${iconSvg}</span>
        <div class="toast-message">${escapeHtml(message)}</div>
        <button type="button" class="toast-close-btn" aria-label="Close notification">&times;</button>
    `;

    const closeBtn = toast.querySelector('.toast-close-btn');
    function dismiss() {
        if (toast.classList.contains('toast-closing')) return;
        toast.classList.add('toast-closing');
        setTimeout(() => {
            if (toast.parentNode) toast.parentNode.removeChild(toast);
        }, 260);
    }

    closeBtn.onclick = dismiss;

    if (duration > 0) {
        setTimeout(dismiss, duration);
    }

    container.appendChild(toast);

    // Automatically mirror significant module actions into the Global Notification Bell
    if (typeof window.captureToastIntoNotifications === 'function') {
        try { window.captureToastIntoNotifications(message, type); } catch (e) {}
    }
}

window.showToast = showToast;

// Completely deprecate window.alert by routing all alerts to in-app toast
window.alert = function(msg) {
    window.showToast(msg, 'info', 4000);
};

/*
|--------------------------------------------------------------------------
| GLOBAL TOPBAR NOTIFICATION BELL & CROSS-MODULE NOTIFICATION ENGINE
|--------------------------------------------------------------------------
| Connected to ALL modules:
|  - Dashboard Analytics & SLA Command (analytics.html)
|  - Monitor Truck & Mobile Live GPS (trucks.html)
|  - Reports & Issues (reports.html)
|  - CLENRO Historical Data & DSS (clenro-reports.html)
|  - Collection Schedule (schedule.html)
|  - User, Field Workforce & Attendance Management (users.html)
|  - Activity Logs (activity-logs.html)
*/
const GLOBAL_NOTIF_STORAGE_KEY = 'clenro_global_notifications_v1';
const GLOBAL_NOTIF_READ_IDS_KEY = 'clenro_global_notif_read_ids_v1';
const GLOBAL_NOTIF_PREFS_KEY = 'clenro_global_notif_prefs_v1';

let globalNotifFilter = 'all';
let globalNotifExpandedAll = false;
let globalNotifSyncTimer = null;

function formatNotifTimestamp(isoOrDate) {
    let d = isoOrDate ? new Date(isoOrDate) : new Date();
    if (isNaN(d.getTime())) d = new Date();
    const datePart = d.toLocaleDateString('en-US', {
        month: 'short',
        day: 'numeric',
        year: 'numeric'
    });
    const timePart = d.toLocaleTimeString('en-US', {
        hour: 'numeric',
        minute: '2-digit',
        hour12: true
    });
    return `${datePart} | ${timePart}`;
}

function getNotifReadSet() {
    try {
        const raw = localStorage.getItem(getSideStorageKey(GLOBAL_NOTIF_READ_IDS_KEY));
        return new Set(raw ? JSON.parse(raw) : []);
    } catch (e) {
        return new Set();
    }
}

function saveNotifReadSet(readSet) {
    try {
        localStorage.setItem(getSideStorageKey(GLOBAL_NOTIF_READ_IDS_KEY), JSON.stringify(Array.from(readSet)));
    } catch (e) {}
}

function getNotifPrefs() {
    try {
        const raw = localStorage.getItem(getSideStorageKey(GLOBAL_NOTIF_PREFS_KEY));
        return Object.assign({ liveSync: true, soundBadge: true, showAllModules: true }, raw ? JSON.parse(raw) : {});
    } catch (e) {
        return { liveSync: true, soundBadge: true, showAllModules: true };
    }
}

function saveNotifPrefs(prefs) {
    try {
        localStorage.setItem(getSideStorageKey(GLOBAL_NOTIF_PREFS_KEY), JSON.stringify(prefs));
    } catch (e) {}
}

function detectCurrentModuleMeta() {
    const path = (window.location.pathname || '').toLowerCase();
    if (path.includes('trucks')) return { moduleKey: 'trucks', moduleLabel: 'Monitor Truck', link: 'trucks.html', avatarText: 'MT', avatarClass: 'mod-trucks', badgeEmoji: '🚛' };
    if (path.includes('reports') && !path.includes('clenro-reports')) return { moduleKey: 'reports', moduleLabel: 'Reports & Issues', link: 'reports.html', avatarText: 'RI', avatarClass: 'mod-reports', badgeEmoji: '📋' };
    if (path.includes('clenro-reports')) return { moduleKey: 'dss', moduleLabel: 'CLENRO Historical Data', link: 'clenro-reports.html', avatarText: 'HD', avatarClass: 'mod-dss', badgeEmoji: '🛡️' };
    if (path.includes('schedule')) return { moduleKey: 'schedule', moduleLabel: 'Collection Schedule', link: 'schedule.html', avatarText: 'CS', avatarClass: 'mod-schedule', badgeEmoji: '📅' };
    if (path.includes('residents')) return { moduleKey: 'users', moduleLabel: 'Resident Accounts', link: 'residents.html', avatarText: 'RA', avatarClass: 'mod-users', badgeEmoji: '👤' };
    if (path.includes('users')) return { moduleKey: 'users', moduleLabel: 'User & Workforce Management', link: 'users.html', avatarText: 'UM', avatarClass: 'mod-users', badgeEmoji: '👥' };
    if (path.includes('archives')) return { moduleKey: 'archives', moduleLabel: 'Records & Archives', link: 'archives.html', avatarText: 'RC', avatarClass: 'mod-dss', badgeEmoji: '🗄️' };
    if (path.includes('activity-logs')) return { moduleKey: 'analytics', moduleLabel: 'Activity Logs', link: 'activity-logs.html', avatarText: 'AL', avatarClass: 'mod-analytics', badgeEmoji: '🕒' };
    if (path.includes('settings')) return { moduleKey: 'settings', moduleLabel: 'Settings & Preferences', link: 'settings.html', avatarText: 'SP', avatarClass: 'mod-users', badgeEmoji: '⚙️' };
    if (path.includes('barangay-overview')) return { moduleKey: 'analytics', moduleLabel: 'Barangay Overview', link: 'barangay-overview.html', avatarText: 'BO', avatarClass: 'mod-analytics', badgeEmoji: '📍' };
    return { moduleKey: 'analytics', moduleLabel: 'Dashboard Analytics', link: 'analytics.html', avatarText: 'DA', avatarClass: 'mod-analytics', badgeEmoji: '📊' };
}

function getBaselineModuleNotifications() {
    const now = Date.now();
    const items = [];

    // Helper to safely extract a clean string from any value (preventing [object Object])
    const resolveSectorString = (val, fallback = 'Poblacion Corridor') => {
        if (!val) return fallback;
        if (typeof val === 'object') {
            return val.name || val.barangay_name || val.sector_name || val.sector || val.title || fallback;
        }
        const str = String(val).trim();
        if (!str || str === '[object Object]' || str.includes('[object Object]')) {
            return fallback;
        }
        return str;
    };

    // Also pull live localStorage events from all modules so custom actions persist across pages
    try {
        const pickupLogs = JSON.parse(localStorage.getItem('clenro_custom_pickup_logs') || '[]');
        pickupLogs.slice(0, 4).forEach((log, idx) => {
            const sectorName = resolveSectorString(log.barangay || log.sector || log.location_zone, 'Poblacion Corridor');
            items.unshift({
                id: `notif-pickup-${log.id || idx}-${log.truck_code || 'KAL'}`,
                moduleKey: 'trucks',
                moduleLabel: 'Monitor Truck',
                actor: `Truck ${log.truck_code || 'KAL-104'}`,
                handle: `@${String(log.driver_name || 'Driver').replace(/\s+/g, '_')}`,
                actionText: `recorded ${log.weight_tons || log.tons || '4.2'} tons waste pickup in ${sectorName}.`,
                timestamp: log.created_at || new Date(now - (idx + 1) * 60000).toISOString(),
                link: 'trucks.html',
                avatarText: String(log.truck_code || 'TK').slice(-2),
                avatarClass: 'mod-trucks',
                badgeEmoji: '⚖️'
            });
        });
    } catch (e) {}

    try {
        const dssApplied = JSON.parse(localStorage.getItem('clenro_dss_applied_decisions') || '[]');
        dssApplied.slice(0, 4).forEach((dec, idx) => {
            const actorLabel = resolveSectorString(dec.barangay || dec.sector, 'CLENRO Command');
            items.unshift({
                id: `notif-dss-dec-${dec.id || idx}`,
                moduleKey: 'dss',
                moduleLabel: 'CLENRO Historical Data',
                actor: actorLabel,
                handle: '@DSS_Applied',
                actionText: `applied DSS action: ${dec.action || dec.recommendation || 'Dispatched supplemental compactor unit'}.`,
                timestamp: dec.applied_at || dec.timestamp || new Date(now - (idx + 2) * 90000).toISOString(),
                link: 'clenro-reports.html',
                avatarText: 'DS',
                avatarClass: 'mod-dss',
                badgeEmoji: '⚡'
            });
        });
    } catch (e) {}

    try {
        const dssSchedules = JSON.parse(localStorage.getItem('clenro_dss_schedules') || '[]');
        dssSchedules.slice(0, 3).forEach((sched, idx) => {
            const rawBrgy = sched.barangay_name || sched.barangay;
            const actorLabel = resolveSectorString(rawBrgy, 'Barangay Corridor');
            const truckHandle = typeof sched.truck === 'object' && sched.truck 
                ? (sched.truck.truck_code || sched.truck.code || sched.truck.plate_number) 
                : (sched.truck_code || sched.assigned_truck || 'KAL-104');
            items.unshift({
                id: `notif-sched-${sched.id || idx}`,
                moduleKey: 'schedule',
                moduleLabel: 'Collection Schedule',
                actor: actorLabel,
                handle: `@${String(truckHandle || 'KAL-104').replace(/\s+/g, '_')}`,
                actionText: `scheduled ${sched.shift || 'Morning'} collection run (${sched.collection_days || 'Daily'}).`,
                timestamp: sched.created_at || new Date(now - (idx + 3) * 120000).toISOString(),
                link: 'schedule.html',
                avatarText: 'SC',
                avatarClass: 'mod-schedule',
                badgeEmoji: '📅'
            });
        });
    } catch (e) {}

    return items;
}

function getStoredCustomNotifications() {
    try {
        const raw = localStorage.getItem(getSideStorageKey(GLOBAL_NOTIF_STORAGE_KEY));
        const parsed = raw ? JSON.parse(raw) : [];
        if (!Array.isArray(parsed)) return [];
        return parsed.map(item => {
            if (!item) return item;
            const sanitize = (val, fb = 'Barangay Corridor') => {
                if (!val) return fb;
                if (typeof val === 'object') return val.name || val.barangay_name || val.title || fb;
                const s = String(val).trim();
                return (!s || s === '[object Object]' || s.includes('[object Object]')) ? fb : s;
            };
            item.actor = sanitize(item.actor, item.moduleLabel || 'Barangay Corridor');
            item.handle = sanitize(item.handle, '@Dispatcher');
            item.actionText = sanitize(item.actionText, 'updated scheduled collection run.');
            return item;
        });
    } catch (e) {
        return [];
    }
}

function saveStoredCustomNotifications(list) {
    try {
        localStorage.setItem(getSideStorageKey(GLOBAL_NOTIF_STORAGE_KEY), JSON.stringify(list.slice(0, 40)));
    } catch (e) {}
}

function getAllMergedNotifications() {
    const custom = getStoredCustomNotifications();
    const baseline = getBaselineModuleNotifications();
    const prefs = getNotifPrefs();
    const isSuper = getUserRole() === 'super_admin';
    const seen = new Set();
    const merged = [];

    [...custom, ...baseline].forEach(item => {
        if (!item || !item.id) return;
        if (seen.has(item.id)) return;
        const mk = String(item.moduleKey || '').toLowerCase();
        if (prefs.trucks === false && mk === 'trucks') return;
        if (prefs.reports === false && mk === 'reports') return;
        if (prefs.markets === false && (mk === 'vendors' || mk === 'schedule')) return;
        if (prefs.workforce === false && (mk === 'attendance' || mk === 'employees' || mk === 'dss')) return;
        if (!isSuper && item.link) {
            const linkSlug = String(item.link).replace(/\.html$/i, '').toLowerCase();
            if (SUPER_ADMIN_ONLY_PAGES.has(linkSlug)) {
                item = { ...item, link: 'barangay-overview.html' };
            }
        }
        seen.add(item.id);
        merged.push(item);
    });

    merged.sort((a, b) => new Date(b.timestamp || 0).getTime() - new Date(a.timestamp || 0).getTime());
    return merged;
}

function pushModuleNotification(notif = {}) {
    const modMeta = detectCurrentModuleMeta();
    const entry = {
        id: notif.id || `notif-${Date.now()}-${Math.random().toString(36).substring(2, 6)}`,
        moduleKey: notif.moduleKey || modMeta.moduleKey,
        moduleLabel: notif.moduleLabel || modMeta.moduleLabel,
        actor: notif.actor || modMeta.moduleLabel,
        handle: notif.handle || '@CLENRO_Live',
        actionText: notif.actionText || notif.message || 'updated module records.',
        timestamp: notif.timestamp || new Date().toISOString(),
        link: notif.link || modMeta.link,
        avatarText: notif.avatarText || modMeta.avatarText,
        avatarClass: notif.avatarClass || modMeta.avatarClass,
        badgeEmoji: notif.badgeEmoji || modMeta.badgeEmoji
    };

    const custom = getStoredCustomNotifications();
    // Prevent duplicate consecutive identical messages within 5 seconds
    if (custom.length > 0 && custom[0].actionText === entry.actionText && (Date.now() - new Date(custom[0].timestamp).getTime()) < 5000) {
        return;
    }

    custom.unshift(entry);
    saveStoredCustomNotifications(custom);
    renderGlobalNotifications(true);
}
window.pushModuleNotification = pushModuleNotification;

function captureToastIntoNotifications(message, type) {
    if (!message || typeof message !== 'string') return;
    const clean = message.trim();
    if (!clean) return;
    // Ignore notification dropdown's own toasts to avoid recursion
    if (clean.includes('notifications marked as read') || clean.includes('Notification feed synced')) return;

    const modMeta = detectCurrentModuleMeta();
    const userStr = localStorage.getItem('user');
    let actorName = modMeta.moduleLabel;
    let handleStr = `@${modMeta.moduleKey.toUpperCase()}`;
    if (userStr) {
        try {
            const u = JSON.parse(userStr);
            if (u && u.name) {
                handleStr = `@${String(u.name).replace(/\s+/g, '_')}`;
            }
        } catch (e) {}
    }

    pushModuleNotification({
        moduleKey: modMeta.moduleKey,
        moduleLabel: modMeta.moduleLabel,
        actor: actorName,
        handle: handleStr,
        actionText: clean,
        link: modMeta.link,
        avatarText: modMeta.avatarText,
        avatarClass: modMeta.avatarClass,
        badgeEmoji: type === 'error' ? '⚠️' : modMeta.badgeEmoji
    });
}
window.captureToastIntoNotifications = captureToastIntoNotifications;

function recordApiMutationNotification(endpoint, method, data, result) {
    if (!endpoint) return;
    const ep = String(endpoint).toLowerCase();
    // Skip login/logout or background location ping spam
    if (ep.includes('/login') || ep.includes('/logout') || ep.includes('/notifications')) return;

    let mod = detectCurrentModuleMeta();
    if (ep.includes('truck')) mod = { moduleKey: 'trucks', moduleLabel: 'Monitor Truck', link: 'trucks.html', avatarText: 'MT', avatarClass: 'mod-trucks', badgeEmoji: '🚛' };
    else if (ep.includes('report')) mod = { moduleKey: 'reports', moduleLabel: 'Reports & Issues', link: 'reports.html', avatarText: 'RI', avatarClass: 'mod-reports', badgeEmoji: '📋' };
    else if (ep.includes('schedule')) mod = { moduleKey: 'schedule', moduleLabel: 'Collection Schedule', link: 'schedule.html', avatarText: 'CS', avatarClass: 'mod-schedule', badgeEmoji: '📅' };
    else if (ep.includes('attendance')) mod = { moduleKey: 'attendance', moduleLabel: 'Attendance Roster', link: 'users.html?tab=attendance', avatarText: 'AR', avatarClass: 'mod-attendance', badgeEmoji: '✅' };
    else if (ep.includes('employee')) mod = { moduleKey: 'employees', moduleLabel: 'Field Employees', link: 'users.html?tab=employees', avatarText: 'FE', avatarClass: 'mod-employees', badgeEmoji: '👷' };
    else if (ep.includes('user')) mod = { moduleKey: 'users', moduleLabel: 'User Management', link: 'users.html', avatarText: 'UM', avatarClass: 'mod-users', badgeEmoji: '👤' };

    const verb = method === 'POST' ? 'created a new record in' : (method === 'DELETE' ? 'removed a record from' : 'updated a record in');
    const detail = (result && result.message) ? result.message : `${verb} ${mod.moduleLabel}.`;

    pushModuleNotification({
        moduleKey: mod.moduleKey,
        moduleLabel: mod.moduleLabel,
        actor: mod.moduleLabel,
        handle: `@${method}_Sync`,
        actionText: detail,
        link: mod.link,
        avatarText: mod.avatarText,
        avatarClass: mod.avatarClass,
        badgeEmoji: mod.badgeEmoji
    });
}
window.recordApiMutationNotification = recordApiMutationNotification;

let notifSyncInFlight = false;

async function syncAllModuleNotifications(silent = true) {
    const token = localStorage.getItem('auth_token');
    if (!token) {
        renderGlobalNotifications(false);
        return;
    }
    if (silent && document.hidden) return;
    if (notifSyncInFlight) return;
    notifSyncInFlight = true;

    try {
        // Lightweight authenticated notifications feed (deduplicated & zero redundant live-tracking call)
        const notifJson = await apiRequest('/notifications?limit=15', 'GET', null, { fresh: !silent }).catch(() => null);
        if (notifJson) {
            const rows = Array.isArray(notifJson.notifications)
                ? notifJson.notifications
                : (Array.isArray(notifJson.data) ? notifJson.data : (Array.isArray(notifJson) ? notifJson : []));
            if (rows.length > 0) {
                const custom = getStoredCustomNotifications();
                let changed = false;
                rows.slice(0, 5).forEach(r => {
                    const id = `api-notif-${r.id || r.created_at}`;
                    if (!custom.some(c => c.id === id)) {
                        custom.push({
                            id,
                            moduleKey: 'analytics',
                            moduleLabel: r.type || 'System Alert',
                            actor: r.title || 'CLENRO Command',
                            handle: '@System_API',
                            actionText: r.message || r.description || 'System notification received.',
                            timestamp: r.created_at || new Date().toISOString(),
                            link: getUserRole() === 'super_admin' ? 'activity-logs.html' : 'barangay-overview.html',
                            avatarText: 'CL',
                            avatarClass: 'mod-analytics',
                            badgeEmoji: '🔔'
                        });
                        changed = true;
                    }
                });
                if (changed) {
                    saveStoredCustomNotifications(custom);
                }
            }
        }
    } catch (e) {
    } finally {
        notifSyncInFlight = false;
    }

    renderGlobalNotifications(false);
    if (!silent) {
        showToast('Notification feed synced across all modules.', 'success', 2500);
    }
}
window.syncAllModuleNotifications = syncAllModuleNotifications;

function renderGlobalNotifications(ringBell = false) {
    const listEl = document.getElementById('gnotif-list');
    const badgeEl = document.getElementById('global-notif-badge');
    const bellBtn = document.getElementById('global-notif-bell-btn');
    if (!listEl) return;

    const readSet = getNotifReadSet();
    const allItems = getAllMergedNotifications();

    const unreadCount = allItems.filter(item => !readSet.has(item.id)).length;
    if (badgeEl) {
        if (unreadCount > 0) {
            badgeEl.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
            badgeEl.classList.remove('hidden');
        } else {
            badgeEl.textContent = '0';
            badgeEl.classList.add('hidden');
        }
    }

    if (ringBell && bellBtn) {
        bellBtn.classList.remove('bell-ringing');
        void bellBtn.offsetWidth;
        bellBtn.classList.add('bell-ringing');
    }

    const filtered = globalNotifFilter === 'all'
        ? allItems
        : allItems.filter(item => item.moduleKey === globalNotifFilter);

    const displayItems = globalNotifExpandedAll ? filtered : filtered.slice(0, 5);

    if (displayItems.length === 0) {
        listEl.innerHTML = `<div class="gnotif-empty">No notifications in this module filter yet.</div>`;
        return;
    }

    const cardsHtml = displayItems.map(item => {
        const isRead = readSet.has(item.id);
        const formattedTime = formatNotifTimestamp(item.timestamp);
        const cleanActor = (!item.actor || typeof item.actor === 'object' || String(item.actor).includes('[object Object]'))
            ? ((item.actor && typeof item.actor === 'object' && item.actor.name) ? item.actor.name : (item.moduleLabel || 'Barangay Corridor'))
            : String(item.actor);
        const cleanHandle = (!item.handle || typeof item.handle === 'object' || String(item.handle).includes('[object Object]'))
            ? '@KAL-104'
            : String(item.handle);
        const cleanActionText = (!item.actionText || typeof item.actionText === 'object' || String(item.actionText).includes('[object Object]'))
            ? String(item.actionText || 'scheduled collection run').replace(/\[object Object\]/g, 'Barangay Corridor')
            : String(item.actionText);

        return `
            <div class="gnotif-card ${isRead ? 'read' : 'unread'}" onclick="handleGlobalNotifClick('${escapeHtml(item.id)}', '${escapeHtml(item.link || 'analytics.html')}')">
                <div class="gnotif-avatar ${escapeHtml(item.avatarClass || 'mod-analytics')}">
                    <span>${escapeHtml(item.avatarText || 'CL')}</span>
                    <span class="gnotif-avatar-badge" title="${escapeHtml(item.moduleLabel || 'Module')}">${item.badgeEmoji || '🔔'}</span>
                </div>
                <div class="gnotif-content">
                    <div class="gnotif-text">
                        <strong>${escapeHtml(cleanActor)}</strong>
                        <span class="gnotif-handle">${escapeHtml(cleanHandle)}</span>
                        ${escapeHtml(cleanActionText)}
                    </div>
                    <div class="gnotif-meta">
                        <span>${escapeHtml(formattedTime)}</span>
                        <span>&bull;</span>
                        <span class="gnotif-mod-tag">${escapeHtml(item.moduleLabel)}</span>
                    </div>
                </div>
                ${!isRead ? `<span class="gnotif-unread-dot" title="Unread notification"></span>` : ''}
            </div>
        `;
    }).join('');

    const isSuper = getUserRole() === 'super_admin';
    const seeAllLinkHtml = (!globalNotifExpandedAll || isSuper)
        ? `<a href="${isSuper ? 'activity-logs.html' : '#'}" class="gnotif-see-all-link" onclick="handleSeeAllGlobalNotifs(event)">
                ${globalNotifExpandedAll ? 'Open Activity Logs' : 'See All'} &rarr;
           </a>`
        : '';

    const seeAllRowHtml = `
        <div class="gnotif-see-all-row">
            <button type="button" class="gnotif-mark-read-link" onclick="markAllGlobalNotifsRead(event)">Mark all read</button>
            ${seeAllLinkHtml}
        </div>
    `;

    listEl.innerHTML = cardsHtml + seeAllRowHtml;
}

function handleGlobalNotifClick(notifId, targetLink) {
    const readSet = getNotifReadSet();
    if (notifId) {
        readSet.add(notifId);
        saveNotifReadSet(readSet);
    }
    renderGlobalNotifications(false);

    if (targetLink) {
        const currentPage = window.location.pathname.split('/').pop() || 'analytics.html';
        if (currentPage === targetLink) {
            const dropdown = document.getElementById('global-notif-dropdown');
            const bellBtn = document.getElementById('global-notif-bell-btn');
            if (dropdown) dropdown.classList.remove('open');
            if (bellBtn) bellBtn.classList.remove('active');
        } else {
            window.location.href = targetLink;
        }
    }
}
window.handleGlobalNotifClick = handleGlobalNotifClick;

function handleSeeAllGlobalNotifs(event) {
    if (!globalNotifExpandedAll) {
        event.preventDefault();
        event.stopPropagation();
        globalNotifExpandedAll = true;
        renderGlobalNotifications(false);
    }
}
window.handleSeeAllGlobalNotifs = handleSeeAllGlobalNotifs;

function markAllGlobalNotifsRead(event) {
    if (event) event.stopPropagation();
    const readSet = getNotifReadSet();
    getAllMergedNotifications().forEach(item => readSet.add(item.id));
    saveNotifReadSet(readSet);
    renderGlobalNotifications(false);
}
window.markAllGlobalNotifsRead = markAllGlobalNotifsRead;

function setGlobalNotifFilter(filterKey, event) {
    if (event) event.stopPropagation();
    globalNotifFilter = filterKey;
    document.querySelectorAll('.gnotif-chip').forEach(btn => {
        btn.classList.toggle('active', btn.getAttribute('data-filter') === filterKey);
    });
    renderGlobalNotifSkeletonStage(190, () => {
        renderGlobalNotifications(false);
    });
}
window.setGlobalNotifFilter = setGlobalNotifFilter;

function renderGlobalNotifSkeletonStage(durationMs = 220, onComplete = null) {
    const listEl = document.getElementById('gnotif-list');
    if (!listEl) {
        if (typeof onComplete === 'function') onComplete();
        return;
    }
    listEl.innerHTML = [1, 2, 3].map(() => `
        <div class="gnotif-skeleton-card" aria-hidden="true">
            <div class="gnotif-skeleton-avatar"></div>
            <div class="gnotif-skeleton-lines">
                <div class="gnotif-skeleton-line"></div>
                <div class="gnotif-skeleton-line short"></div>
            </div>
        </div>
    `).join('');

    setTimeout(() => {
        if (typeof onComplete === 'function') onComplete();
    }, durationMs);
}
window.renderGlobalNotifSkeletonStage = renderGlobalNotifSkeletonStage;

function toggleGlobalNotifDropdown(event) {
    if (event) event.stopPropagation();
    const dropdown = document.getElementById('global-notif-dropdown');
    const bellBtn = document.getElementById('global-notif-bell-btn');
    if (!dropdown || !bellBtn) return;

    // Close account menu if open
    closeAccountMenu(false);

    const isOpen = dropdown.classList.toggle('open');
    bellBtn.classList.toggle('active', isOpen);
    bellBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');

    if (isOpen) {
        renderGlobalNotifSkeletonStage(210, () => {
            renderGlobalNotifications(false);
        });
    }
}
window.toggleGlobalNotifDropdown = toggleGlobalNotifDropdown;

function toggleGlobalGearDropdown(event) {
    if (event) event.stopPropagation();
    const trigger = document.getElementById('account-menu-trigger');
    if (trigger) trigger.click();
}
window.toggleGlobalGearDropdown = toggleGlobalGearDropdown;

function closeGlobalGearDropdown() {
    closeAccountMenu(false);
}
window.closeGlobalGearDropdown = closeGlobalGearDropdown;

/*
|--------------------------------------------------------------------------
| TOPBAR GEAR MENU ACCOMPANYING MODULES:
| 1. Help & Safety
| 2. Switch Accounts (Verified Credential Re-Authentication — No Hardcoded Passwords)
|--------------------------------------------------------------------------
*/
function ensureGearCompanionModals() {
    if (document.getElementById('katok-gear-modals-root')) return;
    const isSuperAdmin = getUserRole() === 'super_admin';
    const root = document.createElement('div');
    root.id = 'katok-gear-modals-root';
    root.innerHTML = `
        <!-- 1. HELP & SAFETY MODULE MODAL -->
        <div class="katok-gear-modal-overlay" id="katok-help-safety-modal" onclick="if(event.target===this)closeGearModuleModal('katok-help-safety-modal')">
            <div class="katok-gear-modal-card katok-gear-modal-wide">
                <div class="katok-gear-modal-header">
                    <div class="katok-gear-modal-title-group">
                        <div class="katok-gear-modal-icon">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        </div>
                        <div>
                            <h3>Help &amp; Safety Center</h3>
                            <p>CLENRO Operational Guides, Role Isolation Rules &amp; Account Protection</p>
                        </div>
                    </div>
                    <button type="button" class="katok-gear-modal-close" onclick="closeGearModuleModal('katok-help-safety-modal')" aria-label="Close">&times;</button>
                </div>
                <div class="katok-gear-modal-body">
                    <div class="katok-help-grid">
                        <div class="katok-help-card">
                            <div class="katok-help-card-head">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2.3"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                                <h4>Role &amp; Profile Isolation</h4>
                            </div>
                            <p>Super Admin (CLENRO Central) and Barangay Admin accounts operate in isolated scopes. Switching accounts requires full server-side authentication.</p>
                        </div>
                        <div class="katok-help-card">
                            <div class="katok-help-card-head">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#0284c7" stroke-width="2.3"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                <h4>Collection Schedule &amp; Calendar</h4>
                            </div>
                            <p>Collection routes sync live with driver and resident apps (Asia/Manila). Past and completed schedules are automatically retired via the Auto-Purge Engine.</p>
                        </div>
                        <div class="katok-help-card">
                            <div class="katok-help-card-head">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#d97706" stroke-width="2.3"><rect x="1" y="3" width="15" height="13" rx="2"/><path d="M16 8h4l3 3v5h-7V8z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
                                <h4>Live Fleet &amp; SLA Safety</h4>
                            </div>
                            <p>Monitor Truck tracks active haulers in real time while Reports &amp; Issues flags uncollected waste pileups and barangay SLA risks for immediate dispatch.</p>
                        </div>
                        <div class="katok-help-card">
                            <div class="katok-help-card-head">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#7c3aed" stroke-width="2.3"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                                <h4>Shortcuts &amp; Credentials</h4>
                            </div>
                            <p>Press <strong>Ctrl + B</strong> to toggle full-width showcase mode, <strong>Esc</strong> to close menus/modals, and manage your password in Settings &amp; Security.</p>
                        </div>
                    </div>

                    <div class="katok-help-footer-bar">
                        <div class="katok-help-status">
                            <span class="katok-help-live-dot"></span>
                            <span>CLENRO System Status: <strong>All Modules Operational</strong></span>
                        </div>
                        <div class="katok-help-actions">
                            ${isSuperAdmin ? '<a href="activity-logs.html" class="katok-gear-btn-outline">Security Audit Logs</a>' : ''}
                            <a href="settings.html" class="katok-gear-btn-primary">Open Full Settings</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- 2. SWITCH ACCOUNTS MODULE MODAL (Authenticated Credential Re-Login) -->
        <div class="katok-gear-modal-overlay" id="katok-switch-accounts-modal" onclick="if(event.target===this)closeGearModuleModal('katok-switch-accounts-modal')">
            <div class="katok-gear-modal-card">
                <div class="katok-gear-modal-header">
                    <div class="katok-gear-modal-title-group">
                        <div class="katok-gear-modal-icon">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/></svg>
                        </div>
                        <div>
                            <h3>Switch Accounts</h3>
                            <p>Re-authenticate with your target account credentials</p>
                        </div>
                    </div>
                    <button type="button" class="katok-gear-modal-close" onclick="closeGearModuleModal('katok-switch-accounts-modal')" aria-label="Close">&times;</button>
                </div>
                <div class="katok-gear-modal-body">
                    <div class="katok-switch-accounts-list" id="katok-switch-accounts-list"></div>
                    <form id="katok-switch-account-form" onsubmit="submitSwitchAccountLogin(event)" style="display:flex;flex-direction:column;gap:10px;margin-top:12px;">
                        <div id="katok-switch-error" style="display:none;padding:8px 12px;border-radius:8px;background:#fef2f2;color:#b91c1c;font-size:12.5px;font-weight:600;"></div>
                        <div>
                            <label for="katok-switch-email" style="display:block;font-size:12px;font-weight:600;margin-bottom:4px;">Account Email</label>
                            <input type="email" id="katok-switch-email" class="form-control" required autocomplete="username" placeholder="officer@katokkalinis.com">
                        </div>
                        <div>
                            <label for="katok-switch-password" style="display:block;font-size:12px;font-weight:600;margin-bottom:4px;">Password</label>
                            <input type="password" id="katok-switch-password" class="form-control" required autocomplete="current-password" placeholder="Enter account password">
                        </div>
                        <button type="submit" id="katok-switch-submit-btn" class="katok-gear-btn-primary" style="width:100%;justify-content:center;">
                            Verify &amp; Switch Account
                        </button>
                    </form>
                    <div class="katok-switch-accounts-footer" style="margin-top:10px;">
                        <button type="button" class="katok-gear-btn-outline" style="width:100%;justify-content:center;" onclick="logout()">
                            Sign Out &amp; Go to Login Page
                        </button>
                    </div>
                </div>
            </div>
        </div>
    `;
    document.body.appendChild(root);
}

function renderSwitchAccountsList() {
    const listEl = document.getElementById('katok-switch-accounts-list');
    if (!listEl) return;
    const currentUser = getCurrentStoredUser() || {};
    const displayName = currentUser.name || 'Signed-In Officer';
    const displayEmail = currentUser.email || '';
    const roleSlug = getUserRole() || currentUser.role || 'admin';
    const roleTitle = getRoleDisplayName(roleSlug);
    const avatarUrl = getEffectiveUserAvatar(currentUser);
    const initials = displayName.split(' ').filter(Boolean).slice(0, 2).map(n => n[0].toUpperCase()).join('') || 'CA';
    const avatarHtml = avatarUrl
        ? `<img src="${escapeHtml(avatarUrl)}" alt="${escapeHtml(displayName)}" class="katok-switch-avatar-img" onerror="this.remove();">`
        : `<span>${escapeHtml(initials)}</span>`;

    listEl.innerHTML = `
        <div class="katok-switch-acct-item active" style="cursor:default;">
            <div class="katok-switch-acct-avatar" style="border-color:${roleSlug === 'super_admin' ? '#16a34a' : '#0284c7'};">
                ${avatarHtml}
            </div>
            <div class="katok-switch-acct-info">
                <div class="katok-switch-acct-top">
                    <strong>${escapeHtml(displayName)}</strong>
                    <span class="katok-switch-role-pill ${roleSlug === 'super_admin' ? 'super' : 'barangay'}">${escapeHtml(roleTitle)}</span>
                </div>
                <div class="katok-switch-acct-email">${escapeHtml(displayEmail)}</div>
            </div>
            <div class="katok-switch-acct-status">
                <span class="katok-switch-active-badge"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8"><polyline points="20 6 9 17 4 12"/></svg> Active</span>
            </div>
        </div>
    `;
}

async function submitSwitchAccountLogin(event) {
    if (event) event.preventDefault();
    const emailInput = document.getElementById('katok-switch-email');
    const passwordInput = document.getElementById('katok-switch-password');
    const errorEl = document.getElementById('katok-switch-error');
    const submitBtn = document.getElementById('katok-switch-submit-btn');

    const email = (emailInput ? emailInput.value : '').trim();
    const password = passwordInput ? passwordInput.value : '';
    if (!email || !password) return;

    if (errorEl) {
        errorEl.style.display = 'none';
        errorEl.textContent = '';
    }
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Authenticating...';
    }

    try {
        const res = await fetch(`${API_BASE_URL}/login`, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ email, password })
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || !data.token || !data.user) {
            throw new Error(data.message || 'Invalid email or password.');
        }

        const nextRole = extractUserRoleFromObj(data.user);
        if (!['super_admin', 'admin', 'barangay_admin'].includes(nextRole)) {
            throw new Error('Only Super Admin and Barangay Admin accounts can sign in to the web dashboard.');
        }

        // Best-effort revoke previous token before replacing session
        const oldToken = localStorage.getItem('auth_token');
        if (oldToken && oldToken !== data.token) {
            fetch(`${API_BASE_URL}/logout`, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'Authorization': `Bearer ${oldToken}` },
                keepalive: true
            }).catch(() => {});
        }

        localStorage.removeItem('user_avatar');
        localStorage.setItem('auth_token', data.token);
        localStorage.setItem('user', JSON.stringify(data.user));
        if (passwordInput) passwordInput.value = '';
        closeGearModuleModal('katok-switch-accounts-modal');
        showToast(`Signed in as ${data.user.name} (${getRoleDisplayName(nextRole)}).`, 'success');

        const destPage = getHomePage(nextRole);
        if (getCurrentPageSlug() === 'settings') {
            window.location.reload();
        } else {
            window.location.href = destPage;
        }
    } catch (err) {
        if (errorEl) {
            errorEl.textContent = err.message || 'Authentication failed.';
            errorEl.style.display = 'block';
        }
    } finally {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = 'Verify & Switch Account';
        }
    }
}
window.submitSwitchAccountLogin = submitSwitchAccountLogin;

function openGearModuleModal(modalType, event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    closeGlobalGearDropdown();
    ensureGearCompanionModals();

    if (modalType === 'help-safety') {
        const modal = document.getElementById('katok-help-safety-modal');
        if (modal) modal.classList.add('open');
    } else if (modalType === 'switch-accounts') {
        renderSwitchAccountsList();
        const errorEl = document.getElementById('katok-switch-error');
        if (errorEl) errorEl.style.display = 'none';
        const modal = document.getElementById('katok-switch-accounts-modal');
        if (modal) modal.classList.add('open');
    }
}
window.openGearModuleModal = openGearModuleModal;

function closeGearModuleModal(modalId) {
    const modal = document.getElementById(modalId);
    if (modal) modal.classList.remove('open');
}
window.closeGearModuleModal = closeGearModuleModal;

function toggleGlobalNotifSettings(event) {
    if (event) event.stopPropagation();
    const panel = document.getElementById('gnotif-settings-panel');
    if (panel) {
        panel.classList.toggle('open');
    }
}
window.toggleGlobalNotifSettings = toggleGlobalNotifSettings;

function initGlobalNotificationBell() {
    const topbar = document.querySelector('.topbar');
    if (!topbar) return;

    // Remove legacy single-page notification bell if present so there's never a duplicate bell
    const legacyBell = document.getElementById('notification-bell-wrap');
    if (legacyBell) {
        legacyBell.style.display = 'none';
    }

    if (document.getElementById('global-notif-bell-wrap')) {
        renderGlobalNotifications(false);
        return;
    }

    const userNameEl = document.getElementById('topbar-user');
    let rightContainer = topbar.querySelector('.topbar-right-area') || topbar.querySelector('.topbar-right-cluster');

    if (!rightContainer) {
        rightContainer = document.createElement('div');
        rightContainer.className = 'topbar-right-cluster';
        if (userNameEl && userNameEl.parentNode === topbar) {
            topbar.insertBefore(rightContainer, userNameEl);
            rightContainer.appendChild(userNameEl);
        } else {
            topbar.appendChild(rightContainer);
        }
    }

    const bellWrap = document.createElement('div');
    bellWrap.className = 'global-notif-wrap';
    bellWrap.id = 'global-notif-bell-wrap';

    bellWrap.innerHTML = `
        <button type="button" class="global-notif-bell-btn" id="global-notif-bell-btn" onclick="toggleGlobalNotifDropdown(event)" title="Notifications across all modules" aria-label="Notifications" aria-expanded="false">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="currentColor" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                <path d="M13.73 21a2 2 0 0 1-3.46 0" fill="none" stroke-width="2.2"></path>
            </svg>
            <span class="global-notif-badge hidden" id="global-notif-badge">0</span>
        </button>

        <div class="global-notif-dropdown" id="global-notif-dropdown" onclick="event.stopPropagation()">
            <div class="gnotif-header">
                <div class="gnotif-header-title">
                    <span>Notifications</span>
                </div>
                <div class="gnotif-header-actions">
                    <button type="button" class="gnotif-mark-read-link" onclick="markAllGlobalNotifsRead(event)">Mark all read</button>
                </div>
            </div>

            <div class="gnotif-filter-bar">
                <button type="button" class="gnotif-chip active" data-filter="all" onclick="setGlobalNotifFilter('all', event)">All Modules</button>
                <button type="button" class="gnotif-chip" data-filter="trucks" onclick="setGlobalNotifFilter('trucks', event)">Monitor Truck</button>
                <button type="button" class="gnotif-chip" data-filter="reports" onclick="setGlobalNotifFilter('reports', event)">Reports</button>
                <button type="button" class="gnotif-chip" data-filter="vendors" onclick="setGlobalNotifFilter('vendors', event)">Markets</button>
                <button type="button" class="gnotif-chip" data-filter="attendance" onclick="setGlobalNotifFilter('attendance', event)">Attendance</button>
                <button type="button" class="gnotif-chip" data-filter="schedule" onclick="setGlobalNotifFilter('schedule', event)">Schedule</button>
                <button type="button" class="gnotif-chip" data-filter="dss" onclick="setGlobalNotifFilter('dss', event)">DSS &amp; SLA</button>
            </div>

            <div class="gnotif-body" id="gnotif-list"></div>
        </div>
    `;

    if (userNameEl && userNameEl.parentNode === rightContainer) {
        rightContainer.insertBefore(bellWrap, userNameEl);
    } else {
        rightContainer.appendChild(bellWrap);
    }
    syncGlobalThemeControls();

    // Close notification dropdown and companion modals on outside click / Escape
    document.addEventListener('click', (e) => {
        const dropdown = document.getElementById('global-notif-dropdown');
        const bellBtn = document.getElementById('global-notif-bell-btn');
        if (dropdown && dropdown.classList.contains('open')) {
            if (!bellWrap.contains(e.target)) {
                dropdown.classList.remove('open');
                if (bellBtn) {
                    bellBtn.classList.remove('active');
                    bellBtn.setAttribute('aria-expanded', 'false');
                }
            }
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            const dropdown = document.getElementById('global-notif-dropdown');
            const bellBtn = document.getElementById('global-notif-bell-btn');
            if (dropdown && dropdown.classList.contains('open')) {
                dropdown.classList.remove('open');
                if (bellBtn) {
                    bellBtn.classList.remove('active');
                    bellBtn.setAttribute('aria-expanded', 'false');
                }
            }
            closeGearModuleModal('katok-help-safety-modal');
            closeGearModuleModal('katok-switch-accounts-modal');
        }
    });

    // Listen to role-scoped storage updates from other tabs (notifications + light/dark theme)
    window.addEventListener('storage', (e) => {
        const scopedThemeKey = typeof getSideStorageKey === 'function' ? getSideStorageKey('theme') : 'theme';
        if (e.key === scopedThemeKey || e.key === 'theme') {
            applyStoredTheme();
            window.dispatchEvent(new CustomEvent('kk-theme-change', { detail: { theme: getStoredThemeMode() } }));
            return;
        }
        const scopedNotifKey = typeof getSideStorageKey === 'function' ? getSideStorageKey(GLOBAL_NOTIF_STORAGE_KEY) : GLOBAL_NOTIF_STORAGE_KEY;
        const scopedReadKey = typeof getSideStorageKey === 'function' ? getSideStorageKey(GLOBAL_NOTIF_READ_IDS_KEY) : GLOBAL_NOTIF_READ_IDS_KEY;
        if (
            e.key === scopedNotifKey ||
            e.key === scopedReadKey ||
            e.key === 'clenro_custom_pickup_logs' ||
            e.key === 'clenro_dss_applied_decisions' ||
            e.key === 'clenro_dss_schedules' ||
            e.key === 'clenro_trucks_roster'
        ) {
            renderGlobalNotifications(true);
        }
    });

    // Infinite scroll lazy-loading stage inside the notification dropdown
    const listBodyEl = document.getElementById('gnotif-list');
    if (listBodyEl) {
        let isLazyExpanding = false;
        listBodyEl.addEventListener('scroll', () => {
            if (globalNotifExpandedAll || isLazyExpanding) return;
            if (listBodyEl.scrollTop + listBodyEl.clientHeight >= listBodyEl.scrollHeight - 24) {
                isLazyExpanding = true;
                const loader = document.createElement('div');
                loader.className = 'gnotif-lazy-more-indicator';
                loader.innerHTML = `<span class="global-floating-lazy-spinner"></span> Lazy-loading more module notifications...`;
                listBodyEl.appendChild(loader);
                setTimeout(() => {
                    globalNotifExpandedAll = true;
                    isLazyExpanding = false;
                    renderGlobalNotifications(false);
                }, 280);
            }
        });
    }

    renderGlobalNotifications(false);

    // Defer initial notification sync briefly so primary page data finishes first
    setTimeout(() => {
        if (!document.hidden) syncAllModuleNotifications(true);
    }, 900);

    if (globalNotifSyncTimer && typeof globalNotifSyncTimer.stop === 'function') {
        globalNotifSyncTimer.stop();
    } else if (globalNotifSyncTimer) {
        clearInterval(globalNotifSyncTimer);
    }
    globalNotifSyncTimer = createSmartPoller(() => syncAllModuleNotifications(true), 45000, { minResumeGapMs: 15000 });
}
window.initGlobalNotificationBell = initGlobalNotificationBell;

/*
|--------------------------------------------------------------------------
| GLOBAL SKELETON LOADER & FLOATING BAR ENGINE (ALL 17 WEB MODULES)
|--------------------------------------------------------------------------
| Provides compositor-only, reduced-motion-safe skeleton loaders across all
| authenticated pages without touching or breaking any page's JS logic,
| API sync, role filters, or createSmartPoller background refreshes.
*/
const FLOATING_BAR_SELECTORS = [
    '.topbar',
    '.exec-header-banner',
    '.clenro-header-banner',
    '.filter-bar',
    '.filter-panel',
    '.ops-toolbar',
    '.ops-tabs',
    '.vendor-tabs-bar',
    '.card-filter-row',
    '.exec-sectors-header',
    '.pagination-container',
    '#pagination-container',
    '.analytics-chart-card',
    '.exec-kpi-card',
    '.sidebar-profile-card',
    '.sidebar-expand-float-btn'
].join(', ');

let lazyProgressActiveCount = 0;
let lazyProgressHideTimer = null;
let floatingBarIntersectionObserver = null;
let kkInitialKpiSkeletonReleased = false;
let kkInitialApiRequestSeen = false;
const kkActiveKpiObservers = [];

const KK_LOADING_TEXT_RX = /^loading(?:\b|\.{2,3})[\s\S]{0,65}$/i;

function createTableSkeletonRows(colCount = 5, rowCount = 5) {
    const cols = Math.max(1, Math.min(12, parseInt(colCount, 10) || 5));
    const rows = Math.max(1, Math.min(10, parseInt(rowCount, 10) || 5));
    const primaryWidths = ['72%', '60%', '78%', '64%', '70%', '66%'];
    const subWidths = ['46%', '38%', '52%', '42%', '48%', '40%'];
    const midWidths = ['68%', '54%', '76%', '62%', '58%', '72%'];

    let html = '';
    for (let r = 0; r < rows; r++) {
        let cells = '';
        for (let c = 0; c < cols; c++) {
            if (c === 0) {
                const pw = primaryWidths[r % primaryWidths.length];
                const sw = subWidths[r % subWidths.length];
                cells += cols >= 3
                    ? `<td><div class="kk-skel-cell-stack"><span class="kk-skel kk-skel-avatar"></span><div class="kk-skel-cell-lines"><span class="kk-skel kk-skel-line md" style="width:${pw};"></span><span class="kk-skel kk-skel-line xs" style="width:${sw};"></span></div></div></td>`
                    : `<td><div class="kk-skel-cell-lines"><span class="kk-skel kk-skel-line md" style="width:${pw};"></span><span class="kk-skel kk-skel-line xs" style="width:${sw};"></span></div></td>`;
            } else if (c === cols - 1 && cols >= 4) {
                cells += `<td><div class="kk-skel-actions"><span class="kk-skel kk-skel-btn"></span><span class="kk-skel kk-skel-btn"></span></div></td>`;
            } else if (c === cols - 2 && cols >= 5) {
                cells += `<td><span class="kk-skel kk-skel-pill"></span></td>`;
            } else {
                const mw = midWidths[(r + c) % midWidths.length];
                cells += `<td><span class="kk-skel kk-skel-line" style="width:${mw};"></span></td>`;
            }
        }
        html += `<tr class="kk-skel-row" data-kk-skeleton="true" aria-hidden="true">${cells}</tr>`;
    }
    return html;
}
window.createTableSkeletonRows = createTableSkeletonRows;

function createCardSkeletonMarkup(itemCount = 3) {
    const count = Math.max(1, Math.min(8, parseInt(itemCount, 10) || 3));
    const widths = ['62%', '74%', '56%', '68%'];
    const subWidths = ['42%', '48%', '36%', '44%'];
    let items = '';
    for (let i = 0; i < count; i++) {
        items += `
            <div class="kk-skel-card-item">
                <span class="kk-skel kk-skel-avatar"></span>
                <div class="kk-skel-card-body">
                    <span class="kk-skel kk-skel-line md" style="width:${widths[i % widths.length]};"></span>
                    <span class="kk-skel kk-skel-line xs" style="width:${subWidths[i % subWidths.length]};"></span>
                </div>
                <span class="kk-skel kk-skel-pill" style="width:62px;"></span>
            </div>
        `;
    }
    return `<div class="kk-skel-card-list" data-kk-skeleton="true" aria-hidden="true">${items}</div>`;
}
window.createCardSkeletonMarkup = createCardSkeletonMarkup;

function isInsideModalContainer(el) {
    return Boolean(el && el.closest && el.closest('.modal, .exec-modal-backdrop, .katok-gear-modal-overlay, .kk-dialog-backdrop, .image-lightbox-modal'));
}

function attachBusyCleanupObserver(targetEl, busyHost) {
    if (!targetEl || !('MutationObserver' in window)) return;
    if (targetEl._kkBusyObserver) {
        try { targetEl._kkBusyObserver.disconnect(); } catch (e) {}
    }
    const obs = new MutationObserver(() => {
        if (targetEl.dataset.kkSkelLock === '1') return;
        const stillSkeleton = Boolean(targetEl.querySelector('[data-kk-skeleton="true"]'));
        if (!stillSkeleton) {
            if (busyHost) busyHost.removeAttribute('aria-busy');
            obs.disconnect();
            targetEl._kkBusyObserver = null;
        }
    });
    targetEl._kkBusyObserver = obs;
    obs.observe(targetEl, { childList: true, subtree: false });
}

function upgradeTableBodySkeleton(tbody, allowEmpty = false) {
    if (!tbody || !(tbody instanceof HTMLElement)) return false;
    if (tbody.dataset.kkSkelLock === '1') return false;
    if (tbody.querySelector('tr[data-kk-skeleton="true"]')) return false;

    const rows = Array.from(tbody.children).filter(el => el.tagName === 'TR');
    let shouldUpgrade = false;
    let inferredCols = 0;

    if (rows.length === 1) {
        const text = (rows[0].textContent || '').trim();
        if (KK_LOADING_TEXT_RX.test(text)) {
            shouldUpgrade = true;
            const td = rows[0].querySelector('td, th');
            const colspan = td ? parseInt(td.getAttribute('colspan') || '0', 10) : 0;
            if (colspan > 1) inferredCols = colspan;
        }
    } else if (allowEmpty && rows.length === 0 && !isInsideModalContainer(tbody)) {
        const table = tbody.closest('table');
        if (table && table.closest('.main-content')) {
            shouldUpgrade = true;
        }
    }

    if (!shouldUpgrade) return false;

    const table = tbody.closest('table');
    if (inferredCols <= 1 && table) {
        const thCount = table.querySelectorAll('thead tr:first-child th').length;
        if (thCount > 0) inferredCols = thCount;
    }
    const finalCols = inferredCols > 0 ? inferredCols : 5;

    tbody.dataset.kkSkelLock = '1';
    if (table) table.setAttribute('aria-busy', 'true');
    tbody.innerHTML = createTableSkeletonRows(finalCols, 5);
    attachBusyCleanupObserver(tbody, table || tbody);
    Promise.resolve().then(() => {
        delete tbody.dataset.kkSkelLock;
    });
    return true;
}

function upgradeContainerLoadingSkeleton(el) {
    if (!el || !(el instanceof HTMLElement)) return false;
    if (el.dataset.kkSkelLock === '1') return false;
    if (isInsideModalContainer(el)) return false;
    if (el.querySelector('[data-kk-skeleton="true"], table, input, select, button, textarea, canvas')) return false;

    const text = (el.textContent || '').trim();
    if (!KK_LOADING_TEXT_RX.test(text)) return false;

    el.dataset.kkSkelLock = '1';
    el.setAttribute('aria-busy', 'true');
    el.innerHTML = createCardSkeletonMarkup(3);
    attachBusyCleanupObserver(el, el);
    Promise.resolve().then(() => {
        delete el.dataset.kkSkelLock;
    });
    return true;
}

function scanAndUpgradeLoadingSkeletons(rootEl, allowEmptyTables = false) {
    const scope = rootEl || document.querySelector('.main-content') || document;
    if (!scope || !scope.querySelectorAll) return;

    scope.querySelectorAll('tbody').forEach(tbody => {
        upgradeTableBodySkeleton(tbody, allowEmptyTables);
    });

    scope.querySelectorAll('.empty-state-box, .market-records, .activity-feed-list, .record-grid, [data-skeleton-target]').forEach(container => {
        upgradeContainerLoadingSkeleton(container);
    });
}
window.scanAndUpgradeLoadingSkeletons = scanAndUpgradeLoadingSkeletons;

function releaseInitialKpiSkeletons() {
    if (kkInitialKpiSkeletonReleased) return;
    kkInitialKpiSkeletonReleased = true;
    document.querySelectorAll('.kk-kpi-loading').forEach(el => {
        el.classList.remove('kk-kpi-loading');
        el.removeAttribute('aria-busy');
    });
    while (kkActiveKpiObservers.length > 0) {
        const obs = kkActiveKpiObservers.pop();
        try { obs.disconnect(); } catch (e) {}
    }
}
window.releaseInitialKpiSkeletons = releaseInitialKpiSkeletons;

function initInitialKpiSkeletons() {
    if (isAuthPage() || kkInitialKpiSkeletonReleased) return;
    const main = document.querySelector('.main-content');
    if (!main) return;

    const kpiNodes = Array.from(main.querySelectorAll('.exec-kpi-val, .exec-kpi-num, .overview-stat-num'))
        .filter(el => !isInsideModalContainer(el));

    if (kpiNodes.length === 0) {
        kkInitialKpiSkeletonReleased = true;
        return;
    }

    kpiNodes.forEach(el => {
        const initialText = (el.textContent || '').trim();
        el.classList.add('kk-kpi-loading');
        el.setAttribute('aria-busy', 'true');

        if ('MutationObserver' in window) {
            const obs = new MutationObserver(() => {
                const nextText = (el.textContent || '').trim();
                if (nextText !== initialText) {
                    el.classList.remove('kk-kpi-loading');
                    el.removeAttribute('aria-busy');
                    obs.disconnect();
                }
            });
            obs.observe(el, { childList: true, characterData: true, subtree: true });
            kkActiveKpiObservers.push(obs);
        }
    });

    // If a page doesn't trigger any API calls on load (e.g. static settings), release quickly
    setTimeout(() => {
        if (!kkInitialApiRequestSeen && lazyProgressActiveCount === 0) {
            releaseInitialKpiSkeletons();
        }
    }, 320);

    // Hard failsafe so zero-value KPIs (e.g. "0" active trucks) never stay masked
    setTimeout(() => {
        releaseInitialKpiSkeletons();
    }, 1500);
}

// Slim global top progress rail (zero popup/pill distraction)
function ensureGlobalLazyIndicators() {
    const legacyPill = document.getElementById('global-floating-lazy-pill');
    if (legacyPill) legacyPill.remove();
    const legacyWrap = document.getElementById('global-lazy-progress-wrap');
    if (legacyWrap) legacyWrap.remove();
    if (!document.getElementById('kk-global-load-bar') && document.body) {
        const rail = document.createElement('div');
        rail.id = 'kk-global-load-bar';
        rail.setAttribute('aria-hidden', 'true');
        document.body.appendChild(rail);
    }
}

function startGlobalLazyProgress() {
    if (isAuthPage()) return;
    ensureGlobalLazyIndicators();
    kkInitialApiRequestSeen = true;
    lazyProgressActiveCount++;
    if (lazyProgressHideTimer) {
        clearTimeout(lazyProgressHideTimer);
        lazyProgressHideTimer = null;
    }
    document.documentElement.setAttribute('data-lazy-stage', 'loading');
}
window.startGlobalLazyProgress = startGlobalLazyProgress;

function finishGlobalLazyProgress() {
    if (isAuthPage()) return;
    lazyProgressActiveCount = Math.max(0, lazyProgressActiveCount - 1);
    if (lazyProgressActiveCount > 0) return;

    lazyProgressHideTimer = setTimeout(() => {
        document.documentElement.setAttribute('data-lazy-stage', 'ready');
        releaseInitialKpiSkeletons();
    }, 140);
}
window.finishGlobalLazyProgress = finishGlobalLazyProgress;

function hydrateVisualProgressBarsInside(rootEl) {
    const scope = rootEl || document;
    scope.querySelectorAll('.visual-bar-fill, .stacked-bar-segment').forEach((barEl, idx) => {
        if (barEl.dataset.lazyWidthHydrated === 'true') return;
        barEl.dataset.lazyWidthHydrated = 'true';
        barEl.classList.add('lazy-bar-hold');
        setTimeout(() => {
            barEl.classList.remove('lazy-bar-hold');
            barEl.classList.add('lazy-bar-animate');
        }, 70 + idx * 35);
    });
}

function triggerFloatingBarLazyStage(el, durationMs = 120) {
    if (!el || !(el instanceof HTMLElement)) return;
    el.classList.add('lazy-floating-bar', 'lazy-stage-ready');
    el.classList.remove('lazy-stage-loading');
    setTimeout(() => {
        hydrateVisualProgressBarsInside(el);
    }, Math.min(durationMs, 160));
}
window.triggerFloatingBarLazyStage = triggerFloatingBarLazyStage;

function observeFloatingBarElement(el, staggerIndex = 0) {
    if (!el || !(el instanceof HTMLElement)) return;
    if (el.dataset.lazyFloatingRegistered === 'true') return;
    el.dataset.lazyFloatingRegistered = 'true';
    el.classList.add('lazy-floating-bar', 'lazy-stage-ready');

    const delay = Math.min(200, 60 + staggerIndex * 25);
    if (floatingBarIntersectionObserver) {
        el.dataset.lazyDelayMs = String(delay);
        floatingBarIntersectionObserver.observe(el);
    } else {
        hydrateVisualProgressBarsInside(el);
    }
}

function initGlobalFloatingBarLazyLoading() {
    if (isAuthPage()) return;
    ensureGlobalLazyIndicators();

    // Immediately upgrade all "Loading..." tables/cards and prime initial KPI skeletons
    scanAndUpgradeLoadingSkeletons(document.querySelector('.main-content') || document, true);
    initInitialKpiSkeletons();

    if ('IntersectionObserver' in window && !floatingBarIntersectionObserver) {
        floatingBarIntersectionObserver = new IntersectionObserver((entries, observer) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    hydrateVisualProgressBarsInside(entry.target);
                    observer.unobserve(entry.target);
                }
            });
        }, {
            root: null,
            rootMargin: '100px 0px',
            threshold: 0.05
        });
    }

    const bars = Array.from(document.querySelectorAll(FLOATING_BAR_SELECTORS));
    bars.forEach((el, index) => {
        observeFloatingBarElement(el, index);
    });

    hydrateVisualProgressBarsInside(document);

    // Watch .main-content for dynamically inserted "Loading..." table rows/panels (filter/tab reloads)
    const mainContent = document.querySelector('.main-content') || document.body;
    if ('MutationObserver' in window && mainContent) {
        const mutObserver = new MutationObserver((mutations) => {
            mutations.forEach(m => {
                if (m.target && m.target.tagName === 'TBODY') {
                    upgradeTableBodySkeleton(m.target, false);
                }
                m.addedNodes.forEach(node => {
                    if (!(node instanceof HTMLElement)) return;
                    if (node.dataset && node.dataset.kkSkeleton === 'true') return;

                    if (node.tagName === 'TR' && node.parentElement && node.parentElement.tagName === 'TBODY') {
                        upgradeTableBodySkeleton(node.parentElement, false);
                    } else if (node.tagName === 'TBODY') {
                        upgradeTableBodySkeleton(node, false);
                    } else if (node.matches && node.matches('.empty-state-box, .market-records, .activity-feed-list, .record-grid, [data-skeleton-target]')) {
                        upgradeContainerLoadingSkeleton(node);
                    }

                    if (node.matches && node.matches(FLOATING_BAR_SELECTORS)) {
                        observeFloatingBarElement(node, 1);
                    }
                    if (node.querySelectorAll) {
                        node.querySelectorAll(FLOATING_BAR_SELECTORS).forEach((child, idx) => {
                            observeFloatingBarElement(child, idx + 1);
                        });
                    }
                });
            });
        });
        mutObserver.observe(mainContent, { childList: true, subtree: true });
    }
}
window.initGlobalFloatingBarLazyLoading = initGlobalFloatingBarLazyLoading;

// Run auth check on load
checkAuth();

document.addEventListener('DOMContentLoaded', () => {
    if (!isAuthPage()) {
        loadSidebar();
    }
    initResponsiveLayout();
    if (!isAuthPage()) {
        initGlobalNotificationBell();
        initGlobalFloatingBarLazyLoading();
    }
});

// Synchronize avatar updates in real-time across tabs and modules
window.addEventListener('katok-avatar-changed', () => {
    if (!isAuthPage() && typeof loadSidebar === 'function') {
        loadSidebar();
    }
});
window.addEventListener('storage', (e) => {
    if (e.key === 'user' || (e.key && (e.key.startsWith('user_avatar') || e.key.startsWith('clenro_profile_overrides')))) {
        if (!isAuthPage() && typeof loadSidebar === 'function') {
            loadSidebar();
        }
    }
});

/*
|--------------------------------------------------------------------------
| BRANDED KATOKKALINIS NOTIFICATION & CONFIRMATION DIALOG SYSTEM
|--------------------------------------------------------------------------
| Replaces native browser alert()/confirm() ("localhost:3000 says") across
| every web module with a clean, themed, accessible KatokKalinis modal.
*/
(function initKatokDialogSystem() {
    const ICONS = {
        success: '<svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>',
        danger: '<svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>',
        warning: '<svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>',
        info: '<svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>'
    };

    function openKatokDialog(opts = {}) {
        return new Promise((resolve) => {
            const existing = document.getElementById('kk-global-dialog-backdrop');
            if (existing) existing.remove();

            const variant = ['success', 'danger', 'warning', 'info'].includes(opts.variant) ? opts.variant : 'success';
            const mode = opts.mode === 'alert' ? 'alert' : 'confirm';
            const badgeText = opts.badge || 'KatokKalinis Notification';
            const titleText = opts.title || (mode === 'confirm' ? 'Confirm Action' : 'Notice');
            const messageText = opts.message || '';
            const confirmText = opts.confirmText || (mode === 'confirm' ? 'Confirm' : 'Got it');
            const cancelText = opts.cancelText || 'Cancel';
            const details = Array.isArray(opts.details) ? opts.details.filter(d => d && d.label) : [];
            const listItems = Array.isArray(opts.items) ? opts.items : [];

            const detailsHtml = details.length > 0
                ? `<div class="kk-dialog-details">${details.map(d => `
                    <div class="kk-dialog-detail-row">
                        <span class="kk-dialog-detail-label">${escapeHtml(d.label)}</span>
                        <span class="kk-dialog-detail-val">${escapeHtml(d.value ?? '-')}</span>
                    </div>`).join('')}</div>`
                : '';

            const listHtml = listItems.length > 0
                ? `<div class="kk-dialog-list">${listItems.map(item => `
                    <div class="kk-dialog-list-item">${escapeHtml(item)}</div>`).join('')}</div>`
                : '';

            const backdrop = document.createElement('div');
            backdrop.id = 'kk-global-dialog-backdrop';
            backdrop.className = 'kk-dialog-backdrop';
            backdrop.setAttribute('role', 'dialog');
            backdrop.setAttribute('aria-modal', 'true');
            backdrop.innerHTML = `
                <div class="kk-dialog-card variant-${variant}">
                    <div class="kk-dialog-accent"></div>
                    <div class="kk-dialog-topbar">
                        <span class="kk-dialog-brand">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                            ${escapeHtml(badgeText)}
                        </span>
                        <button type="button" class="kk-dialog-close" aria-label="Close">&times;</button>
                    </div>
                    <div class="kk-dialog-body">
                        <div class="kk-dialog-head-row">
                            <div class="kk-dialog-icon">${ICONS[variant] || ICONS.info}</div>
                            <div class="kk-dialog-text-col">
                                <h3 class="kk-dialog-title">${escapeHtml(titleText)}</h3>
                                ${messageText ? `<p class="kk-dialog-message">${escapeHtml(messageText)}</p>` : ''}
                            </div>
                        </div>
                        ${detailsHtml}
                        ${listHtml}
                    </div>
                    <div class="kk-dialog-actions">
                        ${mode === 'confirm' ? `<button type="button" class="kk-dialog-btn kk-dialog-btn-cancel">${escapeHtml(cancelText)}</button>` : ''}
                        <button type="button" class="kk-dialog-btn kk-dialog-btn-confirm">${escapeHtml(confirmText)}</button>
                    </div>
                </div>
            `;

            document.body.appendChild(backdrop);
            requestAnimationFrame(() => backdrop.classList.add('active'));

            const confirmBtn = backdrop.querySelector('.kk-dialog-btn-confirm');
            const cancelBtn = backdrop.querySelector('.kk-dialog-btn-cancel');
            const closeBtn = backdrop.querySelector('.kk-dialog-close');

            let settled = false;
            const finish = (result) => {
                if (settled) return;
                settled = true;
                document.removeEventListener('keydown', onKeyDown, true);
                backdrop.classList.remove('active');
                setTimeout(() => backdrop.remove(), 170);
                resolve(result);
            };

            const onKeyDown = (e) => {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                    finish(false);
                } else if (e.key === 'Enter' && document.activeElement !== cancelBtn) {
                    e.preventDefault();
                    e.stopPropagation();
                    finish(true);
                }
            };

            document.addEventListener('keydown', onKeyDown, true);
            backdrop.addEventListener('click', (e) => {
                if (e.target === backdrop) finish(false);
            });
            if (closeBtn) closeBtn.addEventListener('click', () => finish(false));
            if (cancelBtn) cancelBtn.addEventListener('click', () => finish(false));
            if (confirmBtn) {
                confirmBtn.addEventListener('click', () => finish(true));
                setTimeout(() => confirmBtn.focus(), 40);
            }
        });
    }

    window.showConfirmDialog = function showConfirmDialog(options) {
        if (typeof options === 'string') {
            return openKatokDialog({ mode: 'confirm', message: options });
        }
        return openKatokDialog({ ...(options || {}), mode: 'confirm' });
    };

    window.showAlertDialog = function showAlertDialog(options) {
        if (typeof options === 'string') {
            return openKatokDialog({ mode: 'alert', variant: 'info', message: options });
        }
        return openKatokDialog({ variant: 'info', ...(options || {}), mode: 'alert' });
    };
})();




