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
    loadDssDashboard(false);
});

function switchDssTab(tabName, btn) {
    document.querySelectorAll('.dss-tab').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.dss-panel').forEach(p => p.classList.remove('active'));
    if (btn) btn.classList.add('active');
    const panel = document.getElementById(`tab-${tabName}`);
    if (panel) panel.classList.add('active');

    if (tabName === 'dispatch') loadTripsTable();
    if (tabName === 'disposal') loadVerifications();
    if (tabName === 'hotspots') { loadRecommendations(false); loadHotspots(); }
    if (tabName === 'infra') { loadCheckpoints(); loadRoadClosures(); }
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
        const drivers = users.filter(u => (u.roles || []).some(r => r.name === 'driver'));
        const driverSelect = document.getElementById('dispatch-driver');
        if (driverSelect) {
            driverSelect.innerHTML = drivers.map(d => `<option value="${d.id}">${escapeHtml(d.name)} (${escapeHtml(d.email)})</option>`).join('');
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
        document.getElementById('kpi-collection').innerHTML = [
            kpi('Total Scheduled', c.total_scheduled),
            kpi('To Dispatch', c.to_dispatch),
            kpi('In Transit', c.in_transit),
            kpi('In Progress', c.in_progress),
            kpi('Completed', c.completed, '#16a34a'),
            kpi('Delayed Trips', c.delayed, '#d97706'),
            kpi('With Incidents', c.with_incidents, '#dc2626')
        ].join('');

        const f = res.fleet_overview;
        document.getElementById('kpi-fleet').innerHTML = [
            kpi('Total Registered', f.total_vehicles),
            kpi('Available', f.available, '#16a34a'),
            kpi('Assigned / On Route', f.assigned_on_route, '#2563eb'),
            kpi('In Maintenance', f.in_maintenance, '#dc2626'),
            kpi('Maintenance Needed', f.maintenance_needed, '#d97706'),
            kpi('No Maintenance Needed', f.no_maintenance_needed, '#16a34a')
        ].join('');

        const cap = res.capacity_monitoring;
        document.getElementById('kpi-capacity').innerHTML = [
            kpi('Trucks at 50% (Half)', cap.at_50, '#2563eb'),
            kpi('Trucks at 70% (High)', cap.at_70, '#d97706'),
            kpi('Trucks at 100% (Full)', cap.at_100, '#dc2626'),
            kpi('Pending Backup Approvals', (cap.pending_reassignments || []).length, '#7c3aed')
        ].join('');

        renderReassignments(cap.pending_reassignments || []);
        renderAlerts(res.alerts || {});
        if (refreshRecs) loadRecommendations(true);
    } catch (e) {
        console.error(e);
    }
}

function kpi(label, val, color = '#111827') {
    return `<div class="kpi-card"><div class="kpi-label">${escapeHtml(label)}</div><div class="kpi-value" style="color:${color};">${val ?? 0}</div></div>`;
}

function renderAlerts(alerts) {
    const el = document.getElementById('alerts-container');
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
        if (!rec.recommended_truck) {
            box.innerHTML = `<div class="rec-box" style="background:#fef2f2;border-color:#fca5a5;">No available trucks found (vehicles In Maintenance are excluded).</div>`;
            return;
        }
        document.getElementById('dispatch-truck').value = rec.recommended_truck.id;
        box.innerHTML = `
            <div class="rec-box">
                <div><strong>DSS Recommended Truck:</strong> ${escapeHtml(rec.recommended_truck.truck_number)} (${escapeHtml(rec.recommended_truck.plate_number)}) — Size: <strong>${escapeHtml((rec.recommended_size || '').toUpperCase())}</strong> (${rec.recommended_truck.capacity_tons}t)</div>
                <div style="font-size:12.5px;margin-top:4px;"><strong>Reason:</strong> ${escapeHtml(rec.reason)}</div>
                <div style="font-size:12px;color:#4b5563;margin-top:4px;">Mode: ${escapeHtml(rec.data_sufficiency)} | Checkpoints: ${rec.supporting_data.active_checkpoints} | Historical Avg Tons: ${rec.supporting_data.avg_estimated_tons} | Active Closures: ${rec.supporting_data.active_road_closures}</div>
            </div>
        `;
    } catch (e) {
        alert(e.message);
    }
}

async function dispatchTrip() {
    try {
        const res = await apiRequest('/dss/trips', 'POST', {
            barangay_id: document.getElementById('dispatch-barangay').value,
            collection_date: document.getElementById('dispatch-date').value,
            expected_start_time: document.getElementById('dispatch-start').value,
            disposal_destination: document.getElementById('dispatch-destination').value,
            truck_id: document.getElementById('dispatch-truck').value,
            driver_id: document.getElementById('dispatch-driver').value,
            crew_names: document.getElementById('dispatch-crew').value
        });
        alert(res.message);
        loadTripsTable();
        loadDssDashboard();
    } catch (e) {
        alert(e.message);
    }
}

async function loadTripsTable() {
    try {
        const res = await apiRequest('/dss/trips');
        const tbody = document.getElementById('trips-tbody');
        const trips = res.trips || [];
        tbody.innerHTML = trips.length ? trips.map(t => `
            <tr>
                <td><strong>${escapeHtml(t.trip_code)}</strong><br><span class="qr-pill">${escapeHtml(t.trip_qr_code)}</span></td>
                <td>${escapeHtml(t.barangay?.name)}<br><small>${escapeHtml(t.collection_date)}</small></td>
                <td>${escapeHtml(t.truck?.truck_number)}<br><span class="qr-pill">${escapeHtml(t.truck?.qr_code || '')}</span></td>
                <td>${escapeHtml(t.driver?.name || 'Unassigned')}</td>
                <td><span class="badge ${t.status === 'completed' ? 'badge-green' : t.status === 'exception' ? 'badge-red' : 'badge-blue'}">${escapeHtml(t.status)}</span></td>
                <td>${t.scanned_checkpoints || 0}/${t.total_checkpoints || 0} (${t.progress_percentage || 0}%)</td>
                <td>${t.latest_capacity_pct ? t.latest_capacity_pct + '%' : '—'}</td>
            </tr>
        `).join('') : '<tr><td colspan="7">No trips scheduled yet.</td></tr>';
    } catch (e) {
        console.error(e);
    }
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
