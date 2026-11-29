document.addEventListener('DOMContentLoaded', () => {
    checkAuth();
    loadSidebar();
    loadBarangayDss();
});

async function loadBarangayDss() {
    try {
        const res = await apiRequest('/dss/barangay-overview');
        if (!res?.success) {
            alert(res?.message || 'Unable to load barangay DSS overview.');
            return;
        }

        const brgy = res.barangay || {};
        document.getElementById('brgy-title').textContent = `${brgy.name || 'Barangay'} — DSS Monitor`;

        const trips = res.trips || [];
        const hotspots = res.hotspot || {};
        const complaints = res.complaints || [];
        const incidents = res.incidents || [];

        document.getElementById('brgy-kpis').innerHTML = [
            kpiCard('Scheduled / Active Trips', trips.length),
            kpiCard('Completed Trips', trips.filter(t => t.status === 'completed').length, '#16a34a'),
            kpiCard('Delayed Trips', trips.filter(t => t.is_delayed).length, '#d97706'),
            kpiCard('Local Complaints', complaints.length, '#2563eb'),
            kpiCard('Local Incidents', incidents.length, '#dc2626'),
            kpiCard('Hotspot Risk', hotspots.risk_category || 'Low', hotspots.risk_category === 'Critical' ? '#dc2626' : '#15803d')
        ].join('');

        const totalCp = (res.checkpoints || []).length;
        document.getElementById('brgy-trips-tbody').innerHTML = trips.length ? trips.map(t => `
            <tr>
                <td><strong>${escapeHtml(t.trip_code)}</strong></td>
                <td>${escapeHtml(t.collection_date)}</td>
                <td>${escapeHtml(t.truck?.truck_number || '—')} (${escapeHtml(t.truck?.plate_number || '')})</td>
                <td>${escapeHtml(t.driver?.name || '—')}</td>
                <td><span class="badge ${t.status === 'completed' ? 'badge-green' : 'badge-blue'}">${escapeHtml(t.status)}</span></td>
                <td>${(t.checkpoint_scans || []).length} / ${totalCp}</td>
                <td>${t.is_delayed ? '<span class="badge badge-amber">Delayed</span>' : '<span class="badge badge-green">On Schedule</span>'}</td>
            </tr>
        `).join('') : '<tr><td colspan="7">No trips scheduled for your barangay yet.</td></tr>';

        document.getElementById('brgy-checkpoints-tbody').innerHTML = (res.checkpoints || []).map(c => `
            <tr>
                <td>${c.sequence_order}</td>
                <td><strong>${escapeHtml(c.name)}</strong></td>
                <td>${escapeHtml(c.purok || '—')}</td>
                <td>${escapeHtml(c.expected_arrival_time || '—')}</td>
                <td>${c.is_accessible ? '<span class="badge badge-green">Accessible</span>' : '<span class="badge badge-red">Blocked</span>'}</td>
            </tr>
        `).join('') || '<tr><td colspan="5">No checkpoints configured.</td></tr>';

        const incHtml = incidents.map(i => `
            <div style="padding:8px 0;border-bottom:1px solid #f3f4f6;">
                <span class="badge badge-amber">${escapeHtml(i.category)}</span>
                <strong>Trip ${escapeHtml(i.trip?.trip_code)}</strong>: ${escapeHtml(i.description)}
                <small style="color:#6b7280;">(${escapeHtml(i.reported_at)})</small>
            </div>
        `).join('');
        const compHtml = complaints.slice(0, 10).map(c => `
            <div style="padding:8px 0;border-bottom:1px solid #f3f4f6;">
                <span class="badge badge-blue">Complaint</span>
                ${escapeHtml(c.description || c.title || 'Resident report')} — <small>${escapeHtml(c.status)}</small>
            </div>
        `).join('');
        document.getElementById('brgy-incidents-list').innerHTML = (incHtml + compHtml) || '<p style="color:#6b7280;margin:0;">No local incidents or complaints.</p>';
    } catch (e) {
        console.error(e);
    }
}

function kpiCard(label, val, color = '#111827') {
    return `<div class="kpi-card"><div class="kpi-label">${escapeHtml(label)}</div><div class="kpi-value" style="color:${color};">${escapeHtml(String(val))}</div></div>`;
}
