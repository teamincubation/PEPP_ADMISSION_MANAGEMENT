<?php
/**
 * PEPP ERP — HRMS Geofence Settings & Individual Staff Overrides
 * Uses Leaflet 1.9.4 interactive map with manual lat/lng fallback.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
require_once 'includes/auth.php';
require_hrms_any_permission(['can_manage_geofence', 'can_manage_attendance_settings'], 'Geofence Settings');

$page_title  = 'Geofence Settings';
$page_sub    = 'Configure office GPS coordinates, radius boundaries, accuracy limits, and staff overrides';
$active_page = 'hrms-geofences';

if (!hrms_schema_ready($pdo)) {
    hrms_render_not_migrated_notice($page_title, $active_page);
}

require_once 'includes/hrms/hrms_ui_helpers.php';
require_once 'includes/hrms/hrms_geofence_service.php';
require_once 'includes/hrms/hrms_staff_service.php';

$tab = hrms_scalar_str($_GET['tab'] ?? 'geofences', 'geofences') === 'overrides' ? 'overrides' : 'geofences';
$inlineError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = hrms_scalar_str($_POST['action'] ?? '');
    try {
        hrms_require_post_csrf();
        $action = $postAction;

        if ($action === 'save_geofence') {
            $saved = hrms_save_geofence($pdo, $_POST);
            hrms_set_flash('geofences', 'ok', 'Saved geofence "' . ($saved['location_name'] ?? '') . '" (' . ($saved['fence_code'] ?? '') . ').');
            hrms_redirect('hrms-geofences.php?tab=geofences');
        } elseif ($action === 'toggle_geofence') {
            $res = hrms_toggle_entity_status($pdo, 'hrms_geofences', hrms_strict_positive_int($_POST['id'] ?? 0, 'geofence ID'));
            hrms_set_flash('geofences', 'ok', 'Geofence "' . $res['label'] . '" status changed to ' . $res['new_status'] . '.');
            hrms_redirect('hrms-geofences.php?tab=geofences');
        } elseif ($action === 'save_override') {
            hrms_save_staff_geofence_override($pdo, $_POST);
            hrms_set_flash('geofences', 'ok', 'Saved staff geofence override.');
            hrms_redirect('hrms-geofences.php?tab=overrides');
        } elseif ($action === 'deactivate_override') {
            hrms_deactivate_staff_geofence_override($pdo, hrms_strict_positive_int($_POST['id'] ?? 0, 'override ID'));
            hrms_set_flash('geofences', 'ok', 'Deactivated staff geofence override.');
            hrms_redirect('hrms-geofences.php?tab=overrides');
        }
    } catch (PDOException $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
        if (in_array($postAction, ['save_override', 'deactivate_override'], true)) {
            $tab = 'overrides';
        }
    } catch (Throwable $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
        if (in_array($postAction, ['save_override', 'deactivate_override'], true)) {
            $tab = 'overrides';
        }
    }
}

$geofences = hrms_list_geofences($pdo);
$activeGeofences = hrms_list_geofences($pdo, ['status' => 'active']);
$overrides = ($tab === 'overrides') ? hrms_list_staff_geofence_overrides($pdo) : [];
$staffOptions = ($tab === 'overrides') ? hrms_list_active_employees_options($pdo, false) : [];
$ovModes = hrms_geofence_override_modes();

$extra_head = '<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">'
            . '<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>';

include 'includes/admin_nav.php';
hrms_render_settings_subnav($active_page, $pdo);
hrms_render_flash_banner('geofences', $inlineError);
?>

<div class="tabs" style="margin-bottom:16px;">
    <a class="tab <?php echo $tab === 'geofences' ? 'active' : ''; ?>" href="hrms-geofences.php?tab=geofences">
        <i class="fas fa-location-dot"></i> Office Geofences <span class="count"><?php echo count($geofences); ?></span>
    </a>
    <a class="tab <?php echo $tab === 'overrides' ? 'active' : ''; ?>" href="hrms-geofences.php?tab=overrides">
        <i class="fas fa-user-shield"></i> Individual Staff Overrides
    </a>
</div>

<?php if ($tab === 'geofences'): ?>
<div class="panel" style="margin-bottom:16px;">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-map-location-dot"></i></span>
        <h2>Interactive Map Preview</h2>
        <div class="head-right"><button type="button" class="btn btn-sm btn-primary" onclick="openGeoModal(null)"><i class="fas fa-plus"></i> Add Geofence</button></div>
    </div>
    <div class="panel-body">
        <div id="geo-overview-map" style="height:260px;border-radius:12px;border:1px solid var(--border);background:var(--input-bg);display:flex;align-items:center;justify-content:center;color:var(--muted-foreground);">
            Map preview loads via Leaflet (or configure exact GPS latitude/longitude directly inside Edit/Add modal).
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--blue-soft);color:var(--blue-ink);"><i class="fas fa-bullseye"></i></span>
        <h2>Configured Office Geofences</h2>
    </div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Code &amp; Location</th>
                    <th>Coordinates</th>
                    <th>Radius &amp; GPS Accuracy</th>
                    <th>Enforcement</th>
                    <th>Overrides</th>
                    <th>Status</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($geofences)): ?>
                <tr><td colspan="7" style="text-align:center;padding:24px;color:var(--muted-foreground);">No office geofences configured yet. Click "Add Geofence" to pin your campus/office.</td></tr>
            <?php else: foreach ($geofences as $g): ?>
                <tr>
                    <td>
                        <strong><?php echo hrms_e($g['location_name']); ?></strong>
                        <?php if ((int)$g['is_default_office'] === 1): ?><span class="badge violet">Default Office</span><?php endif; ?>
                        <br><code><?php echo hrms_e($g['fence_code']); ?></code>
                        <?php if (!empty($g['address_note'])): ?><div style="font-size:.74rem;color:var(--muted-foreground);"><?php echo hrms_e($g['address_note']); ?></div><?php endif; ?>
                    </td>
                    <td style="font-size:.82rem;"><code><?php echo hrms_e($g['latitude'] . ', ' . $g['longitude']); ?></code></td>
                    <td style="font-size:.82rem;">
                        Radius: <strong><?php echo (int)$g['radius_meters']; ?>m</strong><br>
                        Max GPS Acc: <?php echo (int)$g['max_gps_accuracy_meters']; ?>m
                    </td>
                    <td>
                        <span class="badge <?php echo $g['enforcement_mode'] === 'strict' ? 'red' : 'amber'; ?>">
                            <?php echo $g['enforcement_mode'] === 'strict' ? 'Strict Block' : 'Warning Only'; ?>
                        </span>
                    </td>
                    <td><?php echo (int)$g['active_overrides_count']; ?> active</td>
                    <td><?php echo hrms_active_badge((string)$g['status']); ?></td>
                    <td style="text-align:right;white-space:nowrap;">
                        <?php $isActDefGeo = ((int)$g['is_default_office'] === 1 && $g['status'] === 'active'); ?>
                        <button type="button" class="btn btn-sm btn-outline hrms-edit-geo-btn" data-payload="<?php echo hrms_json_attr($g); ?>">Edit</button>
                        <form method="POST" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="toggle_geofence">
                            <input type="hidden" name="id" value="<?php echo (int)$g['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-outline" data-hrms-action="non-destructive" <?php echo $isActDefGeo ? 'disabled title="Default office geofence cannot be deactivated. Mark another active geofence as default office first."' : ''; ?>><?php echo $g['status'] === 'active' ? 'Deactivate' : 'Activate'; ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php else: ?>
<div class="panel" style="margin-bottom:16px;">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--blue-soft);color:var(--blue-ink);"><i class="fas fa-user-plus"></i></span>
        <h2>Add Staff Geofence Override</h2>
    </div>
    <div class="panel-body">
        <form method="POST" class="form-grid hrms-grid-3">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="save_override">
            <div class="field">
                <label>Staff Member <span class="req">*</span></label>
                <select name="employee_id" required>
                    <option value="">— Select Staff —</option>
                    <?php foreach ($staffOptions as $eo): ?>
                        <option value="<?php echo (int)$eo['id']; ?>"><?php echo hrms_e($eo['full_name'] . ' (' . $eo['employee_id'] . ')'); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label>Override Mode <span class="req">*</span></label>
                <select name="override_mode" id="ov-mode" onchange="toggleOvFields()">
                    <?php foreach ($ovModes as $mk => $ml): ?>
                        <option value="<?php echo hrms_e($mk); ?>"><?php echo hrms_e($ml); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label>Geofence Location</label>
                <select name="geofence_id" id="ov-geo">
                    <option value="">— Default Office —</option>
                    <?php foreach ($activeGeofences as $ag): ?>
                        <option value="<?php echo (int)$ag['id']; ?>"><?php echo hrms_e($ag['location_name'] . ' (' . (int)$ag['radius_meters'] . 'm)'); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field"><label>Custom Radius (m)</label><input type="number" name="custom_radius_meters" id="ov-rad" min="10" max="50000" placeholder="Used for Custom Radius"></div>
            <div class="field"><label>Effective From <span class="req">*</span></label><input type="date" name="effective_from" value="<?php echo date('Y-m-d'); ?>" required></div>
            <div class="field"><label>Effective To</label><input type="date" name="effective_to"></div>
            <div class="field full"><label>Remarks</label><input type="text" name="remarks" placeholder="e.g. Field counselor / branch office assignment"></div>
            <div class="full"><button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Save Override</button></div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head"><h2>Active &amp; Historical Staff Overrides (<?php echo count($overrides); ?>)</h2></div>
    <div class="panel-body flush table-wrap">
        <table class="data-table">
            <thead><tr><th>Staff</th><th>Mode</th><th>Location / Radius</th><th>Effective Window</th><th>Remarks</th><th>Status</th><th style="text-align:right;">Action</th></tr></thead>
            <tbody>
            <?php if (empty($overrides)): ?>
                <tr><td colspan="7" style="text-align:center;padding:24px;color:var(--muted-foreground);">No staff geofence overrides configured.</td></tr>
            <?php else: foreach ($overrides as $ov): ?>
                <tr>
                    <td><strong><?php echo hrms_e($ov['full_name']); ?></strong> <br><code><?php echo hrms_e($ov['emp_code']); ?></code></td>
                    <td><span class="badge blue"><?php echo hrms_e($ovModes[$ov['override_mode']] ?? $ov['override_mode']); ?></span></td>
                    <td>
                        <?php echo !empty($ov['location_name']) ? hrms_e($ov['location_name']) : 'Default Office'; ?>
                        <?php if (!empty($ov['custom_radius_meters'])): ?><br><span class="badge amber">Custom: <?php echo (int)$ov['custom_radius_meters']; ?>m</span><?php endif; ?>
                    </td>
                    <td><?php echo hrms_e($ov['effective_from']); ?> &rarr; <?php echo hrms_e($ov['effective_to'] ?: 'Ongoing'); ?></td>
                    <td><?php echo hrms_e($ov['remarks'] ?: '—'); ?></td>
                    <td><?php echo hrms_active_badge((string)$ov['status']); ?></td>
                    <td style="text-align:right;">
                        <?php if ($ov['status'] === 'active'): ?>
                        <form method="POST" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="action" value="deactivate_override">
                            <input type="hidden" name="id" value="<?php echo (int)$ov['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-soft-red" data-hrms-action="non-destructive">Deactivate</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<div class="modal-backdrop" id="geo-modal">
    <div class="modal" style="max-width:740px;">
        <div class="modal-head">
            <h3 id="gf-modal-title">Office Geofence</h3>
            <button type="button" class="modal-close" onclick="closeModal('geo-modal')">&times;</button>
        </div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="save_geofence">
            <input type="hidden" name="id" id="gf-id" value="0">
            <div class="modal-body" style="max-height:74vh;overflow-y:auto;">
                <div id="gf-picker-map" style="height:220px;border-radius:10px;border:1px solid var(--border);margin-bottom:12px;background:var(--input-bg);"></div>
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;gap:8px;flex-wrap:wrap;">
                    <span style="font-size:.78rem;color:var(--muted-foreground);">Click anywhere on the map to pin coordinates, or enter Latitude/Longitude manually.</span>
                    <button type="button" class="btn btn-sm btn-outline" onclick="useBrowserGps()"><i class="fas fa-crosshairs"></i> Use Current Location</button>
                </div>
                <div class="form-grid hrms-grid-2">
                    <div class="field"><label>Fence Code <span class="req">*</span></label><input type="text" name="fence_code" id="gf-code" required placeholder="e.g. HQ-MAIN"></div>
                    <div class="field"><label>Location Name <span class="req">*</span></label><input type="text" name="location_name" id="gf-name" required></div>
                    <div class="field"><label>Latitude <span class="req">*</span></label><input type="number" step="0.00000001" name="latitude" id="gf-lat" required oninput="syncPickerMarker()"></div>
                    <div class="field"><label>Longitude <span class="req">*</span></label><input type="number" step="0.00000001" name="longitude" id="gf-lng" required oninput="syncPickerMarker()"></div>
                    <div class="field"><label>Radius (metres) <span class="req">*</span></label><input type="number" name="radius_meters" id="gf-rad" min="10" max="50000" value="150" required oninput="syncPickerMarker()"></div>
                    <div class="field"><label>Max GPS Accuracy (m)</label><input type="number" name="max_gps_accuracy_meters" id="gf-acc" min="5" max="5000" value="150"></div>
                    <div class="field">
                        <label>Enforcement Mode</label>
                        <select name="enforcement_mode" id="gf-mode"><option value="strict">Strict Block Outside Fence</option><option value="warning">Warning Only</option></select>
                    </div>
                    <div class="field">
                        <label>Status</label>
                        <select name="status" id="gf-status"><option value="active">Active</option><option value="inactive">Inactive</option></select>
                    </div>
                    <div class="field full"><label>Address / Landmark Note</label><input type="text" name="address_note" id="gf-addr"></div>
                    <div class="field full"><label><input type="checkbox" name="is_default_office" id="gf-def" value="1"> Default Office Geofence</label></div>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" data-allow-always="1" onclick="closeModal('geo-modal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save Geofence</button>
            </div>
        </form>
    </div>
</div>

<?php ob_start(); ?>
<?php echo hrms_json_script($geofences, 'hrms-geofences-data'); ?>
<script>
const EXISTING_FENCES = (function () {
    const el = document.getElementById('hrms-geofences-data');
    if (!el) return [];
    try { return JSON.parse(el.textContent || '[]'); } catch (e) { return []; }
})();
let overviewMap = null;
let pickerMap = null, pickerMarker = null, pickerCircle = null;

function toggleOvFields() {
    const modeEl = document.getElementById('ov-mode');
    const geoEl = document.getElementById('ov-geo');
    const radEl = document.getElementById('ov-rad');
    if (!modeEl || !geoEl || !radEl) return;
    const m = modeEl.value;
    if (m === 'exempt' || m === 'use_default') {
        geoEl.value = '';
        geoEl.disabled = true;
        radEl.value = '';
        radEl.disabled = true;
    } else if (m === 'assign_geofence') {
        geoEl.disabled = false;
        radEl.value = '';
        radEl.disabled = true;
    } else {
        geoEl.disabled = false;
        radEl.disabled = false;
    }
}

document.addEventListener('DOMContentLoaded', function () {
    toggleOvFields();
    const ovEl = document.getElementById('geo-overview-map');
    if (ovEl && typeof L !== 'undefined') {
        ovEl.textContent = '';
        const first = EXISTING_FENCES.find(f => parseFloat(f.latitude) && parseFloat(f.longitude));
        const center = first ? [parseFloat(first.latitude), parseFloat(first.longitude)] : [10.0159, 76.3419];
        overviewMap = L.map('geo-overview-map').setView(center, first ? 15 : 11);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '&copy; OpenStreetMap' }).addTo(overviewMap);
        EXISTING_FENCES.forEach(f => {
            const lat = parseFloat(f.latitude), lng = parseFloat(f.longitude);
            if (!isNaN(lat) && !isNaN(lng)) {
                const pop = document.createElement('div');
                const popTitle = document.createElement('strong');
                popTitle.textContent = f.location_name || '';
                pop.appendChild(popTitle);
                pop.appendChild(document.createElement('br'));
                pop.appendChild(document.createTextNode(String(parseInt(f.radius_meters || 0, 10)) + 'm'));
                L.marker([lat, lng]).addTo(overviewMap).bindPopup(pop);
                L.circle([lat, lng], { radius: parseInt(f.radius_meters || 150, 10) }).addTo(overviewMap);
            }
        });
    }
});

function initPickerMap(lat, lng, rad) {
    if (typeof L === 'undefined') return;
    setTimeout(function () {
        if (!pickerMap) {
            pickerMap = L.map('gf-picker-map').setView([lat, lng], 16);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '&copy; OpenStreetMap' }).addTo(pickerMap);
            pickerMap.on('click', function (e) {
                document.getElementById('gf-lat').value = e.latlng.lat.toFixed(6);
                document.getElementById('gf-lng').value = e.latlng.lng.toFixed(6);
                syncPickerMarker();
            });
        } else {
            pickerMap.setView([lat, lng], 16);
            pickerMap.invalidateSize();
        }
        syncPickerMarker();
    }, 120);
}

function syncPickerMarker() {
    if (!pickerMap || typeof L === 'undefined') return;
    const lat = parseFloat(document.getElementById('gf-lat').value);
    const lng = parseFloat(document.getElementById('gf-lng').value);
    const rad = Math.max(10, parseInt(document.getElementById('gf-rad').value || '150', 10));
    if (isNaN(lat) || isNaN(lng)) return;
    if (pickerMarker) pickerMap.removeLayer(pickerMarker);
    if (pickerCircle) pickerMap.removeLayer(pickerCircle);
    pickerMarker = L.marker([lat, lng]).addTo(pickerMap);
    pickerCircle = L.circle([lat, lng], { radius: rad }).addTo(pickerMap);
}

function useBrowserGps() {
    if (!navigator.geolocation) {
        alert('Geolocation is not supported in this browser.');
        return;
    }
    navigator.geolocation.getCurrentPosition(function (pos) {
        document.getElementById('gf-lat').value = pos.coords.latitude.toFixed(6);
        document.getElementById('gf-lng').value = pos.coords.longitude.toFixed(6);
        if (pickerMap) pickerMap.setView([pos.coords.latitude, pos.coords.longitude], 17);
        syncPickerMarker();
    }, function (err) {
        alert('Could not fetch GPS position: ' + err.message);
    }, { enableHighAccuracy: true, timeout: 8000 });
}

function openGeoModal(g) {
    const lat = g ? parseFloat(g.latitude) : 10.0159;
    const lng = g ? parseFloat(g.longitude) : 76.3419;
    const rad = g ? parseInt(g.radius_meters, 10) : 150;
    document.getElementById('gf-id').value = g ? g.id : 0;
    document.getElementById('gf-modal-title').textContent = g ? ('Edit Geofence: ' + g.fence_code) : 'Add Office Geofence';
    document.getElementById('gf-code').value = g ? g.fence_code : '';
    document.getElementById('gf-name').value = g ? g.location_name : '';
    document.getElementById('gf-lat').value = lat;
    document.getElementById('gf-lng').value = lng;
    document.getElementById('gf-rad').value = rad;
    document.getElementById('gf-acc').value = g ? g.max_gps_accuracy_meters : 150;
    document.getElementById('gf-mode').value = g ? g.enforcement_mode : 'strict';
    document.getElementById('gf-status').value = g ? g.status : 'active';
    document.getElementById('gf-addr').value = g ? (g.address_note || '') : '';
    document.getElementById('gf-def').checked = g ? (parseInt(g.is_default_office, 10) === 1) : false;
    openModal('geo-modal');
    initPickerMap(lat, lng, rad);
}
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.hrms-edit-geo-btn');
    if (!btn) return;
    try { openGeoModal(JSON.parse(btn.getAttribute('data-payload') || '{}')); } catch (err) {}
});
</script>
<?php
$extra_scripts = ob_get_clean();
include 'includes/admin_footer.php';
