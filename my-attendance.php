<?php
/**
 * PEPP ERP — My Attendance Dashboard (Staff Self-Service, Mobile-First GPS Check-In / Check-Out)
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
define('PEPP_SELF_SERVICE_HRMS', true);
require_once 'includes/auth.php';
require_once 'includes/hrms/hrms_ui_helpers.php';
require_once 'includes/hrms/hrms_attendance_service.php';

if (!is_attendance_eligible_staff($pdo, null, null, true)) {
    hrms_render_forbidden_page('My Attendance', []);
}

$page_title  = 'My Attendance';
$page_sub    = 'Mobile GPS Check-In / Check-Out, shift status, worked duration & quick shortcuts';
$active_page = 'my-attendance';

if (!hrms_phase3_schema_ready($pdo)) {
    hrms_render_phase3_not_migrated_notice($page_title, $active_page);
}

$adminId = (int)$_SESSION['admin_id'];
$statusData = hrms_get_staff_attendance_status($pdo, $adminId);
$emp = $statusData['employee'];
$shift = $statusData['shift'];
$rec = $statusData['record'];
$cal = $statusData['calendar_context'];
$geo = $statusData['geofence_summary'];
$polUi = $statusData['policy_ui'];
$openBreak = $statusData['open_break'];
$breaks = $statusData['breaks'];
$state = $statusData['state'];

include 'includes/admin_nav.php';
?>
<style>
.myatt-wrap{max-width:980px;margin:0 auto;}
.myatt-hero{background:var(--card);border:1px solid var(--border);border-radius:16px;padding:18px;margin-bottom:14px;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:14px;}
.myatt-emp-name{font-size:1.18rem;font-weight:700;color:var(--foreground);margin:0;}
.myatt-emp-meta{font-size:.82rem;color:var(--muted-foreground);margin-top:3px;}
.myatt-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin-bottom:14px;}
.myatt-card{background:var(--card);border:1px solid var(--border);border-radius:16px;padding:18px;}
.myatt-punch-card{text-align:center;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:12px;}
.myatt-clock{font-size:2rem;font-weight:800;letter-spacing:-.02em;color:var(--foreground);font-variant-numeric:tabular-nums;}
.myatt-punch-btn{width:100%;max-width:300px;min-height:58px;font-size:1.05rem;font-weight:700;border-radius:14px;border:none;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:10px;transition:transform .12s,opacity .15s;box-shadow:0 6px 20px rgba(15,23,42,.12);}
.myatt-punch-btn:active{transform:scale(.98);}
.myatt-punch-btn:disabled{opacity:.58;cursor:not-allowed;}
.myatt-btn-in{background:#16a34a;color:#fff;}
.myatt-btn-out{background:#dc2626;color:#fff;}
.myatt-btn-done{background:var(--muted);color:var(--muted-foreground);}
.myatt-kv-list{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;width:100%;}
.myatt-kv{background:var(--muted);border:1px solid var(--border);border-radius:10px;padding:10px 12px;text-align:left;}
.myatt-kv-k{font-size:.72rem;color:var(--muted-foreground);text-transform:uppercase;letter-spacing:.04em;}
.myatt-kv-v{font-size:.96rem;font-weight:700;color:var(--foreground);margin-top:2px;word-break:break-word;}
.myatt-shortcuts{display:flex;flex-wrap:wrap;gap:8px;margin-top:4px;}
.myatt-privacy{font-size:.76rem;color:var(--muted-foreground);display:flex;align-items:flex-start;gap:8px;padding:10px 12px;border-radius:10px;background:var(--accent-soft);border:1px solid var(--border);text-align:left;width:100%;box-sizing:border-box;}
.myatt-gps-status{font-size:.82rem;padding:9px 12px;border-radius:10px;border:1px solid var(--border);width:100%;box-sizing:border-box;text-align:left;background:var(--muted);color:var(--foreground);}
@media (max-width:768px){
  .myatt-grid{grid-template-columns:1fr;}
  .myatt-hero{padding:14px;}
  .myatt-card{padding:14px;}
  .myatt-clock{font-size:1.75rem;}
}
</style>

<div class="myatt-wrap">
    <div id="myatt-alert-box"></div>

    <?php if (!empty($cal['is_holiday'])): ?>
        <div class="alert alert-info" style="margin-bottom:12px;">
            <i class="fas fa-umbrella-beach"></i>
            <span>Today (<?php echo hrms_e($statusData['attendance_date']); ?>) is marked as a holiday: <strong><?php echo hrms_e($cal['holiday_name']); ?></strong>.</span>
        </div>
    <?php elseif (!empty($cal['weekly_off'])): ?>
        <div class="alert alert-info" style="margin-bottom:12px;">
            <i class="fas fa-calendar-week"></i>
            <span>Today (<?php echo hrms_e($statusData['attendance_date']); ?>) is configured as your <strong><?php echo hrms_e(ucfirst($cal['weekly_off'])); ?> Weekly Off</strong>.</span>
        </div>
    <?php endif; ?>

    <div class="myatt-hero">
        <div>
            <h2 class="myatt-emp-name"><?php echo hrms_e($emp['full_name']); ?> <span class="badge violet"><?php echo hrms_e($emp['employee_code']); ?></span></h2>
            <div class="myatt-emp-meta">
                <?php echo hrms_e($emp['department'] ?: 'General'); ?> &middot; <?php echo hrms_e($emp['designation'] ?: ucfirst($emp['staff_category'])); ?>
                &middot; Attendance Mode: <strong><?php echo hrms_e(strtoupper(str_replace('_', ' ', $emp['attendance_mode']))); ?></strong>
            </div>
        </div>
        <div class="myatt-shortcuts">
            <a href="my-attendance-history.php" class="btn btn-sm btn-outline"><i class="fas fa-calendar-check"></i> History</a>
            <a href="my-regularization.php" class="btn btn-sm btn-outline"><i class="fas fa-clock-rotate-left"></i> Regularization</a>
            <a href="my-hrms-notifications.php" class="btn btn-sm btn-outline">
                <i class="fas fa-bell"></i> Notifications
                <?php if ((int)$statusData['unread_notifications_count'] > 0): ?>
                    <span class="badge red" id="myatt-unread-badge"><?php echo (int)$statusData['unread_notifications_count']; ?></span>
                <?php endif; ?>
            </a>
        </div>
    </div>

    <div class="myatt-grid">
        <!-- Primary Punch Card -->
        <div class="myatt-card myatt-punch-card">
            <div style="font-size:.8rem;color:var(--muted-foreground);">
                Attendance Date: <strong id="myatt-att-date"><?php echo hrms_e($statusData['attendance_date']); ?></strong> (<?php echo hrms_e($statusData['business_timezone']); ?>)
            </div>
            <div class="myatt-clock" id="myatt-clock"><?php echo hrms_e(substr($statusData['server_time_local'], 11, 8)); ?></div>

            <div id="myatt-status-badges">
                <?php
                if ($rec) {
                    echo hrms_attendance_status_badge((string)$rec['attendance_status'], (int)$rec['is_late'], (int)$rec['is_regularized']);
                } else {
                    echo '<span class="badge gray">Not Checked In Yet</span>';
                }
                ?>
            </div>

            <div style="width:100%;display:flex;justify-content:center;margin:4px 0;">
                <?php if ($state === 'not_checked_in' && !empty($statusData['can_check_in'])): ?>
                    <button type="button" id="myatt-punch-btn" class="myatt-punch-btn myatt-btn-in" onclick="triggerPunch('check_in')">
                        <i class="fas fa-fingerprint"></i> <span>Check In Now</span>
                    </button>
                <?php elseif ($state === 'checked_in'): ?>
                    <button type="button" id="myatt-punch-btn" class="myatt-punch-btn myatt-btn-out" onclick="triggerPunch('check_out')">
                        <i class="fas fa-right-from-bracket"></i> <span>Check Out Now</span>
                    </button>
                <?php elseif ($state === 'auto_checked_out'): ?>
                    <button type="button" id="myatt-punch-btn" class="myatt-punch-btn myatt-btn-done" disabled>
                        <i class="fas fa-clock-rotate-left"></i> <span>Auto-Closed — Regularize</span>
                    </button>
                <?php else: ?>
                    <button type="button" id="myatt-punch-btn" class="myatt-punch-btn myatt-btn-done" disabled>
                        <i class="fas fa-circle-check"></i> <span><?php echo $state === 'not_checked_in' ? 'Eligibility Expired' : 'Completed For Today'; ?></span>
                    </button>
                <?php endif; ?>
            </div>

            <div class="myatt-gps-status" id="myatt-gps-status">
                <strong><i class="fas fa-location-dot"></i> Geofence / Location:</strong>
                <span id="myatt-gps-text">
                    <?php echo $geo['requires_gps']
                        ? hrms_e($geo['location_name']) . ' (' . hrms_e($geo['enforcement_mode']) . ' mode) — Location checked only when you tap Check In / Check Out.'
                        : hrms_e($geo['location_name']) . ' — GPS not required.'; ?>
                </span>
            </div>

            <div class="myatt-privacy">
                <i class="fas fa-shield-halved" style="margin-top:2px;"></i>
                <span>On-demand GPS only: your location is requested strictly when pressing Check In or Check Out. Background tracking is disabled.</span>
            </div>
        </div>

        <!-- Shift & Today's Metrics -->
        <div class="myatt-card" style="display:flex;flex-direction:column;gap:12px;">
            <div style="font-weight:700;font-size:.98rem;color:var(--foreground);display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
                <span><i class="fas fa-clock"></i> Today's Shift &amp; Summary</span>
                <?php if ($shift): ?>
                    <span class="badge blue"><?php echo hrms_e($shift['shift_name']); ?> (<?php echo hrms_e(substr($shift['start_time'], 0, 5) . ' - ' . substr($shift['end_time'], 0, 5)); ?>)</span>
                <?php endif; ?>
            </div>

            <div class="myatt-kv-list">
                <div class="myatt-kv">
                    <div class="myatt-kv-k">Check-In Time</div>
                    <div class="myatt-kv-v" id="kv-checkin"><?php echo $rec && !empty($rec['check_in_at']) ? hrms_e(substr($rec['check_in_at'], 11, 5)) : '—'; ?></div>
                </div>
                <div class="myatt-kv">
                    <div class="myatt-kv-k">Check-Out Time</div>
                    <div class="myatt-kv-v" id="kv-checkout"><?php echo $rec && !empty($rec['check_out_at']) ? hrms_e(substr($rec['check_out_at'], 11, 5)) : '—'; ?></div>
                </div>
                <div class="myatt-kv">
                    <div class="myatt-kv-k">Worked Duration</div>
                    <div class="myatt-kv-v" id="kv-worked"><?php echo $rec ? hrms_e(hrms_format_minutes_hhmm((int)$rec['worked_minutes'])) : '0h 00m'; ?></div>
                </div>
                <div class="myatt-kv">
                    <div class="myatt-kv-k">Late / Early Exit</div>
                    <div class="myatt-kv-v" id="kv-late-early">
                        <?php
                        $lm = $rec ? (int)$rec['late_minutes'] : 0;
                        $em = $rec ? (int)$rec['early_exit_minutes'] : 0;
                        echo hrms_e(($lm > 0 ? "{$lm}m late" : 'On time') . ($em > 0 ? " / {$em}m early" : ''));
                        ?>
                    </div>
                </div>
                <div class="myatt-kv">
                    <div class="myatt-kv-k">In Geofence Status</div>
                    <div class="myatt-kv-v" id="kv-geoin"><?php echo $rec ? hrms_e(ucwords(str_replace('_', ' ', (string)$rec['geofence_in_status']))) : '—'; ?></div>
                </div>
                <div class="myatt-kv">
                    <div class="myatt-kv-k">Out Geofence Status</div>
                    <div class="myatt-kv-v" id="kv-geoout"><?php echo $rec ? hrms_e(ucwords(str_replace('_', ' ', (string)$rec['geofence_out_status']))) : '—'; ?></div>
                </div>
            </div>

            <?php if (!empty($polUi['break_tracking_enabled'])): ?>
            <div id="myatt-break-section" style="border-top:1px solid var(--border);padding-top:12px;">
                <div style="font-weight:700;font-size:.9rem;margin-bottom:8px;display:flex;justify-content:space-between;align-items:center;">
                    <span><i class="fas fa-mug-hot"></i> Break Tracking</span>
                    <span class="badge gray" id="kv-break-mins">Total: <?php echo $rec ? (int)$rec['break_minutes'] : 0; ?>m</span>
                </div>
                <div id="myatt-break-controls" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                    <?php if ($state === 'checked_in' && !$openBreak): ?>
                        <select id="myatt-break-type" style="flex:1;min-width:130px;">
                            <option value="short">Short Break</option>
                            <option value="lunch">Lunch Break</option>
                            <option value="tea">Tea Break</option>
                            <option value="official">Official Task</option>
                        </select>
                        <button type="button" id="myatt-break-btn" class="btn btn-sm btn-outline" onclick="triggerBreak('break_start', this)"><i class="fas fa-play"></i> Start Break</button>
                    <?php elseif ($state === 'checked_in' && $openBreak): ?>
                        <span class="badge amber">Active <?php echo hrms_e($openBreak['break_type']); ?> break since <?php echo hrms_e(substr($openBreak['break_started_at'], 11, 5)); ?></span>
                        <button type="button" id="myatt-break-btn" class="btn btn-sm btn-primary" onclick="triggerBreak('break_end', this)"><i class="fas fa-stop"></i> End Break</button>
                    <?php else: ?>
                        <span style="font-size:.8rem;color:var(--muted-foreground);"><?php echo $state === 'auto_checked_out' ? 'Session auto-closed by system. Submit a regularization request if needed.' : 'Break controls are available while checked in.'; ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php ob_start(); ?>
<script>
const MYATT_CSRF = <?php echo json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const MYATT_CONFIG = <?php echo json_encode([
    'requires_gps'            => (bool)$geo['requires_gps'],
    'gps_timeout_ms'          => (int)$polUi['gps_timeout_ms'],
    'gps_max_age_ms'          => (int)$polUi['gps_max_age_ms'],
    'gps_max_accuracy_meters' => (int)$polUi['gps_max_accuracy_meters'],
    'server_epoch_ms'         => strtotime($statusData['server_time_utc'] . ' UTC') * 1000,
    'tz'                      => $statusData['business_timezone'],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
let pendingIdempotencyKey = null;
let breakInFlight = false;
let pendingBreakKey = null;
let serverOffsetMs = MYATT_CONFIG.server_epoch_ms - Date.now();

function newIdemKey(prefix) {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
        return prefix + '-' + window.crypto.randomUUID();
    }
    return prefix + '-' + Date.now() + '-' + Math.random().toString(16).slice(2, 10);
}

function showAlert(type, msg) {
    const cls = type === 'ok' ? 'alert-success' : (type === 'warn' ? 'alert-warn' : 'alert-error');
    const box = document.getElementById('myatt-alert-box');
    box.innerHTML = '';
    const d = document.createElement('div');
    d.className = 'alert ' + cls;
    d.style.marginBottom = '12px';
    d.textContent = msg;
    box.appendChild(d);
}

function updateLiveClock() {
    const now = new Date(Date.now() + serverOffsetMs);
    try {
        const fmt = new Intl.DateTimeFormat('en-GB', {
            timeZone: MYATT_CONFIG.tz || 'Asia/Kolkata',
            hour12: false, hour: '2-digit', minute: '2-digit', second: '2-digit'
        });
        document.getElementById('myatt-clock').textContent = fmt.format(now);
    } catch (e) {}
}
setInterval(updateLiveClock, 1000);

function getBrowserGps() {
    return new Promise((resolve) => {
        if (!navigator.geolocation) {
            resolve({ gps_error_code: 'unavailable' });
            return;
        }
        navigator.geolocation.getCurrentPosition(
            (pos) => resolve({
                latitude: pos.coords.latitude,
                longitude: pos.coords.longitude,
                accuracy: pos.coords.accuracy
            }),
            (err) => {
                if (err && err.code === 1) {
                    resolve({ gps_error_code: 'permission_denied' });
                } else {
                    resolve({ gps_error_code: 'unavailable' });
                }
            },
            {
                enableHighAccuracy: true,
                timeout: MYATT_CONFIG.gps_timeout_ms || 15000,
                maximumAge: MYATT_CONFIG.gps_max_age_ms || 30000
            }
        );
    });
}

async function triggerPunch(action) {
    const btn = document.getElementById('myatt-punch-btn');
    const gpsText = document.getElementById('myatt-gps-text');
    if (!btn || btn.disabled) return;
    btn.disabled = true;
    const oldHtml = btn.innerHTML;
    if (!pendingIdempotencyKey) {
        pendingIdempotencyKey = newIdemKey(action);
    }

    try {
        let payload = { action: action, idempotency_key: pendingIdempotencyKey };
        if (MYATT_CONFIG.requires_gps) {
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Acquiring GPS...</span>';
            if (gpsText) gpsText.textContent = 'Requesting high-accuracy browser GPS...';
            const gps = await getBrowserGps();
            payload = Object.assign(payload, gps);
            if (gps.latitude !== undefined && gpsText) {
                gpsText.textContent = 'Location captured (accuracy ~' + Math.round(gps.accuracy || 0) + 'm). Validating with server...';
            }
        }

        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Recording...</span>';
        const resp = await fetch('api/v1/hrms/my-punch.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': MYATT_CSRF, 'Accept': 'application/json' },
            body: JSON.stringify(payload)
        });
        const json = await resp.json();
        if (!resp.ok || !json.success) {
            showAlert('err', json.message || 'Attendance action rejected.');
            if (gpsText && json.message) gpsText.textContent = json.message;
            pendingIdempotencyKey = null;
            btn.disabled = false;
            btn.innerHTML = oldHtml;
            return;
        }
        pendingIdempotencyKey = null;
        showAlert('ok', json.message || 'Attendance saved.');
        setTimeout(() => window.location.reload(), 650);
    } catch (err) {
        showAlert('err', 'Network error while recording attendance. Please try again.');
        btn.disabled = false;
        btn.innerHTML = oldHtml;
    }
}

async function triggerBreak(action, btnEl) {
    if (breakInFlight) return;
    breakInFlight = true;
    const btn = btnEl || document.getElementById('myatt-break-btn');
    const oldHtml = btn ? btn.innerHTML : '';
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Updating...';
    }
    if (!pendingBreakKey) {
        pendingBreakKey = newIdemKey(action);
    }
    const btEl = document.getElementById('myatt-break-type');
    const payload = {
        action: action,
        break_type: btEl ? btEl.value : 'short',
        idempotency_key: pendingBreakKey
    };
    try {
        const resp = await fetch('api/v1/hrms/my-punch.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': MYATT_CSRF, 'Accept': 'application/json' },
            body: JSON.stringify(payload)
        });
        const json = await resp.json();
        if (!resp.ok || !json.success) {
            showAlert('err', json.message || 'Unable to update break.');
            pendingBreakKey = null;
            breakInFlight = false;
            if (btn) { btn.disabled = false; btn.innerHTML = oldHtml; }
            return;
        }
        pendingBreakKey = null;
        showAlert('ok', json.message || 'Break updated.');
        setTimeout(() => window.location.reload(), 500);
    } catch (err) {
        showAlert('err', 'Network error updating break.');
        breakInFlight = false;
        if (btn) { btn.disabled = false; btn.innerHTML = oldHtml; }
    }
}
</script>
<?php
$extra_scripts = ob_get_clean();
include 'includes/admin_footer.php';
