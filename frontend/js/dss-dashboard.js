document.addEventListener('DOMContentLoaded', () => {
    checkAuth();
    const role = getUserRole();
    if (role !== 'super_admin') {
        alert('Access denied. CLENRO Super Admin privileges required.');
        window.location.href = getHomePage(role);
        return;
    }
    loadSidebar();

    const today = new Date().toISOString().split('T')[0];
    const dateInput = document.getElementById('dispatch-date');
    if (dateInput) dateInput.value = today;
    const rcDate = document.getElementById('rc-date');
    if (rcDate) rcDate.value = today;

    loadReferenceDropdowns();
    loadMasterOverview();
    loadDssDashboard(false);
    loadRoutesOverviewAndTimeline();
    loadTripsTable();
    loadOpenIncidents();

    // Auto-refresh live monitoring every 30 seconds
    setInterval(() => {
        loadMasterOverview();
    }, 30000);
});

function switchDssTab(tabName, btn) {
    document.querySelectorAll('.dss-tab').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.dss-panel').forEach(p => p.classList.remove('active'));
    if (btn) btn.classList.add('active');
    const panel = document.getElementById(`tab-${tabName}`);
    if (panel) panel.classList.add('active');

    if (tabName === 'routes') { loadMasterOverview(); loadRoutesOverviewAndTimeline(); loadTripsTable(); loadOpenIncidents(); }
    if (tabName === 'fleet') { loadFleetOverview(); loadFleetMaintenance(); loadFleetAlerts(); }
    if (tabName === 'reassignments') loadDssDashboard(false);
    if (tabName === 'disposal') { loadVerifications(); loadTruckUtilization(); loadBarangayPerformance(); }
    if (tabName === 'hotspots') { generateDssRecommendations(false); loadHotspotRankings(); }
    if (tabName === 'infra') { loadDssRoutes(); loadCheckpoints(); loadRoadClosures(); }
}

async function loadReferenceDropdowns() {
    try {
        const [brgyRes, truckRes, userRes] = await Promise.all([
            apiRequest('/barangays'),
            apiRequest('/trucks'),
            apiRequest('/users')
        ]);

        const barangays = brgyRes?.barangays || brgyRes?.data || [];
        const brgyOpts = barangays.map(b => `<option value="${b.id}">${escapeHtml(b.name)}</option>`).join('');
        ['dispatch-barangay', 'cp-barangay', 'rc-barangay'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.innerHTML = brgyOpts;
        });

        const trucks = (truckRes?.trucks || []).filter(t => t.is_active !== false && t.maintenance_status !== 'in_maintenance');
        const truckSelect = document.getElementById('dispatch-truck');
        if (truckSelect) {
            truckSelect.innerHTML = trucks.map(t =>
                `<option value="${t.id}">${escapeHtml(t.truck_number)} (${escapeHtml(t.plate_number)}) - ${(t.size || 'medium').toUpperCase()} (${t.capacity_tons || 5}t) [${t.maintenance_status}]</option>`
            ).join('');
        }

        const users = userRes?.users || userRes?.data || [];
        window._allDssUsers = users;
        const drivers = users.filter(u => (u.roles || []).some(r => r.name === 'driver'));
        const driverSelect = document.getElementById('dispatch-driver');
        if (driverSelect) {
            driverSelect.innerHTML = drivers.map(d => {
                const avail = d.availability_status || 'available';
                const tag = avail !== 'available' ? ` [${avail.toUpperCase()}]` : '';
                return `<option value="${d.id}">${escapeHtml(d.name)} (${escapeHtml(d.email)})${tag}</option>`;
            }).join('');
        }
        const crewSelect = document.getElementById('crew-user-select');
        if (crewSelect) {
            crewSelect.innerHTML = users
                .filter(u => (u.roles || []).some(r => ['driver', 'crew', 'collector', 'admin', 'barangay_admin'].includes(r.name)) || (u.roles || []).length > 0)
                .map(u => `<option value="${u.id}">${escapeHtml(u.name)} (${escapeHtml((u.roles || []).map(r => r.name).join(', ') || 'staff')})</option>`)
                .join('');
        }
    } catch (e) {
        console.error('Failed loading reference dropdowns:', e);
    }
}

async function loadDssDashboard(refreshRecs = false) {
    try {
        const res = await apiRequest('/dss/clenro-overview');
        if (!res?.success) return;

        const c = res.collection_overview;
        const kpiCollEl = document.getElementById('kpi-collection');
        if (kpiCollEl) kpiCollEl.innerHTML = [
            kpi('Total Scheduled', c.total_scheduled),
            kpi('To Dispatch', c.to_dispatch),
            kpi('In Transit', c.in_transit),
            kpi('In Progress', c.in_progress),
            kpi('Completed', c.completed, '#16a34a'),
            kpi('Delayed Trips', c.delayed, '#d97706'),
            kpi('With Incidents', c.with_incidents, '#dc2626')
        ].join('');

        const f = res.fleet_overview;
        const kpiFleetEl = document.getElementById('kpi-fleet');
        if (kpiFleetEl) kpiFleetEl.innerHTML = [
            kpi('Total Registered', f.total_vehicles),
            kpi('Available', f.available, '#16a34a'),
            kpi('Assigned / On Route', f.assigned_on_route, '#2563eb'),
            kpi('In Maintenance', f.in_maintenance, '#dc2626'),
            kpi('Maintenance Needed', f.maintenance_needed, '#d97706'),
            kpi('No Maintenance Needed', f.no_maintenance_needed, '#16a34a')
        ].join('');

        const cap = res.capacity_monitoring;
        const mc = res.manpower_and_capacity || {};
        const kpiCapEl = document.getElementById('kpi-capacity');
        if (kpiCapEl) kpiCapEl.innerHTML = [
            kpi('Trucks at 50% (Half)', cap.at_50, '#2563eb'),
            kpi('Trucks at 70% (High)', cap.at_70, '#d97706'),
            kpi('Trucks at 100% (Full)', cap.at_100, '#dc2626'),
            kpi('Pending Backup Approvals', (cap.pending_reassignments || []).length, '#7c3aed'),
            kpi('Manpower Rate', `${mc.manpower_rate_pct ?? 0}% (${mc.available_drivers ?? 0}/${mc.total_drivers ?? 0})`, '#15803d'),
            kpi('Fleet Capacity Ready', `${mc.capacity_availability_pct ?? 0}% (${mc.available_capacity_tons ?? 0}t)`, '#0284c7'),
            kpi('Total Collected Volume', `${mc.total_collected_tons ?? 0} tons`, '#166534')
        ].join('');

        renderReassignments(cap.pending_reassignments || []);
        renderAlerts(res.alerts || {});
        updateRoute4MeKpis(c, f, cap, mc, res.alerts || {});
        if (refreshRecs && typeof loadRecommendations === 'function') loadRecommendations(true);
    } catch (e) {
        console.error(e);
    }
}

function updateRoute4MeKpis(c, f, cap, mc, alerts) {
    const totalTrips = c.total_scheduled || 0;
    const completedTrips = c.completed || 0;
    const routePct = totalTrips > 0 ? Math.round((completedTrips / totalTrips) * 100) : 0;

    const setEl = (id, html) => { const el = document.getElementById(id); if (el) el.innerHTML = html; };
    setEl('r4m-routes-pct', `${routePct}%`);
    const rRing = document.getElementById('r4m-routes-ring');
    if (rRing) rRing.style.setProperty('--pct', `${routePct}%`);
    setEl('r4m-routes-sub', `${completedTrips} of ${totalTrips} trips`);
    setEl('r4m-routes-meta', `Planned <strong>${c.to_dispatch ?? 0}</strong><br>In Transit <strong>${(c.in_transit ?? 0) + (c.in_progress ?? 0)}</strong><br>Completed <strong>${completedTrips}</strong>`);

    const mpPct = Math.round(mc.manpower_rate_pct ?? 0);
    setEl('r4m-mp-pct', `${mpPct}%`);
    const mRing = document.getElementById('r4m-mp-ring');
    if (mRing) mRing.style.setProperty('--pct', `${mpPct}%`);
    setEl('r4m-mp-sub', `${mc.available_drivers ?? 0} of ${mc.total_drivers ?? 0} drivers ready`);
    setEl('r4m-mp-meta', `Drivers <strong>${mc.available_drivers ?? 0}/${mc.total_drivers ?? 0}</strong><br>Trucks <strong>${f.available ?? 0}/${f.total_vehicles ?? 0}</strong><br>Capacity <strong>${mc.capacity_availability_pct ?? 0}%</strong>`);

    setEl('r4m-tons-val', `${mc.total_collected_tons ?? 0}t`);
    setEl('r4m-cap-meta', `50%: <strong>${cap.at_50 ?? 0}</strong><br>70%: <strong>${cap.at_70 ?? 0}</strong><br>100%: <strong>${cap.at_100 ?? 0}</strong>`);

    const openInc = (alerts.open_incidents || []).length + (c.delayed || 0);
    setEl('r4m-cp-meta', `Delayed <strong>${c.delayed ?? 0}</strong><br>Completed <strong>${completedTrips}</strong><br>Incidents <strong>${openInc}</strong>`);
}

async function loadRoutesOverviewAndTimeline() {
    try {
        const [routesRes, tripsRes] = await Promise.all([
            apiRequest('/dss/routes'),
            apiRequest('/dss/trips')
        ]);
        const routes = routesRes?.routes || [];
        const trips = tripsRes?.trips || [];
        const colors = ['#f97316', '#2563eb', '#16a34a', '#9333ea', '#0891b2'];

        let totalStops = 0;
        let scannedStops = 0;

        const tbody = document.getElementById('r4m-routes-tbody');
        const tlContainer = document.getElementById('r4m-timeline-rows');
        if (!tbody || !tlContainer) return;

        if (routes.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7">No active routes found.</td></tr>';
            tlContainer.innerHTML = '<p style="color:#6b7280;font-size:13px;">No routes to display.</p>';
            return;
        }

        tbody.innerHTML = routes.map((r, idx) => {
            const color = colors[idx % colors.length];
            const brgys = r.barangays || [];
            const brgyIds = new Set(brgys.map(b => b.id));
            const routeTrip = trips.find(t => brgyIds.has(t.barangay_id)) || null;
            const totalCp = routeTrip ? (routeTrip.total_checkpoints || brgys.length || 1) : (brgys.length || 10);
            const doneCp = routeTrip ? (routeTrip.scanned_checkpoints || 0) : 0;
            const pct = routeTrip ? (routeTrip.progress_percentage ?? Math.round((doneCp / totalCp) * 100)) : 0;

            totalStops += totalCp;
            scannedStops += doneCp;

            const statusLabel = routeTrip ? routeTrip.status.replace(/_/g, ' ') : 'Planned';
            const statusClass = routeTrip
                ? (routeTrip.status === 'completed' ? 'badge-green' : routeTrip.is_delayed ? 'badge-amber' : 'badge-blue')
                : 'badge-gray';

            return `
                <tr>
                    <td><span class="route-color-bar" style="background:${color};"></span><strong>#${r.route_number}</strong></td>
                    <td>
                        <button class="btn btn-secondary" style="padding:4px 10px;font-size:11.5px;" onclick="document.getElementById('zone-drilldown')?.scrollIntoView({behavior:'smooth'})">View Stops</button>
                    </td>
                    <td>
                        <strong>${escapeHtml(r.name)} (${escapeHtml(r.route_code)})</strong>
                        <div style="font-size:11.5px;color:#6b7280;">${escapeHtml(r.sector || '')} · ${brgys.length || 10} Barangays · ${escapeHtml(r.schedule_days || '')}</div>
                    </td>
                    <td>${routeTrip?.driver ? escapeHtml(routeTrip.driver.name) : '<span style="color:#9ca3af;">Unassigned</span>'}</td>
                    <td>${routeTrip?.truck ? `${escapeHtml(routeTrip.truck.truck_number)} (${escapeHtml(routeTrip.truck.plate_number)})` : escapeHtml(r.default_truck_code || '—')}</td>
                    <td><span class="badge ${statusClass}">${escapeHtml(statusLabel)}</span></td>
                    <td>
                        <div class="prog-wrap">
                            <div class="prog-track"><div class="prog-fill" style="width:${pct}%;background:${color};"></div></div>
                            <strong style="font-size:12px;">${pct}%</strong>
                        </div>
                    </td>
                </tr>
            `;
        }).join('');

        const cpPct = totalStops > 0 ? Math.round((scannedStops / totalStops) * 100) : 0;
        const cpPctEl = document.getElementById('r4m-cp-pct');
        if (cpPctEl) cpPctEl.textContent = `${cpPct}%`;
        const cpRing = document.getElementById('r4m-cp-ring');
        if (cpRing) cpRing.style.setProperty('--pct', `${cpPct}%`);
        const cpSub = document.getElementById('r4m-cp-sub');
        if (cpSub) cpSub.textContent = `${scannedStops} of ${totalStops} QR stops`;

        tlContainer.innerHTML = routes.map((r, idx) => {
            const brgys = r.barangays || [];
            const stopCount = brgys.length || 10;
            const brgyIds = new Set(brgys.map(b => b.id));
            const routeTrip = trips.find(t => brgyIds.has(t.barangay_id)) || null;
            const scannedCount = routeTrip ? (routeTrip.scanned_checkpoints || 0) : 0;

            const pills = ['<span class="tl-stop tl-depot" title="Depot 06:00">Depot</span>'];
            for (let i = 0; i < stopCount; i++) {
                const bName = brgys[i]?.name || `Stop ${i + 1}`;
                const cls = i < scannedCount ? 'tl-done' : (routeTrip?.is_delayed && i === scannedCount ? 'tl-delayed' : 'tl-pending');
                pills.push(`<span class="tl-stop ${cls}" title="${escapeHtml(bName)}">${i + 1}</span>`);
            }

            return `
                <div class="timeline-row">
                    <div class="timeline-route-meta">
                        <strong>${escapeHtml(r.name)} (${escapeHtml(r.route_code)})</strong>
                        <div style="font-size:11px;color:#6b7280;">${routeTrip?.driver ? escapeHtml(routeTrip.driver.name) : 'Pending Driver'} · ${escapeHtml((r.schedule_time || '06:00').slice(0, 5))}</div>
                    </div>
                    <div class="timeline-track">${pills.join('')}</div>
                </div>
            `;
        }).join('');
    } catch (e) {
        console.error('Failed loading routes overview:', e);
    }
}

function kpi(label, val, color = '#111827') {
    return `<div class="kpi-card"><div class="kpi-label">${escapeHtml(label)}</div><div class="kpi-value" style="color:${color};">${val ?? 0}</div></div>`;
}

function renderAlerts(alerts) {
    const el = document.getElementById('alerts-container');
    if (!el) return;
    const items = [];
    (alerts.full_trucks || []).forEach(t => items.push(`<div style="padding:8px 0;border-bottom:1px solid #f3f4f6;"><span class="badge badge-red">100% FULL</span> Trip <strong>${escapeHtml(t.trip_code)}</strong> (${escapeHtml(t.truck?.truck_number)}) in ${escapeHtml(t.barangay?.name)} requires backup truck approval.</div>`));
    (alerts.open_incidents || []).forEach(i => items.push(`<div style="padding:8px 0;border-bottom:1px solid #f3f4f6;"><span class="badge badge-amber">INCIDENT</span> ${escapeHtml(i.category)}: ${escapeHtml(i.description)} (Trip ${escapeHtml(i.trip?.trip_code)})</div>`));
    (alerts.delayed_trips || []).forEach(d => items.push(`<div style="padding:8px 0;border-bottom:1px solid #f3f4f6;"><span class="badge badge-amber">DELAYED</span> Trip <strong>${escapeHtml(d.trip_code)}</strong> in ${escapeHtml(d.barangay?.name)} (${escapeHtml(d.truck?.truck_number)})</div>`));
    (alerts.active_road_closures || []).forEach(r => items.push(`<div style="padding:8px 0;border-bottom:1px solid #f3f4f6;"><span class="badge badge-blue">ROAD CLOSURE</span> ${escapeHtml(r.barangay?.name)}: ${escapeHtml(r.title)} (${escapeHtml(r.closure_type)})</div>`));
    el.innerHTML = items.length ? items.join('') : '<p style="color:#6b7280;margin:0;">No active alerts or exceptions.</p>';
}

function renderReassignments(list) {
    const el = document.getElementById('reassignments-list');
    if (!list.length) {
        el.innerHTML = '<p style="color:#6b7280;margin:0;">No pending backup truck reassignments.</p>';
        return;
    }
    el.innerHTML = list.map(r => `
        <div style="border:1px solid #e5e7eb;border-radius:8px;padding:12px;margin-bottom:10px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
            <div>
                <div><strong>Trip ${escapeHtml(r.original_trip?.trip_code)}</strong> (${escapeHtml(r.original_trip?.barangay?.name)}) — <span class="badge badge-red">${escapeHtml(r.trigger_type)}</span></div>
                <div style="font-size:12.5px;color:#374151;margin-top:4px;">${escapeHtml(r.reason)}</div>
                <div style="font-size:12px;color:#6b7280;margin-top:3px;">Original: ${escapeHtml(r.original_truck?.truck_number)} → Recommended Backup: <strong>${escapeHtml(r.backup_truck?.truck_number)} (${escapeHtml(r.backup_truck?.plate_number)})</strong> | Remaining Checkpoints: ${(r.remaining_checkpoint_ids || []).length}</div>
            </div>
            <div style="display:flex;gap:8px;">
                <button class="btn btn-primary" onclick="decideReassignment(${r.id}, 'approve')">Approve Backup</button>
                <button class="btn btn-secondary" onclick="decideReassignment(${r.id}, 'reject')">Reject</button>
            </div>
        </div>
    `).join('');
}

async function decideReassignment(id, action) {
    if (!confirm(`Are you sure you want to ${action} this backup truck reassignment?`)) return;
    try {
        const res = await apiRequest(`/dss/reassignments/${id}/${action}`, 'POST', {});
        alert(res.message);
        loadDssDashboard();
    } catch (e) {
        alert(e.message);
    }
}

async function fetchTruckRecommendation() {
    const barangayId = document.getElementById('dispatch-barangay').value;
    const date = document.getElementById('dispatch-date').value;
    if (!barangayId) return;
    try {
        const res = await apiRequest(`/dss/recommend-truck?barangay_id=${barangayId}&collection_date=${date}`);
        const rec = res.recommendation;
        const box = document.getElementById('truck-recommendation-box');
        if (!box) return;
        box.style.display = 'block';
        if (!rec.recommended_truck) {
            box.innerHTML = `<div class="rec-box" style="background:#fef2f2;border-color:#fca5a5;">No available trucks found (vehicles In Maintenance or currently dispatched are excluded). Consider rescheduling.</div>`;
            return;
        }
        document.getElementById('dispatch-truck').value = rec.recommended_truck.id;
        if (rec.recommended_driver?.id) {
            const dSel = document.getElementById('dispatch-driver');
            if (dSel) dSel.value = rec.recommended_driver.id;
        }
        const alts = (rec.alternative_trucks || []).map(a =>
            `${escapeHtml(a.truck_number)} (${escapeHtml((a.size || '').toUpperCase())}, ${a.capacity_tons}t)`
        ).join(' · ');
        const availDrivers = (rec.available_drivers || []).map(d => escapeHtml(d.name)).join(', ');
        const routeTxt = rec.recommended_route ? `${escapeHtml(rec.recommended_route.route_code)} (${escapeHtml(rec.recommended_route.name)})` : 'Unassigned Route';
        const capMatch = rec.capacity_sufficient
            ? '<span class="badge badge-green">Capacity Sufficient</span>'
            : '<span class="badge badge-amber">Review Payload Size</span>';

        box.innerHTML = `
            <div class="rec-box">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
                    <div><strong>DSS Recommended Truck:</strong> ${escapeHtml(rec.recommended_truck.truck_number)} (${escapeHtml(rec.recommended_truck.plate_number)}) — <strong>${escapeHtml((rec.recommended_size || '').toUpperCase())}</strong> (${rec.recommended_truck.capacity_tons}t)</div>
                    ${capMatch}
                </div>
                <div style="font-size:12.5px;margin-top:6px;">
                    <strong>Recommended Driver:</strong> ${rec.recommended_driver ? escapeHtml(rec.recommended_driver.name) : '<span style="color:#dc2626;">None available</span>'}
                    &nbsp;|&nbsp; <strong>Route:</strong> ${routeTxt}
                </div>
                <div style="font-size:12.5px;margin-top:4px;"><strong>Reasoning:</strong> ${escapeHtml(rec.reason)}</div>
                <div style="font-size:12px;color:#4b5563;margin-top:4px;">
                    Basis: <strong>${escapeHtml(rec.data_sufficiency)}</strong> · Checkpoints: ${rec.supporting_data.active_checkpoints} · Historical Avg: ${rec.supporting_data.avg_estimated_tons}t (${rec.supporting_data.historical_trips_count} trips, ${rec.supporting_data.historical_logs_count} logs) · Active Closures: ${rec.supporting_data.active_road_closures}
                </div>
                ${alts ? `<div style="font-size:11.5px;color:#374151;margin-top:4px;"><strong>Alternatives:</strong> ${alts}</div>` : ''}
                ${availDrivers ? `<div style="font-size:11.5px;color:#374151;margin-top:2px;"><strong>Available Drivers (${(rec.available_drivers || []).length}):</strong> ${availDrivers}</div>` : ''}
            </div>
        `;
    } catch (e) {
        alert(e.message);
    }
}

function getTruckRecommendation() {
    return fetchTruckRecommendation();
}

async function dispatchTrip() {
    try {
        const startEl = document.getElementById('dispatch-time') || document.getElementById('dispatch-start');
        const destTypeEl = document.getElementById('dispatch-dest-type');
        const res = await apiRequest('/dss/trips', 'POST', {
            barangay_id: document.getElementById('dispatch-barangay').value,
            collection_date: document.getElementById('dispatch-date').value,
            expected_start_time: startEl ? startEl.value : '06:30',
            disposal_destination: document.getElementById('dispatch-destination').value,
            final_destination_type: destTypeEl ? destTypeEl.value : 'sanitary_landfill',
            truck_id: document.getElementById('dispatch-truck').value,
            driver_id: document.getElementById('dispatch-driver').value,
            crew_names: document.getElementById('dispatch-crew').value
        });
        alert(res.message);
        loadMasterOverview();
        loadTripsTable();
        loadRoutesOverviewAndTimeline();
        loadDssDashboard();
    } catch (e) {
        alert(e.message);
    }
}

async function loadTripsTable() {
    try {
        const res = await apiRequest('/dss/trips');
        const tbody = document.getElementById('trips-tbody');
        if (!tbody) return;
        const trips = res.trips || [];
        tbody.innerHTML = trips.length ? trips.map(t => `
            <tr>
                <td><strong>${escapeHtml(t.trip_code)}</strong><br><span class="qr-pill">${escapeHtml(t.trip_qr_code)}</span></td>
                <td>${escapeHtml(t.barangay?.name)}<br><small>${escapeHtml(t.collection_date)}</small></td>
                <td>${escapeHtml(t.truck?.truck_number)}<br><span class="qr-pill">${escapeHtml(t.truck?.qr_code || '')}</span></td>
                <td>${escapeHtml(t.driver?.name || 'Unassigned')}${t.crew_count ? `<br><small style="color:#6b7280;">+${t.crew_count} crew</small>` : ''}</td>
                <td><span class="badge ${t.status === 'completed' ? 'badge-green' : t.status === 'exception' ? 'badge-red' : 'badge-blue'}">${escapeHtml(t.status)}${t.is_manual_override ? ' (MANUAL)' : ''}</span></td>
                <td>${t.scanned_checkpoints || 0}/${t.total_checkpoints || 0} (${t.progress_percentage || 0}%)</td>
                <td>${t.latest_capacity_pct ? t.latest_capacity_pct + '%' : '—'}</td>
                <td style="white-space:nowrap;">
                    <button class="btn btn-secondary" style="padding:4px 8px;font-size:11px;" onclick="openTripTimelineModal(${t.id}, '${escapeHtml(t.trip_code)}')">Timeline</button>
                    <button class="btn btn-secondary" style="padding:4px 8px;font-size:11px;" onclick="openCrewModal(${t.id}, '${escapeHtml(t.trip_code)}')">Crew</button>
                    <button class="btn btn-outline" style="padding:4px 8px;font-size:11px;" onclick="promptReschedule(${t.id}, '${escapeHtml(t.trip_code)}')">Reschedule</button>
                    <button class="btn btn-outline" style="padding:4px 8px;font-size:11px;" onclick="promptManualOverride(${t.id}, '${escapeHtml(t.trip_code)}')">Override</button>
                </td>
            </tr>
        `).join('') : '<tr><td colspan="8">No trips scheduled yet.</td></tr>';
    } catch (e) {
        console.error(e);
    }
}

async function addNewBarangay() {
    const name = document.getElementById('new-brgy-name')?.value?.trim();
    const route_number = document.getElementById('new-brgy-route')?.value;
    const description = document.getElementById('new-brgy-desc')?.value?.trim();
    if (!name) return alert('Please enter a Barangay name.');
    try {
        const res = await apiRequest('/barangays', 'POST', { name, route_number: Number(route_number), description });
        alert(res.message);
        document.getElementById('new-brgy-name').value = '';
        document.getElementById('new-brgy-desc').value = '';
        await loadReferenceDropdowns();
    } catch (e) { alert(e.message); }
}

async function promptReschedule(tripId, tripCode) {
    const newDate = prompt(`Reschedule ${tripCode}: Enter new date (YYYY-MM-DD) or leave blank to keep date:`);
    const reason = prompt(`Reason for rescheduling / driver reassignment on ${tripCode}:`, 'Driver unavailable - rescheduled by CLENRO');
    if (!reason) return;
    try {
        const payload = { reason };
        if (newDate && /^\d{4}-\d{2}-\d{2}$/.test(newDate.trim())) payload.collection_date = newDate.trim();
        const res = await apiRequest(`/dss/trips/${tripId}/reschedule`, 'POST', payload);
        alert(res.message);
        loadTripsTable();
    } catch (e) { alert(e.message); }
}

async function promptManualOverride(tripId, tripCode) {
    const status = prompt(`Manual Fallback Override for ${tripCode}.\nEnter status (in_transit, out_for_collection, in_progress, completed, cancelled):`, 'completed');
    if (!status) return;
    const reason = prompt(`Reason for manual override (e.g. automatic QR/GPS failed):`, 'Automatic QR scan failed - verified manually by CLENRO');
    if (!reason) return;
    try {
        const res = await apiRequest(`/dss/trips/${tripId}/manual-override`, 'POST', { status: status.trim(), reason });
        alert(res.message);
        loadTripsTable();
        loadDssDashboard();
    } catch (e) { alert(e.message); }
}

async function submitDisposalRecord() {
    try {
        const res = await apiRequest('/dss/disposals', 'POST', {
            trip_qr_code: document.getElementById('disposal-qr').value,
            destination_name: document.getElementById('disposal-dest').value,
            gross_weight_kg: document.getElementById('disposal-gross').value || null,
            tare_weight_kg: document.getElementById('disposal-tare').value || null,
            status: document.getElementById('disposal-status').value
        });
        alert(res.message);
        loadVerifications();
        loadDssDashboard();
    } catch (e) {
        alert(e.message);
    }
}

async function loadVerifications() {
    try {
        const res = await apiRequest('/dss/verifications');
        const tbody = document.getElementById('verifications-tbody');
        const list = res.verifications || [];
        tbody.innerHTML = list.length ? list.map(v => `
            <tr>
                <td><strong>${escapeHtml(v.trip?.trip_code)}</strong></td>
                <td>${escapeHtml(v.trip?.barangay?.name)} / ${escapeHtml(v.trip?.truck?.truck_number)}</td>
                <td>${v.dispatch_verified ? '✅' : '❌'}</td>
                <td>${v.checkpoints_verified ? '✅' : '❌'}</td>
                <td>${v.disposal_verified ? '✅' : '❌'}</td>
                <td><span class="badge ${v.verification_status === 'verified' ? 'badge-green' : v.verification_status === 'needs_review' ? 'badge-amber' : 'badge-red'}">${escapeHtml(v.verification_status)}</span></td>
                <td>${(v.discrepancies || []).map(d => escapeHtml(d)).join('<br>') || 'None'}</td>
                <td><button class="btn btn-secondary" onclick="reviewVerificationPrompt(${v.id})">Review</button></td>
            </tr>
        `).join('') : '<tr><td colspan="8">No verification records yet.</td></tr>';
    } catch (e) { console.error(e); }
}

async function reviewVerificationPrompt(id) {
    const remarks = prompt('Enter CLENRO audit remarks:');
    if (remarks === null) return;
    const status = confirm('Mark as VERIFIED? (Cancel = Needs Review)') ? 'verified' : 'needs_review';
    await apiRequest(`/dss/verifications/${id}/review`, 'POST', { verification_status: status, clenro_remarks: remarks });
    loadVerifications();
}

async function loadRecommendations(refresh = false) {
    try {
        const res = await apiRequest(`/dss/recommendations?refresh=${refresh ? 1 : 0}`);
        const el = document.getElementById('recommendations-list');
        const list = res.recommendations || [];
        el.innerHTML = list.length ? list.map(r => `
            <div style="border:1px solid #e5e7eb;border-radius:8px;padding:12px;margin-bottom:8px;display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                <div>
                    <span class="badge ${r.priority === 'critical' ? 'badge-red' : r.priority === 'high' ? 'badge-amber' : 'badge-blue'}">${escapeHtml(r.priority)}</span>
                    <strong>${escapeHtml(r.title)}</strong> <small style="color:#6b7280;">[${escapeHtml(r.status)}]</small>
                    <div style="font-size:12.5px;margin-top:4px;">${escapeHtml(r.explanation)}</div>
                    <div style="font-size:12px;color:#15803d;margin-top:2px;">Suggested: ${escapeHtml(r.suggested_action)}</div>
                </div>
                ${r.status === 'pending' ? `
                <div style="display:flex;gap:6px;align-items:center;">
                    <button class="btn btn-primary" onclick="reviewRec(${r.id}, 'approved')">Approve</button>
                    <button class="btn btn-secondary" onclick="reviewRec(${r.id}, 'dismissed')">Dismiss</button>
                </div>` : ''}
            </div>
        `).join('') : '<p style="color:#6b7280;margin:0;">No recommendations available. Click Generate Fresh Recommendations.</p>';
    } catch (e) { console.error(e); }
}

async function reviewRec(id, status) {
    await apiRequest(`/dss/recommendations/${id}/review`, 'POST', { status });
    loadRecommendations(false);
}

async function loadHotspots() {
    try {
        const res = await apiRequest('/dss/hotspots');
        const cfg = res.config || {};
        document.getElementById('hw-complaints').value = cfg.weight_complaints ?? 3;
        document.getElementById('hw-missed').value = cfg.weight_missed_collections ?? 4;
        document.getElementById('hw-delayed').value = cfg.weight_delayed_collections ?? 2;
        document.getElementById('hw-pileup').value = cfg.weight_pileup_reports ?? 2.5;
        document.getElementById('hw-incidents').value = cfg.weight_incidents ?? 1.5;

        const tbody = document.getElementById('hotspots-tbody');
        tbody.innerHTML = (res.rankings || []).slice(0, 20).map((h, i) => `
            <tr>
                <td>#${i + 1} <strong>${escapeHtml(h.barangay_name)}</strong></td>
                <td>${h.total_complaints}</td>
                <td>${h.pileup_reports}</td>
                <td>${h.missed_collections}</td>
                <td>${h.delayed_collections}</td>
                <td>${h.recent_incidents}</td>
                <td><strong>${h.hotspot_score}</strong></td>
                <td><span class="badge ${h.risk_category === 'Critical' ? 'badge-red' : h.risk_category === 'High' ? 'badge-amber' : h.risk_category === 'Moderate' ? 'badge-blue' : 'badge-green'}">${escapeHtml(h.risk_category)}</span></td>
                <td style="font-size:12px;">${escapeHtml(h.recommended_action)}</td>
            </tr>
        `).join('');
    } catch (e) { console.error(e); }
}

async function saveHotspotWeights() {
    try {
        await apiRequest('/dss/hotspots/config', 'PUT', {
            weight_complaints: parseFloat(document.getElementById('hw-complaints').value),
            weight_missed_collections: parseFloat(document.getElementById('hw-missed').value),
            weight_delayed_collections: parseFloat(document.getElementById('hw-delayed').value),
            weight_pileup_reports: parseFloat(document.getElementById('hw-pileup').value),
            weight_incidents: parseFloat(document.getElementById('hw-incidents').value),
            threshold_moderate: 10,
            threshold_high: 25,
            threshold_critical: 50
        });
        alert('Hotspot scoring weights updated.');
        loadHotspots();
    } catch (e) { alert(e.message); }
}

async function createCheckpoint() {
    try {
        const res = await apiRequest('/dss/checkpoints', 'POST', {
            barangay_id: document.getElementById('cp-barangay').value,
            name: document.getElementById('cp-name').value,
            purok: document.getElementById('cp-purok').value,
            expected_arrival_time: document.getElementById('cp-time').value
        });
        alert(res.message);
        loadCheckpoints();
    } catch (e) { alert(e.message); }
}

async function loadCheckpoints() {
    try {
        const res = await apiRequest('/dss/checkpoints');
        document.getElementById('checkpoints-tbody').innerHTML = (res.checkpoints || []).map(c => `
            <tr>
                <td>${escapeHtml(c.barangay?.name)}</td>
                <td>${c.sequence_order}</td>
                <td>${escapeHtml(c.name)}</td>
                <td>${escapeHtml(c.expected_arrival_time || '—')}</td>
                <td><span class="qr-pill">${escapeHtml(c.qr_code)}</span></td>
            </tr>
        `).join('');
    } catch (e) { console.error(e); }
}

async function createRoadClosure() {
    try {
        const res = await apiRequest('/dss/road-closures', 'POST', {
            barangay_id: document.getElementById('rc-barangay').value,
            title: document.getElementById('rc-title').value,
            closure_type: document.getElementById('rc-type').value,
            start_date: document.getElementById('rc-date').value,
            perimeter_dropoff_point: document.getElementById('rc-dropoff').value
        });
        alert(res.message);
        loadRoadClosures();
    } catch (e) { alert(e.message); }
}

async function loadRoadClosures() {
    try {
        const res = await apiRequest('/dss/road-closures');
        document.getElementById('closures-tbody').innerHTML = (res.road_closures || []).map(r => `
            <tr>
                <td>${escapeHtml(r.barangay?.name)}</td>
                <td>${escapeHtml(r.title)}</td>
                <td>${escapeHtml(r.closure_type)}</td>
                <td>${escapeHtml(r.perimeter_dropoff_point || '—')}</td>
                <td><span class="badge ${r.status === 'active' ? 'badge-red' : 'badge-green'}">${escapeHtml(r.status)}</span></td>
                <td>${r.status === 'active' ? `<button class="btn btn-secondary" onclick="resolveClosure(${r.id})">Resolve</button>` : 'Resolved'}</td>
            </tr>
        `).join('');
    } catch (e) { console.error(e); }
}

async function resolveClosure(id) {
    await apiRequest(`/dss/road-closures/${id}/resolve`, 'POST', {});
    loadRoadClosures();
}

async function runDelayDetection() {
    try {
        const res = await apiRequest('/dss/detect-delays', 'POST', {});
        alert(`Delay detection complete: ${res.delayed_count} delayed trip(s) identified.`);
        loadDssDashboard();
    } catch (e) { alert(e.message); }
}

async function loadDssRoutes() {
    try {
        const res = await apiRequest('/dss/routes?include_inactive=1');
        const tbody = document.getElementById('routes-tbody');
        if (!tbody) return;
        tbody.innerHTML = (res.routes || []).map(r => `
            <tr>
                <td>#${r.route_number}</td>
                <td><span class="qr-pill">${escapeHtml(r.route_code)}</span></td>
                <td><strong>${escapeHtml(r.name)}</strong></td>
                <td>${escapeHtml(r.sector || '—')}</td>
                <td>${escapeHtml(r.schedule_days || '—')} @ ${escapeHtml((r.schedule_time || '').slice(0, 5))}</td>
                <td>${r.estimated_duration_minutes || 180} mins</td>
                <td><span class="badge ${r.is_active ? 'badge-green' : 'badge-gray'}">${r.is_active ? 'Active' : 'Inactive'}</span></td>
                <td>
                    <button class="btn btn-secondary" onclick="toggleDssRoute(${r.id}, ${r.is_active ? 'false' : 'true'})">
                        ${r.is_active ? 'Deactivate' : 'Activate'}
                    </button>
                </td>
            </tr>
        `).join('');
    } catch (e) { console.error(e); }
}

async function createDssRoute() {
    try {
        const res = await apiRequest('/dss/routes', 'POST', {
            route_number: parseInt(document.getElementById('rt-number').value, 10),
            route_code: document.getElementById('rt-code').value.trim(),
            name: document.getElementById('rt-name').value.trim(),
            sector: document.getElementById('rt-sector').value.trim(),
            schedule_days: document.getElementById('rt-days').value.trim(),
            schedule_time: document.getElementById('rt-time').value,
            estimated_duration_minutes: parseInt(document.getElementById('rt-duration').value, 10) || 180
        });
        alert(res.message || 'Route created.');
        loadDssRoutes();
    } catch (e) { alert(e.message || 'Failed to create route.'); }
}

async function toggleDssRoute(id, nextActive) {
    try {
        await apiRequest(`/dss/routes/${id}`, 'PUT', { is_active: nextActive });
        loadDssRoutes();
    } catch (e) { alert(e.message); }
}

function exportPileupCsv() {
    const base = (typeof API_BASE_URL !== 'undefined' ? API_BASE_URL : 'http://127.0.0.1:8000/api');
    window.open(`${base}/public/clenro/pileup-reports/export`, '_blank');
}


// ─── switchDssTab extension: load reassignments when switching to that tab ───
// (uses window assignment to avoid duplicate function declaration)
window._dssTabExtInstalled = true;

// ─── selectDashboardRoute: scroll to route zone ───────────────────────────────
function selectDashboardRoute(routeNum) {
    const zoneEl = document.getElementById('zone-drilldown');
    if (zoneEl) zoneEl.scrollIntoView({ behavior: 'smooth' });
}

// ─── Master Overview: Live Collection Monitoring ─────────────────────────────
async function loadMasterOverview() {
    try {
        const res = await apiRequest('/dss/master-overview');
        if (!res?.success) return;
        const s = res.summary || {};
        const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
        setTxt('mo-trucks', `${s.available_trucks ?? 0}/${s.total_trucks ?? 0}`);
        setTxt('mo-active', s.active_trips ?? 0);
        setTxt('mo-completed', s.completed_today ?? 0);
        setTxt('mo-delayed', s.delayed_trips ?? 0);
        setTxt('mo-emergency', s.emergency_reports ?? 0);
        setTxt('mo-full', s.full_capacity_alerts ?? 0);
        setTxt('mo-waste-today', `${s.total_waste_today_tons ?? 0}t`);
        setTxt('mo-waste-month', `${s.total_waste_month_tons ?? 0}t`);

        const tbody = document.getElementById('live-trips-tbody');
        if (!tbody) return;
        const trips = res.live_trips || [];
        tbody.innerHTML = trips.length ? trips.map(t => {
            const stClass = t.status === 'exception' ? 'badge-red' : (t.is_delayed ? 'badge-amber' : 'badge-blue');
            return `
                <tr>
                    <td><strong>${escapeHtml(t.trip_code)}</strong><br><span class="qr-pill">${escapeHtml(t.trip_qr_code)}</span></td>
                    <td><span class="badge ${stClass}">${escapeHtml((t.status || '').replace(/_/g, ' '))}</span></td>
                    <td>${escapeHtml(t.driver_name || 'Unassigned')}${t.crew_count ? `<br><small style="color:#6b7280;">+${t.crew_count} crew</small>` : ''}</td>
                    <td>${escapeHtml(t.truck_number || '—')} <small>(${escapeHtml(t.plate_number || '—')})</small></td>
                    <td>${escapeHtml(t.barangay_name || '—')}</td>
                    <td>${t.last_checkpoint ? `${escapeHtml(t.last_checkpoint)}<br><small style="color:#6b7280;">${escapeHtml(String(t.last_scan_time || '').slice(11, 16))}</small>` : '<span style="color:#9ca3af;">Depot / En route</span>'}</td>
                    <td>${t.latest_capacity_pct ? `<span class="badge ${t.latest_capacity_pct >= 100 ? 'badge-red' : t.latest_capacity_pct >= 70 ? 'badge-amber' : 'badge-blue'}">${t.latest_capacity_pct}%</span>` : '—'}</td>
                    <td>${escapeHtml(t.disposal_destination || 'Sanitary Landfill')}</td>
                    <td>
                        <button class="btn btn-secondary" style="padding:4px 8px;font-size:11px;" onclick="openTripTimelineModal(${t.id}, '${escapeHtml(t.trip_code)}')">Timeline</button>
                        <button class="btn btn-secondary" style="padding:4px 8px;font-size:11px;" onclick="openCrewModal(${t.id}, '${escapeHtml(t.trip_code)}')">Crew</button>
                    </td>
                </tr>
            `;
        }).join('') : '<tr><td colspan="9" style="text-align:center;color:#6b7280;">No active live trips at the moment.</td></tr>';
    } catch (e) { console.error('loadMasterOverview', e); }
}

// ─── Trip Timeline Drill-Down Modal ──────────────────────────────────────────
async function openTripTimelineModal(tripId, tripCode) {
    const modal = document.getElementById('timeline-modal');
    const title = document.getElementById('tl-modal-title');
    const body = document.getElementById('tl-modal-body');
    if (!modal || !body) return;
    title.textContent = `Trip Timeline — ${tripCode}`;
    body.innerHTML = 'Loading timeline...';
    modal.style.display = 'flex';
    try {
        const res = await apiRequest(`/dss/trips/${tripId}/timeline`);
        const events = res?.timeline || [];
        body.innerHTML = events.length ? events.map(ev => `
            <div style="border-left:3px solid #15803d;padding:6px 12px;margin-bottom:10px;background:#f9fafb;border-radius:0 8px 8px 0;">
                <div style="display:flex;justify-content:space-between;gap:8px;">
                    <strong style="font-size:13px;">${escapeHtml(ev.title)}</strong>
                    <span style="font-size:11px;color:#6b7280;">${escapeHtml((ev.timestamp || '').replace('T', ' ').slice(0, 19))}</span>
                </div>
                <div style="font-size:12px;color:#4b5563;margin-top:2px;">${escapeHtml(ev.detail || '')}</div>
            </div>
        `).join('') : '<p style="color:#6b7280;">No timeline events recorded yet.</p>';
    } catch (e) {
        body.innerHTML = `<p style="color:#dc2626;">${escapeHtml(e.message || 'Failed to load timeline.')}</p>`;
    }
}

// ─── Crew Assignment Modal ───────────────────────────────────────────────────
async function openCrewModal(tripId, tripCode) {
    const modal = document.getElementById('crew-modal');
    if (!modal) return;
    document.getElementById('crew-modal-title').textContent = `Collection Crew — ${tripCode}`;
    document.getElementById('crew-trip-id').value = tripId;
    modal.style.display = 'flex';
    await loadCrewList(tripId);
}

async function loadCrewList(tripId) {
    const body = document.getElementById('crew-list-body');
    if (!body) return;
    body.innerHTML = 'Loading assigned crew...';
    try {
        const res = await apiRequest(`/dss/trips/${tripId}/crew`);
        const crew = res?.crew || [];
        body.innerHTML = crew.length ? crew.map(c => `
            <div style="display:flex;justify-content:space-between;align-items:center;padding:8px 10px;border:1px solid #e5e7eb;border-radius:8px;margin-bottom:6px;">
                <div>
                    <strong>${escapeHtml(c.name)}</strong>
                    <span class="badge badge-green" style="margin-left:6px;">${escapeHtml(c.role || 'crew')}</span>
                    <div style="font-size:11.5px;color:#6b7280;">${escapeHtml(c.email || '')}</div>
                </div>
                <button class="btn btn-secondary" style="padding:4px 10px;font-size:11px;color:#dc2626;" onclick="removeCrewMember(${tripId}, ${c.user_id})">Remove</button>
            </div>
        `).join('') : '<p style="color:#6b7280;font-size:13px;">No crew members assigned to this trip yet.</p>';
    } catch (e) {
        body.innerHTML = `<p style="color:#dc2626;">${escapeHtml(e.message || 'Failed to load crew.')}</p>`;
    }
}

async function assignCrewMember() {
    const tripId = document.getElementById('crew-trip-id').value;
    const userId = document.getElementById('crew-user-select').value;
    const role = document.getElementById('crew-role-select').value;
    if (!tripId || !userId) return;
    try {
        const res = await apiRequest(`/dss/trips/${tripId}/crew`, 'POST', { user_id: Number(userId), role });
        alert(res.message || 'Crew assigned.');
        await loadCrewList(tripId);
        loadTripsTable();
        loadMasterOverview();
    } catch (e) {
        alert(e.message || 'Failed to assign crew.');
    }
}

async function removeCrewMember(tripId, userId) {
    if (!confirm('Remove this crew member from the trip?')) return;
    try {
        await apiRequest(`/dss/trips/${tripId}/crew/${userId}`, 'DELETE');
        await loadCrewList(tripId);
        loadTripsTable();
        loadMasterOverview();
    } catch (e) {
        alert(e.message || 'Failed to remove crew.');
    }
}

// ─── Truck Utilization & Barangay Performance (Tab 3) ────────────────────────
async function loadTruckUtilization() {
    const tbody = document.getElementById('utilization-tbody');
    if (!tbody) return;
    try {
        const res = await apiRequest('/dss/truck-utilization');
        const list = res?.utilization || [];
        tbody.innerHTML = list.length ? list.map(u => `
            <tr>
                <td><strong>${escapeHtml(u.truck_number)}</strong></td>
                <td>${escapeHtml(u.plate_number)}</td>
                <td>${escapeHtml(u.truck_type || '—')}</td>
                <td>${u.capacity_tons ?? 0}t</td>
                <td>${u.completed_trips}/${u.total_trips}</td>
                <td>${u.utilization_rate}%</td>
                <td><strong>${u.total_waste_tons}t</strong></td>
                <td>${u.maintenance_records ?? 0}</td>
                <td>${u.needs_attention
                    ? `<span class="badge badge-red">Needs Attention (${u.breakdown_count ?? 0} breakdowns)</span>`
                    : `<span class="badge badge-green">Healthy</span>`}</td>
            </tr>
        `).join('') : '<tr><td colspan="9">No truck utilization records found.</td></tr>';
    } catch (e) { console.error('loadTruckUtilization', e); }
}

async function loadBarangayPerformance() {
    const tbody = document.getElementById('brgy-perf-tbody');
    if (!tbody) return;
    try {
        const res = await apiRequest('/dss/barangay-performance');
        const list = res?.performance || [];
        tbody.innerHTML = list.length ? list.map(b => `
            <tr>
                <td><strong>${escapeHtml(b.barangay_name)}</strong></td>
                <td>${b.route_number ? `Route ${b.route_number}` : 'Unassigned'}</td>
                <td>${b.total_trips}</td>
                <td>${b.completed_trips}</td>
                <td>${b.completion_rate}%</td>
                <td>${b.rejection_count}</td>
                <td>${b.incident_count}</td>
                <td><span class="badge ${b.risk_level === 'high' ? 'badge-red' : b.risk_level === 'moderate' ? 'badge-amber' : 'badge-green'}">${escapeHtml((b.risk_level || 'low').toUpperCase())}</span></td>
            </tr>
        `).join('') : '<tr><td colspan="8">No barangay performance data found.</td></tr>';
    } catch (e) { console.error('loadBarangayPerformance', e); }
}

// ─── Load open incidents for CLENRO view ─────────────────────────────────────
async function loadOpenIncidents() {
    try {
        const res = await apiRequest('/dss/clenro-overview');
        const incidents = res?.alerts?.open_incidents || [];
        const container = document.getElementById('open-incidents-list');
        if (!container) return;
        if (!incidents.length) {
            container.innerHTML = '<p style="color:#6b7280;font-size:13px;">No open incidents at this time.</p>';
            return;
        }
        container.innerHTML = incidents.map(inc => `
            <div style="background:#fff;border:1px solid #fecaca;border-radius:8px;padding:12px;margin-bottom:8px;">
                <div style="display:flex;justify-content:space-between;align-items:center;">
                    <strong style="color:#dc2626;">${escapeHtml((inc.category || 'Incident').replace(/_/g, ' ').toUpperCase())}</strong>
                    <span style="font-size:11px;color:#6b7280;">${escapeHtml(inc.trip?.trip_code || '—')} | ${escapeHtml(inc.trip?.barangay?.name || '—')} | ${escapeHtml(inc.truck?.truck_number || '')}</span>
                </div>
                <p style="margin:4px 0 0;font-size:13px;color:#374151;">${escapeHtml(inc.description || '-')}</p>
                <span style="font-size:11px;color:#9ca3af;">Reported: ${escapeHtml((inc.reported_at || inc.created_at || '').toString().replace('T', ' ').slice(0, 19))}</span>
            </div>
        `).join('');
    } catch (e) { console.error('loadOpenIncidents', e); }
}


// ─── TAB 2: Fleet & Alerts Overview ──────────────────────────────────────────

async function loadFleetOverview() {
    try {
        const res = await apiRequest('/dss/master-overview');
        const s = res?.summary || {};
        const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
        setTxt('fleet-planned', s.planned_trips ?? (s.active_trips ?? 0) + (s.completed_today ?? 0));
        setTxt('fleet-intransit', s.active_trips ?? 0);
        setTxt('fleet-completed', s.completed_today ?? 0);
        setTxt('fleet-cancelled', s.cancelled_trips ?? 0);
        setTxt('fleet-exceptions', s.emergency_reports ?? 0);

        // Also populate the trips table with live trips
        const tbody = document.getElementById('fleet-trips-tbody');
        const trips = res?.live_trips || [];
        if (tbody) {
            tbody.innerHTML = trips.length ? trips.map(t => {
                const stClass = t.status === 'exception' ? 'badge-red' : (t.status === 'completed' ? 'badge-green' : 'badge-blue');
                return `<tr>
                    <td><strong>${escapeHtml(t.trip_code)}</strong></td>
                    <td>${escapeHtml(t.route_name || '—')}</td>
                    <td>${escapeHtml(t.barangay_name || '—')}</td>
                    <td>${escapeHtml(t.driver_name || 'Unassigned')}</td>
                    <td>${escapeHtml(t.truck_number || '—')}</td>
                    <td><span class="badge ${stClass}">${escapeHtml((t.status || '').replace(/_/g, ' '))}</span></td>
                    <td>${escapeHtml((t.expected_start_time || t.started_at || '—').toString().slice(11, 16) || '—')}</td>
                    <td>${t.latest_capacity_pct != null ? `<span class="badge ${t.latest_capacity_pct >= 100 ? 'badge-red' : t.latest_capacity_pct >= 70 ? 'badge-amber' : 'badge-blue'}">${t.latest_capacity_pct}%</span>` : '—'}</td>
                </tr>`;
            }).join('') : '<tr><td colspan="8" style="text-align:center;color:#6b7280;">No active trips right now.</td></tr>';
        }
    } catch (e) { console.error('loadFleetOverview', e); }
}

async function loadFleetMaintenance() {
    try {
        const res = await apiRequest('/trucks');
        const trucks = res?.trucks || res?.data || [];
        const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
        setTxt('fleet-total-trucks', trucks.length);
        setTxt('fleet-avail-trucks', trucks.filter(t => t.status === 'available').length);
        setTxt('fleet-assigned-trucks', trucks.filter(t => ['assigned', 'in_transit', 'out_for_collection'].includes(t.status)).length);
        setTxt('fleet-maint-trucks', trucks.filter(t => t.status === 'maintenance' || t.maintenance_status === 'in_maintenance').length);
        setTxt('fleet-unavail-trucks', trucks.filter(t => t.status === 'unavailable').length);

        const tbody = document.getElementById('fleet-trucks-tbody');
        if (tbody) {
            tbody.innerHTML = trucks.length ? trucks.map(t => {
                const maintBadge = t.maintenance_status === 'in_maintenance'
                    ? '<span class="badge badge-amber">In Maintenance</span>'
                    : t.maintenance_status === 'needs_maintenance'
                    ? '<span class="badge badge-red">Needs Attention</span>'
                    : '<span class="badge badge-green">OK</span>';
                const statusBadge = t.status === 'available'
                    ? '<span class="badge badge-green">Available</span>'
                    : t.status === 'in_transit' || t.status === 'assigned'
                    ? '<span class="badge badge-blue">On Duty</span>'
                    : '<span class="badge badge-red">Unavailable</span>';
                return `<tr>
                    <td><strong>${escapeHtml(t.truck_number)}</strong></td>
                    <td>${escapeHtml(t.plate_number || '—')}</td>
                    <td>${escapeHtml(t.truck_type || '—')}</td>
                    <td>${t.capacity_tons != null ? t.capacity_tons + 't' : '—'}</td>
                    <td>${statusBadge}</td>
                    <td>${maintBadge}${t.breakdown_count ? ` <small style="color:#dc2626;">(${t.breakdown_count} breakdowns)</small>` : ''}</td>
                    <td>${escapeHtml(t.last_maintenance_date || '—')}</td>
                    <td>${t.total_trips_completed ?? 0}</td>
                </tr>`;
            }).join('') : '<tr><td colspan="8" style="text-align:center;color:#6b7280;">No trucks found.</td></tr>';
        }

        // Capacity distribution from master overview
        try {
            const ov = await apiRequest('/dss/master-overview');
            const s = ov?.summary || {};
            const setT = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
            setT('fleet-avail-drivers', s.available_drivers ?? '—');
            setT('fleet-assigned-drivers', (s.total_drivers ?? 0) - (s.available_drivers ?? 0));
            setT('fleet-cap50', s.cap_50 ?? 0);
            setT('fleet-cap70', s.cap_70 ?? 0);
            setT('fleet-cap100', s.full_capacity_alerts ?? 0);
        } catch {}
    } catch (e) { console.error('loadFleetMaintenance', e); }
}

async function loadFleetAlerts() {
    const container = document.getElementById('fleet-alerts-list');
    if (!container) return;
    container.innerHTML = '<p style="color:#6b7280;font-size:13px;">Loading alerts...</p>';
    try {
        const res = await apiRequest('/dss/clenro-overview');
        const alerts = res?.alerts || res?.active_alerts || [];
        if (!alerts.length) {
            container.innerHTML = '<p style="color:#16a34a;font-size:13px;">✓ No active alerts. All operations normal.</p>';
            return;
        }
        container.innerHTML = alerts.map(a => {
            const color = a.severity === 'critical' || a.type === 'full_capacity' ? '#dc2626' : a.type === 'delayed' ? '#d97706' : '#2563eb';
            return `<div style="background:#fff;border:1px solid ${color}40;border-left:4px solid ${color};border-radius:8px;padding:12px;margin-bottom:8px;">
                <div style="display:flex;justify-content:space-between;align-items:center;">
                    <strong style="color:${color};">${escapeHtml((a.type || 'Alert').replace(/_/g, ' ').toUpperCase())}</strong>
                    <span style="font-size:11px;color:#6b7280;">${escapeHtml(a.trip_code || a.truck_number || '')}</span>
                </div>
                <p style="margin:4px 0 0;font-size:13px;color:#374151;">${escapeHtml(a.message || a.description || '—')}</p>
            </div>`;
        }).join('');
    } catch (e) {
        console.error('loadFleetAlerts', e);
        container.innerHTML = '<p style="color:#dc2626;font-size:13px;">Failed to load alerts. Check API connectivity.</p>';
    }
}

// ─── TAB 5: Hotspots & Recommendations ───────────────────────────────────────

async function generateDssRecommendations(showAlert = true) {
    const container = document.getElementById('dss-recommendations-list');
    if (container) container.innerHTML = '<p style="color:#6b7280;font-size:13px;">Generating recommendations...</p>';
    try {
        const res = await apiRequest('/dss/recommendations', 'GET');
        const recs = res?.recommendations || res?.data || [];
        if (container) {
            container.innerHTML = recs.length ? recs.map((r, i) => `
                <div style="background:#f0fdf4;border:1px solid #86efac;border-radius:8px;padding:12px;margin-bottom:8px;">
                    <div style="display:flex;justify-content:space-between;align-items:center;">
                        <strong style="color:#15803d;">${i + 1}. ${escapeHtml(r.barangay_name || r.title || 'Recommendation')}</strong>
                        <span class="badge ${r.risk_level === 'high' ? 'badge-red' : r.risk_level === 'medium' ? 'badge-amber' : 'badge-green'}">${escapeHtml(r.risk_level || 'low').toUpperCase()} RISK</span>
                    </div>
                    <p style="margin:6px 0 2px;font-size:13px;color:#374151;">${escapeHtml(r.action || r.recommendation || '—')}</p>
                    <small style="color:#6b7280;">Score: ${r.score ?? '—'} | Complaints: ${r.complaint_count ?? 0} | Pile-ups: ${r.pileup_count ?? 0} | Missed: ${r.missed_count ?? 0}</small>
                </div>
            `).join('') : '<p style="color:#6b7280;font-size:13px;">No DSS recommendations available. Ensure collection data exists in the database.</p>';
        }
        // Also update rankings table
        loadHotspotRankings(recs);
    } catch (e) {
        console.error('generateDssRecommendations', e);
        if (container) container.innerHTML = '<p style="color:#dc2626;font-size:13px;">Failed to generate recommendations. Check API connectivity.</p>';
    }
}

async function loadHotspotRankings(preloaded = null) {
    const tbody = document.getElementById('hotspot-rankings-tbody');
    if (!tbody) return;
    try {
        const data = preloaded || (await apiRequest('/dss/barangay-performance'))?.data || [];
        tbody.innerHTML = data.length ? data.map((r, i) => {
            const riskColor = r.risk_level === 'high' ? '#dc2626' : r.risk_level === 'medium' ? '#d97706' : '#16a34a';
            return `<tr>
                <td><strong>#${i + 1}</strong></td>
                <td>${escapeHtml(r.barangay_name || r.name || '—')}</td>
                <td>${r.complaint_count ?? r.complaints ?? 0}</td>
                <td>${r.pileup_count ?? r.pileups ?? 0}</td>
                <td>${r.missed_count ?? r.missed ?? 0}</td>
                <td>${r.delayed_count ?? r.delayed ?? 0}</td>
                <td>${r.incident_count ?? r.incidents ?? 0}</td>
                <td><strong>${typeof r.score !== 'undefined' ? parseFloat(r.score).toFixed(2) : '—'}</strong></td>
                <td><span style="color:${riskColor};font-weight:700;">${escapeHtml((r.risk_level || 'Low').toUpperCase())}</span></td>
                <td style="font-size:12px;">${escapeHtml(r.action || r.recommended_action || 'Monitor')}</td>
            </tr>`;
        }).join('') : '<tr><td colspan="10" style="text-align:center;color:#6b7280;">No ranking data. Click Generate Fresh Recommendations.</td></tr>';
    } catch (e) { console.error('loadHotspotRankings', e); }
}

function saveHotspotFormula() {
    const weights = {
        complaint: parseFloat(document.getElementById('hs-wt-complaint')?.value || 0.3),
        missed: parseFloat(document.getElementById('hs-wt-missed')?.value || 0.25),
        delayed: parseFloat(document.getElementById('hs-wt-delayed')?.value || 0.2),
        pileup: parseFloat(document.getElementById('hs-wt-pileup')?.value || 0.15),
        incident: parseFloat(document.getElementById('hs-wt-incident')?.value || 0.1),
    };
    const total = Object.values(weights).reduce((a, b) => a + b, 0);
    if (Math.abs(total - 1.0) > 0.05) {
        alert(`Weights must sum to 1.0. Current sum: ${total.toFixed(2)}`);
        return;
    }
    localStorage.setItem('dss_hotspot_weights', JSON.stringify(weights));
    alert('Formula saved. Generating updated rankings...');
    generateDssRecommendations();
}

async function loadPileUpTimeline() {
    const container = document.getElementById('pileup-timeline-list');
    if (!container) return;
    const from = document.getElementById('hs-date-from')?.value;
    const to = document.getElementById('hs-date-to')?.value;
    if (!from || !to) { container.innerHTML = '<p style="color:#d97706;">Please select both From and To dates.</p>'; return; }
    container.innerHTML = '<p style="color:#6b7280;font-size:13px;">Loading pile-up timeline...</p>';
    try {
        const res = await apiRequest(`/dss/barangay-performance?from=${from}&to=${to}`);
        const rows = res?.data || [];
        container.innerHTML = rows.length ? `
            <div style="overflow-x:auto;">
                <table class="data-table">
                    <thead><tr><th>Barangay</th><th>Route</th><th>Total Trips</th><th>Completed</th><th>Completion Rate</th><th>Rejections</th><th>Incidents</th><th>Risk</th></tr></thead>
                    <tbody>${rows.map(r => `<tr>
                        <td>${escapeHtml(r.barangay_name || '—')}</td>
                        <td>${escapeHtml(r.route_number != null ? 'Route ' + r.route_number : '—')}</td>
                        <td>${r.total_trips ?? 0}</td>
                        <td>${r.completed_trips ?? 0}</td>
                        <td>${r.completion_rate != null ? parseFloat(r.completion_rate).toFixed(1) + '%' : '—'}</td>
                        <td>${r.rejection_count ?? 0}</td>
                        <td>${r.incident_count ?? 0}</td>
                        <td><span style="color:${r.risk_level === 'high' ? '#dc2626' : r.risk_level === 'medium' ? '#d97706' : '#16a34a'};font-weight:700;">${escapeHtml((r.risk_level || 'Low').toUpperCase())}</span></td>
                    </tr>`).join('')}</tbody>
                </table>
            </div>` : '<p style="color:#6b7280;font-size:13px;">No pile-up data for the selected range.</p>';
    } catch (e) {
        console.error('loadPileUpTimeline', e);
        container.innerHTML = '<p style="color:#dc2626;font-size:13px;">Failed to load timeline data.</p>';
    }
}

function exportPileUpCsv() {
    const base = (typeof API_BASE_URL !== 'undefined' ? API_BASE_URL : 'http://127.0.0.1:8000/api');
    window.open(`${base}/public/clenro/pileup-reports/export`, '_blank');
}
